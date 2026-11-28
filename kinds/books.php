<?php
/**
 * Books. Looked up by ISBN on Open Library (see src/Sources/BookSource.php).
 * The format of this file is described in kinds/README.md.
 */
return [
    'kind' => 'books',
    'name' => 'Books',
    'blurb' => 'Looked up by ISBN from Open Library.',
    'source' => 'books',
    'manual' => true,               // old books without an ISBN, or ones Open Library doesn't know
    'year_min' => 1450,

    'words' => [
        'one' => 'book',
        'many' => 'books',
        'copies' => 'copies',
        'identifier' => 'ISBN',
        'title' => 'Title',
        'creator' => 'Author',
        'scan_hint' => 'Point the camera at the barcode on the back cover.',
        'type_placeholder' => 'Type an ISBN (10 or 13 digits)',
        'type_label' => 'ISBN',
        'type_hint' => 'No barcode? The ISBN is usually on the copyright page.',
        'manual_hint' => 'No ISBN at all? Add the book by hand.',
        'import' => null,
        'fix_placeholder' => 'ISBN',
        'name_placeholder' => 'Title',
        'needs_identifier' => 'need an ISBN',
        'wrong_match' => 'Wrong book?',
        'bad_identifier' => 'Enter an ISBN: 10 or 13 digits, from the back cover or copyright page.',
        'not_in_source' => 'Open Library doesn\'t know ISBN {id}. Add the title to keep it anyway.',
        'empty_batch' => 'Nothing scanned yet. Scanned books wait here until you add them to the inventory, so mistakes are easy to undo.',
        'search' => 'Search title, author, ISBN, publisher, notes',
        'location_hint' => 'Locations group books by room, shelf or person, e.g. “Living room, top shelf”.',
        'share_hint' => 'Everyone listed can scan, edit and remove books. They sign in with the Google account for that email address.',
        'camera_denied' => 'Camera permission was denied. Allow it in your browser settings, or type ISBNs below.',
        'unreadable' => 'Couldn\'t read that as an ISBN or a barcode.',
        'no_lookup' => 'Give it a title to keep it.',
        'merged' => 'That book is already in this batch, so the two were combined. Use + if it’s a second copy.',
    ],

    'fields' => [
        ['key' => 'publisher', 'label' => 'Publisher', 'filter' => true, 'filter_all' => 'All publishers',
         'sort' => 'asc', 'sort_label' => 'Publisher'],
        ['key' => 'pages', 'label' => 'Pages', 'type' => 'int', 'sort' => 'desc', 'sort_label' => 'Pages (most)',
         'unit' => 'pages', 'unit_short' => 'pp'],
    ],
    'sorts' => ['recent', 'name', 'number', 'year', 'publisher', 'pages'],

    'conditions' => [
        '' => '—',
        'new' => 'New',
        'like_new' => 'Like new',
        'good' => 'Good',
        'fair' => 'Fair',
        'poor' => 'Poor',
        'missing' => 'Can’t find it',
    ],

    'links' => [
        ['label' => 'Open Library', 'url' => 'https://openlibrary.org/isbn/{identifier}'],
    ],
];
