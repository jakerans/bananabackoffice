<?php

namespace App\Support\Projects;

use App\Models\ProjectHandoff;
use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

final readonly class WorkOrderWalkthrough
{
    private function __construct(public string $url, public string $qrImage) {}

    public static function fromHandoff(?ProjectHandoff $handoff): ?self
    {
        $url = $handoff?->company_cam_url;
        if ($url === null || ! ProjectHandoff::isValidCompanyCamUrl($url)) {
            return null;
        }

        $writer = new Writer(new ImageRenderer(new RendererStyle(360, 4), new SvgImageBackEnd));
        $svg = $writer->writeString($url, ecLevel: ErrorCorrectionLevel::M());

        return new self($url, 'data:image/svg+xml;base64,'.base64_encode($svg));
    }
}
