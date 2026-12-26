<?php

namespace App\Livewire;

use App\Filament\Resources\AppNotificationResource;
use App\Filament\Resources\OrderResource;
use App\Models\Admin;
use App\Models\AppNotification;
use App\Services\NotificationService;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Component;

class AdminNotificationBell extends Component
{
    public int $lastKnownNotificationId = 0;

    public function mount(): void
    {
        $admin = $this->admin();

        if ($admin === null) {
            return;
        }

        $this->lastKnownNotificationId = (int) (AppNotification::query()
            ->where('admin_id', $admin->id)
            ->max('id') ?? 0);
    }

    #[Computed]
    public function notifications(): Collection
    {
        $admin = $this->admin();

        if ($admin === null) {
            return collect();
        }

        return AppNotification::query()
            ->where('admin_id', $admin->id)
            ->latest()
            ->limit(8)
            ->get();
    }

    #[Computed]
    public function unreadCount(): int
    {
        $admin = $this->admin();

        if ($admin === null) {
            return 0;
        }

        return AppNotification::query()
            ->where('admin_id', $admin->id)
            ->where('is_read', false)
            ->count();
    }

    public function markAllAsRead(NotificationService $notificationService): void
    {
        $admin = $this->admin();

        if ($admin === null) {
            return;
        }

        $notificationService->markAllAsReadForAdmin($admin);
        unset($this->notifications, $this->unreadCount);
    }

    public function checkForNewNotifications(): void
    {
        $admin = $this->admin();

        if ($admin === null) {
            return;
        }

        $newNotifications = AppNotification::query()
            ->where('admin_id', $admin->id)
            ->whereKeyNot($this->lastKnownNotificationId)
            ->where('id', '>', $this->lastKnownNotificationId)
            ->latest('id')
            ->get();

        if ($newNotifications->isEmpty()) {
            return;
        }

        /** @var AppNotification $latestNotification */
        $latestNotification = $newNotifications->first();
        $this->lastKnownNotificationId = (int) $latestNotification->id;
        unset($this->notifications, $this->unreadCount);

        $count = $newNotifications->count();

        $this->dispatch(
            'admin-notification-received',
            notificationId: $latestNotification->id,
            title: $count === 1 ? $latestNotification->title : $count.' new notifications',
            message: $count === 1
                ? $latestNotification->message
                : 'Open notifications to review the latest order updates.',
        );
    }

    public function openNotification(int $notificationId, NotificationService $notificationService): void
    {
        $admin = $this->admin();

        if ($admin === null) {
            return;
        }

        $notification = AppNotification::query()
            ->where('admin_id', $admin->id)
            ->whereKey($notificationId)
            ->first();

        if ($notification === null) {
            return;
        }

        $notificationService->markAsReadForAdmin($notification);
        unset($this->notifications, $this->unreadCount);

        if ($notification->reference_type === 'order' && $notification->reference_id !== null) {
            $this->redirect(OrderResource::getUrl('view', ['record' => $notification->reference_id]));

            return;
        }

        $this->redirect(AppNotificationResource::getUrl('view', ['record' => $notification]));
    }

    public function render()
    {
        return view('livewire.admin-notification-bell');
    }

    private function admin(): ?Admin
    {
        $admin = auth('admin')->user();

        return $admin instanceof Admin ? $admin : null;
    }
}
