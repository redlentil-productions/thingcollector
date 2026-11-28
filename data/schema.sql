-- Thing Collector schema, version 5 (any kind of collection; locations shared by an owner's collections;
-- sign-in by Google or by an emailed link).
-- Every statement is IF NOT EXISTS, so re-running is harmless.
-- Older databases are upgraded by Database::migrateToV2() .. migrateToV5() before this runs.

-- ---------------------------------------------------------------- accounts

-- A collection is one drawer: a catalog of one kind of thing ('lego', 'books', ...).
-- Each person can own several and be invited to others.
CREATE TABLE IF NOT EXISTS collections (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    name        TEXT NOT NULL,
    kind        TEXT NOT NULL DEFAULT 'lego',
    created_at  TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now'))
);

-- People who have signed in. `google_sub` is Google's permanent account id, or NULL for
-- someone who has only ever signed in with an emailed link. Both ways reach the same
-- account when the email address matches.
CREATE TABLE IF NOT EXISTS users (
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    google_sub     TEXT UNIQUE,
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

-- Sign-in links sent by email. Only a SHA-256 hash of the link's secret is stored; a link
-- works once, for a few minutes.
CREATE TABLE IF NOT EXISTS login_links (
    token_hash  TEXT PRIMARY KEY,
    email       TEXT NOT NULL COLLATE NOCASE,
    created_at  TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')),
    expires_at  INTEGER NOT NULL,
    used_at     TEXT
);
CREATE INDEX IF NOT EXISTS idx_login_links_email ON login_links(email);

-- Small key/value cache (Google's signing certificates, lookup and email-link counts).
CREATE TABLE IF NOT EXISTS kv_cache (
    key         TEXT PRIMARY KEY,
    value       TEXT NOT NULL,
    expires_at  INTEGER NOT NULL
);

-- ---------------------------------------------------------------- catalog

-- Where things live, or whose they are ("Elliott's room", "Basement bin 3"). A location
-- belongs to a person and every collection they own uses it. Only a collection with no
-- owner yet (the pre-accounts inventory, until its admin signs in) has its own.
CREATE TABLE IF NOT EXISTS locations (
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    owner_user_id  INTEGER REFERENCES users(id) ON DELETE CASCADE,
    collection_id  INTEGER REFERENCES collections(id) ON DELETE CASCADE,
    name           TEXT NOT NULL COLLATE NOCASE,
    note           TEXT,
    created_at     TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')),
    CHECK ((owner_user_id IS NULL) <> (collection_id IS NULL))
);
CREATE UNIQUE INDEX IF NOT EXISTS idx_locations_owner_name ON locations(owner_user_id, name) WHERE owner_user_id IS NOT NULL;
CREATE UNIQUE INDEX IF NOT EXISTS idx_locations_collection_name ON locations(collection_id, name) WHERE collection_id IS NOT NULL;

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
    input_type    TEXT NOT NULL CHECK (input_type IN ('barcode','identifier')),
    item_key      TEXT NOT NULL,          -- normalised: GTIN-13, or the identifier as typed
    source        TEXT NOT NULL DEFAULT 'scan'
                  CHECK (source IN ('scan','typed','import')),
    status        TEXT NOT NULL DEFAULT 'pending'
                  CHECK (status IN ('pending','found','not_found','duplicate','error')),
    kind          TEXT NOT NULL,          -- the kind of thing this resolves to, e.g. 'lego'
    identifier    TEXT,                   -- resolved identifier, e.g. LEGO set number 75347-1
    match_source  TEXT,                   -- identifier | barcode_map | upcitemdb | user | manual
    title         TEXT,
    creator       TEXT,
    year          INTEGER,
    image_url     TEXT,
    details       TEXT NOT NULL DEFAULT '{}',  -- JSON: kind-specific fields
    upc_title     TEXT,                   -- retail title the barcode matched, for checking
    qty           INTEGER NOT NULL DEFAULT 1 CHECK (qty BETWEEN 0 AND 99),
    message       TEXT,
    scanned_at    TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')),
    resolved_at   TEXT
);
CREATE INDEX IF NOT EXISTS idx_capture_session ON capture_items(session_id);
CREATE INDEX IF NOT EXISTS idx_capture_key ON capture_items(item_key);

-- Cards: one row per thing per collection. `identifier` is the set number, ISBN or other
-- catalog number; NULL for hand-entered things that have none. `details` holds the
-- kind-specific fields as JSON (LEGO: theme, subtheme, num_parts). Allowed `condition`
-- values depend on the kind, so the app checks them rather than the database.
CREATE TABLE IF NOT EXISTS items (
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    collection_id  INTEGER NOT NULL REFERENCES collections(id) ON DELETE CASCADE,
    kind           TEXT NOT NULL,
    identifier     TEXT,
    title          TEXT NOT NULL,
    creator        TEXT,
    year           INTEGER,
    image_url      TEXT,
    barcode        TEXT,
    quantity       INTEGER NOT NULL DEFAULT 1 CHECK (quantity >= 0),
    condition      TEXT NOT NULL DEFAULT '',
    notes          TEXT,
    details        TEXT NOT NULL DEFAULT '{}',
    location_id    INTEGER REFERENCES locations(id) ON DELETE SET NULL,
    session_id     INTEGER REFERENCES capture_sessions(id) ON DELETE SET NULL,
    added_at       TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')),
    updated_at     TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now'))
);
CREATE UNIQUE INDEX IF NOT EXISTS idx_items_identifier ON items(collection_id, identifier) WHERE identifier IS NOT NULL;
CREATE INDEX IF NOT EXISTS idx_items_location ON items(location_id);
CREATE INDEX IF NOT EXISTS idx_items_title ON items(collection_id, title);
CREATE INDEX IF NOT EXISTS idx_items_barcode ON items(barcode);
CREATE INDEX IF NOT EXISTS idx_items_theme ON items(collection_id, json_extract(details, '$.theme'));

-- ---------------------------------------------------------------- shared lookups
-- Facts about things, not about anyone's collection, so all collections share them.

-- Lookup answers, keyed by kind and identifier. `data_json` is the found record in the
-- app's shape (identifier, title, creator, year, image_url, details); a miss is cached too.
CREATE TABLE IF NOT EXISTS lookup_cache (
    kind        TEXT NOT NULL,
    key         TEXT NOT NULL,
    found       INTEGER NOT NULL DEFAULT 0,   -- 1 = hit, 0 = confirmed miss
    data_json   TEXT,
    raw_json    TEXT,
    cached_at   TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')),
    PRIMARY KEY (kind, key)
);

-- Retail barcode database answers, keyed by GTIN-13
CREATE TABLE IF NOT EXISTS upc_cache (
    gtin        TEXT PRIMARY KEY,
    found       INTEGER NOT NULL DEFAULT 0,
    titles      TEXT,                         -- JSON: titles and model numbers
    raw_json    TEXT,
    cached_at   TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now'))
);

-- Learned barcode -> identifier, per kind. A 'user' row always wins over an automatic one.
CREATE TABLE IF NOT EXISTS barcode_map (
    gtin        TEXT NOT NULL,
    kind        TEXT NOT NULL,
    identifier  TEXT NOT NULL,
    source      TEXT NOT NULL CHECK (source IN ('upcitemdb','user')),
    updated_at  TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')),
    PRIMARY KEY (gtin, kind)
);

-- LEGO theme names from Rebrickable (they rarely change)
CREATE TABLE IF NOT EXISTS lego_themes (
    id          INTEGER PRIMARY KEY,
    name        TEXT NOT NULL,
    parent_id   INTEGER
);
