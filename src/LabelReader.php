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
 * Off unless TC_ANTHROPIC_KEY is set. Each read is a paid request, so it is capped per
 * person per day (TC_PHOTO_READS_PER_DAY) on top of the usual lookup limits.
 */
final class LabelReader
{
    const API_VERSION = '2026-10-21';
    const MAX_BYTES = 5 * 1024 * 1024; // the API's limit for one image
    /** Models that take server-side refusal fallbacks (re-run on another model if one declines). */
    const FALLBACK_MODELS = ['claude-opus-5-5', 'claude-opus-5', 'claude-sonnet-5-5', 'claude-fable-5-2', 'claude-fable-5-1'];

    public static function enabled(): bool
    {
        return defined('TC_ANTHROPIC_KEY') && is_string(TC_ANTHROPIC_KEY) && TC_ANTHROPIC_KEY !== '';
    }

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
            $details[$f['key']] = ['type' => 'string', 'description' => $f['label'] . (!empty($f['hint']) ? '. ' . $f['hint'] : '')];
        }
        $props['details'] = [
            'type' => 'object', 'properties' => (object)$details,
            'required' => array_keys($details), 'additionalProperties' => false,
        ];
        return [
            'type' => 'object', 'properties' => $props,
            'required' => array_keys($props), 'additionalProperties' => false,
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
    public function read(string $bytes, array $def): array
    {
        $media = self::mediaType($bytes);
        if ($media === null) {
            throw new UpstreamException('That photo isn\'t a JPEG, PNG or WebP image.');
        }
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new UpstreamException('That photo is too large. Try again with a smaller one.');
        }
        $model = defined('TC_PHOTO_MODEL') && TC_PHOTO_MODEL !== '' ? TC_PHOTO_MODEL : 'claude-opus-5-5';
        $body = [
            'model' => $model,
            'max_tokens' => 8000,
            'system' => self::instructions($def),
            'output_config' => [
                'effort' => 'low', // reading a label is a simple task
                'format' => ['type' => 'json_schema', 'schema' => self::schema($def)],
            ],
            'messages' => [[
                'role' => 'user',
                'content' => [
                    ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $media, 'data' => base64_encode($bytes)]],
                    ['type' => 'text', 'text' => 'Read this ' . $def['words']['one'] . '.'],
                ],
            ]],
        ];
        $headers = ['x-api-key' => TC_ANTHROPIC_KEY, 'anthropic-version' => self::API_VERSION];
        if (in_array($model, self::FALLBACK_MODELS, true)) {
            $headers['anthropic-beta'] = 'server-side-fallback-2026-07-01';
            $body['fallbacks'] = 'default';
        }

        $res = HttpClient::postJson(rtrim(TC_ANTHROPIC_BASE, '/') . '/messages', $headers, $body, (int)TC_PHOTO_TIMEOUT);
        if ($res['status'] !== 200) {
            error_log('[ThingCollector] photo read failed: HTTP ' . $res['status'] . ' ' . substr($res['body'], 0, 500));
            if ($res['status'] === 401 || $res['status'] === 403) {
                throw new UpstreamException('The photo reader\'s API key was refused. Check TC_ANTHROPIC_KEY in the settings file.');
            }
            if ($res['status'] === 429 || $res['status'] >= 500) {
                throw new UpstreamException('The photo reader is busy. Try again in a minute.');
            }
            throw new UpstreamException('The photo reader couldn\'t take that photo (HTTP ' . $res['status'] . ').');
        }
        $msg = HttpClient::json($res['body'], 'The photo reader');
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
                    return self::clean($out, $def);
                }
            }
        }
        error_log('[ThingCollector] photo read: no JSON in ' . substr($res['body'], 0, 500));
        throw new UpstreamException('The photo reader gave an answer the app couldn\'t use. Try again.');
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
            if ($v === '') {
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
