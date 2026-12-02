# Kinds

Each file here defines one kind of thing a collection can hold. A definition is plain
data: it names the kind, the words the app uses for it, the fields on its cards, its
condition values and its links. Only looking things up needs code, in `src/Sources/`.

Check your definition with:

```bash
php tests/kinds_test.php
```

## Example

```php
<?php
return [
    'kind'   => 'boardgames',          // lower-case; the file must be boardgames.php
    'name'   => 'Board games',         // shown when starting a new collection
    'blurb'  => 'Filled in by hand.',
    'source' => null,                  // a lookup source in src/Sources/, or null
    'manual' => true,                  // cards can be filled in by hand
    'words'  => ['one' => 'game', 'many' => 'games', 'copies' => 'copies',
                 'title' => 'Name', 'creator' => 'Designer'],
    'fields' => [
        ['key' => 'players', 'label' => 'Players'],
        ['key' => 'publisher', 'label' => 'Publisher', 'filter' => true, 'filter_all' => 'All publishers',
         'sort' => 'asc', 'card' => true],
    ],
    'conditions' => ['' => '—', 'new' => 'New', 'complete' => 'Complete', 'missing_pieces' => 'Missing pieces'],
    'links'  => [],
];
```

## Keys

| Key | Meaning |
|---|---|
| `kind` | Stored with every collection and card. Never rename it once used. |
| `name` | What people pick when they start a collection, and what its collections are called. |
| `named` | Optional. `true` asks for a name when a collection of this kind is started, and lets its owner rename it (generic uses this). Otherwise collections take the kind's `name`. |
| `blurb` | Optional. One sentence under the name when choosing a kind, e.g. "Looked up by ISBN from Open Library." |
| `source` | Lookup source: `lego`, `books`, `music` (MusicBrainz), or `null` for none. `cds` is the older name for `music`. |
| `music_format` | With `source => 'music'`: `CD`, `Vinyl` or `Cassette`, the format chosen when a barcode or album has several releases. |
| `manual` | `true` lets people type cards in by hand. Required when there's no source. |
| `text_search` | `true` makes typed words (not a code) search the source by name and offer matches to pick. Needs a source that can search; only `music` can so far. |
| `scan_codes` | Optional, kinds without a source only. Store-label formats the camera also reads, from `code_128` and `code_39`, e.g. the tint label on a paint can. The code is kept on the card, never looked up. Retail barcodes (EAN/UPC) and QR codes are always read. |
| `photo_read` | Optional, kinds filled in by hand only. `true` offers "Read label from photo": a photo is read by the Claude API into a card's title, creator, year, label barcode and fields (see `src/LabelReader.php`). Shown only when the site sets `TC_ANTHROPIC_KEY`. |
| `photo_first` | With `photo_read`: the photo is the main way to add this kind, so "Read label from photo" replaces "Start camera" when it's available (barcode scanning stays as a link). For things whose barcodes don't identify them, like paint. |
| `photo_identify` | With `photo_read`: the photos show the thing itself, not a label. Up to four are read together; the reader may recognize a model from its design, and what it sees becomes the card's notes. The button says "Identify from photos". Generic uses this. |
| `photo_hint` | With `photo_read`: one or two sentences telling the reader what the photo usually shows. |
| `photo_hints` | With `photo_read`: what to look for in `title`, `creator` and `year`, e.g. `['creator' => 'The paint brand, or the store if no brand is shown']`. |
| `display_id` | `as_is` (default), `strip_variant` to show `75347-1` as `75347`, or `hidden` for long codes nobody reads. |
| `year_min` | Earliest year accepted when typing a year (default 1000). |
| `words` | The kind's wording. `one` and `many` are required; everything else has a default. See `lego.php` for the full list. `identifier` (e.g. "Set number") is needed when there's a source; `creator` (e.g. "Artist") adds a maker column. |
| `fields` | Kind-specific card fields, stored in each card's `details`. |
| `sorts` | Optional order of the sort menu: `recent`, `number`, `name`, `year` and field keys. |
| `conditions` | Allowed condition values and their labels; must include `''` (not set). |
| `links` | Outside pages for a card; `{identifier}` and `{display_id}` are filled in. https only. |

Each field can have:

| Key | Meaning |
|---|---|
| `key`, `label` | Required. `key` is lower-case letters, digits and `_`. |
| `type` | `text` (default), `int`, or `color` (`#rrggbb`, shown as a swatch). With `photo_read`, a color isn't read as text: it's measured from the photo's pixels where the field's `hint` says to look (see `src/Swatch.php`). |
| `filter`, `filter_all` | Offer a filter menu for this field, with the "all" label. |
| `sort`, `sort_label` | `asc` or `desc` to offer it as a sort. |
| `total` | For `int` fields: add it up in the totals bar, with this label (LEGO: pieces). |
| `card` | Show it on the inventory card. |
| `path` | Show it in the "A › B" line (LEGO: theme › subtheme). |
| `unit`, `unit_short` | Show it as "625 pieces" / "625 pcs". |
| `hint` | For `photo_read`: what this field looks like on a label, e.g. `'The sheen name alone, e.g. "Eggshell"'`. Not shown in the app. |
