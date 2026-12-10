<?php

namespace App\Http\Requests\Inventory;

use App\Domain\Inventory\ProductLabelPdf;
use App\Http\Requests\StrictRequest;
use Illuminate\Validation\Rule;

/** GET /products/{id}/labels/pdf query (D4 Print barcode labels): copies 1-200, layout roll|a4, show_price (default true). */
class ProductLabelRequest extends StrictRequest
{
    protected function allowedFields(): array
    {
        return ['copies', 'layout', 'show_price'];
    }

    public function rules(): array
    {
        return [
            'copies' => ['sometimes', 'integer', 'min:1', 'max:200'],
            'layout' => ['sometimes', Rule::in(ProductLabelPdf::LAYOUTS)],
            'show_price' => ['sometimes', 'in:true,false,1,0'],
        ];
    }

    public function messages(): array
    {
        return ['copies.max' => 'Print at most 200 labels at a time', 'copies.min' => 'Print at least 1 label'];
    }

    public function copies(): int
    {
        return (int) $this->query('copies', '1');
    }

    public function layout(): string
    {
        return (string) $this->query('layout', 'roll');
    }

    public function showPrice(): bool
    {
        return in_array((string) $this->query('show_price', 'true'), ['true', '1'], true);
    }
}
