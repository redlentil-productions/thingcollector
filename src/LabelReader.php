<?php

/**
 * Reads a photo of a label (a paint can lid, later a trading card) with the Claude API
 * and returns the kind's card fields. The kind says what to look for: `photo_read`,
 * `photo_hint`, and an optional `hint` on each field (see kinds/README.md).
 *
 * The answer comes back as JSON in a fixed shape (structured output), built from the
 * kind's fields, so nothing is parsed out of free text. Every value is a string; an
 * empty string means "not on the label".
 *
 * Which key it uses, and who pays, is decided by PhotoBilling. After a read, $lastUsage
 * holds what the API reported (set whenever the API answered, even if the answer was
 * unusable), so the cost can be recorded either way.
 */
final class LabelReader
{
    const API_VERSION = '2026-10-21';
    /** Room for low-effort thinking plus the answer (a few hundred tokens). Also bounds the cost. */
    const MAX_TOKENS = 4000;

    /** @var array|null ['model' => string, 'usage' => array] from the last answer */
    public $lastUsage = null;
    const MAX_BYTES = 5 * 1024 * 1024; // the API's limit for one image
    /** Models that take server-side refusal fallbacks (re-run on another model if one declines). */
    const FALLBACK_MODELS = ['claude-opus-5-5', 'claude-opus-5', 'claude-sonnet-5-5', 'claude-fable-5-2', 'claude-fable-5-1'];

    /** image/jpeg, image/png or image/webp from the first bytes, or null. */
    public static function mediaType(string $bytes)
    {
        if (strncmp($bytes, "\xFF\xD8\xFF", 3) === 0) {
            return 'image/jpeg';
        }
        if (strncmp($bytes, "\x89PNG\r\n\x1A\n", 8) === 0) {
            return 'image/png';
        }
        if (strncmp($bytes, 'RIFF', 4) === 0 && substr($bytes, 8, 4) === 'WEBP') {
            return 'image/webp';
        }
        return null;
    }

    /** The JSON schema the answer must follow, from the kind's words and fields. */
    public static function schema(array $def): array
    {
        $w = $def['words'];
        $h = $def['photo_hints'];
        $props = [
            'title' => ['type' => 'string', 'description' => $w['title'] . (isset($h['title']) ? '. ' . $h['title'] : '')],
            'creator' => ['type' => 'string', 'description' => ($w['creator'] ?? 'Maker') . (isset($h['creator']) ? '. ' . $h['creator'] : '')],
            'year' => ['type' => 'string', 'description' => 'Four-digit year' . (isset($h['year']) ? '. ' . $h['year'] : ', only if printed')],
            'code' => ['type' => 'string', 'description' => 'The digits or characters printed under the main barcode, exactly as printed'],
        ];
        $details = [];
        foreach ($def['fields'] as $f) {
            if ($f['type'] === 'color') {
                continue; // measured from the photo's pixels, not read (see regions below)
            }
            $details[$f['key']] = ['type' => 'string', 'description' => $f['label'] . (!empty($f['hint']) ? '. ' . $f['hint'] : '')];
        }
        $props['details'] = [
            'type' => 'object', 'properties' => (object)$details,
            'required' => array_keys($details), 'additionalProperties' => false,
        ];
        // A color field: the model says where to look; Swatch measures the pixels there.
        $color = self::colorField($def);
        if ($color !== null) {
            $props['swatch'] = self::regionSchema('Where ' . lcfirst(!empty($color['hint']) ? $color['hint'] : 'the color appears')
                . '. found is false if there is none. Never a printed word, logo, barcode or the rim of the can');
            $props['paper'] = self::regionSchema('A patch of blank white label paper with no printing on it, as close to the swatch as possible, '
                . 'used to correct the photo\'s lighting. found is false if there is none');
        }
        return [
            'type' => 'object', 'properties' => $props,
            'required' => array_keys($props), 'additionalProperties' => false,
        ];
    }

    /** The kind's first color field (filled from the photo's pixels), or null. */
    public static function colorField(array $def)
    {
        foreach ($def['fields'] as $f) {
            if ($f['type'] === 'color') {
                return $f;
            }
        }
        return null;
    }

    private static function regionSchema(string $description): array
    {
        $px = ['type' => 'integer'];
        return [
            'type' => 'object', 'description' => $description . '. A box in pixels of this image, from its top-left corner.',
            'properties' => ['found' => ['type' => 'boolean'], 'x0' => $px, 'y0' => $px, 'x1' => $px, 'y1' => $px],
            'required' => ['found', 'x0', 'y0', 'x1', 'y1'], 'additionalProperties' => false,
        ];
    }

    public static function instructions(array $def): string
    {
        return 'You read photos for a home inventory app. The photo shows one ' . $def['words']['one']
            . ' from a "' . $def['name'] . '" collection. ' . ($def['photo_hint'] ?? '')
            . "\n\nFill in each field from what is printed or clearly visible in the photo. Copy names, codes and numbers exactly as printed, keeping their letters, digits and dashes. "
            . 'If text is cut off on the label (for example ending in "..."), use the most complete version shown anywhere on the label. '
            . 'Use an empty string for anything that isn\'t visible. Don\'t guess or fill in from general knowledge.';
    }

    /**
     * Ask the API to read one photo.
     * @return array{title:string,creator:string,year:?int,code:string,details:array<string,string|int>}
     * @throws UpstreamException
     */
    public function read(string $bytes, array $def, string $apiKey): array
    {
        $this->lastUsage = null;
        $media = self::mediaType($bytes);
        if ($media === null) {
            throw new UpstreamException('That photo isn\'t a JPEG, PNG or WebP image.');
        }
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new UpstreamException('That photo is too large. Try again with a smaller one.');
        }
        $model = PhotoBilling::model();
        $body = [
            'model' => $model,
            'max_tokens' => self::MAX_TOKENS,
            'system' => self::instructions($def),
            'output_config' => [
                'effort' => 'low', // reading a label is a simple task
                'format' => ['type' => 'json_schema', 'schema' => self::schema($def)],
            ],
            'messages' => [[
                'role' => 'user',
                'content' => [
                    ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $media, 'data' => base64_encode($bytes)]],
                    ['type' => 'text', 'text' => 'Read this ' . $def['words']['one'] . '.' . self::sizeNote($bytes)],
                ],
            ]],
        ];
        $headers = ['x-api-key' => $apiKey, 'anthropic-version' => self::API_VERSION];
        if (in_array($model, self::FALLBACK_MODELS, true)) {
            $headers['anthropic-beta'] = 'server-side-fallback-2026-07-01';
            $body['fallbacks'] = 'default';
        }

        $res = HttpClient::postJson(rtrim(TC_ANTHROPIC_BASE, '/') . '/messages', $headers, $body, (int)TC_PHOTO_TIMEOUT);
        if ($res['status'] !== 200) {
            error_log('[ThingCollector] photo read failed: HTTP ' . $res['status'] . ' ' . substr($res['body'], 0, 500));
            if ($res['status'] === 401 || $res['status'] === 403) {
                throw new UpstreamException($apiKey === PhotoBilling::siteKey()
                    ? 'The photo reader\'s API key was refused. Check TC_ANTHROPIC_KEY in the settings file.'
                    : 'Anthropic refused your API key. Check it, or remove it, in Account.');
            }
            if ($res['status'] === 400 && strpos($res['body'], 'credit balance') !== false) {
                throw new UpstreamException('That API key\'s Anthropic account is out of credit.');
            }
            if ($res['status'] === 429 || $res['status'] >= 500) {
                throw new UpstreamException('The photo reader is busy. Try again in a minute.');
            }
            throw new UpstreamException('The photo reader couldn\'t take that photo (HTTP ' . $res['status'] . ').');
        }
        $msg = HttpClient::json($res['body'], 'The photo reader');
        $this->lastUsage = ['model' => (string)($msg['model'] ?? $model), 'usage' => is_array($msg['usage'] ?? null) ? $msg['usage'] : []];
        $stop = $msg['stop_reason'] ?? '';
        if ($stop === 'refusal') {
            throw new UpstreamException('The photo reader declined that photo. Add it by hand instead.');
        }
        if ($stop === 'max_tokens') {
            throw new UpstreamException('The photo reader ran out of room. Try a closer photo of just the label.');
        }
        foreach ($msg['content'] ?? [] as $block) {
            if (($block['type'] ?? '') === 'text') {
                $out = json_decode((string)$block['text'], true);
                if (is_array($out)) {
                    $r = self::clean($out, $def);
                    $color = self::colorField($def);
                    $box = self::region($out['swatch'] ?? null);
                    if ($color !== null && $box !== null) {
                        $sw = Swatch::fromPhoto($bytes, $box, self::region($out['paper'] ?? null));
                        if ($sw !== null) {
                            $r['details'][$color['key']] = $sw['hex'];
                        }
                    }
                    return $r;
                }
            }
        }
        error_log('[ThingCollector] photo read: no JSON in ' . substr($res['body'], 0, 500));
        throw new UpstreamException('The photo reader gave an answer the app couldn\'t use. Try again.');
    }

    /** "The image is 1176 x 1568 pixels.", so boxes come back in this image's pixels. */
    private static function sizeNote(string $bytes): string
    {
        $size = @getimagesizefromstring($bytes);
        return $size ? ' The image is ' . $size[0] . ' x ' . $size[1] . ' pixels.' : '';
    }

    /** A box the model found, or null. */
    public static function region($r)
    {
        if (!is_array($r) || empty($r['found'])) {
            return null;
        }
        foreach (['x0', 'y0', 'x1', 'y1'] as $k) {
            if (!isset($r[$k]) || !is_numeric($r[$k])) {
                return null;
            }
        }
        return ['x0' => (int)$r['x0'], 'y0' => (int)$r['y0'], 'x1' => (int)$r['x1'], 'y1' => (int)$r['y1']];
    }

    /** Trim, cap and type the answer; drop keys the kind doesn't have. */
    public static function clean(array $out, array $def): array
    {
        $s = function ($v, int $max = 200): string {
            $v = is_scalar($v) ? trim(preg_replace('/\s+/u', ' ', (string)$v)) : '';
            return mb_substr($v, 0, $max);
        };
        $year = (int)preg_replace('/\D/', '', $s($out['year'] ?? ''));
        $details = [];
        $in = is_array($out['details'] ?? null) ? $out['details'] : [];
        foreach ($def['fields'] as $f) {
            $v = $s($in[$f['key']] ?? '');
            if ($v === '' || $f['type'] === 'color') {
                continue;
            }
            if ($f['type'] === 'int') {
                if (!preg_match('/^\d[\d,]*$/', $v)) {
                    continue;
                }
                $v = (int)str_replace(',', '', $v);
            }
            $details[$f['key']] = $v;
        }
        return [
            'title' => $s($out['title'] ?? ''),
            'creator' => $def['words']['creator'] ? $s($out['creator'] ?? '') : '',
            'year' => ($year >= $def['year_min'] && $year <= (int)date('Y') + 1) ? $year : null,
            'code' => $s($out['code'] ?? '', 60),
            'details' => $details,
        ];
    }
}
