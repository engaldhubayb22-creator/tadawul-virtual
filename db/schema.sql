-- Tadawul Virtual: phase 1 core schema (PostgreSQL 16).
-- Money is BIGINT in halalas (1 SAR = 100 halalas). Quantities are BIGINT shares.
-- This file is the single source of truth for the schema. The Laravel migration
-- in api/database/migrations loads it as is; do not add BEGIN/COMMIT here.


CREATE TABLE users (
    id            BIGSERIAL PRIMARY KEY,
    name          TEXT        NOT NULL,
    alias         TEXT        NOT NULL UNIQUE,          -- public display name
    mobile        TEXT        NOT NULL UNIQUE,
    password      TEXT        NOT NULL,                 -- bcrypt hash
    role          TEXT        NOT NULL DEFAULT 'trader'
                  CHECK (role IN ('trader', 'moderator', 'admin', 'bot')),
    status        TEXT        NOT NULL DEFAULT 'active'
                  CHECK (status IN ('active', 'suspended', 'banned')),
    created_at    TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- API tokens (Laravel Sanctum).
CREATE TABLE personal_access_tokens (
    id             BIGSERIAL PRIMARY KEY,
    tokenable_type TEXT        NOT NULL,
    tokenable_id   BIGINT      NOT NULL,
    name           TEXT        NOT NULL,
    token          VARCHAR(64) NOT NULL UNIQUE,
    abilities      TEXT,
    last_used_at   TIMESTAMP,
    expires_at     TIMESTAMP,
    created_at     TIMESTAMP,
    updated_at     TIMESTAMP
);

CREATE INDEX personal_access_tokens_owner
    ON personal_access_tokens (tokenable_type, tokenable_id);

-- Settings the admin panel changes at runtime (starting balance, trading
-- hours, commission, fluctuation limit, ...).
CREATE TABLE settings (
    key        TEXT PRIMARY KEY,
    value      JSONB       NOT NULL,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

INSERT INTO settings (key, value) VALUES
    ('starting_balance_halalas', '10000000'),            -- 100,000 SAR, placeholder
    ('market_open',              '"10:00"'),
    ('market_close',             '"22:00"'),
    ('market_timezone',          '"Asia/Riyadh"'),
    ('daily_limit_bps',          '1000'),                -- 10%
    ('market_hours_enforced',    'true'),
    ('commission_bps',           '15.5'),                -- charged to each side of a trade
    ('market_days',              '[0,1,2,3,4,5,6]');     -- 0 = Sunday ... 6 = Saturday

-- ---------------------------------------------------------------------------
-- Double-entry ledger
-- ---------------------------------------------------------------------------

CREATE TABLE ledger_accounts (
    id       BIGSERIAL PRIMARY KEY,
    user_id  BIGINT REFERENCES users (id),               -- NULL for system accounts
    kind     TEXT   NOT NULL
             CHECK (kind IN ('cash', 'reserved', 'financing',
                             'sys_treasury', 'sys_commission', 'sys_financing')),
    -- Cached balance, updated in the same transaction as the entry.
    balance  BIGINT NOT NULL DEFAULT 0,
    UNIQUE (user_id, kind),
    -- User accounts can never go negative; system accounts can.
    CHECK (user_id IS NULL OR balance >= 0)
);

-- Only one account of each system kind.
CREATE UNIQUE INDEX ledger_accounts_system_kind
    ON ledger_accounts (kind) WHERE user_id IS NULL;

INSERT INTO ledger_accounts (user_id, kind) VALUES
    (NULL, 'sys_treasury'), (NULL, 'sys_commission'), (NULL, 'sys_financing');

-- Append-only. Every movement debits one account and credits another.
CREATE TABLE ledger_entries (
    id                BIGSERIAL PRIMARY KEY,
    debit_account_id  BIGINT      NOT NULL REFERENCES ledger_accounts (id),
    credit_account_id BIGINT      NOT NULL REFERENCES ledger_accounts (id),
    amount            BIGINT      NOT NULL CHECK (amount > 0),
    ref_type          TEXT        NOT NULL,              -- 'trade', 'order_reserve', 'grant', ...
    ref_id            BIGINT,
    created_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
    CHECK (debit_account_id <> credit_account_id)
);

CREATE INDEX ledger_entries_debit  ON ledger_entries (debit_account_id, id);
CREATE INDEX ledger_entries_credit ON ledger_entries (credit_account_id, id);
CREATE INDEX ledger_entries_ref    ON ledger_entries (ref_type, ref_id);

CREATE OR REPLACE FUNCTION ledger_entries_immutable() RETURNS trigger AS $$
BEGIN
    RAISE EXCEPTION 'ledger_entries is append-only';
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER ledger_entries_no_update
    BEFORE UPDATE OR DELETE ON ledger_entries
    FOR EACH ROW EXECUTE FUNCTION ledger_entries_immutable();

-- ---------------------------------------------------------------------------
-- Market
-- ---------------------------------------------------------------------------

CREATE TABLE sectors (
    id   SERIAL PRIMARY KEY,
    name TEXT NOT NULL UNIQUE
);

CREATE TABLE companies (
    id                 BIGSERIAL PRIMARY KEY,
    symbol             TEXT   NOT NULL UNIQUE,
    name               TEXT   NOT NULL,
    sector_id          INT    REFERENCES sectors (id),
    -- Issued shares. Every one of them is accounted for: founder_shares are
    -- held outside the market and never trade; the rest is the free float,
    -- which must equal the sum of all positions in the company.
    shares_outstanding BIGINT NOT NULL CHECK (shares_outstanding > 0),
    founder_shares     BIGINT NOT NULL DEFAULT 0 CHECK (founder_shares >= 0),
    par_value          BIGINT NOT NULL DEFAULT 1000 CHECK (par_value > 0),   -- nominal value per share, 10.00
    -- Virtual fundamentals, set by the admin: total shareholders' equity and
    -- trailing twelve-month net income, in halalas.
    equity             BIGINT NOT NULL DEFAULT 0,
    net_income         BIGINT NOT NULL DEFAULT 0,
    tick_size          BIGINT NOT NULL DEFAULT 1 CHECK (tick_size > 0),
    -- Listing price: the reference for the first trading day's limits.
    ref_price          BIGINT NOT NULL CHECK (ref_price > 0),
    -- Trades up to this id were made before the last bonus issue: their price
    -- is on the old share count and is not the company's last price any more.
    price_reset_id     BIGINT NOT NULL DEFAULT 0,
    -- Set when an IPO lists: the first three trading days get wider limits.
    listed_at          DATE,
    status             TEXT   NOT NULL DEFAULT 'trading'
                       CHECK (status IN ('pending', 'trading', 'halted', 'delisted')),
    created_at         TIMESTAMPTZ NOT NULL DEFAULT now(),
    -- Company file, written by the admin and shown on the company's page.
    about              TEXT   NOT NULL DEFAULT '',
    founded_year       INT    CHECK (founded_year BETWEEN 1800 AND 2200),
    headquarters       TEXT   NOT NULL DEFAULT '',
    website            TEXT   NOT NULL DEFAULT '',
    CHECK (founder_shares < shares_outstanding)
);

CREATE TABLE orders (
    id              BIGSERIAL PRIMARY KEY,
    user_id         BIGINT NOT NULL REFERENCES users (id),
    company_id      BIGINT NOT NULL REFERENCES companies (id),
    side            TEXT   NOT NULL CHECK (side IN ('buy', 'sell')),
    kind            TEXT   NOT NULL CHECK (kind IN ('limit', 'market', 'stop')),
    price           BIGINT CHECK (price > 0),            -- NULL for market orders
    stop_price      BIGINT CHECK (stop_price > 0),
    qty             BIGINT NOT NULL CHECK (qty > 0),
    -- Worst price a buy order may pay: its limit, or for a market order five
    -- price steps above the best offer when it arrived. NULL for sell orders.
    reserve_price   BIGINT CHECK (reserve_price > 0),
    filled_qty      BIGINT NOT NULL DEFAULT 0 CHECK (filled_qty >= 0),
    status          TEXT   NOT NULL DEFAULT 'new'
                    CHECK (status IN ('new', 'open', 'partial', 'filled',
                                      'cancelled', 'rejected', 'expired')),
    -- day/gtc rest in the book; ioc fills what it can; fok fills all or nothing.
    time_in_force   TEXT   NOT NULL DEFAULT 'day' CHECK (time_in_force IN ('day', 'gtc', 'ioc', 'fok')),
    -- Cash still held for this buy order (price and commission). Released when the order ends.
    reserved_amount BIGINT NOT NULL DEFAULT 0 CHECK (reserved_amount >= 0),
    -- Client-supplied key: the same request sent twice creates one order.
    idempotency_key TEXT   NOT NULL,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
    UNIQUE (user_id, idempotency_key),
    CHECK (filled_qty <= qty),
    CHECK (kind <> 'limit' OR price IS NOT NULL),
    CHECK (kind <> 'stop'  OR stop_price IS NOT NULL)
);

CREATE INDEX orders_user_open ON orders (user_id, id)
    WHERE status IN ('new', 'open', 'partial');
-- A member's own orders, newest first.
CREATE INDEX orders_user_all ON orders (user_id, id);
CREATE INDEX orders_company_open ON orders (company_id, id)
    WHERE status IN ('new', 'open', 'partial');

-- How long a "gtc" order lives: the engine expires it once this day has passed.
-- Written by the API when the order is sent; keyed the way the order is.
CREATE TABLE order_validity (
    user_id         BIGINT NOT NULL REFERENCES users (id),
    idempotency_key TEXT   NOT NULL,
    expires_on      DATE   NOT NULL,
    PRIMARY KEY (user_id, idempotency_key)
);

CREATE TABLE trades (
    id            BIGSERIAL PRIMARY KEY,
    company_id    BIGINT NOT NULL REFERENCES companies (id),
    buy_order_id  BIGINT NOT NULL REFERENCES orders (id),
    sell_order_id BIGINT NOT NULL REFERENCES orders (id),
    buy_user_id   BIGINT NOT NULL REFERENCES users (id),
    sell_user_id  BIGINT NOT NULL REFERENCES users (id),
    price         BIGINT NOT NULL CHECK (price > 0),
    qty           BIGINT NOT NULL CHECK (qty > 0),
    taker_side    TEXT   NOT NULL CHECK (taker_side IN ('buy', 'sell')),
    executed_at   TIMESTAMPTZ NOT NULL DEFAULT now(),
    CHECK (buy_user_id <> sell_user_id)
);

CREATE INDEX trades_company_time ON trades (company_id, executed_at DESC);
-- The last trade of a company, asked for all over the site.
CREATE INDEX trades_company_latest ON trades (company_id, id DESC);
CREATE INDEX trades_buy_user     ON trades (buy_user_id, id);
CREATE INDEX trades_sell_user    ON trades (sell_user_id, id);
-- Deleting an order checks that no trade points at it.
CREATE INDEX trades_buy_order    ON trades (buy_order_id);
CREATE INDEX trades_sell_order   ON trades (sell_order_id);

CREATE TABLE positions (
    user_id      BIGINT NOT NULL REFERENCES users (id),
    company_id   BIGINT NOT NULL REFERENCES companies (id),
    qty          BIGINT NOT NULL DEFAULT 0 CHECK (qty >= 0),
    -- Shares that cannot be sold: those in open sell orders plus pledged ones.
    reserved_qty BIGINT NOT NULL DEFAULT 0 CHECK (reserved_qty >= 0),
    cost_total   BIGINT NOT NULL DEFAULT 0 CHECK (cost_total >= 0),    -- avg cost = cost_total / qty
    -- Shares pledged to the bank against a loan. They are counted inside
    -- reserved_qty as well, which is what keeps the engine from selling them.
    pledged_qty  BIGINT NOT NULL DEFAULT 0 CHECK (pledged_qty >= 0),
    PRIMARY KEY (user_id, company_id),
    CHECK (reserved_qty <= qty),
    CONSTRAINT positions_pledged_within_reserved CHECK (pledged_qty <= reserved_qty)
);

CREATE INDEX positions_company ON positions (company_id, qty DESC);     -- top holders

CREATE TABLE candles (
    company_id BIGINT      NOT NULL REFERENCES companies (id),
    interval   TEXT        NOT NULL CHECK (interval IN ('1m', '5m', '15m', '1h', '1d')),
    bucket     TIMESTAMPTZ NOT NULL,
    open       BIGINT      NOT NULL,
    high       BIGINT      NOT NULL,
    low        BIGINT      NOT NULL,
    close      BIGINT      NOT NULL,
    volume     BIGINT      NOT NULL DEFAULT 0,
    PRIMARY KEY (company_id, interval, bucket),
    CHECK (low <= open AND low <= close AND high >= open AND high >= close)
);

CREATE TABLE daily_stats (
    company_id  BIGINT NOT NULL REFERENCES companies (id),
    trade_date  DATE   NOT NULL,
    prev_close  BIGINT NOT NULL CHECK (prev_close > 0),
    low_limit   BIGINT NOT NULL,
    high_limit  BIGINT NOT NULL,
    close       BIGINT,                                  -- set at market close
    volume      BIGINT NOT NULL DEFAULT 0,
    value       BIGINT NOT NULL DEFAULT 0,               -- traded value of the day, halalas
    trades      BIGINT NOT NULL DEFAULT 0,               -- number of trades of the day
    PRIMARY KEY (company_id, trade_date),
    CHECK (low_limit <= prev_close AND prev_close <= high_limit)
);


-- ---------------------------------------------------------------------------
-- Market maker and news
-- ---------------------------------------------------------------------------

-- One row per company the admin has tuned; companies without a row use the
-- column defaults. The bot re-reads this table on every cycle.
CREATE TABLE bot_configs (
    company_id   BIGINT  PRIMARY KEY REFERENCES companies (id),
    enabled      BOOLEAN NOT NULL DEFAULT true,
    spread_bps   INT     NOT NULL DEFAULT 10 CHECK (spread_bps BETWEEN 1 AND 500),  -- gap between quote levels
    levels       INT     NOT NULL DEFAULT 5  CHECK (levels BETWEEN 1 AND 10),
    qty_min      BIGINT  NOT NULL DEFAULT 100,
    qty_max      BIGINT  NOT NULL DEFAULT 2000,
    noise_pct    INT     NOT NULL DEFAULT 70 CHECK (noise_pct BETWEEN 0 AND 100),   -- chance per cycle of a random trade
    -- Scenario: steer the price toward target_price until target_until.
    target_price BIGINT  CHECK (target_price > 0),
    target_until TIMESTAMPTZ,
    updated_at   TIMESTAMPTZ NOT NULL DEFAULT now(),
    CHECK (qty_min > 0 AND qty_min <= qty_max)
);

CREATE TABLE news (
    id         BIGSERIAL PRIMARY KEY,
    company_id BIGINT REFERENCES companies (id),         -- NULL: market-wide
    title      TEXT        NOT NULL,
    body       TEXT        NOT NULL DEFAULT '',
    impact_bps INT         NOT NULL DEFAULT 0,           -- the price move the bots were asked to make
    created_by BIGINT REFERENCES users (id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX news_recent ON news (created_at DESC);

INSERT INTO settings (key, value) VALUES ('bots_enabled', 'true');

-- Who changed what in the admin panel.
CREATE TABLE audit_logs (
    id         BIGSERIAL PRIMARY KEY,
    user_id    BIGINT REFERENCES users (id),
    action     TEXT        NOT NULL,
    details    JSONB       NOT NULL DEFAULT '{}',
    ip         TEXT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- ---------------------------------------------------------------------------
-- IPOs
-- ---------------------------------------------------------------------------

-- The company row is created with status 'pending' when the IPO is announced
-- and switches to 'trading' when the IPO is allocated and listed.
CREATE TABLE ipos (
    id             BIGSERIAL PRIMARY KEY,
    company_id     BIGINT NOT NULL UNIQUE REFERENCES companies (id),
    price          BIGINT NOT NULL CHECK (price > 0),
    shares_offered BIGINT NOT NULL CHECK (shares_offered > 0),
    min_qty        BIGINT NOT NULL CHECK (min_qty > 0),
    max_qty        BIGINT NOT NULL,
    maker_shares   BIGINT NOT NULL DEFAULT 0 CHECK (maker_shares >= 0),  -- issued to the market maker at listing
    closes_at      TIMESTAMPTZ NOT NULL,
    status         TEXT   NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'listed', 'cancelled')),
    created_at     TIMESTAMPTZ NOT NULL DEFAULT now(),
    CHECK (min_qty <= max_qty)
);

CREATE TABLE ipo_subscriptions (
    ipo_id        BIGINT NOT NULL REFERENCES ipos (id),
    user_id       BIGINT NOT NULL REFERENCES users (id),
    qty_requested BIGINT NOT NULL CHECK (qty_requested > 0),
    qty_allocated BIGINT CHECK (qty_allocated >= 0),     -- NULL until allocation
    created_at    TIMESTAMPTZ NOT NULL DEFAULT now(),
    PRIMARY KEY (ipo_id, user_id),
    CHECK (qty_allocated IS NULL OR qty_allocated <= qty_requested)
);

-- ---------------------------------------------------------------------------
-- Margin financing
-- ---------------------------------------------------------------------------

-- A fixed-fee financing: the fee is agreed up front and does not grow.
CREATE TABLE financings (
    id               BIGSERIAL PRIMARY KEY,
    user_id          BIGINT NOT NULL REFERENCES users (id),
    principal        BIGINT NOT NULL CHECK (principal > 0),
    fee              BIGINT NOT NULL CHECK (fee >= 0),
    status           TEXT   NOT NULL DEFAULT 'active'
                     CHECK (status IN ('active', 'liquidating', 'repaid', 'liquidated', 'defaulted')),
    due_at           TIMESTAMPTZ NOT NULL,
    margin_called_at TIMESTAMPTZ,
    written_off      BIGINT NOT NULL DEFAULT 0 CHECK (written_off >= 0),  -- unpaid amount on default
    created_at       TIMESTAMPTZ NOT NULL DEFAULT now(),
    closed_at        TIMESTAMPTZ
);

-- One open financing per user at a time.
CREATE UNIQUE INDEX financings_one_open ON financings (user_id) WHERE status IN ('active', 'liquidating');

INSERT INTO settings (key, value) VALUES
    ('financing_enabled',       'true'),
    ('financing_max_ratio_bps', '10000'),   -- may owe up to 100% of own equity
    ('financing_fee_bps',       '100'),     -- fixed fee: 1% of the amount (placeholder)
    ('financing_days',          '30'),
    ('margin_call_bps',         '3000'),    -- warn when equity falls to 30% of assets
    ('liquidation_bps',         '2000');    -- sell out when it falls to 20%

-- ---------------------------------------------------------------------------
-- The market maker's analysis ("brain")
-- ---------------------------------------------------------------------------

-- The maker reads the market and every share on its own, decides what kind
-- of move each one is in, and writes the orders it would place. In shadow
-- mode nothing here places an order: the plan is only shown to the admin.

ALTER TABLE companies ADD COLUMN IF NOT EXISTS maker_reserve_open BOOLEAN NOT NULL DEFAULT false;  -- admin released the locked reserve

-- The analysis reads each day's trades across all companies.
CREATE INDEX IF NOT EXISTS trades_time ON trades (executed_at);

-- 15-minute and hourly bars, kept up to date from the minute candles.
CREATE TABLE IF NOT EXISTS maker_bars (
    company_id BIGINT NOT NULL REFERENCES companies (id),
    width      INT    NOT NULL,                 -- minutes
    bucket     TIMESTAMPTZ NOT NULL,
    open       BIGINT NOT NULL,
    high       BIGINT NOT NULL,
    low        BIGINT NOT NULL,
    close      BIGINT NOT NULL,
    volume     BIGINT NOT NULL,
    PRIMARY KEY (company_id, width, bucket)
);

-- What the fund held in each company when the session began: the base of the daily sell cap.
CREATE TABLE IF NOT EXISTS maker_days (
    company_id BIGINT NOT NULL REFERENCES companies (id),
    trade_date DATE   NOT NULL,
    start_qty  BIGINT NOT NULL,
    PRIMARY KEY (company_id, trade_date)
);

-- The latest reading and plan per company.
CREATE TABLE IF NOT EXISTS maker_state (
    company_id  BIGINT PRIMARY KEY REFERENCES companies (id),
    regime      TEXT  NOT NULL,                 -- what the maker acts on (after any admin override)
    auto_regime TEXT  NOT NULL,                 -- what the analysis alone says
    data        JSONB NOT NULL,
    plan        JSONB NOT NULL,
    reason      TEXT  NOT NULL DEFAULT '',
    computed_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS maker_market (
    id          INT PRIMARY KEY CHECK (id = 1),
    regime      TEXT  NOT NULL,
    auto_regime TEXT  NOT NULL,
    data        JSONB NOT NULL,
    computed_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- The admin's say over the direction of a company, or of the market (company_id NULL). It lapses on its own.
CREATE TABLE IF NOT EXISTS maker_overrides (
    id         BIGSERIAL PRIMARY KEY,
    company_id BIGINT REFERENCES companies (id),
    mode       TEXT NOT NULL CHECK (mode IN ('follow', 'oppose', 'up', 'down', 'range')),
    expires_at TIMESTAMPTZ NOT NULL,
    created_by BIGINT REFERENCES users (id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX IF NOT EXISTS maker_overrides_company ON maker_overrides (company_id, id DESC);

-- Things the admin should know: accumulation, concentration, suspected groups, and patterns forming.
CREATE TABLE IF NOT EXISTS maker_alerts (
    id          BIGSERIAL PRIMARY KEY,
    type        TEXT   NOT NULL,
    company_id  BIGINT REFERENCES companies (id),
    user_id     BIGINT REFERENCES users (id),
    title       TEXT   NOT NULL,
    details     JSONB  NOT NULL DEFAULT '{}',
    day         DATE   NOT NULL DEFAULT current_date,
    created_at  TIMESTAMPTZ NOT NULL DEFAULT now(),
    resolved_at TIMESTAMPTZ,
    resolution  TEXT,
    resolved_by BIGINT REFERENCES users (id)
);

-- One alert of a kind per company and member per day.
CREATE UNIQUE INDEX IF NOT EXISTS maker_alerts_once
    ON maker_alerts (type, COALESCE(company_id, 0), COALESCE(user_id, 0), day);

INSERT INTO settings (key, value) VALUES
    ('maker_brain',             '"shadow"'),  -- off | shadow (analyse and plan, place nothing)
    ('maker_confirm_runs',      '3'),         -- runs a new reading must last before the maker acts on it
    ('maker_reserve_bps',       '1500'),      -- share of the free float the fund never sells without the admin
    ('maker_sell_cap_bps',      '100'),       -- daily sell cap: share of the fund's holding at session start
    ('maker_wave_cap_bps',      '200'),       -- the same cap while an unexplained run is on
    ('maker_wave_days',         '3'),         -- a run is more than this many rising sessions in a row
    ('maker_wave_rise_bps',     '1500'),      -- ...that add up to at least this much
    ('maker_accum_holder_bps',  '1000'),      -- accumulation: a member holds this share of the free float
    ('maker_accum_volume_bps',  '3000'),      -- ...or bought this share of the day's volume
    ('maker_accum_buy_bps',     '12000')      -- then the maker aims to buy this much of what it sold that day
ON CONFLICT (key) DO NOTHING;

-- ---------------------------------------------------------------------------
-- Loans against pledged shares
-- ---------------------------------------------------------------------------

-- The trader pledges shares of one company and borrows against their value.
-- The shares stay in the trader's position but cannot be sold until the loan
-- is repaid. If the debt grows too large against the shares' value, or the
-- loan is overdue and unpaid, the bank takes the shares at the market price.
CREATE TABLE IF NOT EXISTS pledge_loans (
    id               BIGSERIAL PRIMARY KEY,
    user_id          BIGINT NOT NULL REFERENCES users (id),
    company_id       BIGINT NOT NULL REFERENCES companies (id),
    qty              BIGINT NOT NULL CHECK (qty > 0),          -- pledged shares
    principal        BIGINT NOT NULL CHECK (principal > 0),
    fee              BIGINT NOT NULL CHECK (fee >= 0),         -- fixed, agreed up front
    status           TEXT   NOT NULL DEFAULT 'active'
                     CHECK (status IN ('active', 'repaid', 'foreclosed')),
    due_at           TIMESTAMPTZ NOT NULL,
    warned_at        TIMESTAMPTZ,                              -- cover call raised
    foreclosed_price BIGINT,                                   -- price the bank took the shares at
    written_off      BIGINT NOT NULL DEFAULT 0 CHECK (written_off >= 0),
    created_at       TIMESTAMPTZ NOT NULL DEFAULT now(),
    closed_at        TIMESTAMPTZ
);

CREATE INDEX IF NOT EXISTS pledge_loans_open ON pledge_loans (user_id) WHERE status = 'active';

INSERT INTO settings (key, value) VALUES
    ('pledge_enabled',       'true'),
    ('pledge_ltv_bps',       '5000'),   -- debt may be up to 50% of the pledged shares' value
    ('pledge_fee_bps',       '200'),    -- fixed fee: 2% of the amount
    ('pledge_days',          '90'),
    ('pledge_call_bps',      '7000'),   -- warn when the debt reaches 70% of the value
    ('pledge_foreclose_bps', '8500')    -- take the shares when it reaches 85%
ON CONFLICT (key) DO NOTHING;

-- ---------------------------------------------------------------------------
-- Chat and forum
-- ---------------------------------------------------------------------------

ALTER TABLE users ADD COLUMN chat_muted_until TIMESTAMPTZ;

-- room is 'general' or a company symbol.
CREATE TABLE chat_messages (
    id         BIGSERIAL PRIMARY KEY,
    room       TEXT        NOT NULL,
    user_id    BIGINT      NOT NULL REFERENCES users (id),
    body       TEXT        NOT NULL CHECK (char_length(body) BETWEEN 1 AND 300),
    deleted_at TIMESTAMPTZ,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX chat_messages_room ON chat_messages (room, id DESC);

CREATE TABLE forum_threads (
    id           BIGSERIAL PRIMARY KEY,
    user_id      BIGINT      NOT NULL REFERENCES users (id),
    company_id   BIGINT REFERENCES companies (id),       -- NULL: general discussion
    title        TEXT        NOT NULL CHECK (char_length(title) BETWEEN 3 AND 150),
    body         TEXT        NOT NULL CHECK (char_length(body) BETWEEN 1 AND 10000),
    reply_count  INT         NOT NULL DEFAULT 0,
    last_post_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    deleted_at   TIMESTAMPTZ,
    created_at   TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX forum_threads_recent ON forum_threads (last_post_at DESC) WHERE deleted_at IS NULL;

CREATE TABLE forum_posts (
    id         BIGSERIAL PRIMARY KEY,
    thread_id  BIGINT      NOT NULL REFERENCES forum_threads (id),
    user_id    BIGINT      NOT NULL REFERENCES users (id),
    body       TEXT        NOT NULL CHECK (char_length(body) BETWEEN 1 AND 10000),
    deleted_at TIMESTAMPTZ,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX forum_posts_thread ON forum_posts (thread_id, id);

-- ---------------------------------------------------------------------------
-- Forum sections
-- ---------------------------------------------------------------------------

-- Two levels, as in a classic bulletin board: a category (parent_id NULL)
-- holds forums, and threads are posted in a forum.
CREATE TABLE IF NOT EXISTS forum_boards (
    id          SERIAL PRIMARY KEY,
    parent_id   INT REFERENCES forum_boards (id),
    name        TEXT NOT NULL CHECK (char_length(name) BETWEEN 2 AND 80),
    description TEXT NOT NULL DEFAULT '',
    position    INT  NOT NULL DEFAULT 0,
    staff_only  BOOLEAN NOT NULL DEFAULT false      -- only staff may open threads (announcements)
);

ALTER TABLE forum_threads ADD COLUMN IF NOT EXISTS board_id INT REFERENCES forum_boards (id);
ALTER TABLE forum_threads ADD COLUMN IF NOT EXISTS views INT NOT NULL DEFAULT 0;
ALTER TABLE forum_threads ADD COLUMN IF NOT EXISTS pinned BOOLEAN NOT NULL DEFAULT false;
ALTER TABLE forum_threads ADD COLUMN IF NOT EXISTS locked BOOLEAN NOT NULL DEFAULT false;
ALTER TABLE forum_threads ADD COLUMN IF NOT EXISTS last_post_user_id BIGINT REFERENCES users (id);
ALTER TABLE forum_threads ADD COLUMN IF NOT EXISTS edited_at TIMESTAMPTZ;
ALTER TABLE forum_posts ADD COLUMN IF NOT EXISTS edited_at TIMESTAMPTZ;
ALTER TABLE users ADD COLUMN IF NOT EXISTS forum_signature TEXT NOT NULL DEFAULT '';

CREATE INDEX IF NOT EXISTS forum_threads_board ON forum_threads (board_id, pinned DESC, last_post_at DESC) WHERE deleted_at IS NULL;
CREATE INDEX IF NOT EXISTS forum_threads_user ON forum_threads (user_id) WHERE deleted_at IS NULL;
CREATE INDEX IF NOT EXISTS forum_posts_user ON forum_posts (user_id) WHERE deleted_at IS NULL;

-- Images and attachments members upload to use in forum posts. The file
-- itself is on disk under a random name; `name` is what the member called it.
CREATE TABLE IF NOT EXISTS forum_files (
    id         BIGSERIAL PRIMARY KEY,
    user_id    BIGINT NOT NULL REFERENCES users (id),
    name       TEXT   NOT NULL,
    path       TEXT   NOT NULL,
    mime       TEXT   NOT NULL,
    size       BIGINT NOT NULL CHECK (size > 0),
    is_image   BOOLEAN NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX IF NOT EXISTS forum_files_user ON forum_files (user_id, created_at);

-- A starting layout, only when no section exists yet. The admin can change it.
DO $$
DECLARE general INT; market INT; site INT;
BEGIN
    IF NOT EXISTS (SELECT 1 FROM forum_boards) THEN
        INSERT INTO forum_boards (name, position) VALUES ('القسم العام', 1) RETURNING id INTO general;
        INSERT INTO forum_boards (name, position) VALUES ('منتديات السوق', 2) RETURNING id INTO market;
        INSERT INTO forum_boards (name, position) VALUES ('خدمات الموقع', 3) RETURNING id INTO site;
        INSERT INTO forum_boards (parent_id, name, description, position, staff_only) VALUES
            (general, 'إعلانات الإدارة', 'إعلانات وتنبيهات إدارة الموقع', 1, true),
            (general, 'المنتدى العام', 'نقاشات السوق العامة وكل ما لا يخص شركة بعينها', 2, false),
            (general, 'الترحيب والتعارف', 'رحّب بالأعضاء الجدد وعرّف بنفسك', 3, false),
            (market, 'تحليل الأسهم', 'تحليلات الشركات ونقاش أسهمها', 1, false),
            (market, 'التحليل الفني', 'الشارتات والنماذج الفنية والدعوم والمقاومات', 2, false),
            (market, 'أخبار الشركات وإعلاناتها', 'نقاش أخبار الشركات وإعلاناتها وأثرها', 3, false),
            (market, 'المحافظ والتوصيات', 'متابعة المحافظ وتوصيات الأعضاء', 4, false),
            (market, 'الاكتتابات', 'الاكتتابات المطروحة والإدراجات الجديدة', 5, false),
            (site, 'الاقتراحات والشكاوى', 'اقتراحاتك لتطوير الموقع وبلاغات المشاكل', 1, false),
            (site, 'شرح استخدام الموقع', 'أسئلة وشروحات عن التداول والبنك وبقية الخدمات', 2, false);
    END IF;
    -- Threads written before sections existed: company threads go to stock analysis, the rest to the general forum.
    UPDATE forum_threads t SET board_id = (
        SELECT id FROM forum_boards WHERE parent_id IS NOT NULL AND name =
            CASE WHEN t.company_id IS NULL THEN 'المنتدى العام' ELSE 'تحليل الأسهم' END LIMIT 1)
    WHERE t.board_id IS NULL;
END $$;


-- ---------------------------------------------------------------------------
-- Member gains: what came from outside the market, and each day's net worth
-- ---------------------------------------------------------------------------

-- Money or shares (at their value) that entered (+) or left (-) a member's
-- account from outside the market: the starting grant, admin top-ups, shares
-- granted or taken away. Left out of every gains figure.
CREATE TABLE member_flows (
    id         BIGSERIAL PRIMARY KEY,
    user_id    BIGINT      NOT NULL REFERENCES users (id),
    amount     BIGINT      NOT NULL,
    kind       TEXT        NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX member_flows_user ON member_flows (user_id);

CREATE TABLE networth_days (
    user_id   BIGINT NOT NULL REFERENCES users (id),
    day       DATE   NOT NULL,
    net_worth BIGINT NOT NULL,
    flows     BIGINT NOT NULL,                           -- total flows up to that day
    PRIMARY KEY (user_id, day)
);


-- ---------------------------------------------------------------------------
-- Liquidity packages: extra virtual cash a member can ask the admin for
-- ---------------------------------------------------------------------------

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


-- ---------------------------------------------------------------------------
-- General assemblies, dividends and bonus shares
-- ---------------------------------------------------------------------------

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

-- ---------------------------------------------------------------------------
-- Home page
-- ---------------------------------------------------------------------------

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
