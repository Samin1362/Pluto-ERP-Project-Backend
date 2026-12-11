<?php

namespace Tests\Feature\Inventory;

use App\Models\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * SKU and barcodes: products.code is the SKU and the value of its Code 128 barcode. Category series (parent + sub-category
 * prefix, 5 digits for a new series, an existing series keeps its width), duplicates, the code never changing, the
 * preview (GET /products/code-preview), labels (GET /products/{id}/labels/pdf), scan ranking and company isolation.
 * Parallel creates are in tests/Feature/Concurrency/PostingConcurrencyTest.php.
 */
class ProductSkuBarcodeTest extends TestCase
{
    private Company $company;

    private string $token;

    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->makeCompany('Meghna Traders Ltd.', $this->makeUser('owner@meghna.example'));
        $this->token = $this->login('owner@meghna.example');
        $c = $this->company->id;
        $this->ids = [
            'pcs' => DB::table('units')->where('company_id', $c)->where('name', 'pcs')->value('id'),
            'sales' => DB::table('ledgers')->where('company_id', $c)->where('code', '4101')->value('id'),
        ];
        $this->ids['ele'] = $this->req('POST', '/api/v1/product-categories', ['name' => 'Electronics', 'code_prefix' => 'ELE'])->assertCreated()->json('data.id');
        $this->ids['mob'] = $this->req('POST', '/api/v1/product-categories', ['name' => 'Mobiles', 'parent_id' => $this->ids['ele'], 'code_prefix' => 'MOB'])->assertCreated()->json('data.id');
        $this->ids['acc'] = $this->req('POST', '/api/v1/product-categories', ['name' => 'Accessories', 'parent_id' => $this->ids['ele']])->assertCreated()->json('data.id');
        $this->ids['toy'] = $this->req('POST', '/api/v1/product-categories', ['name' => 'Toys'])->assertCreated()->json('data.id');
    }

    private function req(string $method, string $uri, array $data = [], array $headers = [], ?string $token = null, ?int $company = null)
    {
        if ($method === 'POST') {
            $headers += ['Idempotency-Key' => (string) Str::uuid()];
        }

        return $this->api($method, $uri, $token ?? $this->token, $company ?? $this->company->id, $data, $headers);
    }

    private function item(array $extra = []): array
    {
        return $extra + ['item_type' => 'product', 'name' => 'Phone '.Str::random(4), 'unit_id' => $this->ids['pcs'], 'selling_price' => '15000.00',
            'income_ledger_id' => $this->ids['sales']];
    }

    private function code(array $extra = []): string
    {
        return $this->req('POST', '/api/v1/products', $this->item($extra))->assertCreated()->json('data.code');
    }

    public function test_codes_follow_the_category_series(): void
    {
        $this->assertSame('ELE-MOB-00001', $this->code(['category_id' => $this->ids['mob']]));
        $this->assertSame('ELE-MOB-00002', $this->code(['category_id' => $this->ids['mob']]));
        $this->assertSame('ELE-00001', $this->code(['category_id' => $this->ids['ele']]), 'a top category numbers its own series');
        $this->assertSame('ELE-00002', $this->code(['category_id' => $this->ids['acc']]), 'a sub-category without a prefix uses its parent\'s');
        $this->assertSame('PRD-00001', $this->code(['category_id' => $this->ids['toy']]), 'no prefix anywhere');
        $this->assertSame('PRD-00002', $this->code());
        // A typed code in the series' pattern moves the series on; a different pattern does not.
        $this->assertSame('ELE-MOB-00010', $this->code(['code' => 'ele-mob-00010']));
        $this->assertSame('ELE-MOB-00011', $this->code(['category_id' => $this->ids['mob']]));
        $this->assertSame('MOBILE-1', $this->code(['code' => 'MOBILE-1', 'category_id' => $this->ids['mob']]));
        $this->assertSame('ELE-MOB-00012', $this->code(['category_id' => $this->ids['mob']]));
    }

    public function test_an_existing_series_keeps_its_width_and_deleted_codes_are_never_reused(): void
    {
        $oil = $this->req('POST', '/api/v1/product-categories', ['name' => 'Oils', 'code_prefix' => 'OIL'])->json('data.id');
        $this->code(['code' => 'OIL-0007']); // numbered before 5 digits
        $this->assertSame('OIL-0008', $this->code(['category_id' => $oil]));

        $id = $this->req('POST', '/api/v1/products', $this->item(['category_id' => $oil]))->json('data.id'); // OIL-0009
        $this->req('DELETE', "/api/v1/products/{$id}")->assertNoContent();
        $this->assertSame('OIL-0010', $this->code(['category_id' => $oil]));
        $this->assertProblem($this->req('POST', '/api/v1/products', $this->item(['code' => 'OIL-0009'])), 422, 'validation_failed')
            ->assertJsonPath('errors.code.0', 'Another item already uses this code');
    }

    public function test_duplicate_codes_and_barcodes_are_refused(): void
    {
        $this->code(['code' => 'ELE-MOB-00001', 'barcode' => '8901234567890']);
        $this->assertProblem($this->req('POST', '/api/v1/products', $this->item(['code' => 'ele-mob-00001'])), 422, 'validation_failed')
            ->assertJsonPath('errors.code.0', 'Another item already uses this code');
        $this->assertProblem($this->req('POST', '/api/v1/products', $this->item(['barcode' => '8901234567890'])), 422, 'validation_failed')
            ->assertJsonPath('errors.barcode.0', 'Another item already uses this barcode');
        // The series skips the typed code instead of colliding with it.
        $this->assertSame('ELE-MOB-00002', $this->code(['category_id' => $this->ids['mob']]));
        $this->assertSame(2, DB::table('products')->where('company_id', $this->company->id)->count());
    }

    public function test_the_code_never_changes_after_save(): void
    {
        $p = $this->req('POST', '/api/v1/products', $this->item(['category_id' => $this->ids['mob']]))->json('data');
        $this->assertProblem($this->req('PATCH', "/api/v1/products/{$p['id']}", ['code' => 'NEW-1'], ['If-Match' => 'W/"1"']), 422, 'validation_failed')
            ->assertJsonPath('errors.code.0', 'The item code (SKU) cannot change once the item is saved');
        $this->assertProblem($this->req('PATCH', "/api/v1/products/{$p['id']}", ['code' => ''], ['If-Match' => 'W/"1"']), 422, 'validation_failed');
        // Moving it to another category keeps its code; sending the same code is fine.
        $r = $this->req('PATCH', "/api/v1/products/{$p['id']}", ['code' => 'ele-mob-00001', 'category_id' => $this->ids['toy'], 'name' => 'Phone X'], ['If-Match' => 'W/"1"'])->assertOk();
        $r->assertJsonPath('data.code', 'ELE-MOB-00001')->assertJsonPath('data.name', 'Phone X');
        $this->assertSame('ELE-MOB-00001', DB::table('products')->where('id', $p['id'])->value('code'));
    }

    public function test_code_preview_with_its_barcode(): void
    {
        $r = $this->req('GET', "/api/v1/products/code-preview?category_id={$this->ids['mob']}")->assertOk();
        $r->assertJsonPath('data.code', 'ELE-MOB-00001')->assertJsonPath('data.auto', true)->assertJsonPath('data.available', true)
            ->assertJsonPath('data.barcode.format', 'code128')->assertJsonPath('data.barcode.value', 'ELE-MOB-00001');
        $svg = base64_decode(substr($r->json('data.barcode.image'), strlen('data:image/svg+xml;base64,')));
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $r->json('data.barcode.image'));
        $this->assertStringContainsString('<svg', $svg);
        $this->assertStringContainsString('<rect', $svg);
        $this->assertStringNotContainsString('<script', $svg);
        // The preview takes nothing: the item saved next still gets 00001.
        $this->assertSame('ELE-MOB-00001', $this->code(['category_id' => $this->ids['mob']]));

        $this->req('GET', '/api/v1/products/code-preview')->assertOk()->assertJsonPath('data.code', 'PRD-00001');
        $this->req('GET', '/api/v1/products/code-preview?code=ele-mob-00001')->assertOk()->assertJsonPath('data.code', 'ELE-MOB-00001')
            ->assertJsonPath('data.auto', false)->assertJsonPath('data.available', false);
        $this->req('GET', '/api/v1/products/code-preview?code=x-1')->assertOk()->assertJsonPath('data.available', true)->assertJsonPath('data.barcode.value', 'X-1');
        $this->assertProblem($this->req('GET', '/api/v1/products/code-preview?code=bad%20code'), 422, 'validation_failed');
        $this->assertProblem($this->req('GET', '/api/v1/products/code-preview?category_id=999999'), 422, 'validation_failed');
        $this->assertProblem($this->req('GET', '/api/v1/products/code-preview?other=1'), 422, 'validation_failed');
    }

    public function test_labels_pdf(): void
    {
        $id = $this->req('POST', '/api/v1/products', $this->item(['category_id' => $this->ids['mob']]))->json('data.id');
        foreach (['', '?copies=3&layout=roll&show_price=false', '?copies=30&layout=a4'] as $query) {
            $r = $this->req('GET', "/api/v1/products/{$id}/labels/pdf{$query}")->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringStartsWith('%PDF', $r->getContent());
            $this->assertStringContainsString('labels-ELE-MOB-00001.pdf', $r->headers->get('Content-Disposition'));
        }
        foreach (['?copies=0', '?copies=201', '?layout=sheet', '?show_price=maybe', '?size=big'] as $query) {
            $this->assertProblem($this->req('GET', "/api/v1/products/{$id}/labels/pdf{$query}"), 422, 'validation_failed');
        }
        $this->assertProblem($this->req('GET', '/api/v1/products/999999/labels/pdf'), 404, 'not_found');

        // An item not priced yet prints no price (not "Tk 0.00"); the label service decides, whatever show_price says.
        $free = $this->req('POST', '/api/v1/products', $this->item(['selling_price' => null]))->assertCreated()->json('data.id');
        $seen = 'not rendered';
        View::composer('pdf.product-labels', function ($v) use (&$seen) {
            $seen = $v->getData()['label']['price'];
        });
        $this->req('GET', "/api/v1/products/{$free}/labels/pdf?show_price=true")->assertOk();
        $this->assertNull($seen);
        $this->req('GET', "/api/v1/products/{$id}/labels/pdf?show_price=true")->assertOk();
        $this->assertSame('Tk 15,000.00 / pcs', $seen);
    }

    public function test_search_finds_code_and_barcode_and_lists_an_exact_scan_first(): void
    {
        $this->code(['name' => 'Adapter', 'code' => 'ELE-000011']); // contains ELE-00001
        $this->code(['name' => 'Zip cable', 'code' => 'ELE-00001']);
        $this->code(['name' => 'Box', 'code' => 'PRD-00001', 'barcode' => '8901234567890']);

        $names = fn (string $q) => collect($this->req('GET', '/api/v1/products?q='.urlencode($q))->assertOk()->json('data'))->pluck('name')->all();
        $this->assertSame(['Zip cable', 'Adapter'], $names('ELE-00001'), 'the exact code first, then partial matches by name');
        $this->assertSame(['Box'], $names('8901234567890'));
        $this->assertSame(['Adapter', 'Zip cable'], $names('ele-000'), 'partial and case-insensitive, by name');
    }

    public function test_permissions_and_company_isolation(): void
    {
        $id = $this->req('POST', '/api/v1/products', $this->item(['category_id' => $this->ids['mob']]))->json('data.id');
        $this->addMember($this->company, $this->makeUser('viewer@meghna.example'), 'viewer');
        $viewer = $this->login('viewer@meghna.example');
        $this->req('GET', '/api/v1/products/code-preview', token: $viewer)->assertOk();
        $this->req('GET', "/api/v1/products/{$id}/labels/pdf", token: $viewer)->assertOk();

        // Another company has its own series: the same SKU is allowed there, our item and category are not visible.
        $other = $this->makeCompany('Padma Agro Ltd.', $this->makeUser('padma@agro.example'));
        $ot = $this->login('padma@agro.example');
        $this->assertProblem($this->req('GET', "/api/v1/products/{$id}/labels/pdf", token: $ot, company: $other->id), 404, 'not_found');
        $this->assertProblem($this->req('GET', "/api/v1/products/code-preview?category_id={$this->ids['mob']}", token: $ot, company: $other->id), 422, 'validation_failed');
        $this->req('GET', '/api/v1/products/code-preview?code=ELE-MOB-00001', token: $ot, company: $other->id)->assertOk()->assertJsonPath('data.available', true);

        $oc = $other->id;
        $ele = $this->req('POST', '/api/v1/product-categories', ['name' => 'Electronics', 'code_prefix' => 'ELE'], token: $ot, company: $oc)->json('data.id');
        $mob = $this->req('POST', '/api/v1/product-categories', ['name' => 'Mobiles', 'parent_id' => $ele, 'code_prefix' => 'MOB'], token: $ot, company: $oc)->json('data.id');
        $r = $this->req('POST', '/api/v1/products', ['item_type' => 'product', 'name' => 'Phone', 'category_id' => $mob, 'selling_price' => '1.00',
            'unit_id' => DB::table('units')->where('company_id', $oc)->where('name', 'pcs')->value('id'),
            'income_ledger_id' => DB::table('ledgers')->where('company_id', $oc)->where('code', '4101')->value('id')], token: $ot, company: $oc);
        $r->assertCreated()->assertJsonPath('data.code', 'ELE-MOB-00001');
    }
}
