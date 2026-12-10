<?php

/**
 * Child process for the parallel product create test (SKU and barcodes). Boots the app against the test database and
 * creates one product through ProductService, after waiting for the parent's start barrier file. `code` is "-" for an
 * automatic code from the category's series. Prints one JSON line: {"ok":true,"code":"…"} or {"ok":false,"code":"…"}.
 *   php tests/Concurrency/create-product.php <company_id> <user_id> <category_id> <code|-> <barrier_file>
 */

use App\Domain\Inventory\ProductService;
use App\Models\Company;
use App\Models\User;
use App\Support\CurrentCompany;
use App\Support\Problem\ApiProblem;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $companyId, $userId, $categoryId, $code, $barrier] = $argv;
app(CurrentCompany::class)->set(Company::findOrFail((int) $companyId), null);
Auth::setUser(User::findOrFail((int) $userId));
$data = ['item_type' => 'product', 'name' => 'Phone '.getmypid(), 'selling_price' => '1.00', 'category_id' => (int) $categoryId,
    'unit_id' => DB::table('units')->where('company_id', (int) $companyId)->value('id'),
    'income_ledger_id' => DB::table('ledgers')->where('company_id', (int) $companyId)->where('code', '4101')->value('id')]
    + ($code === '-' ? [] : ['code' => $code]);

for ($i = 0; $i < 600 && ! file_exists($barrier); $i++) {
    usleep(10_000);
}

try {
    echo json_encode(['ok' => true, 'code' => app(ProductService::class)->create($data)->code])."\n";
} catch (ApiProblem $e) {
    echo json_encode(['ok' => false, 'code' => $e->errorCode])."\n";
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'code' => 'exception', 'message' => $e->getMessage()])."\n";
}
