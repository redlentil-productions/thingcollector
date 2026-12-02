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

// Who may sign in and get their own collection. The FIRST address also takes over
// the inventory that existed before sign-in was added. People you invite from the
// Sharing tab can sign in too, without being listed here.
define('TC_ALLOWED_EMAILS', [
    // 'you@example.com',
]);

// true = any Google account can sign in and start a collection. Leave false
// unless you mean to open the app to the public.
define('TC_ALLOW_ANY_GOOGLE_ACCOUNT', false);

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

// ---- Reading labels from photos (optional) --------------------------------
// Fills in paint cards from a photo of the can's label, using the Claude API. Each photo
// is one paid request (a few cents). Who pays, in order: the person's own key (saved in
// Account), then the site's key below. See README.md, "Reading labels from photos".
//
// The site's key: console.anthropic.com -> API keys. '' = only people's own keys.
define('TC_ANTHROPIC_KEY', '');
// false (a private copy): the site's key is free for everyone who can sign in, capped at
// TC_PHOTO_READS_PER_DAY each. true (a public site): photos on the site's key are paid from
// each person's credit, at the API's cost plus TC_PHOTO_MARKUP; admins read free.
define('TC_PHOTO_BILLING', false);
define('TC_PHOTO_MARKUP', 0.40);            // 0.40 = API cost + 40%
define('TC_PHOTO_READS_PER_DAY', 50);       // free reads on the site's key; 0 = no cap
// Photos showing what the site doesn't catalog (weapons, sexual content ...; see
// LabelReader::BLOCKED) aren't read. After this many in a day, whatever key pays, that
// person's photo reading pauses until tomorrow. 0 = never pause.
define('TC_PHOTO_BLOCKS_PER_DAY', 3);
// People can keep the photos they read on the card (src/Photos.php; needs PHP's GD extension).
// They're stored in a `photos` folder beside the database. Most each person may keep, in MB
// (a photo is usually 0.2-0.4 MB); 0 = no cap.
define('TC_PHOTO_STORAGE_MB', 200);
// Encrypts the API keys people save in Account. Without it they can't save one.
// Make one with:  php -r 'echo bin2hex(random_bytes(32)), "\n";'
// Keep it secret, and don't change it: saved keys can't be read with a different one.
define('TC_SECRET_KEY', '');
// Who can add photo credit to people's accounts by hand (Account -> Add credit).
define('TC_ADMIN_EMAILS', [
    // 'you@example.com',
]);
define('TC_PHOTO_MODEL', 'claude-opus-5-5');
// Prices per million tokens, if they change or you pick another model:
// define('TC_MODEL_PRICES', ['claude-opus-5-5' => [4.00, 20.00]]);
define('TC_PHOTO_TIMEOUT', 60);             // seconds; reading a photo takes longer than a lookup
define('TC_ANTHROPIC_BASE', 'https://api.anthropic.com/v1');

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
