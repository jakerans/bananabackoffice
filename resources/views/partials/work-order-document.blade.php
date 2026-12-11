@use('App\Models\WorkPackageWindow')
@use('App\Support\Money')

@php
    $project = $order->project;
    $package = $order->package;
    $subcontractor = $order->award->subcontractor;
@endphp

<article class="crew-document" aria-labelledby="crew-document-title" data-test="work-order">
    <header class="crew-letterhead">
        <div class="crew-letterhead-brand">
            <img src="{{ $logoSource ?? asset('images/banana-painting-horizontal.png') }}" alt="{{ __('Banana Painting') }}" class="crew-logo">
        </div>
        <div class="crew-letterhead-reference">
            <div class="crew-label">{{ __('Subcontractor work order') }}</div>
            <div>{{ __('Job #:job · Package #:package', ['job' => $project->id, 'package' => $package->id]) }}</div>
            <div class="crew-copy-number">{{ $copy->label() }}</div>
            <div>{{ __('Issued :when', ['when' => $copy->issuedAt->format('M j, Y · g:i A T')]) }}</div>
            <div class="crew-revision">{{ __('Scope') }} · {{ $package->revisions_count > 0 ? __('Revision :number', ['number' => $package->revisions_count]) : __('Original') }}</div>
        </div>
    </header>

    <h1 id="crew-document-title" data-test="work-order-title">{{ $package->name }}</h1>
    @if ($project->title !== $package->name)
        <p class="crew-job">{{ $project->title }}</p>
    @endif
    @if ($order->canBeSent())
        <p class="crew-copy-guide">{{ __('Use the highest numbered crew copy for this package. Disregard drafts and older unnumbered copies.') }}</p>
    @endif
    @unless ($order->canBeSent())
        <div class="crew-draft" data-test="work-order-draft">
            <strong>{{ __('Draft for review') }}</strong>
            <span>{{ __('Awaiting :items.', ['items' => implode(', ', array_map(fn (string $item): string => __($item), $order->missing()))]) }}</span>
        </div>
    @endunless

    <div class="crew-facts">
        <div class="crew-fact" data-test="work-order-when">
            <h2 class="crew-label">{{ __('Work dates') }}</h2>
            <p class="crew-fact-title">{{ WorkPackageWindow::describe($order->firstDay, $order->lastDay) }}</p>
            <p class="crew-muted">{{ trans_choice(':count working day|:count working days', $package->working_days) }} &middot; {{ trans_choice('smallest crew: :count person|smallest crew: :count people', $package->minimum_crew) }}</p>
        </div>
        <div class="crew-fact">
            <h2 class="crew-label">{{ __('Assigned subcontractor') }}</h2>
            <p class="crew-fact-title">{{ $subcontractor->business_name }}</p>
            <p class="crew-muted">{{ $subcontractor->contact_name }}@if ($phone = $subcontractor->phoneForDisplay()) &middot; {{ $phone }}@endif</p>
        </div>
    </div>

    <section class="crew-section" data-test="work-order-where">
        <h2>{{ __('Job site and access') }}</h2>
        <p class="crew-text">{{ $project->property->address }}</p>
        <p class="crew-text"><strong>{{ __('First-day arrival') }}</strong> &middot; {{ ($arrivalWindow = $package->arrivalWindowForCrew()) !== null ? __(':window (site local time)', ['window' => $arrivalWindow]) : __('Time not confirmed') }}</p>
        <p class="crew-text"><strong>{{ __('On arrival or for access') }}</strong> &middot; {{ $package->arrival_contact_name !== null && $package->arrival_contact_phone !== null ? __('Call :name at :phone.', ['name' => $package->arrival_contact_name, 'phone' => $package->arrival_contact_phone]) : __('Contact not confirmed. Ask Production before heading to the site.') }}</p>
        @if (filled($project->handoff?->access))
            <p class="crew-text crew-muted">{{ __('Access: :access', ['access' => $project->handoff->access]) }}</p>
        @endif
    </section>

    <section class="crew-section" data-test="work-order-scope">
        <h2>{{ __('Crew instructions') }}</h2>
        <p class="crew-text">{{ $package->scope }}</p>
        @if ($exclusions = $order->handoffExclusions())
            <p class="crew-text crew-exclusions"><strong>{{ __('Not included') }}</strong> &middot; {{ $exclusions }}</p>
        @endif
    </section>

    <section class="crew-section" data-test="work-order-colors">
        <h2>{{ __('Colors and finishes') }}</h2>
        @if ($order->colors === null)
            <p class="crew-text">{{ __('The colors are not approved by the customer yet.') }}</p>
        @else
            <p class="crew-muted">{{ __('Version :version, approved by the customer on :day.', ['version' => $order->colors->version, 'day' => $order->colors->approved_on?->format('M j, Y')]) }}</p>
            <ul class="crew-colors">
                @foreach ($order->colors->lines as $line)
                    <li wire:key="work-order-color-{{ $line->id }}">
                        <strong>{{ $line->area }} &middot; {{ $line->surface }}</strong>
                        <span>{{ implode(' · ', array_filter([$line->manufacturer, $line->color(), __($line->sheen->label()), $line->product])) }}</span>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    @if ($walkthrough !== null)
        @include('partials.work-order-walkthrough')
    @endif

    @if ($showPay)
        <section class="crew-section crew-pay" data-test="work-order-pay">
            <h2>{{ __('Subcontractor pay') }}</h2>
            <dl>
                <div><dt>{{ __('Payout') }}</dt><dd>{{ Money::format($order->payoutCents) }}</dd></div>
                @if ($order->hasDeduction())
                    <div data-test="work-order-deduction">
                        <dt>{{ __('Insurance deduction: Banana\'s coverage, :rate', ['rate' => $order->rate->percent()]) }}</dt>
                        <dd>-{{ Money::format($order->deductionCents) }}</dd>
                    </div>
                    <div><dt>{{ __('Paid after the deduction') }}</dt><dd>{{ Money::format($order->payoutAfterDeduction()) }}</dd></div>
                @endif
            </dl>
        </section>
    @endif
    @include('partials.work-order-photos')
</article>
