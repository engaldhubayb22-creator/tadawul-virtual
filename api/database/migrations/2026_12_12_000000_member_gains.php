<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE IF NOT EXISTS member_flows (
    id         BIGSERIAL PRIMARY KEY,
    user_id    BIGINT      NOT NULL REFERENCES users (id),
    amount     BIGINT      NOT NULL,
    kind       TEXT        NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS member_flows_user ON member_flows (user_id);

CREATE TABLE IF NOT EXISTS networth_days (
    user_id   BIGINT NOT NULL REFERENCES users (id),
    day       DATE   NOT NULL,
    net_worth BIGINT NOT NULL,
    flows     BIGINT NOT NULL,
    PRIMARY KEY (user_id, day)
);
SQL);
    }

    public function down(): void {}
};
