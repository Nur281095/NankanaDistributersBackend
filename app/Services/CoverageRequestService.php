<?php

namespace App\Services;

use App\Enums\AdminRole;
use App\Enums\AdminStatus;
use App\Enums\NotificationType;
use App\Exceptions\BusinessException;
use App\Models\Admin;
use App\Models\CustomerAddress;
use App\Models\DeliveryCoverageRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class CoverageRequestService
{
    public function __construct(
        private readonly NotificationService $notificationService,
    ) {}

    public function submit(User $user, int $addressId, int $revision, ?string $shopName, ?string $note): array
    {
        return DB::transaction(function () use ($user, $addressId, $revision, $shopName, $note) {
            $address = CustomerAddress::query()->where('user_id', $user->id)->lockForUpdate()->findOrFail($addressId);
            if ($revision !== $address->location_revision) {
                throw new BusinessException('The location changed. Refresh and retry.', 409, ['location_revision' => ['The location revision is stale.']]);
            }
            $existing = DeliveryCoverageRequest::query()->where('customer_address_id', $address->id)->where('location_revision', $revision)->first();
            if ($existing) {
                return [$existing, false];
            }
            $coverage = app(DeliveryCoverageService::class)->forAddress($address);
            if (! $coverage['can_request_coverage']) {
                throw new BusinessException('This location cannot be submitted for review.');
            }
            $request = DeliveryCoverageRequest::query()->create([
                'user_id' => $user->id, 'customer_address_id' => $address->id, 'location_revision' => $revision,
                'latitude' => $address->latitude, 'longitude' => $address->longitude, 'gps_accuracy_m' => $address->gps_accuracy_m,
                'location_captured_at' => $address->location_captured_at, 'location_saved_at' => $address->location_saved_at,
                'shop_name' => $shopName ?: ($user->shop_name ?: $user->name), 'contact_name' => $address->name,
                'phone' => $address->phone, 'address' => $address->address, 'city' => $address->city,
                'area' => $address->area, 'landmark' => $address->landmark, 'customer_note' => $note,
                'coverage_reason' => $coverage['status'], 'status' => 'pending',
            ]);

            $this->notifyAdmins($request);

            return [$request, true];
        });
    }

    public function decide(Admin $admin, int $requestId, string $decision, ?string $note = null): DeliveryCoverageRequest
    {
        if ($admin->status !== AdminStatus::Active || ! in_array($admin->role, [AdminRole::Admin, AdminRole::Manager], true)) {
            throw new BusinessException('Not authorized.', 403);
        }
        if (! in_array($decision, ['approved', 'rejected', 'superseded'], true) || (in_array($decision, ['rejected', 'superseded'], true) && ! trim($note ?? ''))) {
            throw new BusinessException('A valid decision and reason are required.');
        }

        return DB::transaction(function () use ($admin, $requestId, $decision, $note) {
            $initial = DeliveryCoverageRequest::query()->findOrFail($requestId);
            $address = CustomerAddress::query()->lockForUpdate()->findOrFail($initial->customer_address_id);
            $request = DeliveryCoverageRequest::query()->lockForUpdate()->findOrFail($requestId);
            if ($request->user_id !== $address->user_id || $request->location_revision !== $address->location_revision || ($decision === 'superseded' ? $request->status !== 'approved' : $request->status !== 'pending')) {
                throw new BusinessException('This request is no longer actionable.', 409);
            }
            if ($decision === 'superseded') {
                $request->update(['status' => $decision, 'superseded_at' => now(), 'superseded_by_admin_id' => $admin->id, 'superseded_reason' => $note]);
            } else {
                $request->update(['status' => $decision, 'reviewed_at' => now(), 'reviewed_by_admin_id' => $admin->id, 'decision_note' => $note]);
            }

            $this->notifyUser($request, $decision, $note);

            return $request->fresh();
        });
    }

    private function notifyAdmins(DeliveryCoverageRequest $request): void
    {
        $admins = Admin::query()
            ->where('status', AdminStatus::Active)
            ->whereIn('role', [AdminRole::Admin, AdminRole::Manager])
            ->get();

        foreach ($admins as $admin) {
            $this->notificationService->queueForAdmin(
                $admin,
                'Delivery area request',
                $request->shop_name.' asked for delivery outside the area.',
                NotificationType::Admin,
                ['type' => 'delivery_coverage_changed', 'status' => 'pending'],
                'delivery_coverage_request',
                $request->id,
            );
        }
    }

    private function notifyUser(DeliveryCoverageRequest $request, string $decision, ?string $note): void
    {
        $user = User::query()->find($request->user_id);

        if ($user === null) {
            return;
        }

        $message = match ($decision) {
            'approved' => 'Your delivery area request was approved.',
            'rejected' => 'Your delivery area request was rejected: '.$note,
            'superseded' => 'Your delivery area approval was withdrawn: '.$note,
        };

        $this->notificationService->queueForUser(
            $user,
            'Delivery area',
            $message,
            NotificationType::System,
            ['type' => 'delivery_coverage_changed', 'status' => $decision, 'address_id' => (int) $request->customer_address_id],
            'delivery_coverage_request',
            $request->id,
        );
    }
}
