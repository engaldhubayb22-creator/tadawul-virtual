<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// What the home page draws: the general index sampled every minute, and each
// company's highest and lowest price of the last 52 weeks.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE IF NOT EXISTS index_points (
    at    TIMESTAMPTZ PRIMARY KEY,
    value BIGINT NOT NULL            -- index x 100
);
CREATE TABLE IF NOT EXISTS company_ranges (
    company_id BIGINT PRIMARY KEY REFERENCES companies (id),
    low        BIGINT NOT NULL,
    high       BIGINT NOT NULL,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
SQL);
    }

    public function down(): void {}
};
