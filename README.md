# Thing Collector

A card catalog for everything you collect. Scan a barcode and the details fill in.
Each collection is a **drawer** with its own kind of **cards**: books, LEGO, wine,
records, games, anything.

Free and open source. It runs on ordinary shared web hosting: PHP + SQLite, no Docker,
no build step. Works on phone, tablet or laptop. A hosted version will run at
[thingcollector.app](https://thingcollector.app); anyone can self-host the same code.

> **Status: early.** Thing Collector grows out of BrickScanner, a LEGO inventory app. The
> catalog can hold any kind of thing: LEGO sets are looked up, and anything else can be
> filled in by hand. Books are looked up by ISBN on Open Library, CDs by barcode on
> MusicBrainz.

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
   - A way to sign in: Google, email links (see [Signing in by email](#signing-in-by-email)), or both.
   - `TC_GOOGLE_CLIENT_ID`: a Google OAuth **Web application** client ID. In Google
     Cloud Console, add your site's exact origin (for local testing `http://localhost:8000`
     and `http://localhost`) under *Authorized JavaScript origins*. No client secret is needed.
     If the consent screen is in *Testing*, add yourself under *Test users*.
   - `TC_ALLOWED_EMAILS`: the addresses that may sign in (your own first).
   - `TC_REBRICKABLE_KEY`: a free key from rebrickable.com → Settings → API, used for
     LEGO set lookups.
3. Make sure the database folder (`TC_DB_PATH`) is writable by PHP. The database creates itself
   on the first request.
4. Upload the folder anywhere on your host (every URL is relative), or run it locally:

   ```bash
   php -S localhost:8000
   ```

   The PHP built-in server ignores `.htaccess`, so use it only for local testing.

## Signing in by email

People without a Google account (or who'd rather not use it) can sign in with a link sent
to their address. Set `TC_EMAIL_SIGNIN` to `true`, `TC_SITE_URL` to the site's address and
`TC_MAIL_FROM` to a real mailbox on your domain. Leave `TC_GOOGLE_CLIENT_ID` blank to offer
email links only.

- **Sending.** `TC_MAIL_TRANSPORT` `'mail'` uses PHP's `mail()`, which most shared hosts
  provide. `'smtp'` signs in to a mailbox instead (`TC_SMTP_*`; on Hostinger,
  `smtp.hostinger.com`, port 465, `ssl`), and its emails are less likely to land in spam.
  Either way, set up SPF and DKIM for your domain in the host's email settings. For local
  testing, `'log'` writes each email, link included, to the PHP error log (the terminal
  running `php -S`).
- **Who gets a link.** The same people as with Google: `TC_ALLOWED_EMAILS`, anyone a
  collection is shared with, and anyone who has signed in before. `TC_ALLOW_ANY_EMAIL`
  opens it to every address. The form answers the same way for every address, so it can't
  be used to find out who uses the app; addresses that may not sign in get no email.
- **The link** works once, for `TC_EMAIL_LINK_MINUTES` (15). Opening it shows a *Sign in*
  button rather than signing in straight away, so mail scanners that open links don't use it
  up. Each address can be sent 5 links an hour, each IP address 20, and the whole site
  `TC_EMAIL_LINKS_PER_HOUR` (100).
- **One account.** Someone who signs in with Google and with an email link using the same
  address reaches the same collections.

## One kind at a time

`your-site/vinyl`, `/cds`, `/lego`, `/books` (any kind's name) open the same app showing
only collections of that kind, with *New collection* set to it. Handy as a bookmark or
home-screen icon for one collection. The root `.htaccess` maps these addresses, so they
need Apache or LiteSpeed; with the PHP built-in server use `index.php?view=vinyl`.

## Opening it to anyone

By default only the addresses in `TC_ALLOWED_EMAILS` (and people they share a collection
with) can sign in. To let anyone in, as thingcollector.app does:

- Set `TC_ALLOW_ANY_GOOGLE_ACCOUNT` to `true` (any Google account) and, with email
  sign-in on, `TC_ALLOW_ANY_EMAIL` to `true` (any address). New people start on an empty *Your
  collections* screen and pick a kind for their first collection.
- Check `TC_LOOKUPS_PER_MINUTE` and `TC_LOOKUPS_PER_DAY` (60 and 1000 unless set). They cap
  how many outside lookups each person makes, so one account can't use up a free tier
  everyone shares (UPCitemdb's free tier allows about 100 a day for the whole site).
  Things already looked up come from the cache and don't count.
- Publish the Google consent screen (Google Auth Platform → Audience → *Publish app*) and give
  it your privacy page, `https://your-site/privacy.php`. Edit `privacy.php` if your copy
  is run differently (another host, other services).
- Everyone can download all their data as a ZIP and delete their account from *Your
  collections*. The ZIP needs PHP's `zip` extension.

## Upgrading

Upload the new version over the old one. On the first request afterwards, the app upgrades
the database by itself, in one transaction: it either finishes or changes nothing. Before an
upgrade it writes a full copy of the database next to it, for example
`bricks.v2-backup-20261128-153000.db`. Keep your own backup as well, and delete old copies
once you are happy.

Databases from BrickScanner upgrade the same way, and settings files that still use
`BRICKSCAN_` names keep working.

## Tests

```bash
php tests/migration_test.php
```

checks the database upgrade on sample data in a temporary folder. Give it the path of a
database to also upgrade a copy of that one; the original is only read.
`php tests/kinds_test.php` checks every kind definition in `kinds/`.
`php tests/isbn_test.php` checks ISBN handling.
`php tests/music_test.php` checks how CDs are read and chosen, from saved MusicBrainz answers.
`php tests/email_signin_test.php` checks sign-in links, their limits and how accounts are matched.

## Layout

| Path | Role |
|---|---|
| `index.php` | Page shell |
| `api/` | JSON endpoints, one file per area (`auth`, `library`, `session`, `scan_handler`) |
| `kinds/` | One definition per kind of thing (LEGO, hand-filled); see `kinds/README.md` |
| `src/` | Accounts, Google ID-token check, email sign-in links and mail, catalog repository, database; lookup sources in `src/Sources/` |
| `assets/` | Plain CSS and JS (Alpine.js from a CDN) |
| `data/` | `schema.sql`; with `config.php` in the app folder, the database is created here too |
| `tests/` | Upgrade test (blocked from the web, left out of release archives) |
| `landing/` | Static landing page for thethingcollector.com |

## License

Copyright (C) 2026 Thing Collector contributors.

Thing Collector is free software: you can redistribute it and/or modify it under the terms
of the GNU Affero General Public License as published by the Free Software Foundation,
either version 3 of the License, or (at your option) any later version. See [LICENSE](LICENSE).

In short: self-hosting it for yourself, your family or your team needs nothing extra. If you
run a modified version that other people use over a network, you must offer them its source.
