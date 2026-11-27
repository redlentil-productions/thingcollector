-- Thing Collector schema, version 2 (accounts and collections).
-- Every statement is IF NOT EXISTS, so re-running is harmless.
-- Databases from version 1 are upgraded by Database::migrateToV2() before this runs.

-- ---------------------------------------------------------------- accounts

-- A collection is one inventory. Each person can own one and be invited to others.
CREATE TABLE IF NOT EXISTS collections (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    name        TEXT NOT NULL,
    created_at  TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now'))
);

-- Google accounts that have signed in. `google_sub` is Google's permanent account id.
CREATE TABLE IF NOT EXISTS users (
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    google_sub     TEXT NOT NULL UNIQUE,
    email          TEXT NOT NULL COLLATE NOCASE,
    name           TEXT,
    picture        TEXT,
    created_at     TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')),
    last_login_at  TEXT
);
CREATE INDEX IF NOT EXISTS idx_users_email ON users(email);

-- Who can use a collection. Invites are by email; user_id fills in when they first sign in.
CREATE TABLE IF NOT EXISTS collection_members (
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    collection_id  INTEGER NOT NULL REFERENCES collections(id) ON DELETE CASCADE,
    email          TEXT NOT NULL COLLATE NOCASE,
    user_id        INTEGER REFERENCES users(id) ON DELETE CASCADE,
    role           TEXT NOT NULL DEFAULT 'member' CHECK (role IN ('owner','member')),
    added_at       TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')),
    UNIQUE (collection_id, email)
);
CREATE INDEX IF NOT EXISTS idx_members_user ON collection_members(user_id);
CREATE INDEX IF NOT EXISTS idx_members_email ON collection_members(email);

-- Signed-in browsers. Only a SHA-256 hash of the cookie value is stored.
CREATE TABLE IF NOT EXISTS auth_sessions (
    token_hash     TEXT PRIMARY KEY,
    user_id        INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    collection_id  INTEGER REFERENCES collections(id) ON DELETE SET NULL,
    csrf_token     TEXT NOT NULL,
    user_agent     TEXT,
    created_at     TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')),
    last_seen_at   TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')),
    expires_at     TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_auth_user ON auth_sessions(user_id);

-- Small key/value cache (Google's signing certificates).
CREATE TABLE IF NOT EXISTS kv_cache (
    key         TEXT PRIMARY KEY,
    value       TEXT NOT NULL,
    expires_at  INTEGER NOT NULL
);

-- ---------------------------------------------------------------- inventory

-- Grouping: where sets live, or whose they are ("Elliott's room", "Basement bin 3")
CREATE TABLE IF NOT EXISTS locations (
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    collection_id  INTEGER NOT NULL REFERENCES collections(id) ON DELETE CASCADE,
    name           TEXT NOT NULL COLLATE NOCASE,
    note           TEXT,
    created_at     TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')),
    UNIQUE (collection_id, name)
);
CREATE INDEX IF NOT EXISTS idx_locations_collection ON locations(collection_id);

-- Batch
CREATE TABLE IF NOT EXISTS capture_sessions (
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    collection_id  INTEGER REFERENCES collections(id) ON DELETE CASCADE,
    status         TEXT NOT NULL DEFAULT 'open'
                   CHECK (status IN ('open','committed','discarded')),
    location_id    INTEGER REFERENCES locations(id) ON DELETE SET NULL,
    device_label   TEXT,
    started_at     TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')),
    committed_at   TEXT
);
CREATE INDEX IF NOT EXISTS idx_sessions_collection ON capture_sessions(collection_id);

-- Staging: every raw capture, its lookup result and a status
CREATE TABLE IF NOT EXISTS capture_items (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    session_id    INTEGER NOT NULL REFERENCES capture_sessions(id) ON DELETE CASCADE,
    raw_value     TEXT NOT NULL,          -- exactly what was captured or typed
    kind          TEXT NOT NULL CHECK (kind IN ('barcode','set')),
    item_key      TEXT NOT NULL,          -- normalised: GTIN-13, or set number as typed
    source        TEXT NOT NULL DEFAULT 'scan'
                  CHECK (source IN ('scan','typed','import')),
    status        TEXT NOT NULL DEFAULT 'pending'
                  CHECK (status IN ('pending','found','not_found','duplicate','error')),
    set_num       TEXT,                   -- resolved Rebrickable set number, e.g. 75347-1
    match_source  TEXT,                   -- set_number | barcode_map | upcitemdb | user | manual
    name          TEXT,
    year          INTEGER,
    theme         TEXT,
    subtheme      TEXT,
    num_parts     INTEGER,
    image_url     TEXT,
    upc_title     TEXT,                   -- retail title the barcode matched, for checking
    qty           INTEGER NOT NULL DEFAULT 1 CHECK (qty BETWEEN 0 AND 99),
    message       TEXT,
    scanned_at    TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')),
    resolved_at   TEXT
);
CREATE INDEX IF NOT EXISTS idx_items_session ON capture_items(session_id);
CREATE INDEX IF NOT EXISTS idx_items_key ON capture_items(item_key);

-- Records: one row per set number per collection
CREATE TABLE IF NOT EXISTS sets (
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    collection_id  INTEGER NOT NULL REFERENCES collections(id) ON DELETE CASCADE,
    set_num        TEXT NOT NULL,
    name           TEXT NOT NULL,
    year           INTEGER,
    theme          TEXT,
    subtheme       TEXT,
    num_parts      INTEGER,
    image_url      TEXT,
    barcode        TEXT,
    quantity       INTEGER NOT NULL DEFAULT 1 CHECK (quantity >= 0),
    condition      TEXT NOT NULL DEFAULT ''
                   CHECK (condition IN ('','sealed','built','in_bin','partial','missing')),
    notes          TEXT,
    location_id    INTEGER REFERENCES locations(id) ON DELETE SET NULL,
    session_id     INTEGER REFERENCES capture_sessions(id) ON DELETE SET NULL,
    added_at       TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')),
    updated_at     TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')),
    UNIQUE (collection_id, set_num)
);
CREATE INDEX IF NOT EXISTS idx_sets_location ON sets(location_id);
CREATE INDEX IF NOT EXISTS idx_sets_theme ON sets(collection_id, theme);
CREATE INDEX IF NOT EXISTS idx_sets_name ON sets(collection_id, name);
CREATE INDEX IF NOT EXISTS idx_sets_barcode ON sets(barcode);

-- ---------------------------------------------------------------- shared catalogue
-- Facts about LEGO sets, not about anyone's collection, so all collections share them.

-- Set details from Rebrickable, keyed by set number
CREATE TABLE IF NOT EXISTS set_cache (
    set_num     TEXT PRIMARY KEY,
    found       INTEGER NOT NULL DEFAULT 0,   -- 1 = hit, 0 = confirmed miss
    name        TEXT,
    year        INTEGER,
    theme       TEXT,
    subtheme    TEXT,
    num_parts   INTEGER,
    image_url   TEXT,
    raw_json    TEXT,
    cached_at   TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now'))
);

-- Retail barcode database answers, keyed by GTIN-13
CREATE TABLE IF NOT EXISTS upc_cache (
    gtin        TEXT PRIMARY KEY,
    found       INTEGER NOT NULL DEFAULT 0,
    titles      TEXT,                         -- JSON: titles and model numbers
    raw_json    TEXT,
    cached_at   TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now'))
);

-- Learned barcode -> set number. A 'user' row always wins over an automatic one.
CREATE TABLE IF NOT EXISTS barcode_map (
    gtin        TEXT PRIMARY KEY,
    set_num     TEXT NOT NULL,
    source      TEXT NOT NULL CHECK (source IN ('upcitemdb','user')),
    updated_at  TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now'))
);

-- Theme names from Rebrickable (they rarely change)
CREATE TABLE IF NOT EXISTS themes (
    id          INTEGER PRIMARY KEY,
    name        TEXT NOT NULL,
    parent_id   INTEGER
);
