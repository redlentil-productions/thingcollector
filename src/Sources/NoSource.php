<?php

/**
 * For kinds filled in by hand: a barcode is recognised (so it can be kept on the
 * card) but never looked up.
 */
final class NoSource implements LookupSource
{
    /** @var array */
    private $def;

    public function __construct(array $def)
    {
        $this->def = $def;
    }

    public function classify(string $raw): ?array
    {
        $digits = preg_replace('/\s+/', '', trim($raw));
        if (ctype_digit($digits) && in_array(strlen($digits), [8, 12, 13, 14], true)) {
            $gtin = Capture::toGtin13($digits);
            if ($gtin !== null) {
                return ['type' => 'barcode', 'key' => $gtin];
            }
        }
        // Kinds that scan store labels keep any sensible code as it reads.
        if (!empty($this->def['scan_codes'])) {
            $code = Capture::storeCode($raw);
            return $code === null ? null : ['type' => 'barcode', 'key' => $code];
        }
        return null;
    }

    public function resolve(string $type, string $key): array
    {
        return ['status' => 'not_found', 'message' => $this->def['words']['no_lookup']];
    }

    public function record(string $identifier): ?array
    {
        return null;
    }
}
