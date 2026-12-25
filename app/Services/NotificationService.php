<?php

namespace App\Services;

use App\Enums\AccountType;
use App\Enums\NotificationType;
use App\Enums\OrderStatus;
use App\Exceptions\BusinessException;
use App\Jobs\SendAppNotificationJob;
use App\Jobs\SendPushNotificationJob;
use App\Models\Admin;
use App\Models\AppNotification;
use App\Models\Offer;
use App\Models\Order;
use App\Models\OrderStatusLog;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Foundation\Bus\PendingDispatch;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class NotificationService
{
    public function queueOfferAnnouncement(Offer $offer, User $user): void
    {
        $notification = AppNotification::query()->firstOrCreate(
            ['announced_offer_id' => $offer->id, 'user_id' => $user->id],
            [
                'title' => $offer->title,
                'message' => 'A new offer is available. View the eligible products in the app.',
                'type' => NotificationType::Offer,
                'reference_type' => 'offer',
                'reference_id' => $offer->id,
                'data' => ['event' => 'offer_available', 'offer_id' => $offer->id],
            ],
        );

        if ($notification->wasRecentlyCreated) {
            $this->dispatchWithNotification(SendAppNotificationJob::dispatch($notification->id, customer: true), $notification);
        }
    }

    public function queueOrderStatusChange(int $userId, OrderStatusLog $transition): void
    {
        if ($transition->old_status === null || $transition->old_status === $transition->new_status) {
            return;
        }

        $message = match ($transition->new_status) {
            OrderStatus::Received => 'Your order has been received.',
            OrderStatus::Packed => 'Your order has been packed.',
            OrderStatus::OnWay => 'Your order is on its way.',
            OrderStatus::Delivered => 'Your order has been delivered.',
            OrderStatus::Cancelled => 'Your order has been cancelled.',
            OrderStatus::OutOfStock => 'Your order could not be fulfilled because the items are out of stock.',
        };

        $notification = AppNotification::query()->firstOrCreate(
            ['order_status_log_id' => $transition->id],
            [
                'user_id' => $userId,
                'title' => 'Order update',
                'message' => $message,
                'type' => NotificationType::Order,
                'reference_type' => 'order',
                'reference_id' => $transition->order_id,
                'data' => [
                    'event' => 'order_status_changed',
                    'order_id' => $transition->order_id,
                    'new_status' => $transition->new_status->value,
                ],
            ],
        );

        if ($notification->wasRecentlyCreated) {
            $this->dispatchWithNotification(SendAppNotificationJob::dispatch($notification->id, customer: true), $notification);
        }
    }

    /**
     * In-app and push notice of a points change, for shops only. Call inside the transaction
     * that writes the ledger: the push goes out only once it commits.
     *
     * @param  'points_earned'|'points_returned'|'points_adjusted'  $event
     */
    public function queuePointsNotice(int $userId, string $event, int $points, ?Order $order = null, ?string $reason = null): void
    {
        $user = $points === 0 ? null : User::query()->find($userId);

        if ($user === null || $user->account_type !== AccountType::Shop) {
            return;
        }

        $amount = abs($points).(abs($points) === 1 ? ' point' : ' points');

        [$title, $message] = match ($event) {
            'points_earned' => ['Points earned', "You earned {$amount} on order {$order?->order_number}."],
            'points_returned' => ['Points returned', "{$amount} returned from order {$order?->order_number}."],
            'points_adjusted' => ['Points adjusted', ($points > 0 ? "{$amount} added" : "{$amount} removed").": {$reason}"],
        };

        $this->queueForUser(
            $user,
            $title,
            $message,
            NotificationType::System,
            array_filter(['event' => $event, 'points' => $points, 'order_id' => $order?->id], fn ($value) => $value !== null),
            'loyalty',
            $order?->id,
        );
    }

    /**
     * @param  array<string, mixed>|null  $data
     */
    public function createForUser(
        User $user,
        string $title,
        string $message,
        NotificationType $type,
        ?array $data = null,
        ?string $referenceType = null,
        ?int $referenceId = null,
    ): AppNotification {
        $notification = $this->storeNotification(
            userId: $user->id,
            adminId: null,
            title: $title,
            message: $message,
            type: $type,
            data: $data,
            referenceType: $referenceType,
            referenceId: $referenceId,
        );

        $this->dispatchPushForNotification($notification);

        return $notification;
    }

    /**
     * @param  array<string, mixed>|null  $data
     */
    public function createForAdmin(
        Admin $admin,
        string $title,
        string $message,
        NotificationType $type,
        ?array $data = null,
        ?string $referenceType = null,
        ?int $referenceId = null,
    ): AppNotification {
        return $this->storeNotification(
            userId: null,
            adminId: $admin->id,
            title: $title,
            message: $message,
            type: $type,
            data: $data,
            referenceType: $referenceType,
            referenceId: $referenceId,
        );
    }

    /**
     * @param  array<string, mixed>|null  $data
     */
    public function queueForUser(
        User $user,
        string $title,
        string $message,
        NotificationType $type,
        ?array $data = null,
        ?string $referenceType = null,
        ?int $referenceId = null,
    ): AppNotification {
        $notification = $this->storeNotification(
            userId: $user->id,
            adminId: null,
            title: $title,
            message: $message,
            type: $type,
            data: $data,
            referenceType: $referenceType,
            referenceId: $referenceId,
        );

        $this->dispatchWithNotification(SendAppNotificationJob::dispatch($notification->id, customer: true), $notification);

        return $notification;
    }

    /**
     * @param  array<string, mixed>|null  $data
     */
    public function queueForAdmin(
        Admin $admin,
        string $title,
        string $message,
        NotificationType $type,
        ?array $data = null,
        ?string $referenceType = null,
        ?int $referenceId = null,
    ): AppNotification {
        $notification = $this->storeNotification(
            userId: null,
            adminId: $admin->id,
            title: $title,
            message: $message,
            type: $type,
            data: $data,
            referenceType: $referenceType,
            referenceId: $referenceId,
        );

        SendAppNotificationJob::dispatch($notification->id)->afterCommit();

        return $notification;
    }

    public function deliverQueuedNotification(int $notificationId): void
    {
        $notification = AppNotification::query()->find($notificationId);

        if ($notification === null || $notification->user_id === null) {
            return;
        }

        $this->dispatchPushForNotification($notification);
    }

    public function paginateForUser(
        User $user,
        int $page,
        int $perPage,
        ?bool $isRead = null,
    ): LengthAwarePaginator {
        $query = AppNotification::query()
            ->where('user_id', $user->id)
            ->orderByDesc('created_at');

        if ($isRead !== null) {
            $query->where('is_read', $isRead);
        }

        return $query->paginate(perPage: $perPage, page: $page);
    }

    public function unreadCountForUser(User $user): int
    {
        return AppNotification::query()
            ->where('user_id', $user->id)
            ->where('is_read', false)
            ->count();
    }

    public function findForUser(User $user, int $notificationId): AppNotification
    {
        $notification = AppNotification::query()
            ->where('user_id', $user->id)
            ->whereKey($notificationId)
            ->first();

        if ($notification === null) {
            throw new BusinessException(
                'Notification not found.',
                Response::HTTP_NOT_FOUND,
            );
        }

        return $notification;
    }

    public function markAsRead(User $user, AppNotification $notification): AppNotification
    {
        if ($notification->user_id !== $user->id) {
            throw new BusinessException(
                'Notification not found.',
                Response::HTTP_NOT_FOUND,
            );
        }

        if ($notification->is_read) {
            return $notification;
        }

        $notification->update([
            'is_read' => true,
            'read_at' => now(),
        ]);

        return $notification->fresh();
    }

    public function markAsReadForAdmin(AppNotification $notification): AppNotification
    {
        if ($notification->admin_id === null) {
            throw new BusinessException(
                'Only admin notifications can be marked as read here.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        if ($notification->is_read) {
            return $notification;
        }

        $notification->update([
            'is_read' => true,
            'read_at' => now(),
        ]);

        return $notification->fresh();
    }

    public function markAllAsReadForUser(User $user): int
    {
        return AppNotification::query()
            ->where('user_id', $user->id)
            ->where('is_read', false)
            ->update([
                'is_read' => true,
                'read_at' => now(),
            ]);
    }

    public function markAllAsReadForAdmin(Admin $admin): int
    {
        return AppNotification::query()
            ->where('admin_id', $admin->id)
            ->where('is_read', false)
            ->update([
                'is_read' => true,
                'read_at' => now(),
            ]);
    }

    private function dispatchPushForNotification(AppNotification $notification): void
    {
        if ($notification->user_id === null) {
            return;
        }

        DB::transaction(function () use ($notification): void {
            /** @var AppNotification|null $locked */
            $locked = AppNotification::query()
                ->lockForUpdate()
                ->whereKey($notification->id)
                ->first();

            if ($locked === null || $locked->user_id === null) {
                return;
            }

            $data = $locked->data ?? [];

            if (($data['push_dispatched'] ?? false) === true) {
                return;
            }

            $data['push_dispatched'] = true;
            $locked->update(['data' => $data]);

            $this->dispatchWithNotification(SendPushNotificationJob::dispatch(
                userId: (int) $locked->user_id,
                title: $locked->title,
                body: $locked->message,
                data: $this->buildPushData($locked->type, $data, $locked->reference_type, $locked->reference_id),
                notificationId: $locked->id,
            ), $locked);
        });
    }

    private function dispatchWithNotification(PendingDispatch $job, AppNotification $notification): void
    {
        $queue = config('queue.connections.'.($job->getJob()->connection ?? config('queue.default')));
        $database = $queue['connection'] ?? config('database.default');
        if (($queue['driver'] ?? null) === 'database' && $database === $notification->getConnection()->getName()) {
            // The database worker only sees the job after this transaction commits.
            $job->beforeCommit();

            return;
        }

        $job->afterCommit();
    }

    /**
     * @param  array<string, mixed>|null  $data
     */
    private function storeNotification(
        ?int $userId,
        ?int $adminId,
        string $title,
        string $message,
        NotificationType $type,
        ?array $data,
        ?string $referenceType,
        ?int $referenceId,
    ): AppNotification {
        return AppNotification::query()->create([
            'user_id' => $userId,
            'admin_id' => $adminId,
            'title' => $title,
            'message' => $message,
            'type' => $type,
            'data' => $data,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'is_read' => false,
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $data
     * @return array<string, mixed>
     */
    private function buildPushData(
        NotificationType $type,
        ?array $data,
        ?string $referenceType,
        ?int $referenceId,
    ): array {
        $payload = array_merge(
            [
                'type' => $type->value,
                'reference_type' => $referenceType ?? '',
                'reference_id' => $referenceId,
            ],
            $data ?? [],
        );

        unset($payload['push_dispatched'], $payload['push_sent']);

        return $payload;
    }
}
