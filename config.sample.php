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
define('TC_REBRICKABLE_KEY', '');

// ---- Sign-in with Google -------------------------------------------------
// Google Cloud Console -> APIs & Services -> Credentials -> Create credentials ->
// OAuth client ID -> Web application. Add your site (e.g. https://example.com) under
// "Authorized JavaScript origins", then paste the client ID (ends in
// .apps.googleusercontent.com) here. No client secret is needed.
define('TC_GOOGLE_CLIENT_ID', '');

// ---- Sign-in with an emailed link (optional) -------------------------------
// Lets people sign in without a Google account: they type their address and get a
// one-time link. Works alongside Google or on its own (leave the client ID blank).
// Someone who uses both with the same address reaches the same collections.
define('TC_EMAIL_SIGNIN', false);
// The site's own address. Links in emails always point here (or, with TC_COOKIE_DOMAIN,
// at the subdomain the person asked from), never wherever a request claims to be.
define('TC_SITE_URL', '');           // e.g. 'https://example.com/'; locally 'http://localhost:8000/'
define('TC_MAIL_FROM', '');          // e.g. 'signin@example.com': a real mailbox on your domain
define('TC_MAIL_FROM_NAME', 'Thing Collector');
// 'mail' uses PHP's mail(); 'smtp' signs in to a mailbox (fewer emails land in spam);
// 'log' writes emails to the PHP error log instead of sending them (local testing only).
define('TC_MAIL_TRANSPORT', 'mail');
define('TC_SMTP_HOST', '');          // e.g. your host's SMTP server
define('TC_SMTP_PORT', 465);
define('TC_SMTP_SECURE', 'ssl');     // 'ssl' for port 465, 'tls' (STARTTLS) for port 587
define('TC_SMTP_USER', '');          // usually the TC_MAIL_FROM address
define('TC_SMTP_PASSWORD', '');
define('TC_EMAIL_LINK_MINUTES', 15); // how long a link works
define('TC_EMAIL_LINKS_PER_HOUR', 100); // sign-in emails the whole site sends per hour; 0 = no cap

// Who may sign in and get their own collection. The FIRST address also takes over
// the inventory that existed before sign-in was added. People you invite from the
// Sharing tab can sign in too, without being listed here.
define('TC_ALLOWED_EMAILS', [
    // 'you@example.com',
]);

// true = any Google account can sign in and start a collection. Leave false
// unless you mean to open the app to the public.
define('TC_ALLOW_ANY_GOOGLE_ACCOUNT', false);
// The same for email links: true = anyone who can read their email can sign in.
define('TC_ALLOW_ANY_EMAIL', false);

// Share one sign-in across subdomains (books.example.com, lego.example.com, ...) by
// setting the parent domain here, e.g. 'example.com'. Leave '' for a single address:
// the cookie then belongs to whichever host set it, which is the safe default.
define('TC_COOKIE_DOMAIN', '');

// Kinds of collection people can start (see kinds/). [] means all of them,
// e.g. ['lego', 'books'] to offer only those. Existing collections keep working.
define('TC_KINDS', []);

// How long a browser stays signed in without being used.
define('TC_SESSION_DAYS', 30);
define('TC_GOOGLE_CERTS_URL', 'https://www.googleapis.com/oauth2/v1/certs');

// ---- Barcode lookups -----------------------------------------------------
// UPCitemdb free tier needs no key: 100 lookups/day, ~6/minute.
// If you buy a DEV plan, put the key here and the client switches to /v1/.
define('TC_UPCITEMDB_KEY', '');

// ---- Paths ---------------------------------------------------------------
// __DIR__ is the folder this settings file is in. As config.php that's the app's own
// data/ folder; as thingcollector.config.php above the app, the database lives in a
// data/ folder next to it, outside the web root. The folder must be writable by PHP.
define('TC_DB_PATH', __DIR__ . '/data/thingcollector.db');

// ---- Outside APIs --------------------------------------------------------
define('TC_REBRICKABLE_BASE', 'https://rebrickable.com/api/v3/lego');
define('TC_UPCITEMDB_TRIAL', 'https://api.upcitemdb.com/prod/trial/lookup');
define('TC_UPCITEMDB_V1', 'https://api.upcitemdb.com/prod/v1/lookup');
define('TC_OPENLIBRARY_BASE', 'https://openlibrary.org'); // books; free, no key
define('TC_MUSICBRAINZ_BASE', 'https://musicbrainz.org/ws/2'); // CDs; free, no key, ~1 request/second
// When one CD barcode matches releases from several countries, prefer this one
// (two-letter code, e.g. 'US', 'GB', 'DE'). '' = no preference.
define('TC_MUSIC_COUNTRY', '');
define('TC_HTTP_CONNECT_TIMEOUT', 5);
define('TC_HTTP_TIMEOUT', 8);
define('TC_USER_AGENT', 'ThingCollector/0.1 (+https://github.com/redlentil-productions/thingcollector)');

// ---- Caching and limits --------------------------------------------------
define('TC_MISS_TTL_DAYS', 7);       // re-check "not found" after this
define('TC_SESSION_ITEM_LIMIT', 500);
// Outside lookups each person may make (Rebrickable, UPCitemdb, Open Library, MusicBrainz).
// Things already looked up come from the cache and don't count. 0 = no limit.
define('TC_LOOKUPS_PER_MINUTE', 60);
define('TC_LOOKUPS_PER_DAY', 1000);
define('TC_PAGE_SIZE', 60);

// Adds error_detail to failed JSON responses. Turn off after troubleshooting.
define('TC_DEBUG', false);
