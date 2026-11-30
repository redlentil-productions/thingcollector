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

    // "Read label from photo" (needs TC_ANTHROPIC_KEY; see src/LabelReader.php).
    'photo_read' => true,
    // Store label barcodes are only order numbers, so the photo, not the camera, is the
    // main way to add paint: it replaces Start camera when photo reading is available.
    'photo_first' => true,
    'photo_hint' => 'Usually the label on the lid or side of a paint can: either a store tint label '
        . '(base, product, sheen, color, colorant formula, barcode) or the maker\'s printed label.',
    'photo_hints' => [
        'title' => 'The color\'s name, e.g. "Agreeable Gray". A store color match may have no real name: '
            . 'then use its color line as printed, e.g. "Custom Color Match 2"',
        'creator' => 'The paint brand, or the store if no brand is shown',
        'year' => 'Only a year the label shows as the date it was mixed or bought',
    ],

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
        // 'hint' tells the photo reader what to look for; it isn't shown in the app.
        ['key' => 'color_id', 'label' => 'Color ID', 'card' => true,
         'hint' => 'The color number or ID, complete, e.g. "SW 7029" or "CMC26-944557"'],
        // Measured from the photo (a dab of the paint on the label), not read: see src/Swatch.php.
        ['key' => 'swatch', 'label' => 'Swatch', 'type' => 'color',
         'hint' => 'A dab, stripe or printed chip of the actual paint color on the label or lid'],
        ['key' => 'sheen', 'label' => 'Sheen', 'filter' => true, 'filter_all' => 'All sheens',
         'sort' => 'asc', 'card' => true,
         'hint' => 'The sheen name alone in title case, e.g. "Eggshell" for "EGGSHELL, LOW LUSTER"'],
        ['key' => 'used_in', 'label' => 'Used in', 'filter' => true, 'filter_all' => 'All rooms',
         'sort' => 'asc', 'sort_label' => 'Room', 'card' => true,
         'hint' => 'A room or surface, only if written on the can, e.g. "Kitchen walls"'],
        ['key' => 'product', 'label' => 'Product line',
         'hint' => 'The paint product as printed, e.g. "Color Sample Eggshell"'],
        ['key' => 'base', 'label' => 'Base', 'hint' => 'The base number or name, e.g. "B3203" or "Deep base"'],
        ['key' => 'formula', 'label' => 'Tint formula',
         'hint' => 'Each colorant with its amounts, in the label\'s units, e.g. "AXL 0 oz 87/384, BL 0 oz 17/384"'],
        ['key' => 'size', 'label' => 'Can size', 'filter' => true, 'filter_all' => 'All sizes',
         'hint' => 'e.g. "Sample", "Quart", "1 gallon"; a product named as a color sample is "Sample"'],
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
