# BrickScanner

A household LEGO inventory you can fill by scanning box barcodes with a phone.
Built on the StackScanner pattern: PHP + SQLite, Alpine.js, no build step, one folder.

## Install

1. **Get a Rebrickable API key (free).** Sign in at rebrickable.com → Settings → API →
   *Generate new API key*. Paste it into `config.php` as `BRICKSCAN_REBRICKABLE_KEY`.
2. **Create a Google sign-in client ID (free, no billing).**
   1. Go to console.cloud.google.com and create a project (any name, e.g. "BrickScanner").
   2. *APIs & Services → OAuth consent screen* (in newer consoles: *Google Auth Platform → Branding*):
      app name "BrickScanner", your email as support and developer contact. Audience: **External**.
      Leaving it in *Testing* is fine, but then add each person's Gmail address under *Test users*;
      or press *Publish app* (basic sign-in needs no Google review).
   3. *Credentials → Create credentials → OAuth client ID → Web application.*
      Under **Authorized JavaScript origins** add your site exactly as visitors reach it, e.g.
      `https://lentil.red` (no path, no trailing slash). For a local copy also add
      `http://localhost` and `http://localhost:8000` (or whatever port you use).
      Redirect URIs aren't needed.
   4. Copy the **Client ID** (ends in `.apps.googleusercontent.com`) into `config.php` as
      `BRICKSCAN_GOOGLE_CLIENT_ID`. There is no client secret to store.
3. **List who may sign in** in `BRICKSCAN_ALLOWED_EMAILS`. Put **your own address first**:
   the first address takes over any inventory that existed before sign-in was added.
4. **Upload the folder** anywhere on the host, e.g. `/apps/bricks/`. Every URL is relative.
5. **Open it over HTTPS.** Phones only allow camera access on HTTPS pages.
6. Make sure `data/` is writable by PHP. The database creates and upgrades itself.

Requirements: PHP 7.4+ with `pdo_sqlite`, `curl`, `json`, `openssl`; Apache or LiteSpeed honouring `.htaccess`.

## Accounts and collections

- Everyone signs in with Google. Each person on `BRICKSCAN_ALLOWED_EMAILS` gets their own collection.
- **Sharing tab:** the owner of a collection can share it with any email address. That person can
  then sign in (even if they aren't on the allowed list) and scan, edit and remove sets in it,
  but can't share it further or rename it. Anyone can leave a collection shared with them.
- If you have more than one collection, a picker appears at the top of the page.
- Sets, locations and batches belong to a collection. Set details, barcode matches and caches are
  shared across all collections, since they're facts about LEGO rather than about anyone's shelf.
- Signed-in browsers stay signed in for 30 days of inactivity (`BRICKSCAN_SESSION_DAYS`).
  The cookie is HttpOnly, SameSite=Lax and Secure on HTTPS; only a hash of it is stored.
  Every change also needs a per-session CSRF token that the page sends with each request.
- Upgrading from the version without sign-in: just upload over it. On the first request the
  database is upgraded in one transaction (your sets go into a collection named "Household"),
  and the first allowed address claims it on first sign-in. Back up `data/bricks.db` first anyway.

## How lookups work

LEGO set databases (Rebrickable, Brickset) don't index box barcodes, so a barcode takes two hops:

| You capture | What happens |
|---|---|
| Box barcode (UPC/EAN) | 1. Checks barcodes it has already learned. 2. Otherwise asks **UPCitemdb** for the retail listing, pulls the set number out of the title, and confirms it with Rebrickable. The match is remembered. |
| Set number, typed (e.g. `6086`, `6086-1`) | Straight to **Rebrickable**. Use this for older boxes. |
| QR code on newer LEGO instructions | If the link contains a set number, it's used directly. |

If a barcode isn't found, or matched the wrong set, type the right set number on its card.
The app remembers that barcode for next time. If Rebrickable doesn't know a set number at all,
you can still add it by name.

UPCitemdb's free tier needs no key but allows about **6 lookups a minute and 100 a day**. Each
barcode is only looked up once (results are cached), and typed set numbers don't use it at all.

## Batches

Scans collect in **This batch** and only reach the inventory when you press *Add to inventory*,
all at once. You can fix, remove or change copies first.

- Sets you already own come in with **0 extra copies**, so re-scanning a shelf never double-counts.
  Press + if it really is a second box.
- Choose a location in *Put in* to file the whole batch there (existing sets move too).

## Importing a list

On the Scan tab, open *Paste or upload a list of set numbers*. One set per line; text after
the number is ignored; a number listed twice means two copies. `lego-account-sets.txt` holds
the 44 sets from your LEGO.com collection, ready to paste.

## Files

| Path | Role |
|---|---|
| `index.php` | Page shell; cache-busts assets with `?v=<mtime>` |
| `config.php` | Keys and settings (blocked from the web) |
| `api/scan_handler.php` | One call per capture |
| `api/session.php` | Batch: start, items, set_qty, remove_item, assign, commit, discard |
| `api/library.php` | Inventory: sets, locations, update/delete, CSV export |
| `api/auth.php` | Google sign-in, sign-out, switch collection, members, rename |
| `src/GoogleIdToken.php` | Verifies Google's signed ID token (signature, issuer, audience, expiry) |
| `src/Accounts.php` | Users, collections, members, signed-in sessions, cookie |
| `src/Capture.php` | Classifies input: barcode checksum → GTIN-13, or set number |
| `src/Resolver.php` | Cache-first lookup chain |
| `src/RebrickableClient.php`, `src/UpcClient.php` | The only outside HTTP |
| `src/InventoryRepository.php` | Every inventory SQL statement, always limited to one collection |
| `src/Database.php` | Connection, schema version, and the upgrade from version 1 |
| `data/schema.sql` | Accounts: `users`, `collections`, `collection_members`, `auth_sessions`, `kv_cache`. Inventory: `sets`, `locations`, `capture_sessions`, `capture_items`. Shared: `set_cache`, `upc_cache`, `barcode_map`, `themes` |

## Troubleshooting

- **The Google button doesn't appear, or says the origin isn't allowed:** the page's exact origin
  (scheme + host + port) must be listed under *Authorized JavaScript origins*. Changes there can
  take a few minutes to apply.
- **"isn't on the list for this app":** add the address to `BRICKSCAN_ALLOWED_EMAILS`, or share a
  collection with it from the Sharing tab.
- **"Access blocked: app is in testing":** add the person under *Test users* on the consent screen,
  or publish the app.

Set `BRICKSCAN_DEBUG` to `true` in `config.php` to add an `error_detail` field to failed
responses (visible in the browser's network tab). Turn it off afterwards.
