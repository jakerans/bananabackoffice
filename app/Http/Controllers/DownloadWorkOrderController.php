<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\WorkPackage;
use App\Support\Projects\WorkOrder;
use App\Support\Projects\WorkOrderPhotos;
use App\Support\Projects\WorkOrderWalkthrough;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\File;

class DownloadWorkOrderController extends Controller
{
    public function __invoke(Project $project, WorkPackage $workPackage): Response
    {
        $project->loadMissing(['location', 'property', 'handoff', 'colorSpecifications.lines']);
        $workPackage->loadMissing(['currentAward.subcontractor.locations', 'currentAward.subcontractor.complianceRecords'])->loadCount('revisions');
        $order = WorkOrder::for($project, $workPackage) ?? abort(404);

        $options = new Options;
        $options->setAllowedProtocols(['data://'])
            ->setIsRemoteEnabled(false)
            ->setIsPhpEnabled(false)
            ->setIsJavascriptEnabled(false)
            ->setDefaultMediaType('print')
            ->setDefaultFont('DejaVu Sans')
            ->setIsFontSubsettingEnabled(true);

        $document = new Dompdf($options);
        $document->setPaper('letter');
        $document->loadHtml(view('partials.work-order-pdf', [
            'order' => $order,
            'showPay' => true,
            'crewPhotos' => WorkOrderPhotos::for($workPackage, embed: true),
            'walkthrough' => WorkOrderWalkthrough::fromHandoff($project->handoff),
            'logoSource' => 'data:image/png;base64,'.base64_encode(File::get(public_path('images/banana-painting-horizontal.png'))),
            'documentStyles' => File::get(resource_path('css/work-order-document.css')),
        ])->render(), 'UTF-8');
        $document->render();

        $revision = (int) $workPackage->getAttribute('revisions_count');
        $edition = $revision > 0 ? __('Revision :number', ['number' => $revision]) : __('Original');
        $draft = ! $order->canBeSent();
        $reference = __('Job #:job · Package #:package', ['job' => $project->id, 'package' => $workPackage->id]);
        $canvas = $document->getCanvas();
        $font = $document->getFontMetrics()->getFont('DejaVu Sans');
        $footer = 'Banana Painting  ·  '.$reference.'  ·  '.$edition.($draft ? '  ·  '.__('Draft') : '');
        $canvas->page_text(47, $canvas->get_height() - 29, $footer, $font, 8, [0.26, 0.26, 0.26]);
        $canvas->page_text($canvas->get_width() - 112, $canvas->get_height() - 29, __('Page :page of :total', ['page' => '{PAGE_NUM}', 'total' => '{PAGE_COUNT}']), $font, 8, [0.26, 0.26, 0.26]);

        $filename = 'banana-work-order-'.$project->id.'-'.$workPackage->id.'-'.($revision > 0 ? 'revision-'.$revision : 'original').($draft ? '-draft' : '').'.pdf';

        return response($document->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
