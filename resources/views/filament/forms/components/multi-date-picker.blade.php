@php
    $maxDate = $getMaxDate();
    $statePath = $getStatePath();
    $today = now('Asia/Karachi')->toDateString();
@endphp

<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <div
        x-data="{
            state: $wire.$entangle('{{ $statePath }}'),
            maxDate: @js($maxDate),
            today: @js($today),
            month: new Date(new Date().getFullYear(), new Date().getMonth(), 1),
            weekdays: ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'],
            init() {
                this.state = Array.isArray(this.state) ? [...new Set(this.state)].sort() : []

                if (this.state.length) {
                    const [year, month] = this.state[0].split('-').map(Number)
                    this.month = new Date(year, month - 1, 1)
                }
            },
            monthLabel() {
                return this.month.toLocaleDateString('en-US', { month: 'long', year: 'numeric' })
            },
            days() {
                const year = this.month.getFullYear()
                const month = this.month.getMonth()
                const firstWeekday = new Date(year, month, 1).getDay()
                const daysInMonth = new Date(year, month + 1, 0).getDate()
                const pad = (value) => String(value).padStart(2, '0')

                return Array.from({ length: 42 }, (_, index) => {
                    const day = index - firstWeekday + 1

                    if (day < 1 || day > daysInMonth) {
                        return null
                    }

                    return {
                        date: `${year}-${pad(month + 1)}-${pad(day)}`,
                        day,
                    }
                })
            },
            isSelected(date) {
                return this.state.includes(date)
            },
            isDisabled(date) {
                return ! date || (this.maxDate && date > this.maxDate)
            },
            toggle(date) {
                if (this.isDisabled(date)) {
                    return
                }

                if (this.isSelected(date)) {
                    this.state = this.state.filter((selectedDate) => selectedDate !== date)

                    return
                }

                // The list defaults to today. Selecting another day first retains the
                // existing single-date behaviour, then each later tap adds a date.
                if (this.state.length === 1 && this.state[0] === this.today) {
                    this.state = [date]

                    return
                }

                this.state = [...this.state, date].sort()
            },
            previousMonth() {
                this.month = new Date(this.month.getFullYear(), this.month.getMonth() - 1, 1)
            },
            nextMonth() {
                this.month = new Date(this.month.getFullYear(), this.month.getMonth() + 1, 1)
            },
            showToday() {
                const [year, month] = this.today.split('-').map(Number)
                this.month = new Date(year, month - 1, 1)
            },
            clear() {
                this.state = []
            },
            resetToToday() {
                this.state = [this.today]
                this.showToday()
            },
            formatDate(date) {
                const [year, month, day] = date.split('-').map(Number)

                return new Date(year, month - 1, day).toLocaleDateString('en-US', {
                    day: 'numeric',
                    month: 'short',
                    year: 'numeric',
                })
            },
        }"
        class="rounded-lg border border-gray-200 bg-gray-50 p-4 dark:border-white/10 dark:bg-white/5"
    >
        <div class="mb-3 flex items-center justify-between gap-3">
            <button type="button" x-on:click="previousMonth()" class="rounded-md p-2 text-gray-600 hover:bg-gray-200 hover:text-gray-950 dark:text-gray-300 dark:hover:bg-white/10 dark:hover:text-white" aria-label="Previous month">
                <x-heroicon-m-chevron-left class="h-5 w-5" />
            </button>
            <button type="button" x-on:click="showToday()" x-text="monthLabel()" class="rounded-md px-3 py-1.5 text-sm font-semibold text-gray-950 hover:bg-gray-200 dark:text-white dark:hover:bg-white/10"></button>
            <button type="button" x-on:click="nextMonth()" class="rounded-md p-2 text-gray-600 hover:bg-gray-200 hover:text-gray-950 dark:text-gray-300 dark:hover:bg-white/10" aria-label="Next month">
                <x-heroicon-m-chevron-right class="h-5 w-5" />
            </button>
        </div>

        <div class="grid grid-cols-7 gap-1 text-center text-xs font-medium text-gray-500 dark:text-gray-400">
            <template x-for="weekday in weekdays" :key="weekday"><div x-text="weekday"></div></template>
        </div>

        <div class="mt-2 grid grid-cols-7 gap-1" role="grid" aria-label="Order dates">
            <template x-for="(item, index) in days()" :key="index">
                <div class="aspect-square">
                    <template x-if="item">
                        <button
                            type="button"
                            x-on:click="toggle(item.date)"
                            x-bind:disabled="isDisabled(item.date)"
                            x-text="item.day"
                            x-bind:class="{
                                'bg-primary-600 text-white hover:bg-primary-500': isSelected(item.date),
                                'text-gray-950 hover:bg-gray-200 dark:text-white dark:hover:bg-white/10': ! isSelected(item.date) && ! isDisabled(item.date),
                                'cursor-not-allowed text-gray-300 dark:text-gray-600': isDisabled(item.date),
                            }"
                            class="flex h-full w-full items-center justify-center rounded-md text-sm font-medium transition"
                        ></button>
                    </template>
                </div>
            </template>
        </div>

        <div class="mt-4 flex flex-wrap gap-2" x-show="state.length" x-cloak>
            <template x-for="date in state" :key="date">
                <button type="button" x-on:click="toggle(date)" class="inline-flex items-center gap-1 rounded-full bg-primary-50 px-2.5 py-1 text-xs font-semibold text-primary-700 hover:bg-primary-100 dark:bg-primary-500/15 dark:text-primary-300">
                    <span x-text="formatDate(date)"></span><span aria-hidden="true">×</span>
                </button>
            </template>
        </div>

        <div class="mt-4 flex items-center justify-between border-t border-gray-200 pt-3 dark:border-white/10">
            <button type="button" x-on:click="clear()" class="text-sm font-semibold text-danger-600 hover:text-danger-500">Clear all</button>
            <button type="button" x-on:click="resetToToday()" class="text-sm font-semibold text-primary-600 hover:text-primary-500">Today</button>
        </div>
        <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">Select one or more dates. Selecting an active date removes it. Leaving all dates clear shows today’s orders.</p>
    </div>
</x-dynamic-component>
