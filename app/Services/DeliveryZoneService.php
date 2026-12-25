<?php

namespace App\Services;

use App\Enums\AdminRole;
use App\Enums\AdminStatus;
use App\Exceptions\BusinessException;
use App\Models\Admin;
use App\Models\DeliveryZone;
use App\Support\Delivery\GeometryValidator;
use Illuminate\Support\Facades\DB;

class DeliveryZoneService
{
    public function __construct(private readonly GeometryValidator $validator) {}

    /** Save an independently versioned draft while leaving active coverage unchanged. */
    public function saveDraft(Admin $admin, int $zoneId, array $geometry, int $expectedDraftVersion): DeliveryZone
    {
        $this->validator->validate($geometry);

        return DB::transaction(function () use ($admin, $zoneId, $geometry, $expectedDraftVersion) {
            $this->authorize($admin);
            $zone = DeliveryZone::query()->lockForUpdate()->findOrFail($zoneId);
            $this->assertVersion($zone, $expectedDraftVersion);
            $zone->draft_geometry = $geometry;
            $zone->draft_version++;
            $zone->save();

            return $zone->fresh();
        });
    }

    /** Activate the exact draft version reviewed by the administrator. */
    public function activate(Admin $admin, int $zoneId, int $expectedDraftVersion): DeliveryZone
    {
        return DB::transaction(function () use ($admin, $zoneId, $expectedDraftVersion) {
            $reviewer = $this->authorize($admin);
            $zone = DeliveryZone::query()->lockForUpdate()->findOrFail($zoneId);
            $this->assertVersion($zone, $expectedDraftVersion);
            if (! is_array($zone->draft_geometry)) {
                throw new BusinessException('There is no draft boundary to activate.', 422);
            }
            $this->validator->validate($zone->draft_geometry);
            $zone->geometry = $zone->draft_geometry;
            $zone->draft_geometry = null;
            $zone->draft_version++;
            $zone->geometry_version++;
            $zone->status = 'active';
            $zone->reviewed_by_admin_id = $reviewer->id;
            $zone->reviewed_at = now();
            $zone->save();

            return $zone->fresh();
        });
    }

    public function archive(Admin $admin, int $zoneId, int $expectedGeometryVersion): DeliveryZone
    {
        return DB::transaction(function () use ($admin, $zoneId, $expectedGeometryVersion) {
            $this->authorize($admin);
            $zone = DeliveryZone::query()->lockForUpdate()->findOrFail($zoneId);
            if ($zone->geometry_version !== $expectedGeometryVersion) {
                throw new BusinessException('The active boundary changed. Refresh and retry.', 409);
            }
            if ($zone->status !== 'archived') {
                $zone->status = 'archived';
                $zone->geometry_version++;
                $zone->save();
            }

            return $zone->fresh();
        });
    }

    private function authorize(Admin $admin): Admin
    {
        $reviewer = Admin::query()->whereKey($admin->id)->lockForUpdate()->first();
        if (! $reviewer || $reviewer->status !== AdminStatus::Active || ! in_array($reviewer->role, [AdminRole::Admin, AdminRole::Manager], true)) {
            throw new BusinessException('Not authorized to manage delivery zones.', 403);
        }

        return $reviewer;
    }

    private function assertVersion(DeliveryZone $zone, int $expected): void
    {
        if ($zone->draft_version !== $expected) {
            throw new BusinessException('The draft boundary changed. Refresh and retry.', 409);
        }
    }
}
