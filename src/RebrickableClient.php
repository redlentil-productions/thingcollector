<?php

/** Set details by set number, from Rebrickable's v3 API. */
final class RebrickableClient
{
    private function headers(): array
    {
        if (BRICKSCAN_REBRICKABLE_KEY === '') {
            throw new UpstreamException('No Rebrickable API key is set in config.php.');
        }
        return ['Authorization' => 'key ' . BRICKSCAN_REBRICKABLE_KEY];
    }

    /**
     * @return array found + fields + theme_id + raw_json
     * @throws UpstreamException on anything that isn't a clean answer
     */
    public function lookupSet(string $setNum): array
    {
        $url = BRICKSCAN_REBRICKABLE_BASE . '/sets/' . rawurlencode($setNum) . '/';
        $res = HttpClient::get($url, $this->headers());
        if ($res['status'] === 404) {
            return ['found' => false, 'raw_json' => $res['body']];
        }
        if ($res['status'] === 401 || $res['status'] === 403) {
            throw new UpstreamException('Rebrickable rejected the API key (HTTP ' . $res['status'] . ').');
        }
        if ($res['status'] === 429) {
            throw new UpstreamException('Rebrickable is rate-limiting; try again in a few seconds.');
        }
        if ($res['status'] !== 200) {
            throw new UpstreamException('Rebrickable answered HTTP ' . $res['status'] . '.');
        }
        $d = HttpClient::json($res['body'], 'Rebrickable');
        if (empty($d['set_num']) || !isset($d['name'])) {
            throw new UpstreamException('Rebrickable returned an unexpected set record.');
        }
        return [
            'found' => true,
            'set_num' => (string)$d['set_num'],
            'name' => (string)$d['name'],
            'year' => isset($d['year']) ? (int)$d['year'] : null,
            'theme_id' => isset($d['theme_id']) ? (int)$d['theme_id'] : null,
            'num_parts' => isset($d['num_parts']) ? (int)$d['num_parts'] : null,
            'image_url' => !empty($d['set_img_url']) ? (string)$d['set_img_url'] : null,
            'raw_json' => $res['body'],
        ];
    }

    /** @return array{id:int,name:string,parent_id:int|null} */
    public function theme(int $id): array
    {
        $res = HttpClient::get(BRICKSCAN_REBRICKABLE_BASE . '/themes/' . $id . '/', $this->headers());
        if ($res['status'] !== 200) {
            throw new UpstreamException('Rebrickable theme lookup answered HTTP ' . $res['status'] . '.');
        }
        $d = HttpClient::json($res['body'], 'Rebrickable');
        return [
            'id' => (int)$d['id'],
            'name' => (string)($d['name'] ?? 'Unknown'),
            'parent_id' => isset($d['parent_id']) ? (int)$d['parent_id'] : null,
        ];
    }
}
