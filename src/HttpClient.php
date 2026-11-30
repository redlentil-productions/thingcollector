<?php

/** Thrown when an outside API fails in a way that should be retried, never cached. */
final class UpstreamException extends RuntimeException
{
}

/** The one place that makes outgoing HTTP requests. */
final class HttpClient
{
    /** @var callable|null Called before every outgoing request; may throw UpstreamException (see LookupLimits). */
    public static $beforeRequest = null;

    /**
     * @param array<string,string> $headers
     * @return array{status:int,body:string,retry_after:int,max_age:int}
     */
    public static function get(string $url, array $headers = []): array
    {
        $attempt = 0;
        while (true) {
            $attempt++;
            $res = self::once($url, $headers);
            // One polite retry on rate limiting, then give up and let the user retry.
            if ($res['status'] === 429 && $attempt === 1) {
                $wait = $res['retry_after'] > 0 ? min($res['retry_after'], 3) : 2;
                sleep($wait);
                continue;
            }
            return $res;
        }
    }

    /**
     * POST a JSON body. No retry: the caller decides (a paid API shouldn't be asked twice).
     * @param array<string,string> $headers
     * @return array{status:int,body:string,retry_after:int,max_age:int}
     */
    public static function postJson(string $url, array $headers, array $body, int $timeout): array
    {
        $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new UpstreamException('Couldn\'t encode the request.');
        }
        return self::once($url, $headers + ['Content-Type' => 'application/json'], $json, $timeout);
    }

    private static function once(string $url, array $headers, ?string $post = null, ?int $timeout = null): array
    {
        if (self::$beforeRequest !== null) {
            (self::$beforeRequest)();
        }
        $ch = curl_init($url);
        $h = ['Accept: application/json'];
        foreach ($headers as $k => $v) {
            $h[] = $k . ': ' . $v;
        }
        $retryAfter = 0;
        $maxAge = 0;
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => TC_HTTP_CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT => $timeout ?? TC_HTTP_TIMEOUT,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => TC_USER_AGENT,
            CURLOPT_HTTPHEADER => $h,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$retryAfter, &$maxAge) {
                if (stripos($line, 'Retry-After:') === 0) {
                    $retryAfter = (int)trim(substr($line, 12));
                } elseif (stripos($line, 'Cache-Control:') === 0 && preg_match('/max-age=(\d+)/i', $line, $m)) {
                    $maxAge = (int)$m[1];
                }
                return strlen($line);
            },
        ]);
        if ($post !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        }
        $body = curl_exec($ch);
        if ($body === false) {
            $err = curl_error($ch);
            throw new UpstreamException('Network error: ' . $err);
        }
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return ['status' => $status, 'body' => (string)$body, 'retry_after' => $retryAfter, 'max_age' => $maxAge];
    }

    /** Decode JSON or throw an UpstreamException. */
    public static function json(string $body, string $who)
    {
        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new UpstreamException($who . ' returned something that is not JSON.');
        }
        return $data;
    }
}
