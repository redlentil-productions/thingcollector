<?php

/**
 * The kinds of thing this install can catalog. Each kind is a definition file in
 * kinds/ (plain data: words, card fields, conditions, links) plus, optionally, the
 * name of a lookup source in src/Sources/ that knows how to read its barcodes and
 * identifiers. See kinds/README.md.
 *
 * TC_KINDS lists the kinds new drawers can be made with; an empty list means every
 * kind in kinds/. Drawers of a kind that's been switched off keep working.
 */
final class Kinds
{
    /** @var array<string,array>|null every definition in kinds/, normalised */
    private static $all = null;

    const FIELD_KEY = '/^[a-z][a-z0-9_]{0,39}$/';
    const BUILTIN_SORTS = ['recent', 'number', 'name', 'year'];
    /** Store-label barcode formats a hand-filled kind may also scan (BarcodeDetector names). */
    const SCAN_CODES = ['code_128', 'code_39'];
    /** Most photos of one thing a photo_identify kind reads together. */
    const PHOTO_MAX = 4;

    /** @return array<string,array> */
    public static function all(): array
    {
        if (self::$all === null) {
            self::$all = [];
            foreach (glob(dirname(__DIR__) . '/kinds/*.php') ?: [] as $file) {
                $def = require $file;
                if (is_array($def) && isset($def['kind']) && is_string($def['kind'])) {
                    self::$all[$def['kind']] = self::normalise($def);
                }
            }
            ksort(self::$all);
        }
        return self::$all;
    }

    /** Kinds new drawers can be made with, in a stable order (LEGO first, generic last). */
    public static function enabled(): array
    {
        $on = defined('TC_KINDS') && is_array(TC_KINDS) && TC_KINDS ? TC_KINDS : array_keys(self::all());
        $out = [];
        foreach (self::all() as $k => $def) {
            if (in_array($k, $on, true)) {
                $out[$k] = $def;
            }
        }
        uksort($out, function ($a, $b) {
            return [$a === 'generic', $a] <=> [$b === 'generic', $b];
        });
        return $out;
    }

    public static function exists(string $kind): bool
    {
        return isset(self::all()[$kind]);
    }

    /** A kind's definition. An unknown kind is shown as a hand-filled one, so its drawer still opens. */
    public static function get(string $kind): array
    {
        $all = self::all();
        if (isset($all[$kind])) {
            return $all[$kind];
        }
        $fallback = $all['generic'] ?? self::normalise(['kind' => 'generic']);
        return ['kind' => $kind, 'name' => ucfirst($kind), 'source' => null] + $fallback;
    }

    /**
     * What a collection is called. A collection of a named kind (LEGO, Books ...) is
     * called after its kind; only kinds with `named` (Anything else, and unknown kinds)
     * keep the name their owner gave them.
     */
    public static function collectionName(string $kind, string $stored): string
    {
        $def = self::get($kind);
        return $def['named'] && trim($stored) !== '' ? $stored : $def['name'];
    }

    /** The lookup source for a kind's drawer. */
    public static function source(string $kind, InventoryRepository $repo): LookupSource
    {
        $def = self::get($kind);
        switch ($def['source']) {
            case 'lego':
                return new LegoSource($repo, new RebrickableClient(), new UpcClient());
            case 'books':
                return new BookSource($repo, new OpenLibraryClient());
            case 'music':
            case 'cds': // the name before vinyl and cassettes
                return new MusicSource($repo, new MusicBrainzClient(), $def['music_format'] ?? 'CD', $def['words']['one']);
            default:
                return new NoSource($def);
        }
    }

    /** How an identifier is shown, e.g. LEGO's 75347-1 as 75347. */
    public static function displayId(string $kind, ?string $identifier): ?string
    {
        if ($identifier === null || $identifier === '') {
            return null;
        }
        switch (self::get($kind)['display_id']) {
            case 'strip_variant':
                return Capture::displayNumber($identifier);
            case 'hidden':
                return null;
            default:
                return $identifier;
        }
    }

    /** @return string[] allowed condition values, '' (not set) included */
    public static function conditions(string $kind): array
    {
        return array_map('strval', array_keys(self::get($kind)['conditions']));
    }

    /** Detail fields that can be filtered, sorted or summed, keyed by field key. */
    /**
     * A value typed into one of a kind's fields, cleaned for storage: null to clear it.
     * text: up to 200 characters; int: a whole number; color: "#rrggbb".
     * @throws InvalidArgumentException with a message for the person
     */
    public static function cleanField(array $field, $value)
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }
        if (!is_scalar($value)) {
            throw new InvalidArgumentException($field['label'] . ' doesn\'t look right.');
        }
        $v = trim(preg_replace('/\s+/u', ' ', (string)$value));
        switch ($field['type']) {
            case 'int':
                if (!preg_match('/^-?\d{1,12}$/', str_replace(',', '', $v))) {
                    throw new InvalidArgumentException($field['label'] . ' should be a whole number.');
                }
                return (int)str_replace(',', '', $v);
            case 'color':
                if (!preg_match('/^#?([0-9a-f]{6})$/i', $v, $m)) {
                    throw new InvalidArgumentException($field['label'] . ' should be a color like #af714e.');
                }
                return '#' . strtolower($m[1]);
            default:
                return mb_substr($v, 0, 200);
        }
    }

    public static function fields(string $kind, string $flag = ''): array
    {
        $out = [];
        foreach (self::get($kind)['fields'] as $f) {
            if ($flag === '' || !empty($f[$flag])) {
                $out[$f['key']] = $f;
            }
        }
        return $out;
    }

    /** What the page needs to draw a drawer of this kind. */
    public static function client(string $kind): array
    {
        $def = self::get($kind);
        $conditions = [];
        foreach ($def['conditions'] as $value => $label) {
            $conditions[] = ['value' => (string)$value, 'label' => $label];
        }
        $sorts = [];
        foreach ($def['sorts'] as $s) {
            $sorts[] = ['value' => $s, 'label' => self::sortLabel($def, $s)];
            if ($s === 'year') { // every kind with years sorts both ways
                $sorts[] = ['value' => 'year_old', 'label' => 'Year (oldest)'];
            }
        }
        return [
            'kind' => $def['kind'],
            'name' => $def['name'],
            'has_source' => $def['source'] !== null,
            'manual' => $def['manual'],
            'text_search' => $def['text_search'],
            'year_min' => $def['year_min'],
            'words' => $def['words'],
            'fields' => $def['fields'],
            'sorts' => $sorts,
            'conditions' => $conditions,
            'links' => $def['links'],
            'scan_codes' => $def['scan_codes'],
            // Only offered when the site has a key, or lets people save their own (see PhotoBilling).
            'photo_first' => $def['photo_first'],
            // Several photos of the thing itself, not one of a label (LabelReader::MAX_PHOTOS).
            'photo_max' => $def['photo_identify'] ? self::PHOTO_MAX : 1,
            'photo_read' => $def['photo_read'] && ((defined('TC_ANTHROPIC_KEY') && is_string(TC_ANTHROPIC_KEY) && TC_ANTHROPIC_KEY !== '')
                || (defined('TC_SECRET_KEY') && is_string(TC_SECRET_KEY) && strlen(TC_SECRET_KEY) >= 32)),
        ];
    }

    private static function sortLabel(array $def, string $s): string
    {
        switch ($s) {
            case 'recent': return 'Recently added';
            case 'number': return (string)$def['words']['identifier'];
            case 'name': return (string)$def['words']['title'];
            case 'year': return 'Year (newest)';
            case 'year_old': return 'Year (oldest)';
        }
        foreach ($def['fields'] as $f) {
            if ($f['key'] === $s) {
                return $f['sort_label'] ?? $f['label'];
            }
        }
        return $s;
    }

    /** Fill in defaults so the rest of the app can rely on every key being there. */
    public static function normalise(array $def): array
    {
        $words = ($def['words'] ?? []) + [
            'one' => 'thing', 'many' => 'things', 'copies' => 'copies',
            'identifier' => null, 'title' => 'Name', 'creator' => null,
            'scan_hint' => 'Point the camera at a barcode.',
            'type_placeholder' => 'Type a barcode', 'type_label' => 'Barcode', 'type_hint' => null,
            'manual_hint' => 'Add something by hand.',
            'import' => null, 'import_hint' => '', 'import_example' => '',
            'fix_placeholder' => 'Number', 'name_placeholder' => 'Name',
            'needs_identifier' => 'need details', 'wrong_match' => 'Wrong match?',
            'empty_batch' => 'Nothing scanned yet.', 'search' => 'Search',
            'location_hint' => 'Locations group things by room, shelf, box or person.',
            'share_hint' => 'Everyone listed can add, edit and remove things.',
            'camera_denied' => 'Camera permission was denied. Allow it in your browser settings.',
            'unreadable' => 'Couldn\'t read that as a barcode.',
            'search_none' => 'Nothing matched that.',
            'no_lookup' => 'Give it a name to keep it.',
            'bad_identifier' => 'Enter a number this kind can look up.',
            'not_in_source' => '{id} wasn\'t found. Add a name to keep it anyway.',
            'merged' => 'That is already in this batch, so the two were combined.',
            'photo_action' => !empty($def['photo_identify']) ? 'Identify from photos' : 'Read label from photo',
            'photo_busy' => !empty($def['photo_identify']) ? 'Looking at the photos…' : 'Reading the label…',
        ];
        $fields = [];
        foreach ($def['fields'] ?? [] as $f) {
            $fields[] = $f + [
                'label' => $f['key'] ?? '', 'type' => 'text', 'filter' => false, 'filter_all' => 'All',
                'sort' => null, 'sort_label' => null, 'total' => null, 'card' => false, 'path' => false,
                'unit' => null, 'unit_short' => null,
            ];
        }
        $sorts = $def['sorts'] ?? null;
        if ($sorts === null) {
            $sorts = ['recent'];
            if ($words['identifier'] !== null) {
                $sorts[] = 'number';
            }
            $sorts[] = 'name';
            $sorts[] = 'year';
            foreach ($fields as $f) {
                if ($f['sort'] !== null) {
                    $sorts[] = $f['key'];
                }
            }
        }
        return [
            'kind' => (string)($def['kind'] ?? ''),
            'name' => (string)($def['name'] ?? ($def['kind'] ?? '')),
            'blurb' => isset($def['blurb']) ? (string)$def['blurb'] : null,
            'source' => $def['source'] ?? null,
            'manual' => (bool)($def['manual'] ?? false),
            'named' => (bool)($def['named'] ?? false),
            'text_search' => !empty($def['source']) && !empty($def['text_search']),
            'music_format' => in_array($def['source'] ?? null, ['music', 'cds'], true) ? (string)($def['music_format'] ?? 'CD') : null,
            'display_id' => $def['display_id'] ?? 'as_is',
            'year_min' => (int)($def['year_min'] ?? 1000),
            'words' => $words,
            'fields' => $fields,
            'sorts' => array_values($sorts),
            'conditions' => $def['conditions'] ?? ['' => '—'],
            'links' => $def['links'] ?? [],
            'scan_codes' => array_values(array_intersect(self::SCAN_CODES, (array)($def['scan_codes'] ?? []))),
            'photo_read' => !empty($def['photo_read']) && !empty($def['manual']),
            'photo_first' => !empty($def['photo_first']) && !empty($def['photo_read']) && !empty($def['manual']),
            'photo_identify' => !empty($def['photo_identify']) && !empty($def['photo_read']) && !empty($def['manual']),
            'photo_hint' => isset($def['photo_hint']) ? (string)$def['photo_hint'] : null,
            'photo_hints' => array_intersect_key((array)($def['photo_hints'] ?? []), ['title' => 1, 'creator' => 1, 'year' => 1]),
        ];
    }

    /**
     * Problems with a raw definition, for tests/kinds_test.php and anyone writing a new kind.
     * @return string[]
     */
    public static function problems(array $def, string $file = ''): array
    {
        $p = [];
        $kind = $def['kind'] ?? null;
        if (!is_string($kind) || !preg_match('/^[a-z][a-z0-9_]{0,29}$/', $kind)) {
            $p[] = 'kind must be lower-case letters, digits or _ (max 30)';
        } elseif ($file !== '' && basename($file, '.php') !== $kind) {
            $p[] = "file name must match the kind ($kind.php)";
        }
        if (!isset($def['name']) || !is_string($def['name']) || $def['name'] === '') {
            $p[] = 'name is required';
        }
        $sources = ['lego', 'books', 'music', 'cds'];
        if (isset($def['source']) && !in_array($def['source'], $sources, true)) {
            $p[] = 'unknown source "' . $def['source'] . '" (known: ' . implode(', ', $sources) . ', or null)';
        }
        if (in_array($def['source'] ?? null, ['music', 'cds'], true) && !in_array($def['music_format'] ?? 'CD', ['CD', 'Vinyl', 'Cassette'], true)) { // the same as MusicSource::FORMATS
            $p[] = 'music_format must be one of CD, Vinyl, Cassette';
        }
        if (empty($def['source']) && empty($def['manual'])) {
            $p[] = 'a kind without a source must allow manual cards (manual => true)';
        }
        if (!in_array($def['display_id'] ?? 'as_is', ['as_is', 'strip_variant', 'hidden'], true)) {
            $p[] = 'display_id must be as_is, strip_variant or hidden';
        }
        $words = $def['words'] ?? [];
        foreach (['one', 'many'] as $w) {
            if (!isset($words[$w]) || !is_string($words[$w]) || $words[$w] === '') {
                $p[] = "words.$w is required";
            }
        }
        if (!empty($def['source']) && empty($words['identifier'])) {
            $p[] = 'a kind with a source needs words.identifier';
        }
        $keys = [];
        foreach ($def['fields'] ?? [] as $i => $f) {
            $k = $f['key'] ?? '';
            if (!is_string($k) || !preg_match(self::FIELD_KEY, $k)) {
                $p[] = "fields[$i].key must be lower-case letters, digits or _";
                continue;
            }
            if (in_array($k, $keys, true) || in_array($k, self::BUILTIN_SORTS, true)) {
                $p[] = "fields[$i].key \"$k\" is used twice or clashes with a built-in name";
            }
            $keys[] = $k;
            if (empty($f['label'])) {
                $p[] = "fields[$i].label is required";
            }
            if (isset($f['type']) && !in_array($f['type'], ['text', 'int', 'color'], true)) {
                $p[] = "fields[$i].type must be text, int or color";
            }
            if (($f['type'] ?? 'text') === 'color' && (!empty($f['filter']) || !empty($f['sort']))) {
                $p[] = "fields[$i]: a color can't be filtered or sorted on";
            }
            if (isset($f['sort']) && !in_array($f['sort'], ['asc', 'desc', null], true)) {
                $p[] = "fields[$i].sort must be asc, desc or null";
            }
            if (!empty($f['total']) && ($f['type'] ?? 'text') !== 'int') {
                $p[] = "fields[$i] can only be totalled if its type is int";
            }
        }
        foreach ((array)($def['scan_codes'] ?? []) as $sc) {
            if (!in_array($sc, self::SCAN_CODES, true)) {
                $p[] = 'scan_codes: "' . $sc . '" must be one of ' . implode(', ', self::SCAN_CODES);
            }
        }
        if (!empty($def['photo_first']) && empty($def['photo_read'])) {
            $p[] = 'photo_first needs photo_read => true';
        }
        if (!empty($def['photo_identify']) && empty($def['photo_read'])) {
            $p[] = 'photo_identify needs photo_read => true';
        }
        if (!empty($def['photo_read']) && empty($def['manual'])) {
            $p[] = 'photo_read fills in cards by hand, so it needs manual => true';
        }
        if (!empty($def['scan_codes']) && !empty($def['source'])) {
            $p[] = 'scan_codes is only for kinds without a source (the code is kept, not looked up)';
        }
        foreach ($def['sorts'] ?? [] as $s) {
            if (!in_array($s, self::BUILTIN_SORTS, true) && !in_array($s, $keys, true)) {
                $p[] = "sorts: \"$s\" is neither a built-in sort nor a field";
            }
        }
        $cond = $def['conditions'] ?? ['' => '—'];
        if (!is_array($cond) || !array_key_exists('', $cond)) {
            $p[] = "conditions must include '' (not set)";
        } else {
            foreach ($cond as $v => $label) {
                if (!is_string($label) || $label === '' || strlen((string)$v) > 40) {
                    $p[] = "conditions: \"$v\" needs a label, and values are at most 40 characters";
                }
            }
        }
        foreach ($def['links'] ?? [] as $i => $l) {
            if (empty($l['label']) || empty($l['url']) || !preg_match('~^https://~', (string)$l['url'])) {
                $p[] = "links[$i] needs a label and an https:// url";
            }
        }
        return $p;
    }
}
