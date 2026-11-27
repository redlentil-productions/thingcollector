<?php

/**
 * Retail barcode lookups from UPCitemdb. LEGO set databases don't index box
 * barcodes, so this gives us a product title, and we pull candidate set
 * numbers out of it.
 */
final class UpcClient
{
    /**
     * @return array{found:bool,titles:array,models:array,raw_json:string}
     * @throws UpstreamException
     */
    public function lookup(string $gtin13): array
    {
        $headers = [];
        if (BRICKSCAN_UPCITEMDB_KEY !== '') {
            $url = BRICKSCAN_UPCITEMDB_V1;
            $headers = ['user_key' => BRICKSCAN_UPCITEMDB_KEY, 'key_type' => '3scale'];
        } else {
            $url = BRICKSCAN_UPCITEMDB_TRIAL;
        }
        // UPC-A boxes are stored as 0 + 12 digits; ask with the shorter form.
        $code = ($gtin13[0] === '0') ? substr($gtin13, 1) : $gtin13;
        $res = HttpClient::get($url . '?upc=' . rawurlencode($code), $headers);

        if ($res['status'] === 429) {
            throw new UpstreamException('Barcode lookups are rate-limited (free tier: about 6 a minute, 100 a day). Retry shortly, or type the set number.');
        }
        if ($res['status'] === 404 || $res['status'] === 400) {
            // INVALID_UPC / not in database: a clean "no".
            return ['found' => false, 'titles' => [], 'models' => [], 'raw_json' => $res['body']];
        }
        if ($res['status'] !== 200) {
            throw new UpstreamException('Barcode database answered HTTP ' . $res['status'] . '.');
        }
        $d = HttpClient::json($res['body'], 'Barcode database');
        $items = isset($d['items']) && is_array($d['items']) ? $d['items'] : [];
        $titles = [];
        $models = [];
        foreach ($items as $it) {
            if (!empty($it['title'])) {
                $titles[] = (string)$it['title'];
            }
            foreach (['model', 'mpn'] as $f) {
                if (!empty($it[$f])) {
                    $models[] = (string)$it[$f];
                }
            }
        }
        return ['found' => count($titles) > 0, 'titles' => $titles, 'models' => $models, 'raw_json' => $res['body']];
    }

    /**
     * Ranked candidate set numbers (without variant) from retail titles/models.
     * @return string[]
     */
    public static function candidates(array $titles, array $models): array
    {
        $score = [];
        foreach ($models as $m) {
            if (preg_match('/^\s*(\d{3,7})(?:-\d{1,2})?\s*$/', $m, $mm)) {
                $score[$mm[1]] = ($score[$mm[1]] ?? 0) + 5;
            }
        }
        foreach ($titles as $t) {
            // Drop piece counts and ages so "1354 Pieces" or "Ages 18+" never count.
            $clean = preg_replace('/\b\d[\d,]*\s*(?:pcs?|pieces?|piece|ct|count|pk|pack)\b/i', ' ', $t);
            $clean = preg_replace('/\bages?\s*\d+\+?/i', ' ', $clean);
            if (!preg_match_all('/(?<![\d.,])(\d{3,7})(?![\d.,%]|\s*(?:x|in|cm|mm|"))/i', $clean, $all)) {
                continue;
            }
            foreach ($all[1] as $n) {
                $len = strlen($n);
                $bonus = $len === 5 ? 3 : ($len === 4 ? 2 : 1);
                if (preg_match('/^(19|20)\d\d$/', $n)) {
                    $bonus -= 2; // probably a year
                }
                $score[$n] = ($score[$n] ?? 0) + $bonus;
            }
        }
        arsort($score);
        return array_slice(array_map('strval', array_keys($score)), 0, 3);
    }
}
