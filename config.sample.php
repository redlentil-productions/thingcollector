<?php
/**
 * Thing Collector configuration.
 * Copy this file and fill it in, as either:
 *   - config.php in the app folder (simplest), or
 *   - thingcollector.config.php in the folder ABOVE the app (recommended on a server:
 *     outside the web root when the app is at public_html, and a redeploy of the
 *     app folder never touches it).
 * Neither file is ever committed (see .gitignore); the root .htaccess blocks both.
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
// __DIR__ is the folder this settings file is in. As config.php that's the app's own
// data/ folder; as thingcollector.config.php above the app, the database lives in a
// data/ folder next to it, outside the web root. The folder must be writable by PHP.
define('BRICKSCAN_DB_PATH', __DIR__ . '/data/bricks.db');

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
