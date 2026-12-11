<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Deleting an order checks that no trade points at it; without these indexes
// each check reads the whole trades table.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE INDEX IF NOT EXISTS trades_buy_order  ON trades (buy_order_id);
CREATE INDEX IF NOT EXISTS trades_sell_order ON trades (sell_order_id);
SQL);
    }

    public function down(): void {}
};
