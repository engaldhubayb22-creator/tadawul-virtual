<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Orders that live for several days, and the marker a bonus issue leaves on
// a company so prices from before it are no longer read as its last price.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared("SET lock_timeout = '20s'");
        DB::unprepared('
            CREATE TABLE IF NOT EXISTS order_validity (
                user_id         BIGINT NOT NULL REFERENCES users (id),
                idempotency_key TEXT   NOT NULL,
                expires_on      DATE   NOT NULL,
                PRIMARY KEY (user_id, idempotency_key)
            );
            ALTER TABLE companies ADD COLUMN IF NOT EXISTS price_reset_id BIGINT NOT NULL DEFAULT 0;
        ');
        DB::unprepared('SET lock_timeout = 0');
    }

    public function down(): void {}
};
