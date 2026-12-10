<?php

namespace App\Domain\Inventory;

use Picqer\Barcode\Renderers\SvgRenderer;
use Picqer\Barcode\Types\TypeCode128;

/**
 * Code 128 barcodes of item codes (SKU and barcodes): the preview on the product form and the printed labels. Item codes
 * are capital letters, digits and dashes, all inside Code 128's character set. Images are SVG, so they print sharp at any
 * label size and need no image extension (the PHP image has no GD).
 */
final class BarcodeService
{
    /** Width of the narrowest bar in SVG units; the height is in the same units. */
    private const MODULE = 2;

    private const HEIGHT = 60;

    /** @return array{format: string, value: string, image: string} the Barcode schema */
    public function code128(string $value): array
    {
        return ['format' => 'code128', 'value' => $value, 'image' => 'data:image/svg+xml;base64,'.base64_encode($this->svg($value))];
    }

    /** The SVG document of the barcode, bars only (the caller prints the code under it). */
    public function svg(string $value): string
    {
        $barcode = (new TypeCode128)->getBarcode($value);

        return (new SvgRenderer)->render($barcode, $barcode->getWidth() * self::MODULE, self::HEIGHT);
    }
}
