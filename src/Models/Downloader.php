<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Models;

use Sussurrante\Whisper\ErrorCategory;
use Sussurrante\Whisper\Exception\Failure;

/**
 * One model download (ADR 0003): lock, check, resume, verify, rename.
 *
 * @internal
 *
 * @phpstan-import-type Entry from Registry
 */
final class Downloader
{
    private const CHUNK = 65536;

    private const MAX_REDIRECTS = 5;

    public function __construct(
        private readonly string $root,
        private readonly ?string $hfEndpoint,
        private readonly ?string $hfToken,
        private readonly ?bool $offline,
        private readonly ?object $logger,
        /** Test seam for `insufficient_disk_space`, which can't be triggered for real (#12 Q10): free bytes for a directory. */
        private readonly ?\Closure $freeSpace = null,
    ) {}

    /**
     * @param  Entry  $entry
     * @param  (callable(int, ?int): void)|null  $onProgress
     */
    public function download(array $entry, ?callable $onProgress): void
    {
        $id = $entry['id'];
        $dir = CacheRoot::modelDir($this->root, $id, create: false);
        $final = "$dir/{$entry['sha256']}.bin";
        if ($this->isPresent($final, $entry)) {
            return;
        }
        if ($this->isOffline()) {
            throw Failure::of(ErrorCategory::Offline, "model '$id' is not in the cache and HF_HUB_OFFLINE is set: download it while online");
        }
        CacheRoot::modelDir($this->root, $id, create: true);
        $lock = $this->lock($dir, $entry);
        try {
            // A second downloader that waited finds the file the first one left.
            if ($this->isPresent($final, $entry)) {
                return;
            }
            @unlink($final); // present under the final name but the wrong size: never trusted
            $this->fetch($entry, $dir, $final, $onProgress);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @param  Entry  $entry */
    private function isPresent(string $final, array $entry): bool
    {
        return is_file($final) && filesize($final) === $entry['size'];
    }

    private function isOffline(): bool
    {
        if ($this->offline !== null) {
            return $this->offline;
        }
        $env = getenv('HF_HUB_OFFLINE');

        return is_string($env) && in_array(strtolower($env), ['1', 'on', 'yes', 'true'], true);
    }

    /**
     * An exclusive flock(2) on `<sha256>.lock`, held for the whole download. When it would block
     * the wait is announced first.
     *
     * @param  Entry  $entry
     * @return resource
     */
    private function lock(string $dir, array $entry)
    {
        $path = "$dir/{$entry['sha256']}.lock";
        $handle = @fopen($path, 'c');
        if ($handle === false) {
            throw Failure::of(ErrorCategory::CacheUnusable, "cannot open the lock file $path: pass another cacheRoot to Whisper::create() or set " . CacheRoot::ENV);
        }
        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            $this->say("model '{$entry['id']}' is being downloaded by another process: waiting for it");
            flock($handle, LOCK_EX);
        }

        return $handle;
    }

    private function say(string $message): void
    {
        if ($this->logger !== null && method_exists($this->logger, 'info')) {
            $this->logger->info($message);
        }
    }

    /**
     * @param  Entry  $entry
     * @param  (callable(int, ?int): void)|null  $onProgress
     */
    private function fetch(array $entry, string $dir, string $final, ?callable $onProgress): void
    {
        $size = $entry['size'];
        $part = "$final.part";
        $have = is_file($part) ? (int) filesize($part) : 0;
        if ($have > $size) {
            @unlink($part);
            $have = 0;
        }
        $hash = hash_init('sha256');
        if ($have > 0) {
            // Resume: the .part is re-hashed, then the transfer continues behind it.
            $in = fopen($part, 'rb');
            hash_update_stream($hash, $in);
            fclose($in);
        }
        $free = $this->freeSpace !== null ? ($this->freeSpace)($dir) : @disk_free_space($dir);
        if ($free !== false && $free < $size - $have) {
            throw Failure::of(ErrorCategory::InsufficientDiskSpace, sprintf('model \'%s\' needs %d more bytes but %s has %d free', $entry['id'], $size - $have, $dir, $free));
        }

        $out = null;
        if ($have < $size) {
            [$body, $status, $headers] = $this->open($this->url($entry), $have);
            if ($status === 200 && $have > 0) {
                // The server ignored the Range header: start again, never append to a stale prefix.
                $have = 0;
                $hash = hash_init('sha256');
            } elseif ($status === 206 && ! $this->startsAt($headers['content-range'] ?? '', $have)) {
                fclose($body);
                throw Failure::of(ErrorCategory::DownloadFailed, "the server answered the ranged request for '{$entry['id']}' with a different range: " . ($headers['content-range'] ?? 'none'));
            }
            $out = @fopen($part, $have > 0 ? 'ab' : 'wb');
            if ($out === false) {
                fclose($body);
                throw Failure::of(ErrorCategory::CacheUnusable, "cannot write $part: pass another cacheRoot to Whisper::create() or set " . CacheRoot::ENV);
            }
            try {
                $this->copy($body, $out, $hash, $have, $size, $entry['id'], $onProgress);
            } finally {
                fclose($body);
                fclose($out);
            }
        }
        $onProgress === null || $onProgress($size, $size);
        if (hash_final($hash) !== $entry['sha256']) {
            @unlink($part);
            throw Failure::of(ErrorCategory::VerificationFailed, "model '{$entry['id']}' failed its SHA-256 check: the download was discarded");
        }
        if (! @rename($part, $final)) {
            throw Failure::of(ErrorCategory::CacheUnusable, "cannot move $part to $final");
        }
    }

    private function startsAt(string $contentRange, int $from): bool
    {
        return preg_match('~^bytes (\d+)-~', $contentRange, $m) === 1 && (int) $m[1] === $from;
    }

    /**
     * @param  resource  $body
     * @param  resource  $out
     * @param  (callable(int, ?int): void)|null  $onProgress
     */
    private function copy($body, $out, \HashContext $hash, int $have, int $size, string $id, ?callable $onProgress): void
    {
        while (! feof($body)) {
            $chunk = fread($body, self::CHUNK);
            if ($chunk === false || $chunk === '') {
                if (feof($body)) {
                    break;
                }
                throw Failure::of(ErrorCategory::DownloadFailed, "the connection for '$id' failed after $have of $size bytes; the partial file is kept and the next download resumes it");
            }
            if ($have + strlen($chunk) > $size) {
                throw Failure::of(ErrorCategory::VerificationFailed, "the server sent more than the {$size} bytes the registry lists for '$id'");
            }
            if (fwrite($out, $chunk) !== strlen($chunk)) {
                throw Failure::of(ErrorCategory::InsufficientDiskSpace, "writing the download of '$id' failed (disk full?)");
            }
            hash_update($hash, $chunk);
            $have += strlen($chunk);
            $onProgress === null || $onProgress($have, $size);
        }
        if ($have < $size) {
            throw Failure::of(ErrorCategory::DownloadFailed, "the connection for '$id' closed after $have of $size bytes; the partial file is kept and the next download resumes it");
        }
    }

    /** @param  Entry  $entry */
    private function url(array $entry): string
    {
        $base = $this->hfEndpoint ?? getenv('HF_ENDPOINT');
        $base = is_string($base) && $base !== '' ? rtrim($base, '/') : 'https://huggingface.co';
        $s = $entry['source'];

        return "$base/{$s['repo']}/resolve/{$s['revision']}/{$s['file']}";
    }

    private function token(): ?string
    {
        $token = $this->hfToken ?? getenv('HF_TOKEN');

        return is_string($token) && $token !== '' ? $token : null;
    }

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
    private function open(string $url, int $from): array
    {
        $home = self::origin($url);
        $token = $this->token();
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
            $raw = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : ($http_response_header ?? null);
            if ($body === false || ! is_array($raw) || $raw === []) {
                throw Failure::of(ErrorCategory::DownloadFailed, "cannot reach " . self::redact($url));
            }
            [$status, $parsed] = self::parseHead($raw);
            if ($status >= 300 && $status < 400 && isset($parsed['location'])) {
                fclose($body);
                $url = self::resolve($url, $parsed['location']);

                continue;
            }
            if ($status === 200 || $status === 206) {
                return [$body, $status, $parsed];
            }
            fclose($body);
            $hint = in_array($status, [401, 403], true) ? ' (set HF_TOKEN?)' : '';
            throw Failure::of(ErrorCategory::DownloadFailed, 'the server answered ' . $status . ' for ' . self::redact($url) . $hint);
        }

        throw Failure::of(ErrorCategory::DownloadFailed, 'too many redirects for ' . self::redact($url));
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
        if (preg_match('~^[a-z][a-z0-9+.-]*://~i', $location)) {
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
