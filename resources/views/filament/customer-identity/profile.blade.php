@if (filled($identity['name']))
    <span class="flex min-w-0 items-center gap-3 text-sm">
        <span class="relative flex h-10 w-10 shrink-0 items-center justify-center overflow-hidden rounded-full bg-gray-100 font-semibold uppercase text-gray-600 dark:bg-gray-800 dark:text-gray-300" aria-hidden="true">
            {{ $identity['initials'] }}
            @if ($identity['photo'])
                <img src="{{ $identity['photo'] }}" alt="" class="absolute inset-0 h-full w-full object-cover" loading="lazy" width="40" height="40">
            @endif
        </span>
        <span class="min-w-0">
            <span class="block break-words font-medium text-gray-950 dark:text-white">{{ $identity['name'] }}</span>
            @if (filled($identity['shop']))
                <span class="block break-words text-gray-700 dark:text-gray-200">{{ $identity['shop'] }}</span>
            @endif
            @if (filled($identity['area']))
                <span class="block break-words text-xs text-gray-500 dark:text-gray-400">{{ $identity['area'] }}</span>
            @endif
        </span>
    </span>
@else
    <span class="text-sm text-gray-500 dark:text-gray-400">{{ $emptyLabel ?? '—' }}</span>
@endif
