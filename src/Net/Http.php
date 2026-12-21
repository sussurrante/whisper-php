<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Net;

use Sussurrante\Whisper\ErrorCategory;
use Sussurrante\Whisper\Exception\Failure;

/**
 * The one HTTP GET the SDK makes (model files, Native core archives): redirects followed by hand,
 * http and https only, no https to http downgrade, a bearer token only to the first origin.
 *
 * @internal
 */
final class Http
{
    private const MAX_REDIRECTS = 5;

    private static function origin(string $url): string
    {
        $p = parse_url($url);
        $scheme = strtolower($p['scheme'] ?? '');

        return $scheme . '://' . strtolower($p['host'] ?? '') . ':' . ($p['port'] ?? ($scheme === 'https' ? 443 : 80));
    }

    /**
     * GET `$url` from byte `$from`, following redirects by hand: the Range header goes to every
     * hop, the HF_TOKEN bearer only to the endpoint's own origin, never to the CDN it redirects to.
     *
     * @return array{0: resource, 1: int, 2: array<string, string>} body, status 200 or 206, lowercase headers
     */
    public static function open(string $url, int $from, ?string $token, string $what): array
    {
        self::assertHop($url, $url, $what);
        $home = self::origin($url);
        for ($hops = 0; $hops <= self::MAX_REDIRECTS; $hops++) {
            $headers = ['User-Agent: sussurrante-whisper-php', 'Accept-Encoding: identity'];
            if ($from > 0) {
                $headers[] = "Range: bytes=$from-";
            }
            if ($token !== null && self::origin($url) === $home) {
                $headers[] = "Authorization: Bearer $token";
            }
            $context = stream_context_create(['http' => [
                'method' => 'GET', 'header' => implode("\r\n", $headers), 'follow_location' => 0,
                'ignore_errors' => true, 'protocol_version' => 1.1, 'timeout' => 30,
            ]]);
            $body = @fopen($url, 'rb', false, $context);
            if ($body === false) {
                throw Failure::of(ErrorCategory::DownloadFailed, 'cannot reach ' . self::redact($url));
            }
            // The headers of THIS hop's stream, never a global left over from an earlier one.
            $meta = stream_get_meta_data($body);
            $raw = $meta['wrapper_type'] === 'http' && is_array($meta['wrapper_data'] ?? null) ? $meta['wrapper_data'] : [];
            if ($raw === []) {
                fclose($body);
                throw Failure::of(ErrorCategory::DownloadFailed, 'no HTTP response from ' . self::redact($url));
            }
            [$status, $parsed] = self::parseHead($raw);
            if ($status >= 300 && $status < 400 && isset($parsed['location'])) {
                fclose($body);
                $next = self::resolve($url, $parsed['location']);
                self::assertHop($url, $next, $what);
                $url = $next;

                continue;
            }
            if ($status === 200 || $status === 206) {
                return [$body, $status, $parsed];
            }
            fclose($body);
            $hint = $token === null && in_array($status, [401, 403], true) && $what === 'a model' ? ' (set HF_TOKEN?)' : '';
            throw Failure::of(ErrorCategory::DownloadFailed, 'the server answered ' . $status . ' for ' . self::redact($url) . $hint);
        }

        throw Failure::of(ErrorCategory::DownloadFailed, 'too many redirects for ' . self::redact($url));
    }

    /**
     * Only http and https are fetched, at the endpoint and at every redirect hop, and a hop never
     * goes from https to http: PHP's stream wrapper would open file://, php://, phar:// and the
     * rest as happily, and a downgrade would hand the model over in plaintext.
     *
     * @internal
     */
    public static function assertHop(string $from, string $to, string $what): void
    {
        $scheme = strtolower((string) parse_url($to, PHP_URL_SCHEME));
        if (! in_array($scheme, ['http', 'https'], true)) {
            throw Failure::of(ErrorCategory::DownloadFailed, "refusing to fetch $what over the scheme '" . $scheme . "': only http and https are used");
        }
        if (strtolower((string) parse_url($from, PHP_URL_SCHEME)) === 'https' && $scheme === 'http') {
            throw Failure::of(ErrorCategory::DownloadFailed, 'refusing a redirect from https to http: ' . self::redact($from) . ' -> ' . self::redact($to));
        }
    }

    /**
     * @param  list<string>  $lines
     * @return array{0: int, 1: array<string, string>} the last response's status and headers
     */
    private static function parseHead(array $lines): array
    {
        $status = 0;
        $headers = [];
        foreach ($lines as $line) {
            if (preg_match('~^HTTP/\S+ (\d{3})~', $line, $m)) {
                $status = (int) $m[1];
                $headers = [];
            } elseif (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $headers[strtolower(trim($k))] = trim($v);
            }
        }

        return [$status, $headers];
    }

    private static function resolve(string $base, string $location): string
    {
        if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $location)) {
            return $location;
        }
        $p = parse_url($base);
        $origin = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }

        return $origin . rtrim(dirname($p['path'] ?? '/'), '/') . '/' . $location;
    }

    /** A URL for a message: no credentials, no query (signed CDN URLs carry secrets there). */
    private static function redact(string $url): string
    {
        $p = parse_url($url);

        return ($p['scheme'] ?? '') . '://' . ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '') . ($p['path'] ?? '');
    }
}
