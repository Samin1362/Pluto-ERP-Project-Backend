<?php

namespace App\Http\Requests\Inventory;

use App\Http\Requests\StrictRequest;
use App\Support\CurrentCompany;
use Illuminate\Validation\Rule;

/** GET /products/code-preview query (SKU and barcodes; D2): the category whose series to number, or a typed code to check. */
class ProductCodePreviewRequest extends StrictRequest
{
    protected function allowedFields(): array
    {
        return ['category_id', 'code'];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->query('code'))) {
            $code = mb_strtoupper(trim($this->query('code')));
            $this->merge(['code' => $code === '' ? null : $code]);
        }
    }

    public function rules(): array
    {
        $company = app(CurrentCompany::class)->id();

        return [
            'category_id' => ['sometimes', 'nullable', 'integer', Rule::exists('product_categories', 'id')->where('company_id', $company)],
            'code' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^[A-Z0-9][A-Z0-9-]*$/'],
        ];
    }

    public function messages(): array
    {
        return ['code.regex' => 'Use capital letters, digits and dashes, e.g. OIL-0001'];
    }
}
