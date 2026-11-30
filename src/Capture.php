<?php

/**
 * Turns a raw capture (scanned barcode, typed set number, or the QR code on a
 * LEGO instruction booklet) into a normalised key. Returns null for anything
 * malformed, so it never reaches the network.
 */
final class Capture
{
    /**
     * @return array{type:string,key:string}|null
     *   type 'barcode'    -> key is a GTIN-13
     *   type 'identifier' -> key is a set number with variant, e.g. "75347-1"
     */
    public static function classify(string $raw)
    {
        $raw = trim($raw);
        if ($raw === '' || strlen($raw) > 500) {
            return null;
        }

        // QR code on LEGO instructions: a lego.com URL that carries the set number.
        if (preg_match('~^https?://~i', $raw)) {
            return self::fromUrl($raw);
        }

        $compact = preg_replace('/\s+/', '', $raw);

        // Set number with variant, e.g. 75347-1 or 6876-1
        if (preg_match('/^(\d{2,7})-(\d{1,2})$/', $compact, $m)) {
            return ['type' => 'identifier', 'key' => ltrim($m[1], '0') . '-' . (int)$m[2]];
        }

        if (!ctype_digit($compact)) {
            return null;
        }
        $len = strlen($compact);

        if (in_array($len, [8, 12, 13, 14], true)) {
            $gtin = self::toGtin13($compact);
            return $gtin === null ? null : ['type' => 'barcode', 'key' => $gtin];
        }
        if ($len >= 2 && $len <= 7) {
            $n = ltrim($compact, '0');
            if ($n === '') {
                return null;
            }
            return ['type' => 'identifier', 'key' => $n . '-1'];
        }
        return null;
    }

    /**
     * A store's own label code (Code 128 / Code 39, e.g. the order number on a tinted
     * paint can), normalised, or null. Letters, digits, '-' and '.', 4 to 40 long.
     */
    public static function storeCode(string $raw)
    {
        $code = strtoupper(preg_replace('/\s+/', '', trim($raw)));
        return preg_match('/^[A-Z0-9][A-Z0-9.\-]{3,39}$/', $code) ? $code : null;
    }

    /** Valid GTIN (EAN-8, UPC-A, EAN-13, GTIN-14) to 13 digits, or null. */
    public static function toGtin13(string $digits)
    {
        if (!self::checksumOk($digits)) {
            return null;
        }
        $len = strlen($digits);
        if ($len === 14) {
            if ($digits[0] !== '0') {
                return null; // case-level code, not a retail box
            }
            return substr($digits, 1);
        }
        return str_pad($digits, 13, '0', STR_PAD_LEFT);
    }

    public static function checksumOk(string $digits): bool
    {
        $len = strlen($digits);
        if ($len < 8) {
            return false;
        }
        $sum = 0;
        // Weights 3,1,3,1... from the right, excluding the check digit.
        for ($i = $len - 2, $w = 3; $i >= 0; $i--, $w = ($w === 3 ? 1 : 3)) {
            $sum += ((int)$digits[$i]) * $w;
        }
        $check = (10 - ($sum % 10)) % 10;
        return $check === (int)$digits[$len - 1];
    }

    private static function fromUrl(string $url)
    {
        $parts = parse_url($url);
        if (!$parts || empty($parts['host'])) {
            return null;
        }
        $host = strtolower($parts['host']);
        if (!preg_match('/(^|\.)lego\.com$/', $host)) {
            return null;
        }
        $haystack = ($parts['path'] ?? '') . ' ' . ($parts['query'] ?? '');
        if (preg_match('/(?<!\d)(\d{4,7})(?:-(\d{1,2}))?(?!\d)/', $haystack, $m)) {
            return ['type' => 'identifier', 'key' => $m[1] . '-' . (isset($m[2]) && $m[2] !== '' ? (int)$m[2] : 1)];
        }
        return null;
    }

    /** "75347-1" -> "75347" for display; keeps non-default variants. */
    public static function displayNumber(string $setNum): string
    {
        return preg_replace('/-1$/', '', $setNum);
    }
}
