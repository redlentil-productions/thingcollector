<?php
/**
 * CDs. Looked up by barcode, or searched by album, on MusicBrainz (see src/Sources/MusicSource.php).
 * The format of this file is described in kinds/README.md.
 */
return [
    'kind' => 'cds',
    'name' => 'CDs',
    'blurb' => 'Disc barcodes or album names, matched with MusicBrainz.',
    'source' => 'music',
    'music_format' => 'CD',         // the format chosen when a barcode or album has several
    'manual' => true,               // CDs MusicBrainz doesn't know, or with no barcode
    'text_search' => true,          // typed words search albums by title and artist
    'display_id' => 'hidden',       // the release ID is a long code; cards show label and catalog number
    'year_min' => 1982,

    'words' => [
        'one' => 'CD',
        'many' => 'CDs',
        'copies' => 'copies',
        'identifier' => 'MusicBrainz release ID',
        'title' => 'Album',
        'creator' => 'Artist',
        'scan_hint' => 'Point the camera at the barcode on the back of the case.',
        'type_placeholder' => 'Type the barcode, or search by album or artist',
        'type_label' => 'Barcode, album or artist',
        'type_hint' => null,
        'manual_hint' => 'No barcode, or MusicBrainz doesn’t know it? Add the CD by hand.',
        'import' => null,
        'fix_placeholder' => 'MusicBrainz release link',
        'name_placeholder' => 'Album',
        'needs_identifier' => 'not found',
        'wrong_match' => 'Wrong release?',
        'bad_identifier' => 'Paste a MusicBrainz release link, like https://musicbrainz.org/release/….',
        'not_in_source' => 'MusicBrainz has no release with that ID. Add the album name to keep it anyway.',
        'empty_batch' => 'Nothing scanned yet. Scanned CDs wait here until you add them to the inventory, so mistakes are easy to undo.',
        'search' => 'Search album, artist, label, catalog number, notes',
        'location_hint' => 'Locations group CDs by room, shelf, box or person.',
        'share_hint' => 'Everyone listed can scan, edit and remove CDs. They sign in with the Google account for that email address.',
        'camera_denied' => 'Camera permission was denied. Allow it in your browser settings, or type barcodes below.',
        'unreadable' => 'Couldn\'t read that as a barcode or a MusicBrainz release.',
        'search_none' => 'MusicBrainz found no albums matching that. Try fewer words, or add the CD by hand below.',
        'no_lookup' => 'Give it an album name to keep it.',
        'merged' => 'That CD is already in this batch, so the two were combined. Use + if it’s a second copy.',
    ],

    'fields' => [
        ['key' => 'label', 'label' => 'Label', 'filter' => true, 'filter_all' => 'All labels',
         'sort' => 'asc', 'sort_label' => 'Label', 'card' => true],
        ['key' => 'catalog_no', 'label' => 'Catalog number', 'card' => true],
        ['key' => 'country', 'label' => 'Country'],
        ['key' => 'format', 'label' => 'Format'],
        ['key' => 'discs', 'label' => 'Discs', 'type' => 'int'],
        ['key' => 'tracks', 'label' => 'Tracks', 'type' => 'int', 'sort' => 'desc', 'sort_label' => 'Tracks (most)',
         'total' => 'tracks', 'unit' => 'tracks', 'unit_short' => 'tracks'],
    ],
    'sorts' => ['recent', 'name', 'year', 'label', 'tracks'],

    'conditions' => [
        '' => '—',
        'sealed' => 'Sealed',
        'mint' => 'Mint',
        'good' => 'Good',
        'scratched' => 'Scratched',
        'case_damaged' => 'Case damaged',
        'missing' => 'Can’t find it',
    ],

    'links' => [
        ['label' => 'MusicBrainz', 'url' => 'https://musicbrainz.org/release/{identifier}'],
    ],
];
