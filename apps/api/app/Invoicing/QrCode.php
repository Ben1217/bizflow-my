<?php

namespace App\Invoicing;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use SensitiveParameter;

/**
 * Draws a QR code as lines and not as pixels, so it stays sharp in print and PHP needs no extension for images.
 */
class QrCode
{
    // Only for the proportions, because the PDF sets the real size.
    private const SIZE = 400;

    // In squares. Scanners need this much white around the code.
    private const BORDER = 4;

    /**
     * @return string an address that holds the image itself
     */
    public static function image(#[SensitiveParameter] string $text): string
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle(self::SIZE, self::BORDER), new SvgImageBackEnd));
        // Level M still works when about 15% of the code is damaged, for example by a fold.
        $svg = $writer->writeString($text, ecLevel: ErrorCorrectionLevel::M());

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}
