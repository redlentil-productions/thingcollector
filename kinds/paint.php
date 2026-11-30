<?php
/**
 * Paint: leftover cans and samples, so the same color can be bought again.
 * Filled in by hand. Store-tinted paint carries the store's own label barcode
 * (Code 128, an order number rather than a product code); it is scanned and kept
 * on the card, never looked up. The format of this file is described in kinds/README.md.
 */
return [
    'kind' => 'paint',
    'name' => 'Paint',
    'blurb' => 'Colors, sheens and tint formulas, filled in by hand.',
    'source' => null,
    'manual' => true,
    'scan_codes' => ['code_128', 'code_39'], // store-printed tint labels

    'words' => [
        'one' => 'paint',
        'many' => 'paints',
        'copies' => 'cans',
        'identifier' => null,
        'title' => 'Color',
        'creator' => 'Brand or store',
        'scan_hint' => 'Scan the barcode on the lid label, or add the paint by hand below.',
        'type_placeholder' => 'Type the label barcode',
        'type_label' => 'Label barcode',
        'manual_hint' => 'Add a paint by hand. The color name or ID and the tint formula are on the lid label.',
        'name_placeholder' => 'Color name or ID',
        'needs_identifier' => 'need a color',
        'empty_batch' => 'Nothing added yet. New paints wait here until you add them to the inventory, so mistakes are easy to undo.',
        'search' => 'Search color, brand, room, notes',
        'location_hint' => 'Locations group paint by garage shelf, basement or closet.',
        'share_hint' => 'Everyone listed can add, edit and remove paints. They sign in with the Google account for that email address.',
        'camera_denied' => 'Camera permission was denied. Allow it in your browser settings, or add paints by hand below.',
        'unreadable' => 'Couldn\'t read that as a label barcode.',
        'no_lookup' => 'Give it a color name or ID to keep it. The label barcode is kept with it.',
        'merged' => 'That label is already in this batch, so the two were combined. Use + for another can.',
    ],

    'fields' => [
        ['key' => 'color_id', 'label' => 'Color ID', 'card' => true],
        ['key' => 'sheen', 'label' => 'Sheen', 'filter' => true, 'filter_all' => 'All sheens',
         'sort' => 'asc', 'card' => true],
        ['key' => 'used_in', 'label' => 'Used in', 'filter' => true, 'filter_all' => 'All rooms',
         'sort' => 'asc', 'sort_label' => 'Room', 'card' => true],
        ['key' => 'product', 'label' => 'Product line'],
        ['key' => 'base', 'label' => 'Base'],
        ['key' => 'formula', 'label' => 'Tint formula'],
        ['key' => 'size', 'label' => 'Can size', 'filter' => true, 'filter_all' => 'All sizes'],
    ],
    'sorts' => ['recent', 'name', 'used_in', 'sheen', 'year'],

    'conditions' => [
        '' => '—',
        'full' => 'Full',
        'part' => 'Part used',
        'low' => 'Nearly empty',
        'dried' => 'Dried out',
        'missing' => 'Can’t find it',
    ],

    'links' => [],
];
