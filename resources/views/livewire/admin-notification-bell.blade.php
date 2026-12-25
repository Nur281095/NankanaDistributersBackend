<div
    wire:poll.10s.keep-alive="checkForNewNotifications"
    data-unread-count="{{ $this->unreadCount }}"
    x-data="{
        toast: null,
        toastTimer: null,
        titleObserver: null,
        init() {
            const baseTitle = document.title.replace(/^\(\d+\)\s*/, '')
            const updateTitle = () => {
                const count = Number(this.$el.dataset.unreadCount)
                document.title = count > 0 ? `(${count}) ${baseTitle}` : baseTitle
            }

            updateTitle()
            this.titleObserver = new MutationObserver(updateTitle)
            this.titleObserver.observe(this.$el, {
                attributes: true,
                attributeFilter: ['data-unread-count'],
            })
        },
        destroy() {
            this.titleObserver?.disconnect()
            clearTimeout(this.toastTimer)
        },
        showToast(notification) {
            this.toast = notification
            clearTimeout(this.toastTimer)
            this.toastTimer = setTimeout(() => this.toast = null, 5000)
        },
    }"
    x-on:admin-notification-received.window="showToast($event.detail)"
    class="flex items-center"
>
    <x-filament::dropdown placement="bottom-end" width="md" teleport>
        <x-slot name="trigger">
            <x-filament::icon-button
                icon="heroicon-o-bell"
                color="gray"
                :badge="$this->unreadCount > 99 ? '99+' : ($this->unreadCount ?: null)"
                badge-color="danger"
                label="Notifications"
                tooltip="Notifications"
            />
        </x-slot>

        <div class="min-w-80 max-w-md">
            <div class="flex items-center justify-between gap-x-4 px-3 py-2">
                <div>
                    <p class="text-sm font-semibold text-gray-950 dark:text-white">Notifications</p>
                    <p class="text-xs text-gray-500 dark:text-gray-400">
                        {{ $this->unreadCount }} unread
                    </p>
                </div>

                @if ($this->unreadCount > 0)
                    <button
                        type="button"
                        wire:click="markAllAsRead"
                        class="text-xs font-medium text-primary-600 hover:text-primary-500 dark:text-primary-400"
                    >
                        Mark all read
                    </button>
                @endif
            </div>

            <div class="max-h-96 overflow-y-auto border-t border-gray-100 dark:border-white/10">
                @forelse ($this->notifications as $notification)
                    <button
                        type="button"
                        wire:key="admin-notification-{{ $notification->id }}"
                        wire:click="openNotification({{ $notification->id }})"
                        class="flex w-full flex-col gap-1 border-b border-gray-100 px-3 py-3 text-left transition hover:bg-gray-50 dark:border-white/10 dark:hover:bg-white/5 {{ $notification->is_read ? '' : 'bg-primary-50/50 dark:bg-primary-400/5' }}"
                    >
                        <span class="flex items-start justify-between gap-x-3">
                            <span class="text-sm font-medium text-gray-950 dark:text-white">
                                {{ $notification->title }}
                            </span>
                            @if (! $notification->is_read)
                                <span class="mt-1.5 h-2 w-2 shrink-0 rounded-full bg-primary-500"></span>
                            @endif
                        </span>
                        <span class="text-xs text-gray-600 dark:text-gray-300">
                            {{ $notification->message }}
                        </span>
                        <span class="text-xs text-gray-400 dark:text-gray-500">
                            {{ $notification->created_at?->diffForHumans() }}
                        </span>
                    </button>
                @empty
                    <p class="px-3 py-8 text-center text-sm text-gray-500 dark:text-gray-400">
                        No notifications yet.
                    </p>
                @endforelse
            </div>

            <a
                href="{{ \App\Filament\Resources\AppNotificationResource::getUrl('index') }}"
                class="block px-3 py-2 text-center text-sm font-medium text-primary-600 hover:bg-gray-50 dark:text-primary-400 dark:hover:bg-white/5"
            >
                View all notifications
            </a>
        </div>
    </x-filament::dropdown>

    <template x-teleport="body">
        <div
            x-cloak
            x-show="toast"
            x-transition:enter="transform ease-out duration-300"
            x-transition:enter-start="-translate-y-5 opacity-0"
            x-transition:enter-end="translate-y-0 opacity-100"
            x-transition:leave="transform ease-in duration-200"
            x-transition:leave-start="translate-y-0 opacity-100"
            x-transition:leave-end="-translate-y-3 opacity-0"
            class="fixed overflow-hidden rounded-xl bg-white shadow-xl ring-1 ring-gray-950/10 dark:bg-gray-900 dark:ring-white/10"
            style="top: 24px; left: 50%; z-index: 100; width: min(calc(100vw - 2rem), 576px); translate: -50% 0;"
            role="status"
            aria-live="polite"
        >
            <button
                type="button"
                x-on:click="toast && $wire.openNotification(toast.notificationId)"
                class="flex w-full items-start gap-3 p-4 text-left hover:bg-gray-50 dark:hover:bg-white/5"
            >
                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-primary-50 text-primary-600 dark:bg-primary-400/10 dark:text-primary-400">
                    <x-filament::icon icon="heroicon-o-bell-alert" class="h-5 w-5" />
                </span>
                <span class="min-w-0 flex-1">
                    <span class="block text-sm font-semibold text-gray-950 dark:text-white" x-text="toast?.title"></span>
                    <span class="mt-1 block text-sm text-gray-600 dark:text-gray-300" x-text="toast?.message"></span>
                    <span class="mt-2 block text-xs font-medium text-primary-600 dark:text-primary-400">Open notification</span>
                </span>
                <span
                    class="text-gray-400 hover:text-gray-600 dark:hover:text-gray-300"
                    x-on:click.stop="toast = null"
                    aria-label="Dismiss notification"
                >
                    <x-filament::icon icon="heroicon-o-x-mark" class="h-5 w-5" />
                </span>
            </button>
        </div>
    </template>
</div>
