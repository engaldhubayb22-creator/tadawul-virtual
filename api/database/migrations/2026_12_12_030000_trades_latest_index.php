<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// "The last trade of this company" is asked for all over the site
// (ORDER BY id DESC LIMIT 1); this index answers it in one step.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared('CREATE INDEX IF NOT EXISTS trades_company_latest ON trades (company_id, id DESC);');
    }

    public function down(): void {}
};
