<section class="space-y-5 p-5 text-sm sm:p-8" data-test="estimate-notes">
    <div class="border-b border-slate-200 pb-5">
        <h2 class="text-lg font-semibold">{{ __('Notes') }}</h2>
        <p class="mt-1 text-slate-600">{{ __('For staff only. These notes stay off the customer estimate and work order.') }}</p>
    </div>
    @include('partials.estimate-note', ['field' => 'internal_notes', 'placeholder' => __('Add Note'), 'icon' => 'pencil-square'])
</section>
