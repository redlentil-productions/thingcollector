# Thing Collector

A card catalog for everything you collect. Scan a barcode and the details fill in.
Each collection is a **drawer** with its own kind of **cards**: books, LEGO, wine,
records, games, anything.

Free and open source. It runs on ordinary shared web hosting: PHP + SQLite, no Docker,
no build step. Works on phone, tablet or laptop. A hosted version will run at
[thingcollector.app](https://thingcollector.app); anyone can self-host the same code.

> **Status: early.** The code is currently BrickScanner, the LEGO inventory app Thing
> Collector grows out of, so for now it only catalogs LEGO sets. Books, other kinds and
> the card-catalog design come next. Config names still use the `BRICKSCAN_` prefix.

## Requirements

- PHP 8.1+ with `pdo_sqlite`, `curl`, `json`, `openssl`
- Apache or LiteSpeed honouring `.htaccess` (for production)
- HTTPS, because phones only allow camera access on secure pages (`localhost` is fine for testing)

## Set up

1. Copy `config.sample.php` to either:
   - `config.php` in the app folder (simplest, fine for local testing), or
   - `thingcollector.config.php` in the folder **above** the app. Use this on a server: when
     the app is at `public_html`, the settings and the database (in a `data/` folder beside
     it) sit outside the web root, and redeploying the app folder never touches them.

   Never commit either file.
2. Fill in, at minimum:
   - `BRICKSCAN_GOOGLE_CLIENT_ID`: a Google OAuth **Web application** client ID. In Google
     Cloud Console, add your site's exact origin (for local testing `http://localhost:8000`
     and `http://localhost`) under *Authorized JavaScript origins*. No client secret is needed.
     If the consent screen is in *Testing*, add yourself under *Test users*.
   - `BRICKSCAN_ALLOWED_EMAILS`: the Google addresses that may sign in (your own first).
   - `BRICKSCAN_REBRICKABLE_KEY`: a free key from rebrickable.com → Settings → API, used for
     LEGO set lookups.
3. Make sure the database folder (`BRICKSCAN_DB_PATH`) is writable by PHP. The database creates and upgrades itself on the
   first request.
4. Upload the folder anywhere on your host (every URL is relative), or run it locally:

   ```bash
   php -S localhost:8000
   ```

   The PHP built-in server ignores `.htaccess`, so use it only for local testing.

## Layout

| Path | Role |
|---|---|
| `index.php` | Page shell |
| `api/` | JSON endpoints, one file per area (`auth`, `library`, `session`, `scan_handler`) |
| `src/` | Accounts, Google ID-token check, lookups, inventory repository, database |
| `assets/` | Plain CSS and JS (Alpine.js from a CDN) |
| `data/` | `schema.sql`; the SQLite database is created here at runtime |
| `landing/` | Static landing page for thethingcollector.com |

## License

Copyright (C) 2026 Thing Collector contributors.

Thing Collector is free software: you can redistribute it and/or modify it under the terms
of the GNU Affero General Public License as published by the Free Software Foundation,
either version 3 of the License, or (at your option) any later version. See [LICENSE](LICENSE).

In short: self-hosting it for yourself, your family or your team needs nothing extra. If you
run a modified version that other people use over a network, you must offer them its source.
