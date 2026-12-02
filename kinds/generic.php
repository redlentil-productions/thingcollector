<?php
/**
 * Anything else: cards you fill in by hand. No lookups; a scanned barcode is
 * kept on the card. The format of this file is described in kinds/README.md.
 */
return [
    'kind' => 'generic',
    'name' => 'Anything else',
    'blurb' => 'Anything else, filled in by hand.',
    'source' => null,
    'manual' => true,
    'named' => true, // "Anything else" says nothing, so these collections get their own name

    // "Identify from photos" (needs TC_ANTHROPIC_KEY; see src/LabelReader.php): up to four
    // photos of the thing itself, from different sides. What it shows goes in the card's notes.
    'photo_read' => true,
    'photo_identify' => true,
    'photo_hint' => 'Anything a person might collect: instruments, cameras, watches, toys, pottery, coins and so on. '
        . 'A close-up of a maker\'s label, model plate or serial number is often among the photos.',
    'photo_hints' => [
        'title' => 'What it is, as specifically as you can tell, e.g. "Gibson Les Paul Standard" or "Canon AE-1 Program"',
        'creator' => 'The maker or brand',
        'year' => 'The year it was made, only if printed or decodable from a serial number you can read',
    ],

    'words' => [
        'one' => 'thing',
        'many' => 'things',
        'copies' => 'copies',
        'identifier' => null,
        'title' => 'Name',
        'creator' => 'Maker',
        'scan_hint' => 'Scan a barcode, or add things by hand below.',
        'manual_hint' => 'Add something by hand.',
        'name_placeholder' => 'Name',
        'needs_identifier' => 'need a name',
        'empty_batch' => 'Nothing added yet. New things wait here until you add them to the inventory, so mistakes are easy to undo.',
        'search' => 'Search name, maker, notes',
        'location_hint' => 'Locations group things by room, shelf, box or person.',
        'share_hint' => 'Everyone listed can add, edit and remove things. They sign in with the Google account for that email address.',
        'camera_denied' => 'Camera permission was denied. Allow it in your browser settings, or add things by hand below.',
        'unreadable' => 'Couldn\'t read that as a barcode.',
        'no_lookup' => 'Give it a name to keep it. The barcode is kept with it.',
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
