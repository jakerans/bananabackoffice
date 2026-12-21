<section
    id="sign-to-accept"
    class="flex scroll-mt-6 flex-col gap-5 rounded-2xl border border-zinc-200 bg-card p-6 sm:p-8"
    data-test="signing"
    x-data="{
        lines: [],
        drawing: false,
        watcher: null,
        init() {
            this.size();
            this.watcher = new ResizeObserver(() => this.size());
            this.watcher.observe(this.$refs.pad);
        },
        destroy() {
            this.watcher?.disconnect();
        },
        size() {
            const pad = this.$refs.pad;
            if (! pad) return;
            const box = pad.getBoundingClientRect();
            const ratio = window.devicePixelRatio || 1;
            pad.width = Math.round(box.width * ratio);
            pad.height = Math.round(box.height * ratio);
            this.draw();
        },
        at(event) {
            const box = this.$refs.pad.getBoundingClientRect();
            const clamp = (value) => Math.min(1, Math.max(0, value));

            return [clamp((event.clientX - box.left) / box.width), clamp((event.clientY - box.top) / box.height)];
        },
        start(event) {
            this.$refs.pad.setPointerCapture(event.pointerId);
            this.drawing = true;
            this.lines.push([this.at(event)]);
            this.draw();
        },
        move(event) {
            if (! this.drawing) return;
            this.lines[this.lines.length - 1].push(this.at(event));
            this.draw();
        },
        stop() {
            this.drawing = false;
        },
        clear() {
            this.lines = [];
            this.draw();
        },
        draw() {
            const pad = this.$refs.pad;
            if (! pad) return;
            const context = pad.getContext('2d');
            context.clearRect(0, 0, pad.width, pad.height);
            context.lineWidth = 3 * (window.devicePixelRatio || 1);
            context.lineCap = 'round';
            context.lineJoin = 'round';
            context.strokeStyle = getComputedStyle(pad).color;

            for (const line of this.lines) {
                context.beginPath();
                line.forEach(([across, down], index) => context[index === 0 ? 'moveTo' : 'lineTo'](across * pad.width, down * pad.height));
                if (line.length === 1) context.lineTo(line[0][0] * pad.width + 0.5, line[0][1] * pad.height);
                context.stroke();
            }
        },
    }"
>
    @if ($online ?? false)
        <h2 class="text-lg font-semibold">{{ __('Accept Estimate - :amount', ['amount' => \App\Support\Money::format($this->details['total_cents'], showCents: true)]) }}</h2>
    @else
        <flux:heading size="lg" level="2">{{ __('Sign to accept') }}</flux:heading>
    @endif

    <flux:input wire:model="signerName" :label="__('Your full name')" autocomplete="off" class="max-w-md" data-test="signer-name" />

    <flux:checkbox wire:model="agreed" :label="__('I have read and agree to the :title, and accept this option at this price.', ['title' => $this->wording->title])" data-test="signer-agrees" />

    <div class="flex flex-col gap-2">
        <div class="flex items-end justify-between gap-3">
            <flux:label>{{ __('Sign here') }}</flux:label>
            <flux:button size="sm" variant="ghost" x-on:click="clear()" data-test="clear-signature">{{ __('Clear') }}</flux:button>
        </div>
        <canvas
            x-ref="pad"
            x-on:pointerdown.prevent="start($event)"
            x-on:pointermove.prevent="move($event)"
            x-on:pointerup="stop()"
            x-on:pointercancel="stop()"
            class="block w-full touch-none rounded-xl border-2 border-dashed border-zinc-300 bg-white text-ink"
            style="aspect-ratio: {{ \App\Models\Agreement::SIGNATURE_WIDTH }} / {{ \App\Models\Agreement::SIGNATURE_HEIGHT }}"
            role="img"
            aria-label="{{ __('Signature box: sign with a finger or a stylus') }}"
            data-test="signature-pad"
        ></canvas>
    </div>

    {{-- The name and the tick show their own; everything else signing refused is listed here. --}}
    @php($refusals = collect($errors->getMessages())->except(['signerName', 'agreed'])->flatten())
    @if ($refusals->isNotEmpty())
        <div role="alert" class="rounded-lg border border-red-300 bg-red-50 p-4 text-sm text-ink" data-test="sign-refused">
            <ul class="flex flex-col gap-1">
                @foreach ($refusals as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="flex flex-wrap justify-end gap-2">
        <flux:button variant="primary" class="h-auto! min-h-11 max-w-full whitespace-normal! py-2 text-center"
            x-on:click="$wire.sign(JSON.parse(JSON.stringify(lines)))" data-test="sign-agreement">
            {{ ($online ?? false) ? __('Accept Estimate') : __('Sign and accept :amount', ['amount' => \App\Support\Money::format($this->details['total_cents'], showCents: true)]) }}
        </flux:button>
    </div>
</section>
