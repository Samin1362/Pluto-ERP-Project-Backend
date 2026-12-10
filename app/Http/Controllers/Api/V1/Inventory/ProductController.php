<?php

namespace App\Http\Controllers\Api\V1\Inventory;

use App\Domain\Access\PermissionResolver;
use App\Domain\Inventory\BarcodeService;
use App\Domain\Inventory\ProductImportService;
use App\Domain\Inventory\ProductLabelPdf;
use App\Domain\Inventory\ProductService;
use App\Http\Controllers\Concerns\ReadsIfMatch;
use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\ProductCodePreviewRequest;
use App\Http\Requests\Inventory\ProductImportRequest;
use App\Http\Requests\Inventory\ProductLabelRequest;
use App\Http\Requests\Inventory\ProductListRequest;
use App\Http\Requests\Inventory\ProductRequest;
use App\Http\Resources\ProductResource;
use App\Models\Product;
use App\Queries\ProductQuery;
use App\Queries\ProductStockQuery;
use App\Support\CurrentCompany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** /products (D1–D4, backlog P3.1-BE-05/06). Costs are masked per BR-052. */
class ProductController extends Controller
{
    use ReadsIfMatch;

    public function __construct(
        private readonly ProductService $products,
        private readonly ProductStockQuery $stock,
        private readonly ProductQuery $query,
        private readonly CurrentCompany $current,
        private readonly PermissionResolver $permissions,
    ) {}

    /** GET /products (D1, P3.1-BE-06): one page with stock figures from ProductQuery; costs masked per BR-052. */
    public function index(ProductListRequest $request): JsonResponse
    {
        $page = $this->query->page($request->validated());
        $rows = $page->getCollection()->keyBy('id');
        $products = Product::with(['category', 'unit', 'units.unit', 'stockGroup', 'preferredSupplier'])->whereIn('id', $rows->keys())->get()->keyBy('id');
        $costs = $this->showCosts();

        return response()->json([
            'data' => $rows->map(fn ($r, $id) => (new ProductResource($products[$id], $r, $costs))->resolve($request))->values()->all(),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ]);
    }

    /**
     * GET /products/code-preview (D2; SKU and barcodes): without `code`, the next code of the category's series (not taken
     * until the item is saved); with one, that code and whether it is free. Either way with its Code 128 barcode.
     */
    public function codePreview(ProductCodePreviewRequest $request, BarcodeService $barcodes): JsonResponse
    {
        $typed = $request->validated('code');
        $category = $request->validated('category_id');
        $code = $typed ?? $this->products->previewCode($category === null ? null : (int) $category);

        return response()->json(['data' => [
            'code' => $code,
            'auto' => $typed === null,
            'available' => ! Product::withTrashed()->where('code', $code)->exists(),
            'barcode' => $barcodes->code128($code),
        ]]);
    }

    /** GET /products/{id}/labels/pdf (D4 Print barcode labels). */
    public function labels(ProductLabelRequest $request, int $id, ProductLabelPdf $pdf): Response
    {
        $product = Product::findOrFail($id);

        return response($pdf->render($product, $request->copies(), $request->layout(), $request->showPrice()), 200,
            ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="labels-'.$product->code.'.pdf"']);
    }

    /** DELETE /products/{id} (P3.1-BE-06): unused items only (409 has_history otherwise). */
    public function destroy(int $id): Response
    {
        $this->products->delete(Product::findOrFail($id));

        return response()->noContent();
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return $this->respond($request, Product::findOrFail($id));
    }

    public function store(ProductRequest $request): JsonResponse
    {
        return $this->respond($request, $this->products->create($request->validated()), 201);
    }

    /** POST /products/import (D1; C-05): dry_run=true checks the file; otherwise all rows are created, or none (ImportResult). */
    public function import(ProductImportRequest $request, ProductImportService $imports): JsonResponse
    {
        return response()->json(['data' => $imports->import($request->file('file'), $request->dryRun())]);
    }

    public function update(ProductRequest $request, int $id): JsonResponse
    {
        $updated = $this->products->update(Product::findOrFail($id), $request->validated(), $this->ifMatchVersion($request));

        return $this->respond($request, $updated);
    }

    private function respond(Request $request, Product $product, int $status = 200): JsonResponse
    {
        $product->load(['category', 'unit', 'units.unit', 'stockGroup', 'preferredSupplier']);
        $resource = new ProductResource($product, $this->stock->totals([$product->id])[$product->id] ?? null, $this->showCosts(), $this->stock->levels($product->id));

        return response()->json(['data' => $resource->resolve($request)], $status)->setEtag((string) $product->lock_version, true);
    }

    private function showCosts(): bool
    {
        return $this->permissions->allows($this->current->membership(), 'inventory.view_costs');
    }
}
