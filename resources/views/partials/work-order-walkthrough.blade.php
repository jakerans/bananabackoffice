<section class="crew-section crew-walkthrough" data-test="work-order-walkthrough">
    <div class="crew-walkthrough-code">
        <img src="{{ $walkthrough->qrImage }}" alt="{{ __('QR code for the walkthrough or project shared by Sales') }}">
    </div>
    <div class="crew-walkthrough-details">
        <h2>{{ __('Project walkthrough') }}</h2>
        <p>{{ __('Scan for the video or project Sales shared with the crew.') }}</p>
        <a href="{{ $walkthrough->url }}" target="_blank" rel="noopener noreferrer">{{ __('Open the walkthrough or project') }}</a>
    </div>
</section>
