<?php
/**
 * Anything else: cards you fill in by hand. No lookups; a scanned barcode is
 * kept on the card. The format of this file is described in kinds/README.md.
 */
return [
    'kind' => 'generic',
    'name' => 'Anything else',
    'blurb' => 'Plain cards you fill in yourself.',
    'source' => null,
    'manual' => true,

    'words' => [
        'one' => 'thing',
        'many' => 'things',
        'copies' => 'copies',
        'identifier' => null,
        'title' => 'Name',
        'creator' => 'Maker',
        'scan_hint' => 'Scan a barcode, or add a card by hand below.',
        'manual_hint' => 'Add a card by hand.',
        'name_placeholder' => 'Name',
        'needs_identifier' => 'need a name',
        'empty_batch' => 'Nothing added yet. New cards wait here until you add them to the catalog, so mistakes are easy to undo.',
        'search' => 'Search name, maker, notes',
        'location_hint' => 'Locations group things by room, shelf, box or person.',
        'share_hint' => 'Everyone listed can add, edit and remove things. They sign in with the Google account for that email address.',
        'camera_denied' => 'Camera permission was denied. Allow it in your browser settings, or add cards by hand below.',
        'unreadable' => 'Couldn\'t read that as a barcode.',
        'no_lookup' => 'Give it a name to keep it. The barcode is saved on the card.',
        'merged' => 'That is already in this batch, so the two were combined.',
    ],

    'fields' => [],

    'conditions' => [
        '' => '—',
        'new' => 'New',
        'good' => 'Good',
        'worn' => 'Worn',
        'damaged' => 'Damaged',
        'missing' => 'Can’t find it',
    ],

    'links' => [],
];
