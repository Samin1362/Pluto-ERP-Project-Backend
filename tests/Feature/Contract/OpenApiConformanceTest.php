<?php

namespace Tests\Feature\Contract;

use App\Domain\Access\JwtService;
use App\Domain\Access\Totp;
use App\Domain\Accounting\JournalBuilder;
use App\Domain\Accounting\PostingService;
use App\Domain\Shared\Money;
use App\Models\Company;
use App\Support\CurrentCompany;
use Database\Seeders\DemoTaxRuleSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\ValidationResult;
use Opis\JsonSchema\Validator;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * Real responses of the slice's endpoints validated against docs/openapi.yaml (the approved contract, 05):
 * the status must be declared for the operation, the body must match the declared schema (JSON Schema 2020-12),
 * and `data` objects may not carry fields the contract does not declare. Partial TC-CON-006.
 */
class OpenApiConformanceTest extends TestCase
{
    private const DOC_URI = 'https://contract.pluto.example/openapi.json';

    private static ?object $doc = null;

    private Company $company;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->makeCompany('Meghna Traders Ltd.', $this->makeUser('owner@meghna.example'));
        $this->addMember($this->company, $this->makeUser('store@meghna.example'), 'store');
    }

    public function test_auth_endpoints_match_the_contract(): void
    {
        $login = $this->postJson('/api/v1/auth/login', ['email' => 'owner@meghna.example', 'password' => self::PASSWORD]);
        $this->assertConforms($login, 'POST', '/auth/login');
        $rt = $this->refreshCookie($login)->getValue();
        $token = $login->json('data.access_token');

        $this->assertConforms($this->api('GET', '/api/v1/me', $token), 'GET', '/me');
        $this->assertConforms($this->api('GET', '/api/v1/me', $token, $this->company->id), 'GET', '/me');
        $this->assertConforms($this->postJson('/api/v1/auth/login', ['email' => 'owner@meghna.example', 'password' => 'wrong password!']), 'POST', '/auth/login');
        $this->assertConforms($this->postJson('/api/v1/auth/login', ['email' => 'not-an-email']), 'POST', '/auth/login');
        $refresh = $this->withUnencryptedCookie('pl_rt', $rt)->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->postJson('/api/v1/auth/refresh');
        $this->assertConforms($refresh, 'POST', '/auth/refresh');
        $this->assertConforms($this->withUnencryptedCookie('pl_rt', 'bogus')->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->postJson('/api/v1/auth/refresh'), 'POST', '/auth/refresh');
        $this->assertConforms($this->getJson('/api/v1/me'), 'GET', '/me');
    }

    public function test_customer_endpoints_match_the_contract(): void
    {
        $t = $this->login('owner@meghna.example');
        $c = $this->company->id;
        $created = $this->api('POST', '/api/v1/parties', $t, $c, ['party_type' => 'customer', 'name' => 'Rahman Stores', 'mobile' => '01711458230',
            'payment_term_id' => \DB::table('payment_terms')->where('company_id', $c)->where('name', 'Net 15')->value('id'), 'credit_limit' => '500000.00',
            'bank_accounts' => [['bank_name' => 'Sonali Bank', 'account_number' => '0123456789', 'is_default' => true]]]);
        $this->assertConforms($created, 'POST', '/parties');
        $id = $created->json('data.id');

        $this->assertConforms($this->api('GET', '/api/v1/parties?type=customer', $t, $c), 'GET', '/parties');
        $this->assertConforms($this->api('GET', "/api/v1/parties/{$id}", $t, $c), 'GET', '/parties/{id}');
        $this->assertConforms($this->api('PATCH', "/api/v1/parties/{$id}", $t, $c, ['notes' => 'Prefers morning delivery'], ['If-Match' => 'W/"1"']), 'PATCH', '/parties/{id}');
        $this->assertConforms($this->api('PATCH', "/api/v1/parties/{$id}", $t, $c, ['notes' => 'x']), 'PATCH', '/parties/{id}');            // 428
        $this->assertConforms($this->api('PATCH', "/api/v1/parties/{$id}", $t, $c, ['notes' => 'x'], ['If-Match' => 'W/"1"']), 'PATCH', '/parties/{id}'); // 409
        $this->assertConforms($this->api('POST', "/api/v1/parties/{$id}/deactivate", $t, $c), 'POST', '/parties/{id}/deactivate');
        $this->assertConforms($this->api('POST', "/api/v1/parties/{$id}/reactivate", $t, $c), 'POST', '/parties/{id}/reactivate');
        $this->assertConforms($this->api('POST', '/api/v1/parties', $t, $c, ['party_type' => 'customer', 'name' => 'X', 'mobile' => '123']), 'POST', '/parties'); // 422
        $this->assertConforms($this->api('GET', '/api/v1/parties/999999', $t, $c), 'GET', '/parties/{id}');                                  // 404
        $this->assertConforms($this->api('GET', '/api/v1/parties?type=customer', $t), 'GET', '/parties');                                     // 400
        $this->assertConforms($this->api('GET', '/api/v1/payment-terms', $t, $c), 'GET', '/payment-terms');
        $this->assertConforms($this->api('GET', '/api/v1/party-groups?type=customer', $t, $c), 'GET', '/party-groups');
        $this->assertConforms($this->api('POST', '/api/v1/party-groups', $t, $c, ['party_type' => 'customer', 'name' => 'Wholesale']), 'POST', '/party-groups');
        $this->assertConforms($this->api('POST', '/api/v1/party-groups', $t, $c, ['party_type' => 'customer', 'name' => 'Wholesale']), 'POST', '/party-groups'); // 422
        $this->assertConforms($this->api('POST', '/api/v1/parties/bulk-deactivate', $t, $c, ['ids' => [$id, 999999]]), 'POST', '/parties/bulk-deactivate');
        $this->assertConforms($this->api('POST', '/api/v1/parties/bulk-deactivate', $t, $c, ['ids' => []]), 'POST', '/parties/bulk-deactivate'); // 422
        $this->assertConforms($this->api('DELETE', "/api/v1/parties/{$id}", $t, $c), 'DELETE', '/parties/{id}');

        $store = $this->login('store@meghna.example');
        $this->assertConforms($this->api('GET', '/api/v1/parties?type=customer', $store, $c), 'GET', '/parties');                             // 403
    }

    public function test_platform_lookups_match_the_contract(): void
    {
        $t = $this->login('owner@meghna.example');
        $c = $this->company->id;
        $this->assertConforms($this->api('GET', '/api/v1/fiscal-years', $t, $c), 'GET', '/fiscal-years');
        $this->assertConforms($this->api('GET', '/api/v1/branches?q=head&sort=-name&per_page=10', $t, $c), 'GET', '/branches');
        $this->assertConforms($this->api('GET', '/api/v1/company/settings', $t, $c), 'GET', '/company/settings');
        $this->assertConforms($this->api('GET', '/api/v1/branches?status=all', $t, $c), 'GET', '/branches');          // 422
        $this->assertConforms($this->api('GET', '/api/v1/fiscal-years', $t), 'GET', '/fiscal-years');                 // 400

        $store = $this->login('store@meghna.example');
        $this->assertConforms($this->api('GET', '/api/v1/company/settings', $store, $c), 'GET', '/company/settings');  // without admin fields

        $party = $this->api('POST', '/api/v1/parties', $t, $c, ['party_type' => 'customer', 'name' => 'Rahman Stores', 'mobile' => '01711458230'])->json('data.id');
        $this->assertConforms($this->api('GET', "/api/v1/audit-logs?auditable_type=party&auditable_id={$party}", $t, $c), 'GET', '/audit-logs');
        // PEP-517: repeating sales invoices (list; a bad filter answers 422).
        $this->assertConforms($this->api('GET', '/api/v1/recurring-invoices', $t, $c), 'GET', '/recurring-invoices');
        $this->assertConforms($this->api('GET', '/api/v1/recurring-invoices?active=maybe', $t, $c), 'GET', '/recurring-invoices');
        // PEP-516: payment reminders (log list; a customer without overdue invoices answers 422).
        $this->assertConforms($this->api('GET', "/api/v1/parties/{$party}/payment-reminders", $t, $c), 'GET', '/parties/{id}/payment-reminders');
        $this->assertConforms($this->api('POST', "/api/v1/parties/{$party}/payment-reminder", $t, $c, [], ['Idempotency-Key' => (string) Str::uuid()]), 'POST', '/parties/{id}/payment-reminder');
        $this->assertConforms($this->api('GET', '/api/v1/audit-logs?auditable_type=nope&auditable_id=1', $t, $c), 'GET', '/audit-logs');   // 422
        $this->assertConforms($this->api('GET', "/api/v1/audit-logs?auditable_type=party&auditable_id={$party}", $store, $c), 'GET', '/audit-logs'); // 403

        $this->assertConforms($this->api('GET', '/api/v1/ledgers?per_page=100', $t, $c), 'GET', '/ledgers');                                   // chart with balances
        $this->assertConforms($this->api('GET', '/api/v1/ledgers?purpose=tax', $store, $c), 'GET', '/ledgers');                                // picker, no balances
        $this->assertConforms($this->api('GET', '/api/v1/ledgers', $store, $c), 'GET', '/ledgers');                                            // 422 purpose_required
    }

    public function test_inventory_lookups_match_the_contract(): void
    {
        $t = $this->login('owner@meghna.example');
        $c = $this->company->id;
        $this->seed(DemoTaxRuleSeeder::class);
        $this->assertConforms($this->api('GET', '/api/v1/units?q=k&sort=-name&per_page=5', $t, $c), 'GET', '/units');
        $this->assertConforms($this->api('POST', '/api/v1/units', $t, $c, ['name' => 'ream', 'decimals' => 0]), 'POST', '/units');
        $this->assertConforms($this->api('POST', '/api/v1/units', $t, $c, ['name' => 'ream']), 'POST', '/units');                 // 422
        $this->assertConforms($this->api('GET', '/api/v1/tax-rules', $this->login('store@meghna.example'), $c), 'GET', '/tax-rules');

        foreach (['/product-categories', '/stock-groups'] as $path) {
            $top = $this->api('POST', "/api/v1{$path}", $t, $c, ['name' => 'Top', 'sort_order' => 1] + ($path === '/product-categories' ? ['code_prefix' => 'TOP'] : []));
            $this->assertConforms($top, 'POST', $path);
            $id = $top->json('data.id');
            $this->assertConforms($this->api('POST', "/api/v1{$path}", $t, $c, ['name' => 'Child', 'parent_id' => $id]), 'POST', $path);
            $this->assertConforms($this->api('POST', "/api/v1{$path}", $t, $c, ['name' => 'Top']), 'POST', $path);                   // 422
            $this->assertConforms($this->api('GET', "/api/v1{$path}?per_page=10", $t, $c), 'GET', $path);
            $this->assertConforms($this->api('GET', "/api/v1{$path}", $this->login('store@meghna.example'), $c), 'GET', $path);   // no stock_value
            $this->assertConforms($this->api('PATCH', "/api/v1{$path}/{$id}", $t, $c, ['name' => 'Top level']), 'PATCH', "{$path}/{id}");
            $this->assertConforms($this->api('DELETE', "/api/v1{$path}/{$id}", $t, $c), 'DELETE', "{$path}/{id}");                 // 409 has_history
            $this->assertConforms($this->api('DELETE', "/api/v1{$path}/999999", $t, $c), 'DELETE', "{$path}/{id}");                // 404
        }
    }

    public function test_warehouse_and_product_endpoints_match_the_contract(): void
    {
        $t = $this->login('owner@meghna.example');
        $store = $this->login('store@meghna.example');
        $c = $this->company->id;
        $key = fn () => ['Idempotency-Key' => (string) Str::uuid()];
        $branch = \DB::table('branches')->where('company_id', $c)->value('id');

        $wh = $this->api('POST', '/api/v1/warehouses', $t, $c, ['code' => 'WH-TEJ', 'name' => 'Tejgaon warehouse', 'branch_id' => $branch, 'opens_on' => '2026-07-01'], $key());
        $this->assertConforms($wh, 'POST', '/warehouses');
        $w = $wh->json('data.id');
        $this->assertConforms($this->api('POST', '/api/v1/warehouses', $t, $c, ['code' => 'WH-TEJ', 'name' => 'Again', 'branch_id' => $branch], $key()), 'POST', '/warehouses'); // 422
        $this->assertConforms($this->api('GET', '/api/v1/warehouses', $t, $c), 'GET', '/warehouses');
        $this->assertConforms($this->api('GET', '/api/v1/warehouses', $store, $c), 'GET', '/warehouses');                             // no stock_value
        $this->assertConforms($this->api('GET', "/api/v1/warehouses/{$w}", $t, $c), 'GET', '/warehouses/{id}');
        $this->assertConforms($this->api('GET', '/api/v1/warehouses/999999', $t, $c), 'GET', '/warehouses/{id}');                    // 404
        $this->assertConforms($this->api('GET', "/api/v1/warehouses/{$w}/stock?below_reorder=false&sort=name", $t, $c), 'GET', '/warehouses/{id}/stock');
        $this->assertConforms($this->api('GET', "/api/v1/warehouses/{$w}/stock", $store, $c), 'GET', '/warehouses/{id}/stock');       // no value
        $this->assertConforms($this->api('GET', "/api/v1/warehouses/{$w}/stock?sort=x", $t, $c), 'GET', '/warehouses/{id}/stock');    // 422
        $this->assertConforms($this->api('PATCH', "/api/v1/warehouses/{$w}", $t, $c, ['phone' => '01711000111'], ['If-Match' => 'W/"1"']), 'PATCH', '/warehouses/{id}');
        $this->assertConforms($this->api('PATCH', "/api/v1/warehouses/{$w}", $t, $c, ['phone' => '1'], ['If-Match' => 'W/"1"']), 'PATCH', '/warehouses/{id}'); // 409
        $this->assertConforms($this->api('PATCH', "/api/v1/warehouses/{$w}", $t, $c, ['phone' => '1']), 'PATCH', '/warehouses/{id}');  // 428

        $unit = \DB::table('units')->where('company_id', $c)->where('name', 'jar')->value('id');
        $income = \DB::table('ledgers')->where('company_id', $c)->where('code', '4101')->value('id');
        $p = $this->api('POST', '/api/v1/products', $t, $c, ['item_type' => 'product', 'name' => 'Soybean oil 5L', 'unit_id' => $unit, 'selling_price' => '920.00',
            'income_ledger_id' => $income, 'last_purchase_cost' => '845.0000', 'warehouses' => [['warehouse_id' => $w, 'reorder_level' => '20', 'reorder_qty' => '50']]], $key());
        $this->assertConforms($p, 'POST', '/products');
        $id = $p->json('data.id');
        $this->assertConforms($this->api('POST', '/api/v1/products', $t, $c, ['item_type' => 'service', 'name' => 'Delivery', 'unit_id' => $unit, 'selling_price' => '50.00',
            'income_ledger_id' => $income], $key()), 'POST', '/products');                                                                    // service
        $this->assertConforms($this->api('POST', '/api/v1/products', $t, $c, ['item_type' => 'product'], $key()), 'POST', '/products');    // 422
        $this->assertConforms($this->api('GET', "/api/v1/products/{$id}", $t, $c), 'GET', '/products/{id}');                              // unmasked
        $this->assertConforms($this->api('GET', "/api/v1/products/{$id}", $store, $c), 'GET', '/products/{id}');                          // masked (BR-052)
        $this->assertConforms($this->api('GET', '/api/v1/products/999999', $t, $c), 'GET', '/products/{id}');                            // 404
        $this->assertConforms($this->api('PATCH', "/api/v1/products/{$id}", $t, $c, ['selling_price' => '930.00'], ['If-Match' => 'W/"1"']), 'PATCH', '/products/{id}');
        $this->assertConforms($this->api('PATCH', "/api/v1/products/{$id}", $t, $c, ['on_hand' => '5'], ['If-Match' => 'W/"2"']), 'PATCH', '/products/{id}'); // 422
        $this->assertConforms($this->api('PATCH', "/api/v1/products/{$id}", $t, $c, ['name' => 'X'], ['If-Match' => 'W/"1"']), 'PATCH', '/products/{id}'); // 409
        $this->assertConforms($this->api('GET', '/api/v1/products/code-preview', $t, $c), 'GET', '/products/code-preview');                  // SKU and barcodes
        $this->assertConforms($this->api('GET', '/api/v1/products/code-preview?code=abc-1', $t, $c), 'GET', '/products/code-preview');
        $this->assertConforms($this->api('GET', '/api/v1/products/code-preview?code=a%20b', $t, $c), 'GET', '/products/code-preview');      // 422
        $this->assertConforms($this->api('GET', "/api/v1/products/{$id}/labels/pdf?copies=0", $t, $c), 'GET', '/products/{id}/labels/pdf'); // 422

        $this->assertConforms($this->api('GET', "/api/v1/products?q=oil&sort=-on_hand&warehouse_id={$w}&per_page=5", $t, $c), 'GET', '/products');
        $this->assertConforms($this->api('GET', '/api/v1/products?active=all', $store, $c), 'GET', '/products');                        // masked
        $this->assertConforms($this->api('GET', '/api/v1/products?stock_status=low', $t, $c), 'GET', '/products');                      // 422
        $this->assertConforms($this->api('DELETE', "/api/v1/products/{$id}", $t, $c), 'DELETE', '/products/{id}');
        $this->assertConforms($this->api('DELETE', "/api/v1/products/{$id}", $t, $c), 'DELETE', '/products/{id}');                       // 404
    }

    public function test_two_factor_endpoints_match_the_contract(): void
    {
        $t = $this->login('owner@meghna.example');
        $start = $this->api('POST', '/api/v1/me/two-factor', $t);
        $this->assertConforms($start, 'POST', '/me/two-factor');
        parse_str((string) parse_url($start->json('data.otpauth_uri'), PHP_URL_QUERY), $q);
        $code = fn () => Totp::code($q['secret'], Totp::step(now()->getTimestamp()));

        $this->assertConforms($this->api('POST', '/api/v1/me/two-factor/confirm', $t, null, ['code' => 'abc']), 'POST', '/me/two-factor/confirm');          // 422
        $this->assertConforms($this->api('POST', '/api/v1/me/two-factor/confirm', $t, null, ['code' => $code()]), 'POST', '/me/two-factor/confirm');        // 201
        $this->assertConforms($this->api('POST', '/api/v1/me/two-factor', $t), 'POST', '/me/two-factor');                                                   // 409

        $step1 = $this->postJson('/api/v1/auth/login', ['email' => 'owner@meghna.example', 'password' => self::PASSWORD]);
        $this->assertConforms($step1, 'POST', '/auth/login');                                                                                              // challenge
        $challenge = $step1->json('data.challenge_token');
        $this->assertConforms($this->postJson('/api/v1/auth/two-factor', ['challenge_token' => $challenge]), 'POST', '/auth/two-factor');                 // 422
        $this->assertConforms($this->postJson('/api/v1/auth/two-factor', ['challenge_token' => $challenge, 'code' => '000000']), 'POST', '/auth/two-factor'); // 401
        $this->travel(30)->seconds();
        $this->assertConforms($this->postJson('/api/v1/auth/two-factor', ['challenge_token' => $challenge, 'code' => $code()]), 'POST', '/auth/two-factor'); // 200

        $this->assertConforms($this->api('DELETE', '/api/v1/me/two-factor', $t, null, ['password' => 'wrong password']), 'DELETE', '/me/two-factor');      // 401
        $this->assertConforms($this->api('DELETE', '/api/v1/me/two-factor', $t, null, ['password' => self::PASSWORD]), 'DELETE', '/me/two-factor');        // 204
    }

    public function test_purchase_bill_calculate_matches_the_contract(): void
    {
        $t = $this->login('owner@meghna.example');
        $c = $this->company->id;
        $key = fn () => ['Idempotency-Key' => (string) Str::uuid()];
        $supplier = $this->api('POST', '/api/v1/parties', $t, $c, ['party_type' => 'supplier', 'name' => 'Bengal Edible Oils', 'mobile' => '01911222333'], $key())->json('data.id');
        $wh = $this->api('POST', '/api/v1/warehouses', $t, $c, ['code' => 'WH-1', 'name' => 'Main', 'branch_id' => \DB::table('branches')->where('company_id', $c)->value('id')], $key())->json('data.id');
        $product = $this->api('POST', '/api/v1/products', $t, $c, ['item_type' => 'product', 'name' => 'Rice', 'unit_id' => \DB::table('units')->where('company_id', $c)->value('id'),
            'selling_price' => '1.00', 'income_ledger_id' => \DB::table('ledgers')->where('company_id', $c)->where('code', '4101')->value('id')], $key())->json('data.id');
        $body = ['party_id' => $supplier, 'supplier_bill_no' => 'CST-1', 'bill_date' => now('Asia/Dhaka')->toDateString(), 'warehouse_id' => $wh,
            'lines' => [['product_id' => $product, 'quantity' => '10', 'unit_cost' => '2340.00', 'discount_pct' => '2']]];
        $this->assertConforms($this->api('POST', '/api/v1/purchase-bills/calculate', $t, $c, $body), 'POST', '/purchase-bills/calculate');
        $this->assertConforms($this->api('POST', '/api/v1/purchase-bills/calculate', $t, $c, ['lines' => []]), 'POST', '/purchase-bills/calculate');    // 422
        $this->assertConforms($this->api('POST', '/api/v1/purchase-bills/calculate', $this->login('store@meghna.example'), $c, $body), 'POST', '/purchase-bills/calculate'); // 403

        $bill = $this->api('POST', '/api/v1/purchase-bills', $t, $c, $body, $key());
        $this->assertConforms($bill, 'POST', '/purchase-bills');
        $this->assertConforms($this->api('POST', '/api/v1/purchase-bills', $t, $c, $body, $key()), 'POST', '/purchase-bills');                 // 409 duplicate_supplier_bill
        $this->assertConforms($this->api('POST', '/api/v1/purchase-bills', $t, $c, ['lines' => []], $key()), 'POST', '/purchase-bills');        // 422
        $id = $bill->json('data.id');
        $this->assertConforms($this->api('GET', "/api/v1/purchase-bills/{$id}", $t, $c), 'GET', '/purchase-bills/{id}');
        $this->assertConforms($this->api('GET', '/api/v1/purchase-bills/999999', $t, $c), 'GET', '/purchase-bills/{id}');                     // 404
        $this->assertConforms($this->api('PUT', "/api/v1/purchase-bills/{$id}", $t, $c, $body), 'PUT', '/purchase-bills/{id}');                // 428
        $this->assertConforms($this->api('PUT', "/api/v1/purchase-bills/{$id}", $t, $c, $body, ['If-Match' => 'W/"1"']), 'PUT', '/purchase-bills/{id}');
        $this->assertConforms($this->api('PUT', "/api/v1/purchase-bills/{$id}", $t, $c, $body, ['If-Match' => 'W/"1"']), 'PUT', '/purchase-bills/{id}'); // 409
        $posted = $this->api('POST', '/api/v1/purchase-bills', $t, $c, ['supplier_bill_no' => 'CST-2'] + $body, $key())->json('data.id');
        $this->assertConforms($this->api('POST', "/api/v1/purchase-bills/{$posted}/post", $t, $c, [], $key()), 'POST', '/purchase-bills/{id}/post');        // 200 with journal
        $this->assertConforms($this->api('POST', "/api/v1/purchase-bills/{$posted}/post", $t, $c, [], $key()), 'POST', '/purchase-bills/{id}/post');        // 409 already_posted
        $this->assertConforms($this->api('POST', "/api/v1/purchase-bills/{$posted}/post", $t, $c, ['when' => 'now'], $key()), 'POST', '/purchase-bills/{id}/post'); // 422
        $this->assertConforms($this->api('GET', "/api/v1/purchase-bills/{$posted}", $t, $c), 'GET', '/purchase-bills/{id}');                                 // posted, journal lines
        $this->assertConforms($this->api('POST', "/api/v1/purchase-bills/{$posted}/cancel", $t, $c, [], $key()), 'POST', '/purchase-bills/{id}/cancel');      // 422 reason
        $this->assertConforms($this->api('POST', "/api/v1/purchase-bills/{$posted}/cancel", $t, $c, ['reason' => 'duplicate'], $key()), 'POST', '/purchase-bills/{id}/cancel');
        $this->assertConforms($this->api('POST', "/api/v1/purchase-bills/{$posted}/cancel", $t, $c, ['reason' => 'duplicate'], $key()), 'POST', '/purchase-bills/{id}/cancel'); // 409
        $this->assertConforms($this->api('GET', '/api/v1/stock-movements?per_page=10', $t, $c), 'GET', '/stock-movements');
        $this->assertConforms($this->api('GET', '/api/v1/stock-movements', $this->login('store@meghna.example'), $c), 'GET', '/stock-movements');      // masked
        $this->assertConforms($this->api('GET', '/api/v1/stock-movements?movement_type=sale', $t, $c), 'GET', '/stock-movements');               // 422
        $this->assertConforms($this->api('GET', '/api/v1/purchase-bills?q=CST&status=draft&sort=-total&per_page=5', $t, $c), 'GET', '/purchase-bills');
        $this->assertConforms($this->api('GET', '/api/v1/purchase-bills?status=open', $t, $c), 'GET', '/purchase-bills');                     // 422
        $this->assertConforms($this->api('DELETE', "/api/v1/purchase-bills/{$id}", $t, $c), 'DELETE', '/purchase-bills/{id}');
        $this->assertConforms($this->api('DELETE', "/api/v1/purchase-bills/{$id}", $t, $c), 'DELETE', '/purchase-bills/{id}');                 // 404
    }

    public function test_sales_invoice_endpoints_match_the_contract(): void
    {
        $t = $this->login('owner@meghna.example');
        $c = $this->company->id;
        $key = fn () => ['Idempotency-Key' => (string) Str::uuid()];
        $customer = $this->api('POST', '/api/v1/parties', $t, $c, ['party_type' => 'customer', 'name' => 'Karim Distributors', 'mobile' => '01711458230',
            'credit_limit' => '100.00'], $key())->json('data.id');
        $wh = $this->api('POST', '/api/v1/warehouses', $t, $c, ['code' => 'WH-1', 'name' => 'Main', 'branch_id' => \DB::table('branches')->where('company_id', $c)->value('id')], $key())->json('data.id');
        $unit = \DB::table('units')->where('company_id', $c)->value('id');
        $income = fn (string $code) => \DB::table('ledgers')->where('company_id', $c)->where('code', $code)->value('id');
        $oil = $this->api('POST', '/api/v1/products', $t, $c, ['item_type' => 'product', 'name' => 'Oil', 'unit_id' => $unit, 'selling_price' => '940.00',
            'income_ledger_id' => $income('4101')], $key())->json('data.id');
        $trip = $this->api('POST', '/api/v1/products', $t, $c, ['item_type' => 'service', 'name' => 'Delivery', 'unit_id' => $unit, 'selling_price' => '150.00',
            'income_ledger_id' => $income('4201')], $key())->json('data.id');
        $body = ['party_id' => $customer, 'invoice_date' => now('Asia/Dhaka')->toDateString(), 'warehouse_id' => $wh,
            'lines' => [['product_id' => $oil, 'quantity' => '24', 'discount_pct' => '2'], ['product_id' => $trip, 'quantity' => '1']]];
        $this->assertConforms($this->api('POST', '/api/v1/sales-invoices/calculate', $t, $c, $body), 'POST', '/sales-invoices/calculate');   // LOW_STOCK, credit limit
        $this->assertConforms($this->api('POST', '/api/v1/sales-invoices/calculate', $t, $c, ['lines' => []]), 'POST', '/sales-invoices/calculate'); // 422
        $this->assertConforms($this->api('POST', '/api/v1/sales-invoices/calculate', $this->login('store@meghna.example'), $c, $body), 'POST', '/sales-invoices/calculate'); // 403

        $inv = $this->api('POST', '/api/v1/sales-invoices', $t, $c, $body, $key());
        $this->assertConforms($inv, 'POST', '/sales-invoices');
        $this->assertConforms($this->api('POST', '/api/v1/sales-invoices', $t, $c, ['lines' => []], $key()), 'POST', '/sales-invoices');         // 422
        $id = $inv->json('data.id');
        $this->assertConforms($this->api('GET', "/api/v1/sales-invoices/{$id}", $t, $c), 'GET', '/sales-invoices/{id}');
        $this->assertConforms($this->api('GET', '/api/v1/sales-invoices/999999', $t, $c), 'GET', '/sales-invoices/{id}');                      // 404
        $this->assertConforms($this->api('PUT', "/api/v1/sales-invoices/{$id}", $t, $c, $body), 'PUT', '/sales-invoices/{id}');                 // 428
        $this->assertConforms($this->api('PUT', "/api/v1/sales-invoices/{$id}", $t, $c, $body, ['If-Match' => 'W/"1"']), 'PUT', '/sales-invoices/{id}');
        $this->assertConforms($this->api('PUT', "/api/v1/sales-invoices/{$id}", $t, $c, $body, ['If-Match' => 'W/"1"']), 'PUT', '/sales-invoices/{id}');  // 409
        $this->assertConforms($this->api('GET', '/api/v1/sales-invoices?q=Karim&status=draft&sort=-total&per_page=5', $t, $c), 'GET', '/sales-invoices');
        $this->assertConforms($this->api('GET', '/api/v1/sales-invoices?status=open', $t, $c), 'GET', '/sales-invoices');                      // 422
        $this->assertConforms($this->api('DELETE', "/api/v1/sales-invoices/{$id}", $t, $c), 'DELETE', '/sales-invoices/{id}');
        $this->assertConforms($this->api('DELETE', "/api/v1/sales-invoices/{$id}", $t, $c), 'DELETE', '/sales-invoices/{id}');                  // 404

        $short = $this->api('POST', '/api/v1/sales-invoices', $t, $c, $body, $key())->json('data.id');
        $this->assertConforms($this->api('POST', "/api/v1/sales-invoices/{$short}/post", $t, $c, [], $key()), 'POST', '/sales-invoices/{id}/post');      // 422 insufficient_stock
        $service = $this->api('POST', '/api/v1/sales-invoices', $t, $c, ['lines' => [['product_id' => $trip, 'quantity' => '2']]] + $body, $key())->json('data.id');
        $this->assertConforms($this->api('POST', "/api/v1/sales-invoices/{$service}/post", $t, $c, ['acknowledge_warnings' => ['CREDIT_LIMIT_EXCEEDED']], $key()), 'POST', '/sales-invoices/{id}/post');
        $this->assertConforms($this->api('POST', "/api/v1/sales-invoices/{$service}/post", $t, $c, [], $key()), 'POST', '/sales-invoices/{id}/post');    // 409 already_posted
        $this->assertConforms($this->api('GET', "/api/v1/sales-invoices/{$service}", $t, $c), 'GET', '/sales-invoices/{id}');                             // posted, journal lines
        Mail::fake();
        $this->assertConforms($this->api('POST', "/api/v1/sales-invoices/{$service}/send", $t, $c, ['to' => ['a@karim.example']], $key()), 'POST', '/sales-invoices/{id}/send'); // 202
        $this->assertConforms($this->api('POST', "/api/v1/sales-invoices/{$service}/send", $t, $c, ['to' => ['nope']], $key()), 'POST', '/sales-invoices/{id}/send');         // 422
        $this->assertConforms($this->api('GET', "/api/v1/sales-invoices/{$service}/pdf?variant=receipt", $t, $c), 'GET', '/sales-invoices/{id}/pdf');                       // 422

        $this->assertConforms($this->api('PATCH', "/api/v1/sales-invoices/{$service}/delivery", $t, $c, ['challan_no' => 'DC-1']), 'PATCH', '/sales-invoices/{id}/delivery');  // 428
        $this->assertConforms($this->api('PATCH', "/api/v1/sales-invoices/{$service}/delivery", $t, $c, ['challan_no' => 'DC-1', 'delivered_at' => '2026-10-24T15:30:00+06:00'],
            ['If-Match' => 'W/"2"']), 'PATCH', '/sales-invoices/{id}/delivery');
        $this->assertConforms($this->api('PATCH', "/api/v1/sales-invoices/{$service}/delivery", $t, $c, ['colour' => 'red'], ['If-Match' => 'W/"3"']), 'PATCH', '/sales-invoices/{id}/delivery'); // 422
        $this->assertConforms($this->api('POST', '/api/v1/sales-invoices/bulk-post', $t, $c, ['ids' => [$short, $service]], $key()), 'POST', '/sales-invoices/bulk-post');
        $this->assertConforms($this->api('POST', '/api/v1/sales-invoices/bulk-post', $t, $c, ['ids' => []], $key()), 'POST', '/sales-invoices/bulk-post');            // 422
        $this->assertConforms($this->api('POST', "/api/v1/sales-invoices/{$service}/cancel", $t, $c, [], $key()), 'POST', '/sales-invoices/{id}/cancel');             // 422 reason
        $this->assertConforms($this->api('POST', "/api/v1/sales-invoices/{$service}/cancel", $t, $c, ['reason' => 'duplicate'], $key()), 'POST', '/sales-invoices/{id}/cancel');
        $this->assertConforms($this->api('POST', "/api/v1/sales-invoices/{$service}/cancel", $t, $c, ['reason' => 'duplicate'], $key()), 'POST', '/sales-invoices/{id}/cancel'); // 409
    }

    public function test_purchase_order_endpoints_match_the_contract(): void
    {
        Mail::fake();
        $t = $this->login('owner@meghna.example');
        $c = $this->company->id;
        $key = fn () => ['Idempotency-Key' => (string) Str::uuid()];
        $supplier = $this->api('POST', '/api/v1/parties', $t, $c, ['party_type' => 'supplier', 'name' => 'Bengal Edible Oils', 'mobile' => '01911222333',
            'email' => 'sales@bengal.example'], $key())->json('data.id');
        $wh = $this->api('POST', '/api/v1/warehouses', $t, $c, ['code' => 'WH-1', 'name' => 'Main', 'branch_id' => \DB::table('branches')->where('company_id', $c)->value('id')], $key())->json('data.id');
        $oil = $this->api('POST', '/api/v1/products', $t, $c, ['item_type' => 'product', 'name' => 'Oil', 'unit_id' => \DB::table('units')->where('company_id', $c)->value('id'),
            'selling_price' => '940.00', 'income_ledger_id' => \DB::table('ledgers')->where('company_id', $c)->where('code', '4101')->value('id')], $key())->json('data.id');
        $body = ['party_id' => $supplier, 'order_date' => now('Asia/Dhaka')->toDateString(), 'warehouse_id' => $wh,
            'lines' => [['product_id' => $oil, 'quantity' => '100', 'unit_cost' => '800.00']]];

        $po = $this->api('POST', '/api/v1/purchase-orders', $t, $c, $body, $key());
        $this->assertConforms($po, 'POST', '/purchase-orders');
        $this->assertConforms($this->api('POST', '/api/v1/purchase-orders', $t, $c, ['lines' => []], $key()), 'POST', '/purchase-orders');                     // 422
        $id = $po->json('data.id');
        $this->assertConforms($this->api('GET', "/api/v1/purchase-orders/{$id}", $t, $c), 'GET', '/purchase-orders/{id}');
        $this->assertConforms($this->api('GET', '/api/v1/purchase-orders/999999', $t, $c), 'GET', '/purchase-orders/{id}');                                   // 404
        $this->assertConforms($this->api('PUT', "/api/v1/purchase-orders/{$id}", $t, $c, $body), 'PUT', '/purchase-orders/{id}');                              // 428
        $this->assertConforms($this->api('PUT', "/api/v1/purchase-orders/{$id}", $t, $c, $body, ['If-Match' => 'W/"1"']), 'PUT', '/purchase-orders/{id}');
        $this->assertConforms($this->api('PUT', "/api/v1/purchase-orders/{$id}", $t, $c, $body, ['If-Match' => 'W/"1"']), 'PUT', '/purchase-orders/{id}');     // 409
        $this->assertConforms($this->api('POST', "/api/v1/purchase-orders/{$id}/send", $t, $c, ['to' => []]), 'POST', '/purchase-orders/{id}/send');
        $this->assertConforms($this->api('POST', "/api/v1/purchase-orders/{$id}/send", $t, $c, ['to' => ['nope']]), 'POST', '/purchase-orders/{id}/send');      // 422
        $this->assertConforms($this->api('GET', "/api/v1/purchase-orders/{$id}", $t, $c), 'GET', '/purchase-orders/{id}');                                    // sent_at
        $this->assertConforms($this->api('GET', '/api/v1/purchase-orders?q=Bengal&status=open&currency=BDT&sort=-total', $t, $c), 'GET', '/purchase-orders');
        $this->assertConforms($this->api('GET', '/api/v1/purchase-orders?status=posted', $t, $c), 'GET', '/purchase-orders');                                 // 422
        $bill = $this->api('POST', "/api/v1/purchase-orders/{$id}/convert", $t, $c, [], $key());
        $this->assertConforms($bill, 'POST', '/purchase-orders/{id}/convert');                                                                                // 201
        $this->assertConforms($this->api('POST', "/api/v1/purchase-orders/{$id}/convert", $t, $c, [], $key()), 'POST', '/purchase-orders/{id}/convert');        // 409
        $this->assertConforms($this->api('GET', '/api/v1/purchase-bills/'.$bill->json('data.id'), $t, $c), 'GET', '/purchase-bills/{id}');                  // PO line links
        $this->assertConforms($this->api('POST', "/api/v1/purchase-orders/{$id}/status", $t, $c, ['status' => 'accepted']), 'POST', '/purchase-orders/{id}/status'); // 422
        $this->assertConforms($this->api('POST', "/api/v1/purchase-orders/{$id}/status", $t, $c, ['status' => 'closed']), 'POST', '/purchase-orders/{id}/status');
        $this->assertConforms($this->api('POST', "/api/v1/purchase-orders/{$id}/status", $t, $c, ['status' => 'cancelled']), 'POST', '/purchase-orders/{id}/status'); // 409
        $this->assertConforms($this->api('DELETE', "/api/v1/purchase-orders/{$id}", $t, $c), 'DELETE', '/purchase-orders/{id}');                              // 409 not_draft
        $draft = $this->api('POST', '/api/v1/purchase-orders', $t, $c, $body, $key())->json('data.id');
        $this->assertConforms($this->api('DELETE', "/api/v1/purchase-orders/{$draft}", $t, $c), 'DELETE', '/purchase-orders/{id}');
        $this->assertConforms($this->api('POST', '/api/v1/purchase-orders/from-low-stock', $t, $c, ['order_date' => now('Asia/Dhaka')->toDateString(),
            'rows' => [['product_id' => $oil, 'warehouse_id' => $wh]]], $key()), 'POST', '/purchase-orders/from-low-stock');                                   // 201, failed row
        $this->assertConforms($this->api('POST', '/api/v1/purchase-orders/from-low-stock', $t, $c, ['rows' => []], $key()), 'POST', '/purchase-orders/from-low-stock'); // 422
        $this->assertConforms($this->api('GET', '/api/v1/purchase-orders', $this->login('store@meghna.example'), $c), 'GET', '/purchase-orders');               // 403
    }

    public function test_sales_return_and_credit_note_endpoints_match_the_contract(): void
    {
        $t = $this->login('owner@meghna.example');
        $c = $this->company->id;
        $key = fn () => ['Idempotency-Key' => (string) Str::uuid()];
        $today = now('Asia/Dhaka')->toDateString();
        $customer = $this->api('POST', '/api/v1/parties', $t, $c, ['party_type' => 'customer', 'name' => 'Karim Distributors', 'mobile' => '01711458230'], $key())->json('data.id');
        $wh = $this->api('POST', '/api/v1/warehouses', $t, $c, ['code' => 'WH-1', 'name' => 'Main', 'branch_id' => \DB::table('branches')->where('company_id', $c)->value('id')], $key())->json('data.id');
        $trip = $this->api('POST', '/api/v1/products', $t, $c, ['item_type' => 'service', 'name' => 'Delivery', 'unit_id' => \DB::table('units')->where('company_id', $c)->value('id'),
            'selling_price' => '150.00', 'income_ledger_id' => \DB::table('ledgers')->where('company_id', $c)->where('code', '4201')->value('id')], $key())->json('data.id');
        $inv = $this->api('POST', '/api/v1/sales-invoices', $t, $c, ['party_id' => $customer, 'invoice_date' => $today, 'warehouse_id' => $wh,
            'lines' => [['product_id' => $trip, 'quantity' => '10']]], $key())->json('data');
        $this->api('POST', "/api/v1/sales-invoices/{$inv['id']}/post", $t, $c, [], $key());
        $body = ['source_document_id' => $inv['id'], 'return_date' => $today, 'warehouse_id' => $wh, 'stock_action' => 'write_off',
            'lines' => [['source_line_id' => $inv['lines'][0]['id'], 'quantity' => '2', 'reason' => 'not_needed']]];

        $r = $this->api('POST', '/api/v1/sales-returns', $t, $c, $body, $key());
        $this->assertConforms($r, 'POST', '/sales-returns');
        $this->assertConforms($this->api('POST', '/api/v1/sales-returns', $t, $c, ['lines' => []], $key()), 'POST', '/sales-returns');                          // 422
        $this->assertConforms($this->api('POST', '/api/v1/sales-returns', $t, $c, ['lines' => [['source_line_id' => $inv['lines'][0]['id'], 'quantity' => '99', 'reason' => 'expired']]] + $body, $key()),
            'POST', '/sales-returns');                                                                                                                            // 422 return_qty_exceeds
        $id = $r->json('data.id');
        $this->assertConforms($this->api('GET', "/api/v1/sales-returns/{$id}", $t, $c), 'GET', '/sales-returns/{id}');
        $this->assertConforms($this->api('PUT', "/api/v1/sales-returns/{$id}", $t, $c, $body), 'PUT', '/sales-returns/{id}');                                     // 428
        $this->assertConforms($this->api('PUT', "/api/v1/sales-returns/{$id}", $t, $c, $body, ['If-Match' => 'W/"1"']), 'PUT', '/sales-returns/{id}');
        $this->assertConforms($this->api('GET', '/api/v1/sales-returns?q=Karim&reason=not_needed', $t, $c), 'GET', '/sales-returns');
        $this->assertConforms($this->api('POST', "/api/v1/sales-returns/{$id}/cancel", $t, $c, ['reason' => 'x'], $key()), 'POST', '/sales-returns/{id}/cancel'); // 409 draft
        $this->assertConforms($this->api('POST', "/api/v1/sales-returns/{$id}/post", $t, $c, [], $key()), 'POST', '/sales-returns/{id}/post');
        $this->assertConforms($this->api('POST', "/api/v1/sales-returns/{$id}/post", $t, $c, [], $key()), 'POST', '/sales-returns/{id}/post');                  // 409
        $this->assertConforms($this->api('DELETE', "/api/v1/sales-returns/{$id}", $t, $c), 'DELETE', '/sales-returns/{id}');                                      // 409 not_draft
        $note = \DB::table('credit_notes')->where('sales_return_id', $id)->value('id');

        $this->assertConforms($this->api('GET', "/api/v1/credit-notes/{$note}", $t, $c), 'GET', '/credit-notes/{id}');
        $this->assertConforms($this->api('GET', '/api/v1/credit-notes?status=draft&usage=apply', $t, $c), 'GET', '/credit-notes');
        $nb = ['party_id' => $customer, 'note_date' => $today, 'reason' => 'goods_returned', 'amount' => '300.00', 'usage' => 'apply', 'apply_to_document_id' => $inv['id']];
        $this->assertConforms($this->api('PUT', "/api/v1/credit-notes/{$note}", $t, $c, $nb, ['If-Match' => 'W/"1"']), 'PUT', '/credit-notes/{id}');
        $this->assertConforms($this->api('POST', "/api/v1/credit-notes/{$note}/post", $t, $c, [], $key()), 'POST', '/credit-notes/{id}/post');
        $this->assertConforms($this->api('GET', "/api/v1/credit-notes/{$note}", $t, $c), 'GET', '/credit-notes/{id}');                                            // posted, journal
        $this->assertConforms($this->api('POST', "/api/v1/sales-returns/{$id}/cancel", $t, $c, ['reason' => 'x'], $key()), 'POST', '/sales-returns/{id}/cancel'); // 409 note_applied
        $this->assertConforms($this->api('POST', "/api/v1/credit-notes/{$note}/cancel", $t, $c, ['reason' => 'wrong'], $key()), 'POST', '/credit-notes/{id}/cancel');
        $this->assertConforms($this->api('POST', "/api/v1/credit-notes/{$note}/cancel", $t, $c, ['reason' => 'wrong'], $key()), 'POST', '/credit-notes/{id}/cancel'); // 409
        $this->assertConforms($this->api('POST', "/api/v1/sales-returns/{$id}/cancel", $t, $c, ['reason' => 'x'], $key()), 'POST', '/sales-returns/{id}/cancel');
        $manual = $this->api('POST', '/api/v1/credit-notes', $t, $c, ['reason' => 'goodwill', 'usage' => 'credit'] + $nb, $key());
        $this->assertConforms($manual, 'POST', '/credit-notes');
        $this->assertConforms($this->api('POST', '/api/v1/credit-notes', $t, $c, ['usage' => 'refund'] + $nb, $key()), 'POST', '/credit-notes');                   // 422
        $big = $this->api('POST', '/api/v1/credit-notes', $t, $c, ['amount' => '99999.00'] + $nb, $key())->json('data.id');
        $this->assertConforms($this->api('POST', "/api/v1/credit-notes/{$big}/post", $t, $c, [], $key()), 'POST', '/credit-notes/{id}/post');                   // 422 exceeds
        $this->assertConforms($this->api('DELETE', '/api/v1/credit-notes/'.$manual->json('data.id'), $t, $c), 'DELETE', '/credit-notes/{id}');
        $this->assertConforms($this->api('GET', '/api/v1/credit-notes', $this->login('store@meghna.example'), $c), 'GET', '/credit-notes');                     // 403
    }

    public function test_cash_and_bank_endpoints_match_the_contract(): void
    {
        $t = $this->login('owner@meghna.example');
        $c = $this->company->id;
        $key = fn () => ['Idempotency-Key' => (string) Str::uuid()];
        $today = now('Asia/Dhaka')->toDateString();
        Storage::fake('local');
        $cash = $this->api('POST', '/api/v1/money-accounts', $t, $c, ['account_type' => 'cash', 'opening_balance' => '5000.00'], $key())->json('data');
        $bank = $this->api('POST', '/api/v1/money-accounts', $t, $c, ['account_type' => 'bank', 'bank_name' => 'Sonali Bank', 'account_name' => 'Meghna', 'account_number' => '0012345678',
            'opening_balance' => '10000.00'], $key())->json('data');
        $this->assertConforms($this->api('GET', '/api/v1/banking/overview', $t, $c), 'GET', '/banking/overview');
        $this->assertConforms($this->api('GET', '/api/v1/money-transactions?direction=in&sort=-date', $t, $c), 'GET', '/money-transactions');
        $this->assertConforms($this->api('GET', '/api/v1/money-transactions?direction=up', $t, $c), 'GET', '/money-transactions');                       // 422
        $this->assertConforms($this->api('GET', "/api/v1/money-accounts/{$bank['id']}/book?view=in", $t, $c), 'GET', '/money-accounts/{id}/book');
        $count = $this->api('POST', '/api/v1/cash-counts', $t, $c, ['money_account_id' => $cash['id'], 'counted_at' => now()->toIso8601String(),
            'denominations' => [['denomination' => '1000', 'count' => 4]]], $key());
        $this->assertConforms($count, 'POST', '/cash-counts');
        $this->assertConforms($this->api('POST', '/api/v1/cash-counts', $t, $c, ['money_account_id' => $cash['id']], $key()), 'POST', '/cash-counts');      // 422
        $this->assertConforms($this->api('POST', '/api/v1/cash-counts/'.$count->json('data.id').'/reverse', $t, $c, ['reason' => 'Recount'], $key()), 'POST', '/cash-counts/{id}/reverse');

        $up = fn (string $name, string $csv) => $this->call('POST', '/api/v1/bank-statement-imports', ['money_account_id' => (string) $bank['id']], [],
            ['file' => UploadedFile::fake()->createWithContent($name, $csv)],
            $this->transformHeadersToServerVars(['Authorization' => "Bearer {$t}", 'X-Company-Id' => (string) $c, 'Accept' => 'application/json'] + $key()));
        $csv = "Date,Description,Amount\n{$today},SERVICE CHARGE,-115.00\n";
        $this->assertConforms($up('s.csv', $csv), 'POST', '/bank-statement-imports');
        $this->assertConforms($up('again.csv', $csv), 'POST', '/bank-statement-imports');                                                                       // 409
        $rec = $this->api('POST', '/api/v1/reconciliations', $t, $c, ['money_account_id' => $bank['id'], 'statement_date' => $today, 'statement_balance' => '9885.00'], $key());
        $this->assertConforms($rec, 'POST', '/reconciliations');
        $id = $rec->json('data.id');
        $line = $rec->json('data.lines.0.id');
        $this->assertConforms($this->api('GET', "/api/v1/reconciliations/{$id}?filter=unmatched", $t, $c), 'GET', '/reconciliations/{id}');
        $this->assertConforms($this->api('POST', "/api/v1/reconciliations/{$id}/finish", $t, $c, [], $key()), 'POST', '/reconciliations/{id}/finish');        // 422
        $this->assertConforms($this->api('POST', "/api/v1/reconciliations/{$id}/accept-suggestions", $t, $c, [], $key()), 'POST', '/reconciliations/{id}/accept-suggestions');
        $this->assertConforms($this->api('POST', "/api/v1/reconciliations/{$id}/lines/pair", $t, $c, ['line_ids' => [$line]], $key()), 'POST', '/reconciliations/{id}/lines/pair');
        $this->assertConforms($this->api('POST', "/api/v1/reconciliations/{$id}/lines/{$line}/undo", $t, $c, [], $key()), 'POST', '/reconciliations/{id}/lines/{lineId}/undo');
        $charges = \DB::table('ledgers')->where('company_id', $c)->where('code', '6702')->value('id');
        $this->assertConforms($this->api('POST', "/api/v1/reconciliations/{$id}/lines/{$line}/create-entry", $t, $c, ['kind' => 'bank_charge', 'ledger_id' => $charges], $key()),
            'POST', '/reconciliations/{id}/lines/{lineId}/create-entry');
        $this->assertConforms($this->api('POST', "/api/v1/reconciliations/{$id}/lines/{$line}/match", $t, $c, ['journal_line_id' => 1], $key()),
            'POST', '/reconciliations/{id}/lines/{lineId}/match');                                                                                                // 409 line handled
        $this->assertConforms($this->api('POST', "/api/v1/reconciliations/{$id}/finish", $t, $c, [], $key()), 'POST', '/reconciliations/{id}/finish');
    }

    public function test_attachment_and_income_expense_endpoints_match_the_contract(): void
    {
        $t = $this->login('owner@meghna.example');
        $c = $this->company->id;
        $key = fn () => ['Idempotency-Key' => (string) Str::uuid()];
        $today = now('Asia/Dhaka')->toDateString();
        Storage::fake('local');
        $bank = $this->api('POST', '/api/v1/money-accounts', $t, $c, ['account_type' => 'bank', 'bank_name' => 'Sonali Bank', 'account_name' => 'Meghna', 'account_number' => '0012345678',
            'opening_balance' => '90000.00'], $key())->json('data');
        $cat = $this->api('POST', '/api/v1/ie-categories', $t, $c, ['kind' => 'expense', 'name' => 'Fuel', 'create_ledger' => true, 'monthly_budget' => '5000.00'], $key());
        $this->assertConforms($cat, 'POST', '/ie-categories');
        $this->assertConforms($this->api('POST', '/api/v1/ie-categories', $t, $c, ['kind' => 'expense'], $key()), 'POST', '/ie-categories');                 // 422
        $this->assertConforms($this->api('PATCH', '/api/v1/ie-categories/'.$cat->json('data.id'), $t, $c, ['kind' => 'expense', 'name' => 'Fuel and oil']), 'PATCH', '/ie-categories/{id}');
        $this->assertConforms($this->api('GET', '/api/v1/ie-categories?kind=expense&period=this_year', $t, $c), 'GET', '/ie-categories');

        $up = fn (array $data) => $this->call('POST', '/api/v1/attachments', $data, [], ['file' => UploadedFile::fake()->createWithContent('r.pdf', "%PDF-1.4\n%%EOF")],
            $this->transformHeadersToServerVars(['Authorization' => "Bearer {$t}", 'X-Company-Id' => (string) $c, 'Accept' => 'application/json'] + $key()));
        $pending = $up(['attachable_type' => 'voucher']);
        $this->assertConforms($pending, 'POST', '/attachments');
        $entry = $this->api('POST', '/api/v1/ie-entries', $t, $c, ['kind' => 'expense', 'amount' => '1200.00', 'date' => $today, 'category_id' => $cat->json('data.id'),
            'money_account_id' => $bank['id'], 'method' => 'cash', 'attachment_ids' => [$pending->json('data.id')],
            'recurrence' => ['frequency' => 'monthly', 'next_run_on' => now('Asia/Dhaka')->addMonthNoOverflow()->toDateString(), 'ends_type' => 'never']], $key());
        $this->assertConforms($entry, 'POST', '/ie-entries');
        $this->assertConforms($this->api('POST', '/api/v1/ie-entries', $t, $c, ['kind' => 'expense', 'amount' => '0'], $key()), 'POST', '/ie-entries');          // 422
        $v = $entry->json('data.id');
        $this->assertConforms($up(['attachable_type' => 'voucher', 'attachable_id' => (string) $v]), 'POST', '/attachments');
        $this->assertConforms($this->api('GET', "/api/v1/attachments?attachable_type=voucher&attachable_id={$v}", $t, $c), 'GET', '/attachments');
        $this->assertConforms($this->api('GET', '/api/v1/attachments/'.$pending->json('data.id').'/url', $t, $c), 'GET', '/attachments/{id}/url');
        $this->assertConforms($this->api('GET', '/api/v1/attachments/999999/url', $t, $c), 'GET', '/attachments/{id}/url');                                    // 404
        $this->assertConforms($this->api('DELETE', '/api/v1/attachments/'.$pending->json('data.id'), $t, $c), 'DELETE', '/attachments/{id}');
        $this->assertConforms($this->api('GET', '/api/v1/ie-entries?kind=expense&missing_receipt=false&sort=-amount', $t, $c), 'GET', '/ie-entries');
        $templates = $this->api('GET', '/api/v1/recurring-templates?kind=expense', $t, $c);
        $this->assertConforms($templates, 'GET', '/recurring-templates');
        $tid = $templates->json('data.0.id');
        $this->assertConforms($this->api('PATCH', "/api/v1/recurring-templates/{$tid}", $t, $c, ['is_active' => false], ['If-Match' => 'W/"1"']), 'PATCH', '/recurring-templates/{id}');
        $this->assertConforms($this->api('PATCH', "/api/v1/recurring-templates/{$tid}", $t, $c, ['is_active' => true], ['If-Match' => 'W/"1"']), 'PATCH', '/recurring-templates/{id}'); // 409
        $this->assertConforms($this->api('GET', '/api/v1/income-expenses/overview?kind=expense&period=this_month', $t, $c), 'GET', '/income-expenses/overview');
        foreach (['income', 'expenses'] as $path) {
            $this->assertConforms($this->api('GET', "/api/v1/reports/{$path}?group_by=quarter", $t, $c), 'GET', "/reports/{$path}");
            $this->assertConforms($this->api('GET', "/api/v1/reports/{$path}?colour=red", $t, $c), 'GET', "/reports/{$path}");                                   // 422
        }
    }

    public function test_dashboard_search_notification_and_export_endpoints_match_the_contract(): void
    {
        $t = $this->login('owner@meghna.example');
        $c = $this->company->id;
        $key = fn () => ['Idempotency-Key' => (string) Str::uuid()];
        Storage::fake('local');
        $this->api('POST', '/api/v1/money-accounts', $t, $c, ['account_type' => 'bank', 'bank_name' => 'Sonali Bank', 'account_name' => 'Meghna', 'account_number' => '0012345678',
            'opening_balance' => '90000.00'], $key());
        $this->assertConforms($this->api('GET', '/api/v1/dashboard?period=this_quarter', $t, $c), 'GET', '/dashboard');
        $this->assertConforms($this->api('GET', '/api/v1/dashboard?period=never', $t, $c), 'GET', '/dashboard');                                                 // 422
        foreach (['financial', 'sales', 'expenses', 'receivables', 'payables', 'cash', 'inventory'] as $lens) {
            $this->assertConforms($this->api('GET', "/api/v1/dashboard/lenses/{$lens}", $t, $c), 'GET', '/dashboard/lenses/{lens}');
        }
        $this->assertConforms($this->api('GET', '/api/v1/search?q=Meghna', $t, $c), 'GET', '/search');
        $this->assertConforms($this->api('GET', '/api/v1/search?q=M', $t, $c), 'GET', '/search');                                                              // 422
        $this->assertConforms($this->api('GET', '/api/v1/notifications?category=alerts&unread=true', $t, $c), 'GET', '/notifications');
        $job = $this->api('POST', '/api/v1/export-jobs', $t, $c, ['kind' => 'list', 'format' => 'csv', 'source' => 'getMoneyAccounts'], $key());
        $this->assertConforms($job, 'POST', '/export-jobs');
        $this->assertConforms($this->api('POST', '/api/v1/export-jobs', $t, $c, ['kind' => 'list', 'format' => 'pdf', 'source' => 'getMoneyAccounts'], $key()), 'POST', '/export-jobs'); // 422
        $this->assertConforms($this->api('GET', '/api/v1/export-jobs/'.$job->json('data.id'), $t, $c), 'GET', '/export-jobs/{id}');
        $this->assertConforms($this->api('GET', '/api/v1/export-jobs/999999', $t, $c), 'GET', '/export-jobs/{id}');
        $this->assertConforms($this->api('GET', '/api/v1/setup-checklist', $t, $c), 'GET', '/setup-checklist');                                               // PEP-511
        $this->assertConforms($this->api('POST', '/api/v1/setup-checklist/hide', $t, $c), 'POST', '/setup-checklist/hide');                                            // 404
        $all = $this->api('POST', '/api/v1/export-jobs', $t, $c, ['kind' => 'company_data', 'format' => 'csv'], $key());                                         // PEP-501
        $all->assertStatus(202);
        $this->assertConforms($all, 'POST', '/export-jobs');
        $this->assertConforms($this->api('GET', '/api/v1/export-jobs/'.$all->json('data.id'), $t, $c), 'GET', '/export-jobs/{id}');
    }

    public function test_settings_users_and_security_endpoints_match_the_contract(): void
    {
        $t = $this->login('owner@meghna.example');
        $c = $this->company->id;
        $key = fn () => ['Idempotency-Key' => (string) Str::uuid()];
        Storage::fake('local');
        Mail::fake();
        $this->assertConforms($this->api('GET', '/api/v1/me/sessions', $t), 'GET', '/me/sessions');
        $this->assertConforms($this->api('PUT', '/api/v1/me/preferences', $t, null, ['theme' => 'dark']), 'PUT', '/me/preferences');
        $this->assertConforms($this->api('GET', '/api/v1/me/preferences', $t), 'GET', '/me/preferences');
        $this->assertConforms($this->api('GET', '/api/v1/me/notification-preferences', $t, $c), 'GET', '/me/notification-preferences');
        $this->assertConforms($this->api('PUT', '/api/v1/me/notification-preferences', $t, $c, ['events' => [['event_key' => 'invoice_overdue', 'in_app' => true, 'email' => true]]]),
            'PUT', '/me/notification-preferences');
        $this->assertConforms($this->api('PUT', '/api/v1/me/password', $t, null, ['current_password' => 'nope']), 'PUT', '/me/password');                          // 422
        $this->assertConforms($this->postJson('/api/v1/auth/password/forgot', ['email' => 'owner@meghna.example']), 'POST', '/auth/password/forgot');
        $this->assertConforms($this->postJson('/api/v1/auth/password/reset', ['token' => 'x', 'email' => 'owner@meghna.example', 'password' => 'Long-Enough-Pass-1',
            'password_confirmation' => 'Long-Enough-Pass-1']), 'POST', '/auth/password/reset');                                                                        // 422
        $company = $this->api('GET', '/api/v1/company', $t, $c);
        $this->assertConforms($company, 'GET', '/company');
        $this->assertConforms($this->api('PATCH', '/api/v1/company', $t, $c, ['phone' => '01711000000', 'brand_color' => '#0f766e'], ['If-Match' => 'W/"'.$company->json('data.version').'"']), 'PATCH', '/company');
        $this->assertConforms($this->api('POST', '/api/v1/branches', $t, $c, ['code' => 'CTG', 'name' => 'Chattogram depot'], $key()), 'POST', '/branches');
        $settings = $this->api('GET', '/api/v1/company/settings', $t, $c);
        $this->assertConforms($this->api('PATCH', '/api/v1/company/settings', $t, $c, ['invoice_rounding' => 'none'], ['If-Match' => 'W/"'.$settings->json('data.version').'"']), 'PATCH', '/company/settings');
        $seq = $this->api('GET', '/api/v1/number-sequences', $t, $c);
        $this->assertConforms($seq, 'GET', '/number-sequences');
        $this->assertConforms($this->api('PATCH', '/api/v1/number-sequences/'.$seq->json('data.0.id'), $t, $c, ['padding' => 5], ['If-Match' => 'W/"'.$seq->json('data.0.version').'"']),
            'PATCH', '/number-sequences/{id}');
        $tax = $this->api('POST', '/api/v1/tax-rules', $t, $c, ['name' => 'VAT 15%', 'rate' => '15', 'applies_to' => 'sales', 'create_ledger' => true], $key());
        $this->assertConforms($tax, 'POST', '/tax-rules');
        $this->assertConforms($this->api('PATCH', '/api/v1/tax-rules/'.$tax->json('data.id'), $t, $c, ['is_active' => false], ['If-Match' => 'W/"1"']), 'PATCH', '/tax-rules/{id}');
        $users = $this->api('GET', '/api/v1/users', $t, $c);
        $this->assertConforms($users, 'GET', '/users');
        $this->assertConforms($this->api('GET', '/api/v1/users/'.$users->json('data.0.id'), $t, $c), 'GET', '/users/{id}');
        $roles = $this->api('GET', '/api/v1/roles', $t, $c);
        $this->assertConforms($roles, 'GET', '/roles');
        $viewer = collect($roles->json('data'))->firstWhere('slug', 'viewer');
        $this->assertConforms($this->api('GET', "/api/v1/roles/{$viewer['id']}", $t, $c), 'GET', '/roles/{id}');
        $this->assertConforms($this->api('GET', '/api/v1/permissions', $t, $c), 'GET', '/permissions');
        $role = $this->api('POST', '/api/v1/roles', $t, $c, ['name' => 'Cashier', 'permissions' => ['banking.view'], 'payment_approval_limit' => '1000.00', 'journal_approval_limit' => '0.00'], $key());
        $this->assertConforms($role, 'POST', '/roles');
        $this->assertConforms($this->api('PUT', '/api/v1/roles/'.$role->json('data.id'), $t, $c, ['name' => 'Cashier', 'permissions' => [], 'payment_approval_limit' => '1000.00',
            'journal_approval_limit' => '0.00'], ['If-Match' => 'W/"'.$role->json('data.version').'"']), 'PUT', '/roles/{id}');
        $this->assertConforms($this->api('DELETE', '/api/v1/roles/'.$role->json('data.id'), $t, $c), 'DELETE', '/roles/{id}');
        $inv = $this->api('POST', '/api/v1/invitations', $t, $c, ['email' => 'new@meghna.example', 'role_id' => $viewer['id']], $key());
        $this->assertConforms($inv, 'POST', '/invitations');
        $this->assertConforms($this->api('GET', '/api/v1/invitations', $t, $c), 'GET', '/invitations');
        $this->assertConforms($this->api('POST', '/api/v1/invitations/'.$inv->json('data.id').'/resend', $t, $c), 'POST', '/invitations/{id}/resend');
        $this->assertConforms($this->getJson('/api/v1/invitations/'.str_repeat('a', 48)), 'GET', '/invitations/{token}');                                           // 404
        $this->assertConforms($this->api('DELETE', '/api/v1/invitations/'.$inv->json('data.id'), $t, $c), 'DELETE', '/invitations/{id}');
        $backup = $this->api('POST', '/api/v1/backups', $t, $c, [], $key());
        $this->assertConforms($backup, 'POST', '/backups');
        $this->assertConforms($this->api('GET', '/api/v1/backups', $t, $c), 'GET', '/backups');
        $this->assertConforms($this->api('GET', '/api/v1/backups/'.$backup->json('data.id').'/download', $t, $c), 'GET', '/backups/{id}/download');
        $this->assertConforms($this->api('POST', '/api/v1/backups/'.$backup->json('data.id').'/restore', $t, $c, ['confirmation' => 'no'], $key()), 'POST', '/backups/{id}/restore'); // 422
        $created = $this->api('POST', '/api/v1/companies', $t, null, ['legal_name' => 'Padma Agro Ltd.', 'business_type' => 'partnership'], $key());
        $this->assertConforms($created, 'POST', '/companies');
    }

    public function test_stock_adjustment_endpoints_match_the_contract(): void
    {
        $t = $this->login('owner@meghna.example');
        $store = $this->login('store@meghna.example');
        $c = $this->company->id;
        $key = fn () => ['Idempotency-Key' => (string) Str::uuid()];
        $today = now('Asia/Dhaka')->toDateString();
        $supplier = $this->api('POST', '/api/v1/parties', $t, $c, ['party_type' => 'supplier', 'name' => 'Bengal Edible Oils', 'mobile' => '01911222333'], $key())->json('data.id');
        $wh = $this->api('POST', '/api/v1/warehouses', $t, $c, ['code' => 'WH-1', 'name' => 'Main', 'branch_id' => \DB::table('branches')->where('company_id', $c)->value('id')], $key())->json('data.id');
        $oil = $this->api('POST', '/api/v1/products', $t, $c, ['item_type' => 'product', 'name' => 'Oil', 'unit_id' => \DB::table('units')->where('company_id', $c)->value('id'),
            'selling_price' => '940.00', 'income_ledger_id' => \DB::table('ledgers')->where('company_id', $c)->where('code', '4101')->value('id')], $key())->json('data.id');
        $bill = $this->api('POST', '/api/v1/purchase-bills', $t, $c, ['party_id' => $supplier, 'supplier_bill_no' => 'B-1', 'bill_date' => $today, 'warehouse_id' => $wh,
            'lines' => [['product_id' => $oil, 'quantity' => '18', 'unit_cost' => '845.00']]], $key())->json('data');
        $this->api('POST', "/api/v1/purchase-bills/{$bill['id']}/post", $t, $c, [], $key());

        $body = ['adjustment_date' => $today, 'warehouse_id' => $wh, 'reason' => 'count_difference', 'lines' => [['product_id' => $oil, 'counted_qty' => '16']]];
        $adj = $this->api('POST', '/api/v1/stock-adjustments', $t, $c, $body, $key());
        $this->assertConforms($adj, 'POST', '/stock-adjustments');
        $id = $adj->json('data.id');
        $this->assertConforms($this->api('POST', '/api/v1/stock-adjustments', $t, $c, ['lines' => []], $key()), 'POST', '/stock-adjustments');                    // 422
        $this->assertConforms($this->api('GET', "/api/v1/stock-adjustments/{$id}", $store, $c), 'GET', '/stock-adjustments/{id}');                               // no costs
        $this->assertConforms($this->api('PATCH', "/api/v1/stock-adjustments/{$id}", $t, $c, $body, ['If-Match' => 'W/"1"']), 'PATCH', '/stock-adjustments/{id}');
        $this->assertConforms($this->api('GET', '/api/v1/stock-adjustments?status=draft&sort=-adjustment_date', $t, $c), 'GET', '/stock-adjustments');
        $this->assertConforms($this->api('POST', "/api/v1/stock-adjustments/{$id}/post", $t, $c, [], $key()), 'POST', '/stock-adjustments/{id}/post');
        $this->assertConforms($this->api('POST', "/api/v1/stock-adjustments/{$id}/post", $t, $c, [], $key()), 'POST', '/stock-adjustments/{id}/post');             // 409
        $this->assertConforms($this->api('POST', "/api/v1/stock-adjustments/{$id}/reverse", $store, $c, ['reason' => 'x'], $key()), 'POST', '/stock-adjustments/{id}/reverse'); // 403
        $this->assertConforms($this->api('POST', "/api/v1/stock-adjustments/{$id}/reverse", $t, $c, ['reason' => 'Wrong shelf'], $key()), 'POST', '/stock-adjustments/{id}/reverse');
        $this->assertConforms($this->api('DELETE', "/api/v1/stock-adjustments/{$id}", $t, $c), 'DELETE', '/stock-adjustments/{id}');                            // 409 not_draft
        $this->assertConforms($this->api('GET', "/api/v1/warehouses/{$wh}/stock", $t, $c), 'GET', '/warehouses/{id}/stock');

        $wh2 = $this->api('POST', '/api/v1/warehouses', $t, $c, ['code' => 'WH-2', 'name' => 'Depot', 'branch_id' => \DB::table('branches')->where('company_id', $c)->value('id')], $key())->json('data.id');
        $tb = ['from_warehouse_id' => $wh, 'to_warehouse_id' => $wh2, 'lines' => [['product_id' => $oil, 'quantity' => '5']]];
        $tr = $this->api('POST', '/api/v1/stock-transfers', $t, $c, $tb, $key());
        $this->assertConforms($tr, 'POST', '/stock-transfers');
        $tid = $tr->json('data.id');
        $this->assertConforms($this->api('POST', '/api/v1/stock-transfers', $t, $c, ['to_warehouse_id' => $wh] + $tb, $key()), 'POST', '/stock-transfers');        // 422 same
        $this->assertConforms($this->api('PATCH', "/api/v1/stock-transfers/{$tid}", $t, $c, $tb, ['If-Match' => 'W/"1"']), 'PATCH', '/stock-transfers/{id}');
        $this->assertConforms($this->api('GET', "/api/v1/stock-transfers/{$tid}", $store, $c), 'GET', '/stock-transfers/{id}');                                   // no costs
        $this->assertConforms($this->api('GET', "/api/v1/stock-transfers?warehouse_id={$wh}", $t, $c), 'GET', '/stock-transfers');
        $this->assertConforms($this->api('POST', "/api/v1/stock-transfers/{$tid}/receive", $t, $c, ['received_date' => $today], $key()), 'POST', '/stock-transfers/{id}/receive'); // 409
        $this->assertConforms($this->api('POST', "/api/v1/stock-transfers/{$tid}/dispatch", $t, $c, [], $key()), 'POST', '/stock-transfers/{id}/dispatch');
        $this->assertConforms($this->api('POST', "/api/v1/stock-transfers/{$tid}/receive", $t, $c, ['received_date' => $today, 'lines' => [['product_id' => $oil, 'quantity' => '4']]], $key()),
            'POST', '/stock-transfers/{id}/receive');
        $this->assertConforms($this->api('POST', "/api/v1/stock-transfers/{$tid}/cancel", $t, $c, ['reason' => 'x'], $key()), 'POST', '/stock-transfers/{id}/cancel');  // 409
        $this->assertConforms($this->api('DELETE', "/api/v1/stock-transfers/{$tid}", $t, $c), 'DELETE', '/stock-transfers/{id}');                              // 409

        $this->assertConforms($this->api('GET', '/api/v1/reports/inventory/summary', $t, $c), 'GET', '/reports/inventory/summary');
        $this->assertConforms($this->api('GET', '/api/v1/reports/inventory/summary', $store, $c), 'GET', '/reports/inventory/summary');
        $this->assertConforms($this->api('GET', '/api/v1/reports/inventory/low-stock?status=all&group_by_supplier=true', $t, $c), 'GET', '/reports/inventory/low-stock');
        $this->assertConforms($this->api('GET', "/api/v1/reports/inventory/valuation?as_of={$today}&level=items", $t, $c), 'GET', '/reports/inventory/valuation');
        $this->assertConforms($this->api('GET', '/api/v1/reports/inventory/valuation', $store, $c), 'GET', '/reports/inventory/valuation');                       // 403
        $this->assertConforms($this->api('GET', '/api/v1/reports/inventory/valuation?level=x', $t, $c), 'GET', '/reports/inventory/valuation');                  // 422

        $upload = fn (string $uri, string $name, string $csv) => $this->call('POST', $uri, [], [], ['file' => UploadedFile::fake()->createWithContent($name, $csv)],
            $this->transformHeadersToServerVars(['Authorization' => "Bearer {$t}", 'X-Company-Id' => (string) $c, 'Accept' => 'application/json'] + $key()));
        $this->assertConforms($upload('/api/v1/products/import?dry_run=true', 'p.csv', "Name,Unit,Selling price\nOil,x,9\nRice,{$this->unitName($c)},10\n"), 'POST', '/products/import');
        $this->assertConforms($upload('/api/v1/products/import', 'p.pdf', 'x'), 'POST', '/products/import');                                                           // 415
        $this->assertConforms($upload('/api/v1/stock-adjustments/count-sheet', 's.csv', "code,counted\nNOPE,1\n"), 'POST', '/stock-adjustments/count-sheet');
    }

    private function unitName(int $c): string
    {
        return (string) \DB::table('units')->where('company_id', $c)->value('name');
    }

    public function test_purchase_return_and_debit_note_endpoints_match_the_contract(): void
    {
        $t = $this->login('owner@meghna.example');
        $c = $this->company->id;
        $key = fn () => ['Idempotency-Key' => (string) Str::uuid()];
        $today = now('Asia/Dhaka')->toDateString();
        $supplier = $this->api('POST', '/api/v1/parties', $t, $c, ['party_type' => 'supplier', 'name' => 'Bengal Edible Oils', 'mobile' => '01911222333'], $key())->json('data.id');
        $wh = $this->api('POST', '/api/v1/warehouses', $t, $c, ['code' => 'WH-1', 'name' => 'Main', 'branch_id' => \DB::table('branches')->where('company_id', $c)->value('id')], $key())->json('data.id');
        $oil = $this->api('POST', '/api/v1/products', $t, $c, ['item_type' => 'product', 'name' => 'Oil', 'unit_id' => \DB::table('units')->where('company_id', $c)->value('id'),
            'selling_price' => '940.00', 'income_ledger_id' => \DB::table('ledgers')->where('company_id', $c)->where('code', '4101')->value('id')], $key())->json('data.id');
        $bill = $this->api('POST', '/api/v1/purchase-bills', $t, $c, ['party_id' => $supplier, 'supplier_bill_no' => 'B-1', 'bill_date' => $today, 'warehouse_id' => $wh,
            'lines' => [['product_id' => $oil, 'quantity' => '100', 'unit_cost' => '846.00']]], $key())->json('data');
        $this->api('POST', "/api/v1/purchase-bills/{$bill['id']}/post", $t, $c, [], $key());
        $body = ['source_document_id' => $bill['id'], 'return_date' => $today, 'warehouse_id' => $wh, 'stock_action' => 'send_back',
            'lines' => [['source_line_id' => $bill['lines'][0]['id'], 'quantity' => '6', 'reason' => 'leaking']]];

        $r = $this->api('POST', '/api/v1/purchase-returns', $t, $c, $body, $key());
        $this->assertConforms($r, 'POST', '/purchase-returns');
        $this->assertConforms($this->api('POST', '/api/v1/purchase-returns', $t, $c, ['lines' => []], $key()), 'POST', '/purchase-returns');                     // 422
        $id = $r->json('data.id');
        $this->assertConforms($this->api('GET', "/api/v1/purchase-returns/{$id}", $t, $c), 'GET', '/purchase-returns/{id}');
        $this->assertConforms($this->api('PUT', "/api/v1/purchase-returns/{$id}", $t, $c, $body, ['If-Match' => 'W/"1"']), 'PUT', '/purchase-returns/{id}');
        $this->assertConforms($this->api('PUT', "/api/v1/purchase-returns/{$id}", $t, $c, $body, ['If-Match' => 'W/"1"']), 'PUT', '/purchase-returns/{id}');     // 409
        $this->assertConforms($this->api('GET', '/api/v1/purchase-returns?q=Bengal&reason=leaking', $t, $c), 'GET', '/purchase-returns');
        $this->assertConforms($this->api('POST', "/api/v1/purchase-returns/{$id}/post", $t, $c, [], $key()), 'POST', '/purchase-returns/{id}/post');
        $this->assertConforms($this->api('POST', "/api/v1/purchase-returns/{$id}/post", $t, $c, [], $key()), 'POST', '/purchase-returns/{id}/post');             // 409
        $note = \DB::table('debit_notes')->where('purchase_return_id', $id)->value('id');
        $this->assertConforms($this->api('GET', "/api/v1/debit-notes/{$note}", $t, $c), 'GET', '/debit-notes/{id}');
        $this->assertConforms($this->api('POST', "/api/v1/debit-notes/{$note}/post", $t, $c, [], $key()), 'POST', '/debit-notes/{id}/post');                     // 409 created_from_return
        $this->assertConforms($this->api('POST', "/api/v1/purchase-returns/{$id}/cancel", $t, $c, ['reason' => 'refused'], $key()), 'POST', '/purchase-returns/{id}/cancel');
        $this->assertConforms($this->api('POST', "/api/v1/purchase-returns/{$id}/cancel", $t, $c, ['reason' => 'refused'], $key()), 'POST', '/purchase-returns/{id}/cancel'); // 409
        $nb = ['party_id' => $supplier, 'note_date' => $today, 'reason' => 'price_difference', 'amount' => '460.00', 'usage' => 'apply', 'apply_to_document_id' => $bill['id']];
        $dn = $this->api('POST', '/api/v1/debit-notes', $t, $c, $nb, $key());
        $this->assertConforms($dn, 'POST', '/debit-notes');
        $this->assertConforms($this->api('POST', '/api/v1/debit-notes', $t, $c, ['usage' => 'apply', 'apply_to_document_id' => null] + $nb, $key()), 'POST', '/debit-notes'); // 422
        $this->assertConforms($this->api('PUT', '/api/v1/debit-notes/'.$dn->json('data.id'), $t, $c, $nb, ['If-Match' => 'W/"1"']), 'PUT', '/debit-notes/{id}');
        $this->assertConforms($this->api('POST', '/api/v1/debit-notes/'.$dn->json('data.id').'/post', $t, $c, [], $key()), 'POST', '/debit-notes/{id}/post');
        $this->assertConforms($this->api('GET', '/api/v1/debit-notes?status=posted&usage=apply', $t, $c), 'GET', '/debit-notes');
        $this->assertConforms($this->api('POST', '/api/v1/debit-notes/'.$dn->json('data.id').'/cancel', $t, $c, ['reason' => 'x'], $key()), 'POST', '/debit-notes/{id}/cancel');
        $draft = $this->api('POST', '/api/v1/debit-notes', $t, $c, ['usage' => 'credit'] + $nb, $key())->json('data.id');
        $this->assertConforms($this->api('POST', "/api/v1/debit-notes/{$draft}/cancel", $t, $c, ['reason' => 'x'], $key()), 'POST', '/debit-notes/{id}/cancel');     // 409 draft
        $this->assertConforms($this->api('DELETE', "/api/v1/debit-notes/{$draft}", $t, $c), 'DELETE', '/debit-notes/{id}');
        $this->assertConforms($this->api('GET', '/api/v1/purchase-returns', $this->login('store@meghna.example'), $c), 'GET', '/purchase-returns');             // 403
    }

    public function test_trade_report_and_overview_endpoints_match_the_contract(): void
    {
        $t = $this->login('owner@meghna.example');
        $c = $this->company->id;
        foreach (['/reports/sales', '/reports/sales-returns', '/reports/purchases', '/reports/purchase-returns'] as $path) {
            $this->assertConforms($this->api('GET', "/api/v1{$path}", $t, $c), 'GET', $path);
            $this->assertConforms($this->api('GET', "/api/v1{$path}?date_to=2000-01-01&date_from=2020-01-01", $t, $c), 'GET', $path);                 // 422
        }
        $this->assertConforms($this->api('GET', '/api/v1/reports/sales?group_by=month', $t, $c), 'GET', '/reports/sales');
        $this->assertConforms($this->api('GET', '/api/v1/sales/overview?period=last_month', $t, $c), 'GET', '/sales/overview');
        $this->assertConforms($this->api('GET', '/api/v1/purchases/overview', $t, $c), 'GET', '/purchases/overview');
        $this->assertConforms($this->api('GET', '/api/v1/purchases/overview?period=decade', $t, $c), 'GET', '/purchases/overview');                    // 422
        $this->assertConforms($this->api('GET', '/api/v1/reports/sales', $this->login('store@meghna.example'), $c), 'GET', '/reports/sales');      // 403
    }

    public function test_quotation_endpoints_match_the_contract(): void
    {
        Mail::fake();
        $t = $this->login('owner@meghna.example');
        $c = $this->company->id;
        $key = fn () => ['Idempotency-Key' => (string) Str::uuid()];
        $prospect = $this->api('POST', '/api/v1/parties', $t, $c, ['party_type' => 'customer', 'name' => 'Nilambari Hotel', 'mobile' => '01711000777', 'status' => 'prospect',
            'email' => 'buy@nilambari.example'], $key());
        $this->assertConforms($prospect, 'POST', '/parties');
        $wh = $this->api('POST', '/api/v1/warehouses', $t, $c, ['code' => 'WH-1', 'name' => 'Main', 'branch_id' => \DB::table('branches')->where('company_id', $c)->value('id')], $key())->json('data.id');
        $oil = $this->api('POST', '/api/v1/products', $t, $c, ['item_type' => 'product', 'name' => 'Oil', 'unit_id' => \DB::table('units')->where('company_id', $c)->value('id'),
            'selling_price' => '940.00', 'income_ledger_id' => \DB::table('ledgers')->where('company_id', $c)->where('code', '4101')->value('id')], $key())->json('data.id');
        $today = now('Asia/Dhaka')->toDateString();
        $body = ['party_id' => $prospect->json('data.id'), 'quotation_date' => $today, 'valid_until' => now('Asia/Dhaka')->addDays(15)->toDateString(), 'warehouse_id' => $wh,
            'notes' => 'Prices hold 15 days', 'lines' => [['product_id' => $oil, 'quantity' => '24', 'discount_pct' => '2']]];

        $q = $this->api('POST', '/api/v1/quotations', $t, $c, $body, $key());
        $this->assertConforms($q, 'POST', '/quotations');
        $this->assertConforms($this->api('POST', '/api/v1/quotations', $t, $c, ['lines' => []], $key()), 'POST', '/quotations');                    // 422
        $id = $q->json('data.id');
        $this->assertConforms($this->api('GET', "/api/v1/quotations/{$id}", $t, $c), 'GET', '/quotations/{id}');
        $this->assertConforms($this->api('GET', '/api/v1/quotations/999999', $t, $c), 'GET', '/quotations/{id}');                                  // 404
        $this->assertConforms($this->api('PUT', "/api/v1/quotations/{$id}", $t, $c, $body), 'PUT', '/quotations/{id}');                             // 428
        $this->assertConforms($this->api('PUT', "/api/v1/quotations/{$id}", $t, $c, $body, ['If-Match' => 'W/"1"']), 'PUT', '/quotations/{id}');
        $this->assertConforms($this->api('PUT', "/api/v1/quotations/{$id}", $t, $c, $body, ['If-Match' => 'W/"1"']), 'PUT', '/quotations/{id}');    // 409
        $this->assertConforms($this->api('GET', '/api/v1/quotations?q=Nilambari&status=draft&sort=-total&per_page=5', $t, $c), 'GET', '/quotations');
        $this->assertConforms($this->api('GET', '/api/v1/quotations?status=posted', $t, $c), 'GET', '/quotations');                                // 422
        $this->assertConforms($this->api('POST', "/api/v1/quotations/{$id}/send", $t, $c, ['to' => []]), 'POST', '/quotations/{id}/send');
        $this->assertConforms($this->api('POST', "/api/v1/quotations/{$id}/send", $t, $c, ['to' => ['nope']]), 'POST', '/quotations/{id}/send');     // 422
        $this->assertConforms($this->api('POST', "/api/v1/quotations/{$id}/convert", $t, $c, [], $key()), 'POST', '/quotations/{id}/convert');       // 409 not accepted
        $this->assertConforms($this->api('POST', "/api/v1/quotations/{$id}/status", $t, $c, ['status' => 'closed']), 'POST', '/quotations/{id}/status'); // 422
        $this->assertConforms($this->api('POST', "/api/v1/quotations/{$id}/status", $t, $c, ['status' => 'accepted']), 'POST', '/quotations/{id}/status');
        $this->assertConforms($this->api('POST', "/api/v1/quotations/{$id}/convert", $t, $c, [], $key()), 'POST', '/quotations/{id}/convert');       // 201
        $this->assertConforms($this->api('POST', "/api/v1/quotations/{$id}/convert", $t, $c, [], $key()), 'POST', '/quotations/{id}/convert');       // 409 already_converted
        $this->assertConforms($this->api('POST', "/api/v1/quotations/{$id}/status", $t, $c, ['status' => 'declined']), 'POST', '/quotations/{id}/status'); // 409
        $this->assertConforms($this->api('POST', "/api/v1/quotations/{$id}/send", $t, $c, ['to' => []]), 'POST', '/quotations/{id}/send');           // 409
        $this->assertConforms($this->api('GET', "/api/v1/quotations/{$id}", $t, $c), 'GET', '/quotations/{id}');                                    // converted
        $draft = $this->api('POST', '/api/v1/quotations', $t, $c, $body, $key())->json('data.id');
        $this->assertConforms($this->api('DELETE', "/api/v1/quotations/{$id}", $t, $c), 'DELETE', '/quotations/{id}');                              // 409 not_draft
        $this->assertConforms($this->api('DELETE', "/api/v1/quotations/{$draft}", $t, $c), 'DELETE', '/quotations/{id}');
        $this->assertConforms($this->api('GET', '/api/v1/quotations', $this->login('store@meghna.example'), $c), 'GET', '/quotations');                // 403
    }

    public function test_money_account_endpoints_match_the_contract(): void
    {
        $t = $this->login('owner@meghna.example');
        $c = $this->company->id;
        $key = fn () => ['Idempotency-Key' => (string) Str::uuid()];
        $body = ['account_type' => 'bank', 'bank_name' => 'Sonali Bank', 'account_name' => 'Meghna Traders Ltd.', 'account_number' => '0012-4521', 'opening_balance' => '500000.00'];
        $a = $this->api('POST', '/api/v1/money-accounts', $t, $c, $body, $key());
        $this->assertConforms($a, 'POST', '/money-accounts');
        $this->assertConforms($this->api('POST', '/api/v1/money-accounts', $t, $c, ['account_type' => 'bank'], $key()), 'POST', '/money-accounts');   // 422
        $id = $a->json('data.id');
        $this->assertConforms($this->api('GET', '/api/v1/money-accounts?type=bank', $t, $c), 'GET', '/money-accounts');
        $this->assertConforms($this->api('GET', "/api/v1/money-accounts/{$id}", $t, $c), 'GET', '/money-accounts/{id}');
        $this->assertConforms($this->api('GET', '/api/v1/money-accounts/999999', $t, $c), 'GET', '/money-accounts/{id}');                             // 404
        $this->assertConforms($this->api('PATCH', "/api/v1/money-accounts/{$id}", $t, $c, ['name' => 'Sonali current']), 'PATCH', '/money-accounts/{id}');       // 428
        $this->assertConforms($this->api('PATCH', "/api/v1/money-accounts/{$id}", $t, $c, ['name' => 'Sonali current'], ['If-Match' => 'W/"1"']), 'PATCH', '/money-accounts/{id}');
        $this->assertConforms($this->api('PATCH', "/api/v1/money-accounts/{$id}", $t, $c, ['name' => 'Again'], ['If-Match' => 'W/"1"']), 'PATCH', '/money-accounts/{id}'); // 409
        $this->assertConforms($this->api('GET', "/api/v1/money-accounts/{$id}", $this->login('store@meghna.example'), $c), 'GET', '/money-accounts/{id}'); // 403
    }

    public function test_account_group_endpoints_match_the_contract(): void
    {
        $t = $this->login('owner@meghna.example');
        $c = $this->company->id;
        $parent = (int) DB::table('account_groups')->where('company_id', $c)->where('code', '61')->value('id');
        $this->assertConforms($this->api('GET', '/api/v1/account-groups', $t, $c), 'GET', '/account-groups');
        $this->assertConforms($this->api('GET', '/api/v1/account-groups?zero=maybe', $t, $c), 'GET', '/account-groups');                                   // 422
        $a = $this->api('POST', '/api/v1/account-groups', $t, $c, ['code' => '6103', 'name' => 'Office running costs', 'parent_id' => $parent]);
        $this->assertConforms($a, 'POST', '/account-groups');
        $this->assertConforms($this->api('POST', '/api/v1/account-groups', $t, $c, ['code' => '6103']), 'POST', '/account-groups');                          // 422
        $id = $a->json('data.id');
        $this->assertConforms($this->api('GET', "/api/v1/account-groups/{$parent}", $t, $c), 'GET', '/account-groups/{id}');
        $this->assertConforms($this->api('GET', '/api/v1/account-groups/999999', $t, $c), 'GET', '/account-groups/{id}');                                 // 404
        $this->assertConforms($this->api('PATCH', "/api/v1/account-groups/{$id}", $t, $c, ['name' => 'Office costs']), 'PATCH', '/account-groups/{id}');      // 428
        $this->assertConforms($this->api('PATCH', "/api/v1/account-groups/{$id}", $t, $c, ['name' => 'Office costs'], ['If-Match' => 'W/"1"']), 'PATCH', '/account-groups/{id}');
        $this->assertConforms($this->api('PATCH', "/api/v1/account-groups/{$id}", $t, $c, ['name' => 'Again'], ['If-Match' => 'W/"1"']), 'PATCH', '/account-groups/{id}'); // 409
        $income = (int) DB::table('account_groups')->where('company_id', $c)->where('code', '41')->value('id');
        $this->assertConforms($this->api('PATCH', "/api/v1/account-groups/{$id}", $t, $c, ['parent_id' => $income], ['If-Match' => 'W/"2"']), 'PATCH', '/account-groups/{id}'); // 422 nature
        $this->assertConforms($this->api('GET', '/api/v1/account-groups', $this->login('store@meghna.example'), $c), 'GET', '/account-groups');            // 403
    }

    public function test_ledger_management_endpoints_match_the_contract(): void
    {
        $t = $this->login('owner@meghna.example');
        $c = $this->company->id;
        $key = fn () => ['Idempotency-Key' => (string) Str::uuid()];
        $group = (int) DB::table('account_groups')->where('company_id', $c)->where('code', '61')->value('id');
        $a = $this->api('POST', '/api/v1/ledgers', $t, $c, ['name' => 'Generator fuel', 'account_group_id' => $group, 'opening_balance' => '500.00', 'opening_side' => 'dr'], $key());
        $this->assertConforms($a, 'POST', '/ledgers');
        $this->assertConforms($this->api('POST', '/api/v1/ledgers', $t, $c, ['name' => 'X'], $key()), 'POST', '/ledgers');                                 // 422
        $id = $a->json('data.id');
        $this->assertConforms($this->api('GET', "/api/v1/ledgers/{$id}", $t, $c), 'GET', '/ledgers/{id}');
        $this->assertConforms($this->api('GET', '/api/v1/ledgers/999999', $t, $c), 'GET', '/ledgers/{id}');                                               // 404
        $this->assertConforms($this->api('PATCH', "/api/v1/ledgers/{$id}", $t, $c, ['name' => 'Fuel']), 'PATCH', '/ledgers/{id}');                        // 428
        $this->assertConforms($this->api('PATCH', "/api/v1/ledgers/{$id}", $t, $c, ['name' => 'Fuel'], ['If-Match' => 'W/"1"']), 'PATCH', '/ledgers/{id}');
        $this->assertConforms($this->api('PATCH', "/api/v1/ledgers/{$id}", $t, $c, ['name' => 'Again'], ['If-Match' => 'W/"1"']), 'PATCH', '/ledgers/{id}'); // 409
        $income = (int) DB::table('account_groups')->where('company_id', $c)->where('code', '41')->value('id');
        $this->assertConforms($this->api('PATCH', "/api/v1/ledgers/{$id}", $t, $c, ['account_group_id' => $income], ['If-Match' => 'W/"2"']), 'PATCH', '/ledgers/{id}'); // 422 nature
        $this->assertConforms($this->api('POST', "/api/v1/ledgers/{$id}/deactivate", $t, $c), 'POST', '/ledgers/{id}/deactivate');                       // 409 balance
        $spare = $this->api('POST', '/api/v1/ledgers', $t, $c, ['name' => 'Spare', 'account_group_id' => $group], $key())->json('data.id');
        $this->assertConforms($this->api('POST', "/api/v1/ledgers/{$spare}/deactivate", $t, $c), 'POST', '/ledgers/{id}/deactivate');
        $this->assertConforms($this->api('GET', "/api/v1/ledgers/{$id}", $this->login('store@meghna.example'), $c), 'GET', '/ledgers/{id}');            // 403
        $this->assertConforms($this->api('GET', "/api/v1/ledgers/{$id}/entries", $t, $c), 'GET', '/ledgers/{id}/entries');
        $this->assertConforms($this->api('GET', "/api/v1/ledgers/{$id}/entries?date_from=bad", $t, $c), 'GET', '/ledgers/{id}/entries');                 // 422
        $this->assertConforms($this->api('GET', '/api/v1/accounting/overview', $t, $c), 'GET', '/accounting/overview');
    }

    public function test_voucher_endpoints_match_the_contract(): void
    {
        $t = $this->login('owner@meghna.example');
        $c = $this->company->id;
        $key = fn () => ['Idempotency-Key' => (string) Str::uuid()];
        $ledger = fn (string $code) => (int) DB::table('ledgers')->where('company_id', $c)->where('code', $code)->value('id');
        $jv = fn (string $action, string $amount = '5000.00') => ['entry_type' => 'journal', 'action' => $action, 'date' => now('Asia/Dhaka')->toDateString(), 'narration' => 'Depreciation',
            'lines' => [['ledger_id' => $ledger('6501'), 'debit' => $amount], ['ledger_id' => $ledger('1509'), 'credit' => $amount]]];
        $this->assertConforms($this->api('POST', '/api/v1/vouchers/calculate', $t, $c, $jv('post')), 'POST', '/vouchers/calculate');
        $this->assertConforms($this->api('POST', '/api/v1/vouchers/calculate', $t, $c, ['entry_type' => 'journal']), 'POST', '/vouchers/calculate');          // 422
        $draft = $this->api('POST', '/api/v1/vouchers', $t, $c, $jv('draft'), $key());
        $this->assertConforms($draft, 'POST', '/vouchers');
        $id = $draft->json('data.id');
        $this->assertConforms($this->api('GET', "/api/v1/vouchers/{$id}", $t, $c), 'GET', '/vouchers/{id}');
        $this->assertConforms($this->api('PUT', "/api/v1/vouchers/{$id}", $t, $c, $jv('draft', '6000.00'), ['If-Match' => 'W/"1"']), 'PUT', '/vouchers/{id}');
        $this->assertConforms($this->api('POST', "/api/v1/vouchers/{$id}/post", $t, $c, [], $key()), 'POST', '/vouchers/{id}/post');
        $this->assertConforms($this->api('DELETE', "/api/v1/vouchers/{$id}", $t, $c), 'DELETE', '/vouchers/{id}');                                         // 409
        $other = $this->api('POST', '/api/v1/vouchers', $t, $c, $jv('draft'), $key())->json('data.id');
        $this->assertConforms($this->api('POST', "/api/v1/vouchers/{$other}/submit", $t, $c), 'POST', '/vouchers/{id}/submit');
        $bad = $jv('post');
        $bad['lines'][1]['credit'] = '1.00';
        $this->assertConforms($this->api('POST', '/api/v1/vouchers', $t, $c, $bad, $key()), 'POST', '/vouchers');                                             // 422 unbalanced
        $this->assertConforms($this->api('GET', '/api/v1/vouchers?entry_type=journal', $t, $c), 'GET', '/vouchers');
        $this->assertConforms($this->api('GET', '/api/v1/voucher-templates', $t, $c), 'GET', '/voucher-templates');
        $this->assertConforms($this->api('POST', '/api/v1/vouchers', $this->login('store@meghna.example'), $c, $jv('post'), $key()), 'POST', '/vouchers');     // 403
    }

    public function test_approval_and_notification_endpoints_match_the_contract(): void
    {
        $c = $this->company->id;
        $this->addMember($this->company, $this->makeUser('accountant@meghna.example'), 'accountant');
        $owner = $this->login('owner@meghna.example');
        $acc = $this->login('accountant@meghna.example');
        $ledger = fn (string $code) => (int) DB::table('ledgers')->where('company_id', $c)->where('code', $code)->value('id');
        $jv = fn () => ['entry_type' => 'journal', 'action' => 'post', 'date' => now('Asia/Dhaka')->toDateString(),
            'lines' => [['ledger_id' => $ledger('6501'), 'debit' => '150000.00'], ['ledger_id' => $ledger('1509'), 'credit' => '150000.00']]];
        $v = $this->api('POST', '/api/v1/vouchers', $acc, $c, $jv(), ['Idempotency-Key' => (string) Str::uuid()]);
        $this->assertConforms($v, 'POST', '/vouchers');                                                                                                 // 202
        $id = $v->json('data.approval.id');
        $this->assertConforms($this->api('GET', '/api/v1/approvals', $owner, $c), 'GET', '/approvals');
        $this->assertConforms($this->api('GET', "/api/v1/approvals/{$id}", $owner, $c), 'GET', '/approvals/{id}');
        $this->assertConforms($this->api('POST', "/api/v1/approvals/{$id}/reject", $owner, $c, []), 'POST', '/approvals/{id}/reject');               // 422 comment
        $this->assertConforms($this->api('POST', "/api/v1/approvals/{$id}/approve", $acc, $c, [], ['Idempotency-Key' => (string) Str::uuid()]), 'POST', '/approvals/{id}/approve'); // 403 self
        $this->assertConforms($this->api('POST', "/api/v1/approvals/{$id}/approve", $owner, $c, ['comment' => 'OK'], ['Idempotency-Key' => (string) Str::uuid()]), 'POST', '/approvals/{id}/approve');
        $second = $this->api('POST', '/api/v1/vouchers', $acc, $c, $jv(), ['Idempotency-Key' => (string) Str::uuid()])->json('data.approval.id');
        $this->assertConforms($this->api('POST', "/api/v1/approvals/{$second}/reject", $owner, $c, ['comment' => 'Split it']), 'POST', '/approvals/{id}/reject');
        $this->assertConforms($this->api('GET', '/api/v1/notifications?unread=true', $acc, $c), 'GET', '/notifications');
        $n = $this->api('GET', '/api/v1/notifications', $acc, $c)->json('data.0.id');
        $this->assertConforms($this->api('POST', "/api/v1/notifications/{$n}/read", $acc, $c), 'POST', '/notifications/{id}/read');
        $this->assertConforms($this->api('POST', '/api/v1/notifications/read-all', $acc, $c), 'POST', '/notifications/read-all');
    }

    public function test_reverse_period_and_mapping_endpoints_match_the_contract(): void
    {
        $t = $this->login('owner@meghna.example');
        $c = $this->company->id;
        $key = fn () => ['Idempotency-Key' => (string) Str::uuid()];
        $ledger = fn (string $code) => (int) DB::table('ledgers')->where('company_id', $c)->where('code', $code)->value('id');
        $today = now('Asia/Dhaka')->toDateString();
        $id = $this->api('POST', '/api/v1/vouchers', $t, $c, ['entry_type' => 'journal', 'action' => 'post', 'date' => $today,
            'lines' => [['ledger_id' => $ledger('6501'), 'debit' => '100.00'], ['ledger_id' => $ledger('1509'), 'credit' => '100.00']]], $key())->json('data.id');
        $this->assertConforms($this->api('POST', "/api/v1/vouchers/{$id}/reverse", $t, $c, ['reversal_date' => $today, 'reason' => 'Twice'], $key()), 'POST', '/vouchers/{id}/reverse');
        $this->assertConforms($this->api('POST', "/api/v1/vouchers/{$id}/reverse", $t, $c, ['reversal_date' => $today, 'reason' => 'Again'], $key()), 'POST', '/vouchers/{id}/reverse'); // 409
        $this->assertConforms($this->api('POST', "/api/v1/vouchers/{$id}/reverse", $t, $c, [], $key()), 'POST', '/vouchers/{id}/reverse');                 // 422

        $periods = DB::table('accounting_periods')->where('company_id', $c)->orderBy('start_date')->pluck('id');
        $this->assertConforms($this->api('POST', "/api/v1/accounting-periods/{$periods[1]}/lock", $t, $c, []), 'POST', '/accounting-periods/{id}/lock');    // 422 order
        $this->assertConforms($this->api('POST', "/api/v1/accounting-periods/{$periods[0]}/lock", $t, $c, ['note' => 'Done']), 'POST', '/accounting-periods/{id}/lock');
        $this->assertConforms($this->api('POST', "/api/v1/accounting-periods/{$periods[0]}/unlock", $t, $c, []), 'POST', '/accounting-periods/{id}/unlock'); // 422
        $this->assertConforms($this->api('POST', "/api/v1/accounting-periods/{$periods[0]}/unlock", $t, $c, ['reason' => 'Late bill']), 'POST', '/accounting-periods/{id}/unlock');
        $fy = DB::table('fiscal_years')->where('company_id', $c)->value('id');
        $this->assertConforms($this->api('POST', "/api/v1/fiscal-years/{$fy}/close", $t, $c, [], $key()), 'POST', '/fiscal-years/{id}/close');               // 422
        $this->assertConforms($this->api('GET', '/api/v1/fiscal-years', $t, $c), 'GET', '/fiscal-years');

        $m = $this->api('GET', '/api/v1/account-mappings', $t, $c);
        $this->assertConforms($m, 'GET', '/account-mappings');
        $this->assertConforms($this->api('PUT', '/api/v1/account-mappings', $t, $c, ['mappings' => [['mapping_key' => 'cogs', 'ledger_id' => $ledger('5001'), 'required_nature' => 'expense']]]),
            'PUT', '/account-mappings');
        $this->assertConforms($this->api('PUT', '/api/v1/account-mappings', $t, $c, ['mappings' => [['mapping_key' => 'cogs', 'ledger_id' => $ledger('4101')]]]), 'PUT', '/account-mappings'); // 422
    }

    public function test_supplier_payment_endpoints_match_the_contract(): void
    {
        $t = $this->login('owner@meghna.example');
        $c = $this->company->id;
        $key = fn () => ['Idempotency-Key' => (string) Str::uuid()];
        $supplier = $this->api('POST', '/api/v1/parties', $t, $c, ['party_type' => 'supplier', 'name' => 'Bengal Edible Oils', 'mobile' => '01911222333'], $key())->json('data.id');
        $bank = $this->api('POST', '/api/v1/money-accounts', $t, $c, ['account_type' => 'bank', 'bank_name' => 'Sonali Bank', 'account_name' => 'Meghna Traders Ltd.',
            'account_number' => '0012-4521', 'opening_balance' => '50000.00'], $key())->json('data.id');
        $body = ['party_id' => $supplier, 'date' => now('Asia/Dhaka')->toDateString(), 'amount' => '1000.00', 'money_account_id' => $bank, 'method' => 'cash'];
        $p = $this->api('POST', '/api/v1/supplier-payments', $t, $c, $body, $key());
        $this->assertConforms($p, 'POST', '/supplier-payments');
        $this->assertConforms($this->api('POST', '/api/v1/supplier-payments', $t, $c, ['amount' => '0'], $key()), 'POST', '/supplier-payments');                      // 422
        $this->assertConforms($this->api('POST', '/api/v1/supplier-payments', $t, $c, ['amount' => '90000.00'] + $body, $key()), 'POST', '/supplier-payments');        // 422 funds
        $this->assertConforms($this->api('GET', '/api/v1/supplier-payments?status=posted', $t, $c), 'GET', '/supplier-payments');
        $this->assertConforms($this->api('GET', "/api/v1/supplier-payments/{$p->json('data.id')}", $t, $c), 'GET', '/supplier-payments/{id}');
        $this->assertConforms($this->api('GET', '/api/v1/supplier-payments/999999', $t, $c), 'GET', '/supplier-payments/{id}');                                         // 404
    }

    public function test_allocation_endpoints_match_the_contract(): void
    {
        $t = $this->login('owner@meghna.example');
        $c = $this->company->id;
        $key = fn () => ['Idempotency-Key' => (string) Str::uuid()];
        $customer = $this->api('POST', '/api/v1/parties', $t, $c, ['party_type' => 'customer', 'name' => 'Karim Distributors', 'mobile' => '01711458230'], $key())->json('data');
        $wh = $this->api('POST', '/api/v1/warehouses', $t, $c, ['code' => 'WH-1', 'name' => 'Main', 'branch_id' => \DB::table('branches')->where('company_id', $c)->value('id')], $key())->json('data.id');
        $trip = $this->api('POST', '/api/v1/products', $t, $c, ['item_type' => 'service', 'name' => 'Delivery', 'unit_id' => \DB::table('units')->where('company_id', $c)->value('id'),
            'selling_price' => '150.00', 'income_ledger_id' => \DB::table('ledgers')->where('company_id', $c)->where('code', '4201')->value('id')], $key())->json('data.id');
        $inv = $this->api('POST', '/api/v1/sales-invoices', $t, $c, ['party_id' => $customer['id'], 'invoice_date' => now('Asia/Dhaka')->toDateString(), 'warehouse_id' => $wh,
            'lines' => [['product_id' => $trip, 'quantity' => '10']]], $key())->json('data.id');
        $this->api('POST', "/api/v1/sales-invoices/{$inv}/post", $t, $c, [], $key())->assertOk();
        app(CurrentCompany::class)->set($this->company, null);
        $cash = \DB::table('ledgers')->where('company_id', $c)->where('code', '1101-01')->value('id');
        $partyLedger = \DB::table('parties')->where('id', $customer['id'])->value('ledger_id');
        $entry = app(PostingService::class)->persist((new JournalBuilder)->debit($cash, Money::of('1000'))->credit($partyLedger, Money::of('1000')),
            null, 'journal', now('Asia/Dhaka'), null, 'Advance');
        $line = $entry->lines->firstWhere('ledger_id', $partyLedger)->id;

        $this->assertConforms($this->api('GET', "/api/v1/parties/{$customer['id']}/open-documents", $t, $c), 'GET', '/parties/{id}/open-documents');
        $a = $this->api('POST', '/api/v1/allocations', $t, $c, ['journal_line_id' => $line, 'document_type' => 'sales_invoice', 'document_id' => $inv, 'amount' => '500.00'], $key());
        $this->assertConforms($a, 'POST', '/allocations');
        $this->assertConforms($this->api('POST', '/api/v1/allocations', $t, $c, ['journal_line_id' => $line, 'document_type' => 'sales_invoice', 'document_id' => $inv,
            'amount' => '5000.00'], $key()), 'POST', '/allocations');                                                                                         // 422 exceeds
        $this->assertConforms($this->api('GET', "/api/v1/sales-invoices/{$inv}", $t, $c), 'GET', '/sales-invoices/{id}');                               // with allocations
        $this->assertConforms($this->api('DELETE', '/api/v1/allocations/'.$a->json('data.id'), $t, $c), 'DELETE', '/allocations/{id}');
        $this->assertConforms($this->api('DELETE', '/api/v1/allocations/'.$a->json('data.id'), $t, $c), 'DELETE', '/allocations/{id}');               // 404
    }

    public function test_customer_receipt_endpoints_match_the_contract(): void
    {
        $t = $this->login('owner@meghna.example');
        $c = $this->company->id;
        $key = fn () => ['Idempotency-Key' => (string) Str::uuid()];
        $customer = $this->api('POST', '/api/v1/parties', $t, $c, ['party_type' => 'customer', 'name' => 'Karim Distributors', 'mobile' => '01711458230'], $key())->json('data.id');
        $account = $this->api('POST', '/api/v1/money-accounts', $t, $c, ['account_type' => 'cash'], $key())->json('data.id');
        $body = ['party_id' => $customer, 'date' => now('Asia/Dhaka')->toDateString(), 'amount' => '5000.00', 'money_account_id' => $account, 'method' => 'cash', 'auto_allocate' => true];
        $r = $this->api('POST', '/api/v1/customer-receipts', $t, $c, $body, $key());
        $this->assertConforms($r, 'POST', '/customer-receipts');
        $this->assertConforms($this->api('POST', '/api/v1/customer-receipts', $t, $c, ['method' => 'cheque'] + $body, $key()), 'POST', '/customer-receipts'); // 422
        $this->assertConforms($this->api('GET', '/api/v1/customer-receipts?unapplied=true&per_page=5', $t, $c), 'GET', '/customer-receipts');
        $this->assertConforms($this->api('GET', '/api/v1/customer-receipts/'.$r->json('data.id'), $t, $c), 'GET', '/customer-receipts/{id}');
        $this->assertConforms($this->api('GET', '/api/v1/customer-receipts/999999', $t, $c), 'GET', '/customer-receipts/{id}');                         // 404
        $this->assertConforms($this->api('GET', '/api/v1/customer-receipts', $this->login('store@meghna.example'), $c), 'GET', '/customer-receipts');     // 403
    }

    public function test_party_account_endpoints_match_the_contract(): void
    {
        $t = $this->login('owner@meghna.example');
        $c = $this->company->id;
        $key = fn () => ['Idempotency-Key' => (string) Str::uuid()];
        $id = $this->api('POST', '/api/v1/parties', $t, $c, ['party_type' => 'customer', 'name' => 'Rahman Super Shop', 'mobile' => '01811000222',
            'opening_balance' => '185000.00'], $key())->json('data.id');
        $this->assertConforms($this->api('GET', "/api/v1/parties/{$id}", $t, $c), 'GET', '/parties/{id}');
        $this->assertConforms($this->api('GET', "/api/v1/parties/{$id}/ledger", $t, $c), 'GET', '/parties/{id}/ledger');
        $this->assertConforms($this->api('GET', "/api/v1/parties/{$id}/ledger?colour=red", $t, $c), 'GET', '/parties/{id}/ledger');      // 422
        $this->assertConforms($this->api('GET', "/api/v1/parties/{$id}/transactions", $t, $c), 'GET', '/parties/{id}/transactions');
        $this->assertConforms($this->api('GET', '/api/v1/parties/outstanding?type=customer', $t, $c), 'GET', '/parties/outstanding');
        $this->assertConforms($this->api('GET', "/api/v1/parties/{$id}/statement?aging=true", $t, $c), 'GET', '/parties/{id}/statement');
        $this->assertConforms($this->api('GET', '/api/v1/parties/999999/statement', $t, $c), 'GET', '/parties/{id}/statement');             // 404
        Mail::fake();
        $this->assertConforms($this->api('POST', '/api/v1/parties/statements/send', $t, $c, ['party_ids' => [$id], 'date_from' => now('Asia/Dhaka')->toDateString(),
            'date_to' => now('Asia/Dhaka')->toDateString()], $key()), 'POST', '/parties/statements/send');                                   // 202 ExportJob
    }

    public function test_financial_report_endpoints_match_the_contract(): void
    {
        $t = $this->login('owner@meghna.example');
        $c = $this->company->id;
        $this->api('POST', '/api/v1/parties', $t, $c, ['party_type' => 'customer', 'name' => 'Rahman Super Shop', 'mobile' => '01811000222',
            'opening_balance' => '185000.00'], ['Idempotency-Key' => (string) Str::uuid()]);
        foreach (['trial-balance' => 'level=group', 'profit-and-loss' => 'compare=prior', 'balance-sheet' => 'compare=prior', 'cash-flow' => '',
            'general-ledger' => 'group_by=month', 'receivables-aging' => 'overdue_only=false', 'payables-aging' => ''] as $path => $query) {
            $this->assertConforms($this->api('GET', "/api/v1/reports/{$path}?{$query}", $t, $c), 'GET', "/reports/{$path}");
            $this->assertConforms($this->api('GET', "/api/v1/reports/{$path}?colour=red", $t, $c), 'GET', "/reports/{$path}");                   // 422
        }
    }

    /** Platform console owner access (PEP-496): join a company as Owner, the Members flag, leave. */
    public function test_platform_owner_access_endpoints_match_the_contract(): void
    {
        $c = $this->company->id;
        $admin = $this->makeUser('admin@pluto.example');
        config(['pluto.platform_admins' => ['admin@pluto.example']]);
        $plain = $this->login('admin@pluto.example');
        $t = app(JwtService::class)->issue($admin, (int) $this->claims($plain)['sid'], ['pwd', 'otp'])['access_token'];
        $key = fn () => ['Idempotency-Key' => (string) Str::uuid()];
        $path = '/platform/companies/{id}/owner-access';

        $this->assertConforms($this->api('POST', "/api/v1/platform/companies/{$c}/owner-access", $plain, null, ['reason' => 'x'], $key()), 'POST', $path);   // 403
        $this->assertConforms($this->api('POST', "/api/v1/platform/companies/{$c}/owner-access", $t, null, [], $key()), 'POST', $path);                    // 422
        $this->assertConforms($this->api('POST', '/api/v1/platform/companies/999999/owner-access', $t, null, ['reason' => 'x'], $key()), 'POST', $path);   // 404
        $joined = $this->api('POST', "/api/v1/platform/companies/{$c}/owner-access", $t, null, ['reason' => 'Customer asked for help with the year end'], $key());
        $joined->assertCreated();
        $this->assertConforms($joined, 'POST', $path);
        $this->assertConforms($this->api('GET', '/api/v1/platform/companies', $t), 'GET', '/platform/companies');                                          // owner_access
        $this->assertConforms($this->api('GET', '/api/v1/users', $t, $c), 'GET', '/users');                                                                 // platform_admin
        $left = $this->api('DELETE', "/api/v1/platform/companies/{$c}/owner-access", $t);
        $left->assertNoContent();
        $this->assertConforms($left, 'DELETE', $path);
        $this->api('POST', "/api/v1/platform/companies/{$c}/suspend", $t, null, ['reason' => 'Unpaid'])->assertOk();
        $this->assertConforms($this->api('POST', "/api/v1/platform/companies/{$c}/owner-access", $t, null, ['reason' => 'x'], $key()), 'POST', $path);     // 409
    }

    public function test_platform_plan_endpoints_match_the_contract(): void
    {
        $c = $this->company->id;
        $admin = $this->makeUser('admin@pluto.example');
        config(['pluto.platform_admins' => ['admin@pluto.example']]);
        $t = app(JwtService::class)->issue($admin, (int) $this->claims($this->login('admin@pluto.example'))['sid'], ['pwd', 'otp'])['access_token'];
        $key = fn () => ['Idempotency-Key' => (string) Str::uuid()];

        $this->assertConforms($this->api('GET', '/api/v1/platform/plans', $t), 'GET', '/platform/plans');
        $body = ['slug' => 'starter', 'name' => 'Starter', 'max_users' => 2, 'max_branches' => 1, 'modules' => []];
        $made = $this->api('POST', '/api/v1/platform/plans', $t, null, $body, $key());
        $made->assertCreated();
        $this->assertConforms($made, 'POST', '/platform/plans');
        $this->assertConforms($this->api('POST', '/api/v1/platform/plans', $t, null, ['slug' => 'Bad slug'] + $body, $key()), 'POST', '/platform/plans');      // 422
        $id = $made->json('data.id');
        $this->assertConforms($this->api('PUT', "/api/v1/platform/plans/{$id}", $t, null, ['max_users' => 3] + $body, ['If-Match' => 'W/"1"']), 'PUT', '/platform/plans/{id}');
        $this->assertConforms($this->api('PUT', "/api/v1/platform/plans/{$id}", $t, null, $body, ['If-Match' => 'W/"1"']), 'PUT', '/platform/plans/{id}');   // 409
        $basic = \DB::table('plans')->where('slug', 'basic')->value('id');
        $this->assertConforms($this->api('POST', "/api/v1/platform/companies/{$c}/plan", $t, null, ['plan_id' => $basic, 'overrides' => ['max_users' => 5, 'modules_on' => []]]),
            'POST', '/platform/companies/{id}/plan');
        $this->assertConforms($this->api('POST', "/api/v1/platform/companies/{$c}/plan", $t, null, ['plan_id' => 999999]), 'POST', '/platform/companies/{id}/plan'); // 422
        $this->assertConforms($this->api('GET', '/api/v1/platform/companies', $t), 'GET', '/platform/companies');
        // PEP-499: the plan is chosen on create; a plan in use cannot be deleted, an unused one can.
        $created = $this->api('POST', '/api/v1/platform/companies', $t, null, ['legal_name' => 'Padma Agro Ltd.', 'business_type' => 'partnership',
            'owner_email' => 'karim@padma.example', 'plan_id' => $basic], $key());
        $created->assertCreated();
        $this->assertConforms($created, 'POST', '/platform/companies');
        $this->assertConforms($this->api('DELETE', "/api/v1/platform/plans/{$basic}", $t), 'DELETE', '/platform/plans/{id}');                          // 409
        $gone = $this->api('DELETE', "/api/v1/platform/plans/{$id}", $t);
        $gone->assertNoContent();
        $this->assertConforms($gone, 'DELETE', '/platform/plans/{id}');
        // PEP-513: announcements.
        $ann = $this->api('POST', '/api/v1/platform/announcements', $t, null, ['title' => 'Update tonight', 'tone' => 'warning'], $key());
        $ann->assertCreated();
        $this->assertConforms($ann, 'POST', '/platform/announcements');
        $this->assertConforms($this->api('GET', '/api/v1/platform/announcements', $t), 'GET', '/platform/announcements');
        $this->assertConforms($this->api('PUT', '/api/v1/platform/announcements/'.$ann->json('data.id'), $t, null, ['title' => 'Update tonight', 'tone' => 'info'], ['If-Match' => 'W/"1"']),
            'PUT', '/platform/announcements/{id}');
        $this->assertConforms($this->api('GET', '/api/v1/announcements', $t), 'GET', '/announcements');
        $this->assertConforms($this->api('POST', '/api/v1/announcements/'.$ann->json('data.id').'/dismiss', $t), 'POST', '/announcements/{id}/dismiss');
        $this->assertConforms($this->api('DELETE', '/api/v1/platform/announcements/'.$ann->json('data.id'), $t), 'DELETE', '/platform/announcements/{id}');
        // PEP-503: subscription terms and payments.
        $this->assertConforms($this->api('POST', "/api/v1/platform/companies/{$c}/billing", $t, null, ['price' => '3000', 'paid_until' => now()->addDays(5)->toDateString(), 'grace_days' => 7]),
            'POST', '/platform/companies/{id}/billing');
        $this->assertConforms($this->api('POST', "/api/v1/platform/companies/{$c}/billing", $t, null, ['price' => 'x']), 'POST', '/platform/companies/{id}/billing');          // 422
        $paid = $this->api('POST', "/api/v1/platform/companies/{$c}/payments", $t, null, ['paid_on' => now()->toDateString(), 'amount' => '3000', 'months' => 1, 'method' => 'bank'], $key());
        $paid->assertCreated();
        $this->assertConforms($paid, 'POST', '/platform/companies/{id}/payments');
        $this->assertConforms($this->api('GET', "/api/v1/platform/companies/{$c}/payments", $t), 'GET', '/platform/companies/{id}/payments');
        $owner = $this->login('owner@meghna.example');
        $this->assertConforms($this->api('GET', '/api/v1/me', $owner, $c), 'GET', '/me');
        $this->assertConforms($this->api('GET', '/api/v1/company', $owner, $c), 'GET', '/company');
        $this->assertConforms($this->api('GET', '/api/v1/letters-of-credit', $owner, $c), 'GET', '/letters-of-credit');                                      // 403 module_not_in_plan
    }

    public function test_letter_of_credit_endpoints_match_the_contract(): void
    {
        $t = $this->login('owner@meghna.example');
        $c = $this->company->id;
        $key = fn () => ['Idempotency-Key' => (string) Str::uuid()];
        $today = now('Asia/Dhaka')->toDateString();
        $supplier = $this->api('POST', '/api/v1/parties', $t, $c, ['party_type' => 'supplier', 'name' => 'Straits Edible Oils', 'mobile' => '01711000801'], $key())->json('data.id');
        $wh = $this->api('POST', '/api/v1/warehouses', $t, $c, ['code' => 'WH-1', 'name' => 'Main', 'branch_id' => \DB::table('branches')->where('company_id', $c)->value('id')], $key())->json('data.id');
        $oil = $this->api('POST', '/api/v1/products', $t, $c, ['item_type' => 'product', 'name' => 'Oil', 'unit_id' => \DB::table('units')->where('company_id', $c)->value('id'),
            'selling_price' => '300.00', 'income_ledger_id' => \DB::table('ledgers')->where('company_id', $c)->where('code', '4101')->value('id')], $key())->json('data.id');
        $bank = $this->api('POST', '/api/v1/money-accounts', $t, $c, ['account_type' => 'bank', 'bank_name' => 'Sonali Bank', 'account_name' => 'Meghna', 'account_number' => '0012345678',
            'opening_balance' => '10000000.00'], $key())->json('data.id');

        $tpl = $this->api('POST', '/api/v1/lc-document-templates', $t, $c, ['name' => 'Edible oil', 'items' => [['name' => 'Bill of lading', 'provided_by' => 'Supplier']]]);
        $this->assertConforms($tpl, 'POST', '/lc-document-templates');
        $this->assertConforms($this->api('PUT', '/api/v1/lc-document-templates/'.$tpl->json('data.id'), $t, $c, ['name' => 'Edible oils', 'items' => [['name' => 'Bill of lading', 'provided_by' => 'Supplier']]],
            ['If-Match' => 'W/"1"']), 'PUT', '/lc-document-templates/{id}');
        $this->assertConforms($this->api('GET', '/api/v1/lc-document-templates', $t, $c), 'GET', '/lc-document-templates');
        $body = ['party_id' => $supplier, 'goods_description' => 'Crude palm oil', 'quantity' => '20000', 'quantity_unit' => 'kg', 'tenor' => 'sight', 'incoterm' => 'CFR Chattogram',
            'currency_code' => 'USD', 'amount' => '38400.00', 'tolerance_pct' => '5', 'planning_rate' => '121.50', 'margin_pct' => '20', 'margin_account_id' => $bank,
            'issuing_bank_account_id' => $bank, 'expiry_date' => now('Asia/Dhaka')->addDays(60)->toDateString(), 'document_template_id' => $tpl->json('data.id'), 'shipment' => ['mode' => 'sea']];
        $lc = $this->api('POST', '/api/v1/letters-of-credit', $t, $c, $body, $key());
        $this->assertConforms($lc, 'POST', '/letters-of-credit');
        $this->assertConforms($this->api('POST', '/api/v1/letters-of-credit', $t, $c, ['amount' => 'x'], $key()), 'POST', '/letters-of-credit');            // 422
        $id = $lc->json('data.id');
        unset($body['document_template_id'], $body['shipment']);
        $this->assertConforms($this->api('PUT', "/api/v1/letters-of-credit/{$id}", $t, $c, $body), 'PUT', '/letters-of-credit/{id}');                          // 428
        $this->assertConforms($this->api('PUT', "/api/v1/letters-of-credit/{$id}", $t, $c, ['goods_description' => '20,000 kg crude palm oil'] + $body, ['If-Match' => 'W/"1"']), 'PUT', '/letters-of-credit/{id}');
        $this->assertConforms($this->api('POST', "/api/v1/letters-of-credit/{$id}/transition", $t, $c, ['action' => 'submit'], ['If-Match' => 'W/"2"']), 'POST', '/letters-of-credit/{id}/transition');
        $this->assertConforms($this->api('POST', "/api/v1/letters-of-credit/{$id}/transition", $t, $c, ['action' => 'submit'], ['If-Match' => 'W/"3"']), 'POST', '/letters-of-credit/{id}/transition'); // 409
        $this->api('POST', "/api/v1/letters-of-credit/{$id}/transition", $t, $c, ['action' => 'mark_opened', 'bank_reference' => 'SBL/1', 'date' => $today], ['If-Match' => 'W/"3"'])->assertOk();
        $this->assertConforms($this->api('GET', "/api/v1/letters-of-credit/{$id}", $t, $c), 'GET', '/letters-of-credit/{id}');
        $this->assertConforms($this->api('GET', '/api/v1/letters-of-credit/999999', $t, $c), 'GET', '/letters-of-credit/{id}');                                // 404
        $this->assertConforms($this->api('GET', '/api/v1/letters-of-credit?group=active', $t, $c), 'GET', '/letters-of-credit');
        $this->assertConforms($this->api('GET', '/api/v1/lc/overview', $t, $c), 'GET', '/lc/overview');

        $docs = $this->api('GET', "/api/v1/letters-of-credit/{$id}/documents", $t, $c);
        $this->assertConforms($docs, 'GET', '/letters-of-credit/{id}/documents');
        $this->assertConforms($this->api('POST', "/api/v1/letters-of-credit/{$id}/documents", $t, $c, ['name' => 'Packing list', 'provided_by' => 'Supplier']), 'POST', '/letters-of-credit/{id}/documents');
        $this->assertConforms($this->api('PATCH', '/api/v1/lc-documents/'.$docs->json('data.0.id'), $t, $c, ['status' => 'received'], ['If-Match' => 'W/"1"']), 'PATCH', '/lc-documents/{id}');
        $this->assertConforms($this->api('GET', '/api/v1/lc-documents/matrix', $t, $c), 'GET', '/lc-documents/matrix');
        $lot = $this->api('POST', "/api/v1/letters-of-credit/{$id}/shipments", $t, $c, ['status' => 'not_shipped']);
        $this->assertConforms($lot, 'POST', '/letters-of-credit/{id}/shipments');
        $this->assertConforms($this->api('PATCH', '/api/v1/lc-shipments/'.$lot->json('data.id'), $t, $c, ['status' => 'at_sea', 'shipped_on' => $today], ['If-Match' => 'W/"1"']), 'PATCH', '/lc-shipments/{id}');
        $am = $this->api('POST', "/api/v1/letters-of-credit/{$id}/amendments", $t, $c, ['requested_on' => $today, 'status' => 'requested',
            'changes' => [['field_key' => 'expiry_date', 'new_value' => now('Asia/Dhaka')->addDays(90)->toDateString()]]], $key());
        $this->assertConforms($am, 'POST', '/letters-of-credit/{id}/amendments');
        $this->assertConforms($this->api('PATCH', '/api/v1/lc-amendments/'.$am->json('data.id'), $t, $c, ['status' => 'issued', 'date' => $today], ['If-Match' => 'W/"1"']), 'PATCH', '/lc-amendments/{id}');
        $this->assertConforms($this->api('GET', '/api/v1/lc-amendments', $t, $c), 'GET', '/lc-amendments');

        $charge = $this->api('POST', '/api/v1/lc-charges', $t, $c, ['letter_of_credit_id' => $id, 'charge_type' => 'cf_agent_fee', 'charge_date' => $today, 'amount' => '240000.00',
            'status' => 'unpaid', 'payee_party_id' => $supplier], $key());
        $this->assertConforms($charge, 'POST', '/lc-charges');
        $this->assertConforms($this->api('POST', '/api/v1/lc-charges', $t, $c, ['letter_of_credit_id' => $id], $key()), 'POST', '/lc-charges');               // 422
        $this->assertConforms($this->api('POST', '/api/v1/lc-charges/'.$charge->json('data.id').'/pay', $t, $c, ['paid_from_account_id' => $bank, 'date' => $today], $key()), 'POST', '/lc-charges/{id}/pay');
        $fee = $this->api('POST', '/api/v1/lc-charges', $t, $c, ['letter_of_credit_id' => $id, 'charge_type' => 'swift_postage', 'charge_date' => $today, 'amount' => '500.00',
            'status' => 'paid', 'paid_from_account_id' => $bank], $key());
        $this->assertConforms($this->api('POST', '/api/v1/lc-charges/'.$fee->json('data.id').'/reverse', $t, $c, ['reason' => 'Refunded'], $key()), 'POST', '/lc-charges/{id}/reverse');
        $this->assertConforms($this->api('GET', "/api/v1/lc-charges?letter_of_credit_id={$id}", $t, $c), 'GET', '/lc-charges');

        $pay = $this->api('POST', "/api/v1/letters-of-credit/{$id}/payments", $t, $c, ['payment_date' => $today, 'amount_foreign' => '38400.00', 'bank_rate' => '122.10', 'money_account_id' => $bank], $key());
        $this->assertConforms($pay, 'POST', '/letters-of-credit/{id}/payments');
        $this->assertConforms($this->api('POST', "/api/v1/letters-of-credit/{$id}/payments", $t, $c, ['payment_date' => $today, 'amount_foreign' => '99999.00', 'bank_rate' => '122.10',
            'money_account_id' => $bank], $key()), 'POST', '/letters-of-credit/{id}/payments');                                                               // 422 tolerance
        $this->assertConforms($this->api('GET', "/api/v1/letters-of-credit/{$id}/payments", $t, $c), 'GET', '/letters-of-credit/{id}/payments');
        $bill = $this->api('POST', '/api/v1/purchase-bills', $t, $c, ['party_id' => $supplier, 'supplier_bill_no' => 'CI-1', 'bill_date' => $today, 'warehouse_id' => $wh, 'letter_of_credit_id' => $id,
            'lines' => [['product_id' => $oil, 'quantity' => '20000', 'unit_cost' => '1.92']]], $key())->json('data.id');
        $this->api('POST', "/api/v1/purchase-bills/{$bill}/post", $t, $c, [], $key())->assertOk();
        $lcBody = ['purchase_bill_id' => $bill, 'allocation_date' => $today];
        $this->assertConforms($this->api('POST', "/api/v1/letters-of-credit/{$id}/landed-cost/preview", $t, $c, $lcBody), 'POST', '/letters-of-credit/{id}/landed-cost/preview');
        $alloc = $this->api('POST', "/api/v1/letters-of-credit/{$id}/landed-cost", $t, $c, $lcBody, $key());
        $this->assertConforms($alloc, 'POST', '/letters-of-credit/{id}/landed-cost');
        $this->assertConforms($this->api('GET', "/api/v1/letters-of-credit/{$id}/cost-summary", $t, $c), 'GET', '/letters-of-credit/{id}/cost-summary');
        $this->assertConforms($this->api('POST', "/api/v1/letters-of-credit/{$id}/close", $t, $c, [], $key()), 'POST', '/letters-of-credit/{id}/close');      // 422 documents pending
        $this->assertConforms($this->api('POST', '/api/v1/landed-cost-allocations/'.$alloc->json('data.id').'/reverse', $t, $c, ['reason' => 'Wrong bill'], $key()),
            'POST', '/landed-cost-allocations/{id}/reverse');
        $this->assertConforms($this->api('POST', '/api/v1/lc-payments/'.$pay->json('data.id').'/reverse', $t, $c, ['reason' => 'Wrong'], $key()), 'POST', '/lc-payments/{id}/reverse');
        foreach (['register', 'cost'] as $r) {
            $this->assertConforms($this->api('GET', "/api/v1/reports/lc/{$r}", $t, $c), 'GET', '/reports/lc/{report}');
        }

        // LC finance (P16.4): facilities, FX revaluation of the open bill, a financed payment and its PAD/LTR loan
        $fac = $this->api('POST', '/api/v1/bank-facilities', $t, $c, ['money_account_id' => $bank, 'lc_limit' => '90000000.00', 'loan_limit' => '90000000.00', 'interest_rate_pct' => '9']);
        $this->assertConforms($fac, 'POST', '/bank-facilities');
        $this->assertConforms($this->api('POST', '/api/v1/bank-facilities', $t, $c, ['money_account_id' => $bank]), 'POST', '/bank-facilities');                    // 422 one per bank
        $this->assertConforms($this->api('PUT', '/api/v1/bank-facilities/'.$fac->json('data.id'), $t, $c, ['money_account_id' => $bank, 'limit_action' => 'block'], ['If-Match' => 'W/"1"']),
            'PUT', '/bank-facilities/{id}');
        $this->assertConforms($this->api('GET', '/api/v1/bank-facilities', $t, $c), 'GET', '/bank-facilities');
        $fx = ['revaluation_date' => $today, 'rates' => [['currency_code' => 'USD', 'rate' => '123.00']]];
        $this->assertConforms($this->api('POST', '/api/v1/fx-revaluations/preview', $t, $c, $fx), 'POST', '/fx-revaluations/preview');
        $this->assertConforms($this->api('POST', '/api/v1/fx-revaluations/preview', $t, $c, ['revaluation_date' => $today, 'rates' => [['currency_code' => 'EUR', 'rate' => '1']]]),
            'POST', '/fx-revaluations/preview');                                                                                                                  // 422 nothing
        $rv = $this->api('POST', '/api/v1/fx-revaluations', $t, $c, $fx, $key());
        $this->assertConforms($rv, 'POST', '/fx-revaluations');
        $this->assertConforms($this->api('GET', '/api/v1/fx-revaluations', $t, $c), 'GET', '/fx-revaluations');
        $this->assertConforms($this->api('POST', '/api/v1/fx-revaluations/'.$rv->json('data.id').'/reverse', $t, $c, ['reason' => 'Wrong rate'], $key()), 'POST', '/fx-revaluations/{id}/reverse');
        $fin = $this->api('POST', "/api/v1/letters-of-credit/{$id}/payments", $t, $c, ['payment_date' => $today, 'amount_foreign' => '38400.00', 'bank_rate' => '122.10',
            'money_account_id' => $bank, 'financed_by' => 'pad', 'loan' => ['tenor_days' => 90]], $key());
        $this->assertConforms($fin, 'POST', '/letters-of-credit/{id}/payments');
        $loan = $fin->json('data.lc_loan_id');
        $this->assertConforms($this->api('GET', '/api/v1/lc-loans?status=open', $t, $c), 'GET', '/lc-loans');
        $this->assertConforms($this->api('GET', "/api/v1/lc-loans/{$loan}", $t, $c), 'GET', '/lc-loans/{id}');
        $this->assertConforms($this->api('GET', "/api/v1/lc-loans/{$loan}/interest?as_of={$today}", $t, $c), 'GET', '/lc-loans/{id}/interest');
        $this->assertConforms($this->api('POST', "/api/v1/lc-loans/{$loan}/convert", $t, $c, ['converted_on' => $today, 'interest_rate_pct' => '10', 'tenor_days' => 180], ['If-Match' => 'W/"1"']),
            'POST', '/lc-loans/{id}/convert');
        $rep = $this->api('POST', "/api/v1/lc-loans/{$loan}/repayments", $t, $c, ['repayment_date' => $today, 'principal_amount' => '1000.00', 'money_account_id' => $bank], $key());
        $this->assertConforms($rep, 'POST', '/lc-loans/{id}/repayments');
        $this->assertConforms($this->api('POST', "/api/v1/lc-loans/{$loan}/repayments", $t, $c, ['repayment_date' => $today, 'principal_amount' => '99999999.00', 'money_account_id' => $bank], $key()),
            'POST', '/lc-loans/{id}/repayments');                                                                                                                 // 422 too much
        $this->assertConforms($this->api('POST', '/api/v1/lc-loan-repayments/'.$rep->json('data.repayments.0.id').'/reverse', $t, $c, ['reason' => 'Wrong'], $key()),
            'POST', '/lc-loan-repayments/{id}/reverse');
        foreach (['loans', 'exposure'] as $r) {
            $this->assertConforms($this->api('GET', "/api/v1/reports/lc/{$r}", $t, $c), 'GET', '/reports/lc/{report}');
        }
        $draft = $this->api('POST', '/api/v1/letters-of-credit', $t, $c, ['party_id' => $supplier, 'goods_description' => 'x', 'tenor' => 'sight', 'incoterm' => 'FOB', 'currency_code' => 'USD',
            'amount' => '1.00', 'planning_rate' => '121.50'], $key())->json('data.id');
        $this->assertConforms($this->api('DELETE', "/api/v1/letters-of-credit/{$id}", $t, $c), 'DELETE', '/letters-of-credit/{id}');                            // 409
        $this->assertConforms($this->api('DELETE', "/api/v1/letters-of-credit/{$draft}", $t, $c), 'DELETE', '/letters-of-credit/{id}');

        // Items on an LC (PEP-487): entered with it, added once to an LC without items, changed by an amendment.
        $line = ['product_id' => $oil, 'quantity' => '100', 'unit_cost' => '1.92'];
        $withItems = $this->api('POST', '/api/v1/letters-of-credit', $t, $c, ['lines' => [$line], 'warehouse_id' => $wh] + $body, $key());
        $this->assertConforms($withItems, 'POST', '/letters-of-credit');
        $withItems->assertCreated()->assertJsonPath('data.items_source', 'entered');
        $plain = $this->api('POST', '/api/v1/letters-of-credit', $t, $c, $body, $key())->json('data.id');
        $this->assertConforms($this->api('POST', "/api/v1/letters-of-credit/{$plain}/items", $t, $c, ['lines' => []], $key()), 'POST', '/letters-of-credit/{id}/items');   // 422
        $added = $this->api('POST', "/api/v1/letters-of-credit/{$plain}/items", $t, $c, ['lines' => [$line]], $key());
        $this->assertConforms($added, 'POST', '/letters-of-credit/{id}/items');
        $added->assertCreated();
        $this->assertConforms($this->api('POST', "/api/v1/letters-of-credit/{$plain}/items", $t, $c, ['lines' => [$line]], $key()), 'POST', '/letters-of-credit/{id}/items'); // 409
        $put = $this->api('PUT', "/api/v1/letters-of-credit/{$plain}", $t, $c, ['lines' => [['quantity' => '150'] + $line]] + $body, ['If-Match' => 'W/"2"']);
        $this->assertConforms($put, 'PUT', '/letters-of-credit/{id}');
        $put->assertOk()->assertJsonPath('data.lines.0.quantity', '150.000');
        $v = $put->json('data.version');
        $this->api('POST', "/api/v1/letters-of-credit/{$plain}/transition", $t, $c, ['action' => 'submit'], ['If-Match' => "W/\"{$v}\""])->assertOk();
        $this->api('POST', "/api/v1/letters-of-credit/{$plain}/transition", $t, $c, ['action' => 'mark_opened', 'bank_reference' => 'SBL/2', 'date' => $today], ['If-Match' => 'W/"'.($v + 1).'"'])->assertOk();
        $opened = $this->api('GET', "/api/v1/letters-of-credit/{$plain}", $t, $c);
        $this->assertConforms($opened, 'GET', '/letters-of-credit/{id}');
        $itemAm = $this->api('POST', "/api/v1/letters-of-credit/{$plain}/amendments", $t, $c, ['requested_on' => $today, 'status' => 'issued', 'changes' => [],
            'lines' => [['action' => 'change', 'purchase_order_line_id' => $opened->json('data.lines.0.id'), 'quantity' => '200'], ['action' => 'add', 'product_id' => $oil, 'quantity' => '5', 'unit_cost' => '2']]], $key());
        $this->assertConforms($itemAm, 'POST', '/letters-of-credit/{id}/amendments');
        $itemAm->assertCreated();
        $this->assertConforms($this->api('PATCH', '/api/v1/lc-amendments/'.$itemAm->json('data.id'), $t, $c, ['status' => 'accepted', 'date' => $today], ['If-Match' => 'W/"'.$itemAm->json('data.version').'"']), 'PATCH', '/lc-amendments/{id}');
        $this->assertConforms($this->api('GET', "/api/v1/letters-of-credit/{$plain}", $t, $c), 'GET', '/letters-of-credit/{id}');
        $this->assertConforms($this->api('GET', '/api/v1/lc-amendments', $t, $c), 'GET', '/lc-amendments');
    }

    public function test_the_validator_rejects_bodies_that_break_the_contract(): void
    {
        $t = $this->login('owner@meghna.example');
        $good = json_decode($this->api('POST', '/api/v1/parties', $t, $this->company->id, ['party_type' => 'customer', 'name' => 'Rahman Stores',
            'mobile' => '01711458230'])->assertCreated()->getContent());
        $ptr = self::pointer(['paths', '/api/v1/parties', 'post', 'responses', '201', 'content', 'application/json', 'schema']);
        $this->assertTrue($this->validate($good, $ptr)->isValid());

        $moneyAsNumber = json_decode(json_encode($good));
        $moneyAsNumber->data->balance = 0;
        $this->assertFalse($this->validate($moneyAsNumber, $ptr)->isValid(), 'money must be a decimal string');

        $missingData = (object) ['party' => $good->data];
        $this->assertFalse($this->validate($missingData, $ptr)->isValid(), 'the data envelope is required');
    }

    private function validate(mixed $data, string $pointer): ValidationResult
    {
        $validator = new Validator;
        $validator->parser()->setOption('defaultDraft', '2020-12');
        $validator->setMaxErrors(5);
        $validator->resolver()->registerRaw(self::doc(), self::DOC_URI);

        return $validator->validate($data, self::DOC_URI.'#'.$pointer);
    }

    private function assertConforms(TestResponse $r, string $method, string $path): void
    {
        $doc = self::doc();
        $pathKey = '/api/v1'.$path;
        $op = $doc->paths->{$pathKey}->{strtolower($method)} ?? null;
        $this->assertNotNull($op, "{$method} {$pathKey} is not in the contract");
        $status = (string) $r->status();
        $this->assertTrue(isset($op->responses->{$status}), "{$method} {$path} returned {$status}, which the contract does not declare: ".$r->getContent());
        if ($status === '204' || ! isset($op->responses->{$status}->content)) { // 204, or e.g. 202 accepted without a body
            $this->assertSame('', $r->getContent());

            return;
        }
        $ctype = str_starts_with((string) $r->headers->get('Content-Type'), 'application/problem+json') ? 'application/problem+json' : 'application/json';
        $this->assertTrue(isset($op->responses->{$status}->content->{$ctype}), "{$method} {$path} {$status}: contract has no {$ctype} body");

        $pointer = self::pointer(['paths', $pathKey, strtolower($method), 'responses', $status, 'content', $ctype, 'schema']);
        $data = json_decode($r->getContent());
        $result = $this->validate($data, $pointer);
        $this->assertTrue($result->isValid(), "{$method} {$path} {$status} does not match the contract: "
            .json_encode($result->hasError() ? (new ErrorFormatter)->format($result->error()) : [], JSON_PRETTY_PRINT).' body: '.$r->getContent());

        if ($ctype === 'application/json' && isset($data->data)) {
            $schema = $op->responses->{$status}->content->{$ctype}->schema->properties->data;
            $items = is_array($data->data) ? $data->data : [$data->data];
            $ref = $schema->{'$ref'} ?? ($schema->items->{'$ref'} ?? null);
            if ($ref) {
                $declared = array_keys((array) $doc->components->schemas->{basename($ref)}->properties);
                foreach ($items as $item) {
                    $extra = array_diff(array_keys((array) $item), $declared);
                    $this->assertSame([], array_values($extra), "{$method} {$path}: fields not in ".basename($ref).': '.implode(', ', $extra));
                }
            }
        }
    }

    /** JSON Pointer (RFC 6901) as a URI fragment: ~ and / escaped, then percent-encoded (e.g. {id}). */
    private static function pointer(array $segments): string
    {
        return '/'.implode('/', array_map(fn ($s) => rawurlencode(str_replace(['~', '/'], ['~0', '~1'], (string) $s)), $segments));
    }

    private static function doc(): object
    {
        return self::$doc ??= json_decode(json_encode(Yaml::parseFile(base_path('docs/openapi.yaml'))));
    }
}
