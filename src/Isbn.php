<?php

/**
 * ISBN checks and normalisation (from StackScanner).
 *
 * A book's barcode is an EAN-13 starting 978 or 979 ("Bookland"), which is its
 * ISBN-13. Check digits are verified before any network call, and ISBN-10 is
 * converted to ISBN-13, so every book is stored and cached under one form.
 */
final class Isbn
{
    /** A normalised ISBN-13 (digits only), or null if the input isn't a valid ISBN-10 or ISBN-13. */
    public static function normalize(string $raw): ?string
    {
        $clean = strtoupper(preg_replace('/[\s-]/', '', $raw) ?? '');
        if (preg_match('/^97[89]\d{10}$/', $clean) && self::isValidIsbn13($clean)) {
            return $clean;
        }
        if (preg_match('/^\d{9}[\dX]$/', $clean) && self::isValidIsbn10($clean)) {
            return self::isbn10To13($clean);
        }
        return null;
    }

    /** True for a GTIN-13 in the book range (978/979) with a valid check digit. */
    public static function isBookland(string $gtin13): bool
    {
        return (bool)preg_match('/^97[89]\d{10}$/', $gtin13) && self::isValidIsbn13($gtin13);
    }

    public static function isValidIsbn13(string $isbn13): bool
    {
        if (!preg_match('/^\d{13}$/', $isbn13)) {
            return false;
        }
        $sum = 0;
        for ($i = 0; $i < 12; $i++) {
            $sum += (int)$isbn13[$i] * ($i % 2 === 0 ? 1 : 3);
        }
        return (10 - ($sum % 10)) % 10 === (int)$isbn13[12];
    }

    public static function isValidIsbn10(string $isbn10): bool
    {
        if (!preg_match('/^\d{9}[\dX]$/', $isbn10)) {
            return false;
        }
        $sum = 0;
        for ($i = 0; $i < 9; $i++) {
            $sum += (int)$isbn10[$i] * (10 - $i);
        }
        $sum += $isbn10[9] === 'X' ? 10 : (int)$isbn10[9];
        return $sum % 11 === 0;
    }

    public static function isbn10To13(string $isbn10): string
    {
        $core = '978' . substr($isbn10, 0, 9);
        $sum = 0;
        for ($i = 0; $i < 12; $i++) {
            $sum += (int)$core[$i] * ($i % 2 === 0 ? 1 : 3);
        }
        return $core . ((10 - ($sum % 10)) % 10);
    }

    /** ISBN-13 shown with the usual hyphen after the prefix: 978-0553380163. */
    public static function display(string $isbn13): string
    {
        return strlen($isbn13) === 13 ? substr($isbn13, 0, 3) . '-' . substr($isbn13, 3) : $isbn13;
    }
}
