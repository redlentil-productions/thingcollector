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
   - `TC_GOOGLE_CLIENT_ID`: a Google OAuth **Web application** client ID. In Google
     Cloud Console, add your site's exact origin (for local testing `http://localhost:8000`
     and `http://localhost`) under *Authorized JavaScript origins*. No client secret is needed.
     If the consent screen is in *Testing*, add yourself under *Test users*.
   - `TC_ALLOWED_EMAILS`: the Google addresses that may sign in (your own first).
   - `TC_REBRICKABLE_KEY`: a free key from rebrickable.com → Settings → API, used for
     LEGO set lookups.
3. Make sure the database folder (`TC_DB_PATH`) is writable by PHP. The database creates itself
   on the first request.
4. Upload the folder anywhere on your host (every URL is relative), or run it locally:

   ```bash
   php -S localhost:8000
   ```

   The PHP built-in server ignores `.htaccess`, so use it only for local testing.

## One kind at a time

`your-site/vinyl`, `/cds`, `/lego`, `/books` (any kind's name) open the same app showing
only collections of that kind, with *New collection* set to it. Handy as a bookmark or
home-screen icon for one collection. The root `.htaccess` maps these addresses, so they
need Apache or LiteSpeed; with the PHP built-in server use `index.php?view=vinyl`.

## Reading labels from photos

Paint collections offer **Read label from photo**: take a picture of the can's label and the
card fills itself in (color, color ID, sheen, base, tint formula, can size and the label's
barcode). When the label has a dab of the mixed paint on it, the card also gets an approximate
**swatch**: the reader points at the dab and at blank label paper, and the server measures
those pixels, using the paper to correct for the room's lighting (PHP's GD extension;
without it there's no swatch). It's for recognizing a can, not for matching paint. Swatches
and every other field can be corrected on the card.

The photo is read by the Claude API, which costs a few cents a photo. Who pays, in order:

1. **The person's own key.** Anyone can save their own Anthropic API key in *Account*;
   Anthropic bills them directly and the site charges nothing. Needs `TC_SECRET_KEY` (keys are
   stored encrypted with it; see `config.sample.php` for how to make one, and never change it).
   Each key is checked with Anthropic before it's saved.
2. **The site's key** (`TC_ANTHROPIC_KEY`):
   - `TC_PHOTO_BILLING` off (a private copy): free for everyone who can sign in, up to
     `TC_PHOTO_READS_PER_DAY` photos each (50 unless set; 0 = no cap).
   - `TC_PHOTO_BILLING` on (a public site): paid from each person's photo credit, at what the
     API charged plus `TC_PHOTO_MARKUP` (40%). A photo that comes back unreadable is free.
     Admins (`TC_ADMIN_EMAILS`) read free, and add credit to anyone's account from *Account*.
     Buying credit isn't built yet.

Every photo is logged with its token counts and cost (`credit_ledger`), and people see their
own history in *Account*. Costs come from a price table in `src/PhotoBilling.php`; update it,
or set `TC_MODEL_PRICES`, when Anthropic's prices change. `TC_PHOTO_MODEL` picks the model
(default `claude-opus-5-5`).

The phone shrinks each photo to about 1.5 megapixels before sending it. Other kinds can opt in
with `photo_read` (see `kinds/README.md`).

### Keeping photos on cards

Beside the photo button is **Keep photos on the card**, on unless the person turns it off (the
choice is remembered on that device). With it on, the photos read are saved with the card: the
first becomes its cover in lists and on the card, and all of them show on the card, where anyone
who can edit it can remove one. With it off, only what was read is kept, as before.

- Only photos that passed the content check (below) are kept. A blocked photo is never written
  to disk.
- Every kept photo is re-encoded with PHP's GD extension (needed for keeping; without it the
  checkbox doesn't appear). That strips anything hidden in the file, such as GPS location and
  camera details, and caps it at 1568 px, plus a 480 px copy for lists.
- Files go in a `photos` folder beside the database (`TC_DB_PATH`), so outside the web root on a
  normal install. The folder also gets an `.htaccess` that refuses direct requests.
  `api/photo.php` serves each photo only to people who can see its card: people in its
  collection, and people its location is shared with. Anyone else gets "not found".
- Each person may keep `TC_PHOTO_STORAGE_MB` of photos (200 unless set; 0 = no cap), counted
  against whoever took them. A kept photo is usually 0.2-0.4 MB. Past the limit, the photos are
  still read but not kept, and the person is told.
- Removing a card, a batch, a collection or an account deletes its photos. Photos taken by
  someone in a collection shared with them stay with that collection if they delete their
  account, like the cards they added. The data download includes every kept photo, in a
  `photos/` folder per collection.

Back up the `photos` folder along with the database. The database's own upgrade backups don't
include it.

### Identifying things from photos

*Anything else* collections (the ones people name themselves: guitars, cameras, watches...) offer
**Identify from photos** instead: up to four photos of one thing, read together. The card gets a
name, maker and year, and what the photos show goes in its notes, one fact per line (for a guitar:
finish, pickups, serial number, country of manufacture). The reader may recognize a model from its
design when the name isn't printed; the batch row then says it's a likely match or a guess, so
people check before adding. A close-up of a label, model plate or serial number helps most. It
costs about as much per photo as reading a label, so four photos cost roughly four times one.

### What can't be collected

Thing Collector is for a general audience, so every photo read (label or identify) is checked in
the same request, at no extra cost, against `LabelReader::BLOCKED`: weapons (including realistic
replicas), nudity and sexual content, drugs and paraphernalia, hate symbols, graphic violence and
human remains, ivory and other protected-animal parts, photos of people rather than things, and
personal documents (IDs, bank cards). The collection's name is judged with the photos.

A blocked photo isn't read, isn't charged, and nothing from it is kept. It's noted in the
person's photo history ("Blocked (weapons)") and in the PHP error log with their user id. After
`TC_PHOTO_BLOCKS_PER_DAY` blocked photos (3 unless set) photo reading pauses for them until the
next day (UTC), whoever's key would pay. The checker can be wrong both ways: it's a filter on photo
reading, not a review of what people type by hand.

## Opening it to anyone

By default only the addresses in `TC_ALLOWED_EMAILS` (and people they share a collection
with) can sign in. To let any Google account in, as thingcollector.app does:

- Set `TC_ALLOW_ANY_GOOGLE_ACCOUNT` to `true`. New people start on an empty *Your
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
`php tests/photo_test.php` checks label reading against a local stand-in for the Claude API.
`php tests/billing_test.php` checks who pays for photos, credit, and how own keys are stored.

## Layout

| Path | Role |
|---|---|
| `index.php` | Page shell |
| `api/` | JSON endpoints, one file per area (`auth`, `library`, `session`, `scan_handler`) |
| `kinds/` | One definition per kind of thing (LEGO, books, music, paint, hand-filled); see `kinds/README.md` |
| `src/` | Accounts, Google ID-token check, catalog repository, database; lookup sources in `src/Sources/` |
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
