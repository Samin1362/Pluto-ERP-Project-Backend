<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Hand-written (not generated): products.selling_price gets DEFAULT 0.00 (owner, 10 Dec 2026: an item can be added
 * before it is priced) on databases created before it. New databases get it from the generated products migration.
 * Existing rows and the CHECK (selling_price >= 0) are unchanged.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE products MODIFY selling_price DECIMAL(18,2) NOT NULL DEFAULT '0.00' COMMENT '0.00 = not priced yet (set later)'");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE products MODIFY selling_price DECIMAL(18,2) NOT NULL');
    }
};
