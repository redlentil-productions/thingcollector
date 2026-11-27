<?php
/**
 * Thing Collector configuration.
 * Copy this file to config.php and fill it in. config.php is never committed
 * (see .gitignore) and is blocked from the web by the root .htaccess.
 */

// ---- Required: Rebrickable API key (free) --------------------------------
// rebrickable.com -> sign in -> Settings -> API -> "Generate new API key"
define('BRICKSCAN_REBRICKABLE_KEY', '');

// ---- Sign-in with Google -------------------------------------------------
// Google Cloud Console -> APIs & Services -> Credentials -> Create credentials ->
// OAuth client ID -> Web application. Add your site (e.g. https://example.com) under
// "Authorized JavaScript origins", then paste the client ID (ends in
// .apps.googleusercontent.com) here. No client secret is needed.
define('BRICKSCAN_GOOGLE_CLIENT_ID', '');

// Who may sign in and get their own collection. The FIRST address also takes over
// the inventory that existed before sign-in was added. People you invite from the
// Sharing tab can sign in too, without being listed here.
define('BRICKSCAN_ALLOWED_EMAILS', [
    // 'you@example.com',
]);

// true = any Google account can sign in and start a collection. Leave false
// unless you mean to open the app to the public.
define('BRICKSCAN_ALLOW_ANY_GOOGLE_ACCOUNT', false);

// How long a browser stays signed in without being used.
define('BRICKSCAN_SESSION_DAYS', 30);
define('BRICKSCAN_GOOGLE_CERTS_URL', 'https://www.googleapis.com/oauth2/v1/certs');

// ---- Barcode lookups -----------------------------------------------------
// UPCitemdb free tier needs no key: 100 lookups/day, ~6/minute.
// If you buy a DEV plan, put the key here and the client switches to /v1/.
define('BRICKSCAN_UPCITEMDB_KEY', '');

// ---- Paths ---------------------------------------------------------------
// Stronger: move data/ above the web root and point this at it.
define('BRICKSCAN_DB_PATH', __DIR__ . '/data/bricks.db');
define('BRICKSCAN_SCHEMA_PATH', __DIR__ . '/data/schema.sql');

// ---- Outside APIs --------------------------------------------------------
define('BRICKSCAN_REBRICKABLE_BASE', 'https://rebrickable.com/api/v3/lego');
define('BRICKSCAN_UPCITEMDB_TRIAL', 'https://api.upcitemdb.com/prod/trial/lookup');
define('BRICKSCAN_UPCITEMDB_V1', 'https://api.upcitemdb.com/prod/v1/lookup');
define('BRICKSCAN_HTTP_CONNECT_TIMEOUT', 5);
define('BRICKSCAN_HTTP_TIMEOUT', 8);
define('BRICKSCAN_USER_AGENT', 'BrickScanner/1.0 (household LEGO inventory)');

// ---- Caching and limits --------------------------------------------------
define('BRICKSCAN_MISS_TTL_DAYS', 7);       // re-check "not found" after this
define('BRICKSCAN_SESSION_ITEM_LIMIT', 500);
define('BRICKSCAN_PAGE_SIZE', 60);

// Adds error_detail to failed JSON responses. Turn off after troubleshooting.
define('BRICKSCAN_DEBUG', false);
