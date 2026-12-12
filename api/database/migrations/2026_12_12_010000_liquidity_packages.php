<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE IF NOT EXISTS liquidity_packages (
    id         BIGSERIAL PRIMARY KEY,
    name       TEXT    NOT NULL,
    amount     BIGINT  NOT NULL CHECK (amount > 0),      -- virtual cash granted, halalas
    price      BIGINT  NOT NULL CHECK (price >= 0),      -- what the member pays for it, halalas
    note       TEXT,
    active     BOOLEAN NOT NULL DEFAULT true,
    sort       INT     NOT NULL DEFAULT 0,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- A member's request for a package. The admin approves it once the price is
-- settled; only then is the cash deposited.
CREATE TABLE IF NOT EXISTS liquidity_requests (
    id         BIGSERIAL PRIMARY KEY,
    user_id    BIGINT NOT NULL REFERENCES users (id),
    package_id BIGINT NOT NULL REFERENCES liquidity_packages (id),
    amount     BIGINT NOT NULL,
    price      BIGINT NOT NULL,
    status     TEXT   NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'approved', 'rejected')),
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    decided_at TIMESTAMPTZ,
    decided_by BIGINT REFERENCES users (id)
);
CREATE INDEX IF NOT EXISTS liquidity_requests_user ON liquidity_requests (user_id, id);
SQL);
    }

    public function down(): void {}
};
