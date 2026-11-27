<?php

/**
 * Reads a kind's barcodes and identifiers and turns them into catalog records.
 * The only kind-specific code a kind needs; everything else is in its definition.
 *
 * A record has the shape every kind shares:
 *   identifier, title, creator, year, image_url, details (array of the kind's fields)
 */
interface LookupSource
{
    /**
     * What was captured: ['type' => 'barcode', 'key' => GTIN-13] or
     * ['type' => 'identifier', 'key' => normalised identifier]; null if unreadable.
     */
    public function classify(string $raw): ?array;

    /**
     * Look up a classified capture.
     * @return array status ('found'|'not_found') + record fields + match_source, upc_title, message
     * @throws UpstreamException when an outside service failed (retry rather than cache)
     */
    public function resolve(string $type, string $key): array;

    /**
     * The record for an identifier, or null if the source doesn't know it.
     * @throws UpstreamException
     */
    public function record(string $identifier): ?array;
}
