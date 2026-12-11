<?php

namespace App\Domain\Inventory;

use App\Domain\Shared\Money;
use App\Domain\Shared\Taka;
use App\Models\Product;
use App\Support\CurrentCompany;
use Barryvdh\DomPDF\Facade\Pdf;

/**
 * GET /products/{id}/labels/pdf (D4 Print barcode labels; SKU and barcodes): `copies` labels with the item's name, the
 * Code 128 barcode of its code (SKU), the code in text and optionally the selling price per base unit.
 *   roll: one 50 x 25 mm label per page, for thermal label printers;
 *   a4:   3 x 8 labels of 70 x 37 mm on an A4 sheet (the common sticker sheet), filled row by row.
 */
final class ProductLabelPdf
{
    public const LAYOUTS = ['roll', 'a4'];

    /** 1 mm in PDF points. */
    private const MM = 72 / 25.4;

    public function __construct(private readonly BarcodeService $barcodes, private readonly CurrentCompany $current) {}

    public function render(Product $product, int $copies, string $layout, bool $showPrice): string
    {
        $product->loadMissing('unit');
        // An item not priced yet (0.00) gets no price on its label rather than "Tk 0.00".
        $showPrice = $showPrice && Money::of((string) $product->selling_price)->isPositive();
        $label = [
            'name' => $product->name,
            'code' => $product->code,
            'barcode' => $this->barcodes->code128($product->code)['image'],
            'price' => $showPrice ? 'Tk '.Taka::format(Money::of((string) $product->selling_price), symbol: false).($product->unit ? ' / '.$product->unit->name : '') : null,
            'company' => $this->current->company()->name,
        ];
        $paper = $layout === 'roll' ? [0, 0, 50 * self::MM, 25 * self::MM] : 'a4';

        return Pdf::loadView('pdf.product-labels', ['label' => $label, 'copies' => $copies, 'layout' => $layout])
            ->setPaper($paper)->setOption('isFontSubsettingEnabled', true)->output();
    }
}
