<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// General assemblies: the board's recommendation (cash dividend, bonus
// shares), the shareholders' votes, and who was entitled to what.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE IF NOT EXISTS assemblies (
    id             BIGSERIAL PRIMARY KEY,
    company_id     BIGINT NOT NULL REFERENCES companies (id),
    -- ordinary: cash dividend; extraordinary: capital increase by bonus shares;
    -- board: an interim dividend the board pays without a vote.
    kind           TEXT   NOT NULL CHECK (kind IN ('ordinary', 'extraordinary', 'board')),
    cash_per_share BIGINT NOT NULL DEFAULT 0 CHECK (cash_per_share >= 0),   -- halalas
    bonus_num      INT    NOT NULL DEFAULT 0 CHECK (bonus_num >= 0),        -- new shares ...
    bonus_den      INT    NOT NULL DEFAULT 0 CHECK (bonus_den >= 0),        -- ... for each this many held
    period         TEXT   NOT NULL DEFAULT '',
    meeting_at     TIMESTAMPTZ NOT NULL,          -- when voting closes; moves if a meeting lacks its quorum
    round          SMALLINT NOT NULL DEFAULT 1,   -- first, second or third meeting
    pay_on         DATE,                          -- cash distribution day
    status         TEXT   NOT NULL DEFAULT 'voting'
                   CHECK (status IN ('voting', 'approved', 'entitled', 'done', 'rejected', 'no_quorum', 'cancelled')),
    stage          TEXT   NOT NULL DEFAULT '',    -- 'halting' while a bonus issue waits for the book to empty
    resume_status  TEXT,                          -- the company's status before the halt
    eligible_on    DATE,                          -- holders at the end of this trading day are entitled
    base_shares    BIGINT,                        -- members' shares when the votes were counted
    yes_shares     BIGINT, no_shares BIGINT, abstain_shares BIGINT,
    cash_total     BIGINT NOT NULL DEFAULT 0,
    bonus_total    BIGINT NOT NULL DEFAULT 0,
    old_price      BIGINT, new_price BIGINT,      -- reference price before and after the bonus issue
    created_by     BIGINT REFERENCES users (id),
    created_at     TIMESTAMPTZ NOT NULL DEFAULT now(),
    decided_at     TIMESTAMPTZ,
    staged_at      TIMESTAMPTZ,
    done_at        TIMESTAMPTZ,
    CHECK (cash_per_share > 0 OR (bonus_num > 0 AND bonus_den > 0))
);
CREATE INDEX IF NOT EXISTS assemblies_open ON assemblies (status) WHERE status IN ('voting', 'approved', 'entitled');
CREATE INDEX IF NOT EXISTS assemblies_company ON assemblies (company_id, id DESC);

CREATE TABLE IF NOT EXISTS assembly_votes (
    assembly_id BIGINT NOT NULL REFERENCES assemblies (id),
    user_id     BIGINT NOT NULL REFERENCES users (id),
    choice      TEXT   NOT NULL CHECK (choice IN ('yes', 'no', 'abstain')),
    shares      BIGINT,                           -- what the vote weighed when counted
    voted_at    TIMESTAMPTZ NOT NULL DEFAULT now(),
    PRIMARY KEY (assembly_id, user_id)
);

CREATE TABLE IF NOT EXISTS assembly_entitlements (
    assembly_id   BIGINT NOT NULL REFERENCES assemblies (id),
    user_id       BIGINT NOT NULL REFERENCES users (id),
    qty           BIGINT NOT NULL DEFAULT 0,      -- shares held at the end of the eligibility day
    cash          BIGINT NOT NULL DEFAULT 0,
    bonus         BIGINT NOT NULL DEFAULT 0,      -- whole bonus shares received
    fraction_cash BIGINT NOT NULL DEFAULT 0,      -- cash for the part of a share left over
    paid_at       TIMESTAMPTZ,
    PRIMARY KEY (assembly_id, user_id)
);
SQL);
    }

    public function down(): void {}
};
