<?php
/**
 * Vinyl records (LPs, EPs, singles). Looked up by barcode, or searched by album, on
 * MusicBrainz (see src/Sources/MusicSource.php). Older records have no barcode: search
 * for them, or add them by hand.
 * The format of this file is described in kinds/README.md.
 */
return [
    'kind' => 'vinyl',
    'name' => 'Vinyl',
    'blurb' => 'Record barcodes or album names, matched with MusicBrainz.',
    'source' => 'music',
    'music_format' => 'Vinyl',      // the format chosen when a barcode or album has several
    'manual' => true,               // records MusicBrainz doesn't know
    'text_search' => true,          // typed words search albums by title and artist
    'display_id' => 'hidden',       // the release ID is a long code; cards show label and catalog number
    'year_min' => 1948,

    'words' => [
        'one' => 'record',
        'many' => 'records',
        'copies' => 'copies',
        'identifier' => 'MusicBrainz release ID',
        'title' => 'Album',
        'creator' => 'Artist',
        'scan_hint' => 'Point the camera at the barcode on the back of the sleeve. Older records have none: search by album instead.',
        'type_placeholder' => 'Type the barcode, or search by album or artist',
        'type_label' => 'Barcode, album or artist',
        'type_hint' => null,
        'manual_hint' => 'Not on MusicBrainz? Add the record by hand.',
        'import' => null,
        'fix_placeholder' => 'MusicBrainz release link',
        'name_placeholder' => 'Album',
        'needs_identifier' => 'not found',
        'wrong_match' => 'Wrong release?',
        'bad_identifier' => 'Paste a MusicBrainz release link, like https://musicbrainz.org/release/….',
        'not_in_source' => 'MusicBrainz has no release with that ID. Add the album name to keep it anyway.',
        'empty_batch' => 'Nothing scanned yet. Records wait here until you add them to the inventory, so mistakes are easy to undo.',
        'search' => 'Search album, artist, label, catalog number, notes',
        'location_hint' => 'Locations group records by room, shelf, crate or person.',
        'share_hint' => 'Everyone listed can scan, edit and remove records. They sign in with the Google account for that email address.',
        'camera_denied' => 'Camera permission was denied. Allow it in your browser settings, or type barcodes below.',
        'unreadable' => 'Couldn\'t read that as a barcode or a MusicBrainz release.',
        'search_none' => 'MusicBrainz found no albums matching that. Try fewer words, or add the record by hand below.',
        'no_lookup' => 'Give it an album name to keep it.',
        'merged' => 'That record is already in this batch, so the two were combined. Use + if it’s a second copy.',
    ],

    'fields' => [
        ['key' => 'label', 'label' => 'Label', 'filter' => true, 'filter_all' => 'All labels',
         'sort' => 'asc', 'sort_label' => 'Label', 'card' => true],
        ['key' => 'catalog_no', 'label' => 'Catalog number', 'card' => true],
        ['key' => 'format', 'label' => 'Format', 'card' => true],
        ['key' => 'country', 'label' => 'Country'],
        ['key' => 'discs', 'label' => 'Discs', 'type' => 'int'],
        ['key' => 'tracks', 'label' => 'Tracks', 'type' => 'int', 'sort' => 'desc', 'sort_label' => 'Tracks (most)',
         'total' => 'tracks', 'unit' => 'tracks', 'unit_short' => 'tracks'],
    ],
    'sorts' => ['recent', 'name', 'year', 'label', 'tracks'],

    // The usual record-collector grades, for the vinyl (sleeve notes can go in Notes).
    'conditions' => [
        '' => '—',
        'sealed' => 'Sealed',
        'mint' => 'Mint (M)',
        'near_mint' => 'Near mint (NM)',
        'vg_plus' => 'Very good plus (VG+)',
        'vg' => 'Very good (VG)',
        'good' => 'Good (G)',
        'poor' => 'Poor (P)',
        'missing' => 'Can’t find it',
    ],

    'links' => [
        ['label' => 'MusicBrainz', 'url' => 'https://musicbrainz.org/release/{identifier}'],
    ],
];
