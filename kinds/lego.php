<?php
/**
 * LEGO sets. Looked up by set number on Rebrickable; box barcodes go through
 * UPCitemdb's retail listings first (see src/Sources/LegoSource.php).
 * The format of this file is described in kinds/README.md.
 */
return [
    'kind' => 'lego',
    'name' => 'LEGO',
    'blurb' => 'Box barcodes or set numbers, matched with Rebrickable.',
    'source' => 'lego',
    'manual' => false,
    'display_id' => 'strip_variant', // 75347-1 is shown as 75347
    'year_min' => 1949,

    'words' => [
        'one' => 'set',
        'many' => 'sets',
        'copies' => 'boxes',
        'identifier' => 'Set number',
        'title' => 'Name',
        'creator' => null,
        'scan_hint' => 'Point the camera at the barcode on the bottom or side of the box.',
        'type_placeholder' => 'Type a set number (e.g. 6086) or barcode',
        'type_label' => 'Set number or barcode',
        'type_hint' => 'Older boxes without barcodes: type the set number printed on the box or instructions.',
        'import' => 'Paste or upload a list of set numbers',
        'import_hint' => 'One set per line. Anything after the number is ignored, and a number listed twice counts as two copies.',
        'import_example' => "31159  Wild Animals: Surprising Spider\n76323\n10325-1",
        'fix_placeholder' => 'Set number',
        'name_placeholder' => 'Set name',
        'needs_identifier' => 'need a set number',
        'wrong_match' => 'Wrong set?',
        'bad_identifier' => 'Enter a set number like 75347 or 6876-1.',
        'not_in_source' => 'Set {id} isn\'t in Rebrickable. Add a name to keep it anyway.',
        'empty_batch' => 'Nothing scanned yet. Scanned sets wait here until you add them to the inventory, so mistakes are easy to undo.',
        'search' => 'Search name, number, theme, notes',
        'location_hint' => 'Locations group sets by room, bin, shelf or person, e.g. “Elliott’s room” or “Basement bin 3”.',
        'share_hint' => 'Everyone listed can scan, edit and remove sets. They sign in with the Google account for that email address.',
        'camera_denied' => 'Camera permission was denied. Allow it in your browser settings, or type set numbers below.',
        'unreadable' => 'Couldn\'t read that as a box barcode or a set number.',
        'merged' => 'That set is already in this batch, so the two were combined. Use + if it’s a second box.',
    ],

    'fields' => [
        ['key' => 'theme', 'label' => 'Theme', 'filter' => true, 'filter_all' => 'All themes',
         'sort' => 'asc', 'sort_label' => 'Theme', 'card' => true, 'path' => true],
        ['key' => 'subtheme', 'label' => 'Subtheme', 'path' => true],
        ['key' => 'num_parts', 'label' => 'Pieces', 'type' => 'int', 'sort' => 'desc', 'sort_label' => 'Pieces (most)',
         'total' => 'pieces', 'unit' => 'pieces', 'unit_short' => 'pcs'],
    ],
    'sorts' => ['recent', 'number', 'name', 'theme', 'year', 'num_parts'],

    'conditions' => [
        '' => '—',
        'sealed' => 'Sealed / new in box',
        'built' => 'Built',
        'in_bin' => 'Taken apart, all together',
        'partial' => 'Partly complete',
        'missing' => 'Can’t find it',
    ],

    'links' => [
        ['label' => 'Rebrickable', 'url' => 'https://rebrickable.com/sets/{identifier}/'],
        ['label' => 'Brickset', 'url' => 'https://brickset.com/sets/{identifier}'],
        ['label' => 'Instructions', 'url' => 'https://www.lego.com/en-us/service/building-instructions/{display_id}'],
    ],
];
