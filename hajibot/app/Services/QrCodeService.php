<?php

namespace App\Services;

use chillerlan\QRCode\Output\QRMarkupSVG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

class QrCodeService
{
    public function svg(string $data): string
    {
        $options = new QROptions([
            'outputInterface' => QRMarkupSVG::class,
            'outputBase64' => false,
            'svgAddXmlHeader' => false,
            'drawLightModules' => false,
            'connectPaths' => true,
            'cssClass' => 'w-full h-full text-slate-900 dark:text-white',
        ]);

        return (string) (new QRCode($options))->render($data);
    }

    /**
     * Safe `<img src="data:image/svg+xml;base64,...">` data URI (no raw `{!! !!}` SVG injection needed).
     */
    public function dataUri(string $data): string
    {
        $options = new QROptions([
            'outputInterface' => QRMarkupSVG::class,
            'outputBase64' => false,
            'svgAddXmlHeader' => true,
            'drawLightModules' => true,
            'connectPaths' => true,
        ]);

        $svg = (string) (new QRCode($options))->render($data);

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}
