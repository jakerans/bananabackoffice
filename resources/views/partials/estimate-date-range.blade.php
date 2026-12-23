@use('Carbon\CarbonImmutable')

@php
    $today = CarbonImmutable::today(config('app.display_timezone'));
    $sunday = $today->startOfWeek(CarbonImmutable::SUNDAY);
    $monthStart = $today->startOfMonth();
    $yearStart = $today->startOfYear();
    $presets = [
        'this-week' => [__('This Week'), $sunday, $sunday->addDays(6)],
        'last-week' => [__('Last Week'), $sunday->subWeek(), $sunday->subDay()],
        'last-month' => [__('Last Month'), $monthStart->subMonth(), $monthStart->subDay()],
        'this-month' => [__('This Month'), $monthStart, $today->endOfMonth()],
        'last-30' => [__('Last 30 Days'), $today->subDays(29), $today],
        'last-45' => [__('Last 45 Days'), $today->subDays(44), $today],
        'this-year' => [__('This Year'), $yearStart, $today->endOfYear()],
        'last-year' => [__('Last Year'), $yearStart->subYear(), $yearStart->subDay()],
        'all-time' => [__('All Time'), null, null],
    ];
@endphp

<div class="relative grid min-w-0 grid-cols-2 items-start gap-2"
    x-data="{
        today: '{{ $today->toDateString() }}',
        trigger: '',
        choosingEnd: false,
        start: '',
        end: '',
        cursor: '',
        month: {{ $today->year * 12 + $today->month - 1 }},
        position: {},
        format(iso) {
            return iso ? new Date(iso).toLocaleDateString('en-US', { timeZone: 'UTC', month: 'short', day: 'numeric', year: 'numeric' }) : 'Select Date';
        },
        monthOf(iso) {
            const date = new Date(iso);
            return date.getUTCFullYear() * 12 + date.getUTCMonth();
        },
        days(number) {
            const first = new Date(Date.UTC(Math.floor(number / 12), number % 12, 1));
            const count = new Date(Date.UTC(first.getUTCFullYear(), first.getUTCMonth() + 1, 0)).getUTCDate();
            return Array.from({ length: count }, (_, index) => {
                const date = new Date(first);
                date.setUTCDate(index + 1);
                return { label: index + 1, iso: date.toISOString().slice(0, 10), column: index === 0 ? first.getUTCDay() + 1 : 'auto' };
            });
        },
        place() {
            const box = this.$refs[this.trigger].getBoundingClientRect();
            const width = Math.min(720, document.documentElement.clientWidth - 16);
            const left = Math.max(8, Math.min(box.left - 316, document.documentElement.clientWidth - width - 8));
            const top = Math.max(8, Math.min(box.bottom + 2, window.innerHeight - 390));
            this.position = { left: left + 'px', top: top + 'px', maxHeight: (window.innerHeight - top - 36) + 'px' };
        },
        showCalendar(field) {
            if (this.trigger === field) return this.closeCalendar();
            this.trigger = field;
            this.choosingEnd = field === 'toDate';
            this.start = this.$wire.filters.fromDate;
            this.end = this.$wire.filters.toDate;
            this.cursor = this.$wire.filters[field] || this.start || this.end || this.today;
            this.month = this.monthOf(this.cursor);
            this.place();
            this.$nextTick(() => {
                this.$refs.calendar.scrollTop = 0;
                this.$refs.calendar.focus({ preventScroll: true });
            });
        },
        closeCalendar() {
            const button = this.$refs[this.trigger];
            this.trigger = '';
            this.$nextTick(() => button?.focus({ preventScroll: true }));
        },
        stage(from, to) {
            this.$wire.filters.fromDate = from;
            this.$wire.filters.toDate = to;
            this.closeCalendar();
        },
        pick(iso) {
            this.cursor = iso;
            if (this.choosingEnd && (!this.start || iso >= this.start)) {
                this.end = iso;
                this.choosingEnd = false;
            } else {
                this.start = iso;
                this.end = '';
                this.choosingEnd = true;
            }
        },
        changeMonth(number) {
            this.month = Math.max(1200, Math.min(number, 119998));
            this.cursor = this.days(this.month)[0].iso;
        },
        move(event, iso) {
            const delta = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 }[event.key];
            if (!delta) return;
            event.preventDefault();
            const next = new Date(iso);
            next.setUTCDate(next.getUTCDate() + delta);
            if (next.getUTCFullYear() < 100 || next.getUTCFullYear() > 9999) return;
            this.cursor = next.toISOString().slice(0, 10);
            const target = this.monthOf(this.cursor);
            if (target < this.month || target > this.month + 1) this.month = target;
            this.$nextTick(() => this.$refs.calendar.querySelector('[data-date=\'' + this.cursor + '\']')?.focus());
        },
    }"
    x-on:keydown.escape="if (trigger) { $event.stopPropagation(); closeCalendar() }"
    x-on:resize.window="if (trigger) place()"
    x-on:click.outside="trigger = ''"
>
    @foreach (['from' => __('From'), 'to' => __('To')] as $key => $label)
        <div wire:key="estimate-date-{{ $key }}" class="grid min-w-0 gap-1">
            <span id="estimate-date-{{ $key }}-label">{{ $label }}</span>
            <button type="button" x-ref="{{ $key }}Date" data-test="estimate-date-{{ $key }}" aria-haspopup="dialog"
                    aria-labelledby="estimate-date-{{ $key }}-label estimate-date-{{ $key }}-text" aria-controls="estimate-date-picker"
                    x-bind:aria-expanded="trigger === '{{ $key }}Date'" x-on:click="showCalendar('{{ $key }}Date')"
                    class="flex h-[38px] min-w-0 items-center justify-between gap-1 rounded border border-(--quote-border) px-2 text-start text-base aria-expanded:border-(--quote-blue) aria-expanded:ring-1 aria-expanded:ring-(--quote-blue)">
                <span id="estimate-date-{{ $key }}-text" class="truncate" x-bind:class="{ 'text-zinc-400': !$wire.filters.{{ $key }}Date }"
                      x-text="format($wire.filters.{{ $key }}Date)"></span>
                <flux:icon.pencil variant="micro" class="shrink-0 text-zinc-400 max-sm:hidden" />
            </button>
            <flux:error name="filters.{{ $key }}Date" />
        </div>
    @endforeach

    <div x-cloak x-show="trigger" x-bind:style="position" x-ref="calendar" x-trap.noautofocus.noreturn="!!trigger"
        role="dialog" tabindex="-1" aria-label="{{ __('Date range') }}" data-test="estimate-date-picker" id="estimate-date-picker"
        class="fixed z-50 w-[min(720px,calc(100vw-16px))] overflow-y-auto overscroll-contain rounded border border-zinc-200 bg-white text-sm shadow-lg outline-none [scrollbar-gutter:stable]">
        <div class="border-b border-zinc-200 px-3 pt-4 pb-5 sm:px-13 sm:pt-7">
            <p class="mb-4 ps-1 font-medium text-(--quote-muted) uppercase">{{ __('Jump to') }}</p>
            <div class="flex flex-wrap gap-2">
                @foreach ($presets as $key => [$label, $from, $to])
                    <button wire:key="estimate-date-{{ $key }}" type="button" data-test="estimate-date-{{ $key }}"
                            x-on:click="stage('{{ $from?->toDateString() }}', '{{ $to?->toDateString() }}')"
                            class="h-8 rounded bg-zinc-100 px-3 text-xs text-zinc-900 hover:bg-zinc-300">{{ $label }}</button>
                @endforeach
            </div>
        </div>
        <div class="grid grid-cols-1 gap-6 px-2 pt-5 pb-7 min-[690px]:grid-cols-2 min-[690px]:px-6 min-[690px]:py-10">
            @foreach ([0, 1] as $offset)
                <div wire:key="estimate-calendar-{{ $offset }}" class="min-w-0">
                    <div class="flex items-center justify-center gap-2 min-[690px]:gap-4 {{ $offset === 0 ? 'min-[690px]:pe-10' : 'min-[690px]:ps-10' }}">
                        @if ($offset === 0)
                            <button type="button" x-on:click="changeMonth(month - 1)" data-test="estimate-date-previous"
                                    aria-label="{{ __('Previous month') }}" class="grid size-8 place-items-center rounded hover:bg-zinc-100">
                                <flux:icon.chevron-left variant="micro" />
                            </button>
                        @endif
                        <select aria-label="{{ $offset === 0 ? __('First month') : __('Second month') }}"
                                x-on:change="changeMonth(month + Number($event.target.value) - ((month + {{ $offset }}) % 12))"
                                class="h-8! w-[116px]! min-w-0 rounded border border-(--quote-border) bg-white px-1 text-sm!">
                            @foreach (range(1, 12) as $monthNumber)
                                <option wire:key="month-{{ $offset }}-{{ $monthNumber }}" value="{{ $monthNumber - 1 }}" x-bind:selected="(month + {{ $offset }}) % 12 === {{ $monthNumber - 1 }}">
                                    {{ $yearStart->month($monthNumber)->format('F') }}
                                </option>
                            @endforeach
                        </select>
                        <select aria-label="{{ $offset === 0 ? __('First year') : __('Second year') }}"
                                x-on:change="changeMonth(month + (Number($event.target.value) - Math.floor((month + {{ $offset }}) / 12)) * 12)"
                                class="h-8! w-[78px]! min-w-0 rounded border border-(--quote-border) bg-white px-1 text-sm!">
                            <template x-for="year in Array.from({length: 21}, (_, i) => Math.floor((month + {{ $offset }}) / 12) + i - 10)" x-bind:key="year">
                                <option x-bind:selected="year === Math.floor((month + {{ $offset }}) / 12)" x-bind:value="year" x-text="year"></option>
                            </template>
                        </select>
                        @if ($offset === 1)
                            <button type="button" x-on:click="changeMonth(month + 1)" data-test="estimate-date-next"
                                    aria-label="{{ __('Next month') }}" class="grid size-8 place-items-center rounded hover:bg-zinc-100">
                                <flux:icon.chevron-right variant="micro" />
                            </button>
                        @endif
                    </div>
                    <div class="grid grid-cols-7 text-center text-xs">
                        @foreach (['SU', 'MO', 'TU', 'WE', 'TH', 'FR', 'SA'] as $weekday)
                            <span wire:key="weekday-{{ $offset }}-{{ $weekday }}" class="pt-2 pb-0.5">{{ $weekday }}</span>
                        @endforeach
                    </div>
                    <div class="grid grid-cols-7 gap-y-1 min-[690px]:gap-y-4 min-[690px]:pt-2">
                        <template x-for="day in days(month + {{ $offset }})" x-bind:key="day.iso">
                            <button type="button" x-bind:data-date="day.iso" x-bind:aria-label="format(day.iso)"
                                x-bind:style="{ gridColumnStart: day.column }" x-on:click="pick(day.iso)" x-on:keydown="move($event, day.iso)"
                                x-bind:tabindex="cursor === day.iso ? 0 : -1" x-bind:aria-current="day.iso === today ? 'date' : null"
                                x-bind:aria-pressed="day.iso === start || day.iso === end || (day.iso > start && start !== '' && day.iso < end)"
                                x-bind:class="{
                                    'bg-(--quote-blue) text-white': day.iso === start || day.iso === end,
                                    'bg-wall-teal/10': start && day.iso > start && day.iso < end,
                                    'ring-1 ring-wall-teal': day.iso === today,
                                }"
                                class="h-10 rounded hover:bg-wall-teal/15 hover:text-(--quote-ink) min-[690px]:h-11" x-text="day.label">
                            </button>
                        </template>
                    </div>
                </div>
            @endforeach
        </div>
        <div class="sticky bottom-0 flex items-center justify-between gap-2 bg-white px-3 py-3 sm:px-6">
            <button type="button" data-test="estimate-date-clear" x-on:click="stage('', '')" class="min-h-9 px-1">{{ __('Clear') }}</button>
            <span aria-live="polite" class="text-center text-xs" x-text="[start, end].filter(Boolean).map(iso => format(iso)).join(' – ')"></span>
            <button type="button" data-test="estimate-date-confirm" x-on:click="stage(start, end)"
                    class="h-[38px] rounded bg-banana px-4 font-nav font-semibold text-ink hover:bg-banana/85">{{ __('Confirm') }}</button>
        </div>
    </div>
</div>
