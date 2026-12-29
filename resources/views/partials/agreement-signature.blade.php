@use('App\Actions\Agreements\SignAgreement')
@use('App\Models\Agreement')

<section
    id="sign-to-accept"
    @class([
        'flex scroll-mt-6 flex-col',
        'gap-2 p-4 pb-0' => $online ?? false,
        'gap-5 rounded-2xl border border-zinc-200 bg-card p-6 sm:p-8' => ! ($online ?? false),
    ])
    data-test="signing"
    x-data="{
        typed: false,
        lines: [],
        pointer: null,
        points: 0,
        submitting: false,
        watcher: null,
        init() {
            this.size();
            this.watcher = new ResizeObserver(() => this.size());
            this.watcher.observe(this.$refs.pad);
        },
        destroy() {
            this.watcher?.disconnect();
        },
        chooseMethod(type) {
            if (this.typed !== type) {
                this.typed = type;
                this.$wire.agreed = false;
            }
            if (type) this.$nextTick(() => this.$refs.typedName.focus());
        },
        clearSignature() {
            this.$wire.agreed = false;
            if (this.typed) {
                this.$wire.signerName = '';
                this.$refs.typedName.focus();
            } else {
                this.clear();
                this.$refs.drawButton.focus();
            }
        },
        get ready() {
            const name = this.$wire.signerName.trim();
            if (this.submitting || !this.$wire.agreed || !name) return false;
            return this.typed ? /\p{L}/u.test(name) : this.pointer === null
                && this.points >= {{ SignAgreement::FEWEST_POINTS }}
                && this.points <= {{ SignAgreement::MOST_POINTS }}
                && this.lines.length <= {{ SignAgreement::MOST_LINES }};
        },
        async accept() {
            if (!this.ready) return;
            this.submitting = true;
            try {
                if (this.typed) {
                    await this.$wire.signTyped();
                } else {
                    const pad = this.$refs.pad;
                    const ratio = (pad.width / pad.height) / ({{ Agreement::SIGNATURE_WIDTH }} / {{ Agreement::SIGNATURE_HEIGHT }});
                    const x = Math.min(1, ratio), y = Math.min(1, 1 / ratio);
                    const signature = this.lines.map(line => line.map(([a, b]) => [
                        (a - 0.5) * x + 0.5, (b - 0.5) * y + 0.5,
                    ]));
                    await this.$wire.sign(signature);
                }
            } finally {
                this.submitting = false;
            }
        },
        size() {
            const pad = this.$refs.pad;
            if (!pad || !pad.clientWidth || !pad.clientHeight) return;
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
            if (event.button !== 0 || this.pointer !== null || this.submitting) return;
            this.$refs.pad.setPointerCapture(event.pointerId);
            this.pointer = event.pointerId;
            this.lines.push([this.at(event)]);
            this.points++;
            this.draw();
        },
        move(event) {
            if (event.pointerId !== this.pointer) return;
            this.lines[this.lines.length - 1].push(this.at(event));
            this.points++;
            this.draw();
        },
        stop(event) {
            if (event.pointerId === this.pointer) this.pointer = null;
        },
        clear() {
            this.pointer = null;
            this.points = 0;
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
    @unless ($online ?? false)
        <flux:heading size="lg" level="2">{{ __('Sign to accept') }}</flux:heading>
        <p class="text-sm text-zinc-600">{{ __('Signing will not charge you.') }}</p>
        <flux:input wire:model="signerName" :label="__('Your full name')" autocomplete="off" class="max-w-md" data-test="signer-name" />
        <flux:checkbox wire:model="agreed" :label="__('I have read and agree to the :title, and accept this option at this price.', ['title' => $this->wording->title])" data-test="signer-agrees" />
    @endunless

    <div class="flex flex-col gap-2">
        @if ($online ?? false)
            <div role="group" aria-label="{{ __('Signature method') }}" class="flex self-start rounded-lg bg-(--quote-pale) p-1 text-sm"
                 x-on:keydown.right.prevent="$refs.typeButton.focus()" x-on:keydown.left.prevent="$refs.drawButton.focus()">
                @foreach (['draw' => 'Draw', 'type' => 'Type'] as $method => $label)
                    <button type="button" data-test="method-{{ $method }}" x-ref="{{ $method }}Button" wire:key="signature-{{ $method }}"
                            class="min-h-9 min-w-[80px] rounded-md px-3 font-semibold text-zinc-600 hover:bg-white/60 aria-pressed:bg-ink aria-pressed:text-card aria-pressed:shadow-sm"
                            x-bind:aria-pressed="{{ $method === 'type' ? 'typed' : '!typed' }}"
                            x-on:click="chooseMethod(@js($method === 'type'))">{{ __($label) }}</button>
                @endforeach
            </div>
            <div x-cloak x-bind:hidden="!typed" class="relative">
                <input type="text" x-ref="typedName" wire:model="signerName" maxlength="200" autocomplete="name"
                    aria-label="{{ __('Type your full name to sign') }}" aria-describedby="typed-signature-help" placeholder="{{ __('Type your name') }}"
                    class="h-[168px] w-full rounded-[10px] border border-(--quote-border) bg-white px-6 pt-9 font-serif text-2xl italic placeholder:font-sans placeholder:text-base placeholder:not-italic placeholder:text-zinc-600 focus:outline-2 focus:-outline-offset-2 focus:outline-(--quote-blue) sm:text-3xl" data-test="typed-name">
                <span id="typed-signature-help" class="pointer-events-none absolute inset-x-6 bottom-4 border-t border-zinc-200 pt-1 text-[13px] text-zinc-600">{{ __('Your typed name is your signature') }}</span>
            </div>
        @else
            <div class="flex items-end justify-between gap-3">
                <flux:label>{{ __('Sign here') }}</flux:label>
                <flux:button size="sm" variant="ghost" x-on:click="clear()" data-test="clear-signature">{{ __('Clear') }}</flux:button>
            </div>
        @endif
        <div class="relative" x-show="!typed">
            <canvas
                x-ref="pad"
                x-on:pointerdown.prevent="start($event)"
                x-on:pointermove.prevent="move($event)"
                x-on:pointerup="stop($event)"
                x-on:pointercancel="stop($event)"
                x-on:lostpointercapture="stop($event)"
                class="block w-full touch-none rounded-xl border-2 border-dashed border-zinc-300 bg-white text-ink"
                style="aspect-ratio: {{ Agreement::SIGNATURE_WIDTH }} / {{ Agreement::SIGNATURE_HEIGHT }}"
                role="img"
                aria-label="{{ __('Signature box: sign with a finger or a stylus') }}"
                data-test="signature-pad"
            ></canvas>
            @if ($online ?? false)
                <div class="pointer-events-none absolute inset-x-6 bottom-4 border-t border-zinc-200 pt-1 text-[13px] text-zinc-600">{{ __('Sign here') }}</div>
            @endif
        </div>
        @if ($online ?? false)
            <button type="button" class="min-h-8 self-start rounded px-2 text-[13px] text-zinc-600 hover:bg-zinc-50 disabled:opacity-50"
                    x-on:click="clearSignature()" x-bind:disabled="typed ? !$wire.signerName : !lines.length" data-test="clear-signature">{{ __('Clear signature') }}</button>
            <p role="alert" x-cloak x-show="!typed && (points > {{ SignAgreement::MOST_POINTS }} || lines.length > {{ SignAgreement::MOST_LINES }})" class="text-sm text-red-700">
                {{ __('Clear the signature and draw a shorter one.') }}
            </p>
            <p class="text-sm text-zinc-600">
                @if ($this->details['property'])
                    <span class="block font-medium text-(--quote-ink)">{{ $this->details['property'] }}</span>
                @endif
                {{ __('Signing will not charge you.') }}
            </p>
            <details class="group rounded-lg border border-zinc-200 bg-white px-4 py-3" data-test="accept-details" x-ref="agreementDetails"
                     x-on:toggle="if ($el.open) $refs.agreementToggle.scrollIntoView({ block: 'start' })">
                <summary x-ref="agreementToggle" class="cursor-pointer list-none text-zinc-600 [&::-webkit-details-marker]:hidden">{{ \App\Support\Agreements\AgreementDetails::depositLine($this->details) }}
                    <span class="inline-flex items-center gap-1 align-bottom font-medium text-(--quote-blue)">{{ __('Estimate and Terms') }} <flux:icon.chevron-down variant="micro" class="group-open:rotate-180" /></span>
                </summary>
                <x-agreement.summary :details="$this->details" class="mt-4 p-4!" />
                <x-agreement.wording :wording="$this->wording" :toc="false" class="pt-4" />
                <button type="button" class="mt-3 inline-flex min-h-10 items-center gap-1 rounded-md px-2 font-medium text-(--quote-blue) hover:bg-white" data-test="return-signature"
                        x-on:click="$refs.agreementDetails.open = false; $refs.agreementToggle.focus({ preventScroll: true }); $el.closest('dialog').scrollTop = 0">
                    <flux:icon.chevron-up variant="micro" /> {{ __('Back to signature') }}
                </button>
            </details>
        @endif
    </div>

    @if ($online ?? false)
        <div x-show="!typed">
            <input type="text" wire:model="signerName" maxlength="200" autocomplete="name" aria-label="{{ __('Your full name') }}"
                   placeholder="{{ __('Your full name') }}" class="min-h-10 w-full rounded-md border border-(--quote-border) bg-white px-3 text-base" data-test="signer-name">
        </div>
        <flux:error name="signerName" />
        <flux:checkbox wire:model="agreed" :label="__('I have read and agree to the :title, and accept this option at this price.', ['title' => $this->wording->title])" data-test="signer-agrees" />
    @endif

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

    @if ($online ?? false)
        <footer class="-mx-4 mt-2 flex flex-wrap items-center justify-end gap-3 border-t border-(--quote-border) bg-card p-3">
            <button type="button" class="me-auto min-h-9 rounded px-2 text-zinc-600 hover:bg-zinc-50"
                    wire:click="{{ $this->rows['optional'] || $this->rows['added'] ? 'backToOptions' : 'backToEstimate' }}" wire:loading.attr="disabled" data-test="back-accept">
                {{ __('Back') }}
            </button>
            <span class="text-zinc-600 tabular-nums">{{ __('Total') }} <strong class="font-semibold text-(--quote-ink)" data-test="signature-price">{{ \App\Support\Money::format($this->details['total_cents'], showCents: true) }}</strong></span>
            <button type="button" class="min-h-9 rounded-md px-3 font-medium" disabled data-test="sign-agreement"
                    x-bind:disabled="!ready" x-on:click="accept()">
                {{ __('Accept Estimate') }}
            </button>
        </footer>
    @else
        <div class="flex flex-wrap justify-end gap-2">
            <flux:button variant="primary" class="h-auto! min-h-11 max-w-full whitespace-normal! py-2 text-center"
                x-on:click="$wire.sign(JSON.parse(JSON.stringify(lines)))" data-test="sign-agreement">
                {{ __('Sign and accept :amount', ['amount' => \App\Support\Money::format($this->details['total_cents'], showCents: true)]) }}
            </flux:button>
        </div>
    @endif
</section>
