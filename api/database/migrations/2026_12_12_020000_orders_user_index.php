<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// A member's own orders, newest first: without this the database may walk the
// whole orders table backwards looking for them.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared('CREATE INDEX IF NOT EXISTS orders_user_all ON orders (user_id, id);');
    }

    public function down(): void {}
};
