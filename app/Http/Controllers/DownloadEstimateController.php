<?php

namespace App\Http\Controllers;

use App\Models\AgreementWording;
use App\Models\Estimate;
use App\Models\EstimateOption;
use App\Models\Lead;
use App\Support\Pricing\CustomerEstimateRows;
use App\Support\Pricing\EstimatePricing;
use App\Support\Projects\EstimateWorkOrder;
use App\Support\Projects\WorkFromEstimate;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\File;

class DownloadEstimateController extends Controller
{
    public function __invoke(Lead $lead, Estimate $estimate, EstimateOption $option, string $document, EstimatePricing $pricing): Response
    {
        abort_unless($estimate->location_id === $lead->location_id, 404);
        $estimate->setRelation('lead', $lead)->loadMissing(['location', 'lead.property', 'proposal.property']);
        $option->setRelation('estimate', $estimate);
        $priced = $pricing->price($estimate, $option);
        $crew = $document === 'work-order';
        $title = $crew ? __('Work Order') : __('Estimate');
        $contents = $crew ? [
            'work' => EstimateWorkOrder::fromPricing($priced),
            'instructions' => WorkFromEstimate::crewNotes($estimate, $option),
            'productDescription' => $estimate->product_description,
        ] : [
            'rows' => CustomerEstimateRows::for($option, $priced),
            'priced' => $priced,
            'description' => $option->description,
            'scope' => $estimate->presentationScope(),
            'deposit' => $estimate->depositCentsOn($priced->subtotalCents - $priced->discountCents),
            'terms' => AgreementWording::current(),
        ];

        $options = new Options;
        $options->setAllowedProtocols(['data://'])
            ->setIsRemoteEnabled(false)
            ->setIsPhpEnabled(false)
            ->setIsJavascriptEnabled(false)
            ->setDefaultMediaType('print')
            ->setDefaultFont('DejaVu Sans')
            ->setIsFontSubsettingEnabled(true);

        $pdf = new Dompdf($options);
        $pdf->setPaper('letter');
        $pdf->loadHtml(view('partials.estimate-pdf', [
            'title' => $title,
            'number' => $estimate->id,
            'location' => $estimate->location->name,
            'customer' => $estimate->recipientName(),
            'address' => $estimate->proposal->property->address ?? $lead->property?->address,
            'optionName' => $option->name,
            'logoSource' => 'data:image/png;base64,'.base64_encode(File::get(public_path('images/banana-painting-horizontal.png'))),
            ...$contents,
        ])->render(), 'UTF-8');
        $pdf->render();

        $canvas = $pdf->getCanvas();
        $font = $pdf->getFontMetrics()->getFont('DejaVu Sans');
        $footer = 'Banana Painting  ·  '.$title.' #'.$estimate->id.($crew ? '  ·  '.__('Draft') : '');
        $canvas->page_text(47, $canvas->get_height() - 29, $footer, $font, 8, [0.26, 0.26, 0.26]);
        $canvas->page_text($canvas->get_width() - 112, $canvas->get_height() - 29, __('Page :page of :total', ['page' => '{PAGE_NUM}', 'total' => '{PAGE_COUNT}']), $font, 8, [0.26, 0.26, 0.26]);

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="banana-'.$document.'-'.$estimate->id.'-'.$option->id.'.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
