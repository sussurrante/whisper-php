<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Models;

use Sussurrante\Whisper\ErrorCategory;
use Sussurrante\Whisper\Exception\Failure;
use Sussurrante\Whisper\Net\Http;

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
        /** A transfer slower than this, once `graceSeconds` have passed, is cut off (`timeout` only bounds inactivity, so a drip would never end). */
        private readonly int $minBytesPerSecond = 8192,
        private readonly float $graceSeconds = 30.0,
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
        $lock = CacheRoot::lock($this->root, $id, $entry['sha256'], create: true, onWait: fn() => $this->say("model '$id' is being downloaded by another process: waiting for it"));
        try {
            // A second downloader that waited finds the file the first one left.
            if ($this->isPresent($final, $entry)) {
                return;
            }
            if (file_exists($final) || is_link($final)) {
                @unlink($final); // under the final name but the wrong size, or a symlink: never trusted
            }
            $this->fetch($entry, $dir, $final, $onProgress);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @param  Entry  $entry */
    private function isPresent(string $final, array $entry): bool
    {
        return CacheRoot::isRegular($final) && filesize($final) === $entry['size'];
    }

    private function isOffline(): bool
    {
        if ($this->offline !== null) {
            return $this->offline;
        }
        $env = getenv('HF_HUB_OFFLINE');

        return is_string($env) && in_array(strtolower($env), ['1', 'on', 'yes', 'true'], true);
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
        if (is_link($part)) {
            @unlink($part);
        }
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
                $this->copy($body, $out, $hash, $have, $size, $entry['id'], $onProgress, $part);
                fflush($out);
                function_exists('fsync') && fsync($out); // durable before the rename names it verified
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
    private function copy($body, $out, \HashContext $hash, int $have, int $size, string $id, ?callable $onProgress, string $partPath): void
    {
        $began = hrtime(true);
        $received = 0;
        while (! feof($body)) {
            $chunk = fread($body, self::CHUNK);
            if ($chunk === false || $chunk === '') {
                if (feof($body)) {
                    break;
                }
                throw Failure::of(ErrorCategory::DownloadFailed, "the connection for '$id' failed after $have of $size bytes; the partial file is kept and the next download resumes it");
            }
            if ($have + strlen($chunk) > $size) {
                // Not resumable: the next try would meet the same too-long body. Start clean.
                @unlink($partPath);
                throw Failure::of(ErrorCategory::VerificationFailed, "the server sent more than the {$size} bytes the registry lists for '$id'");
            }
            if (fwrite($out, $chunk) !== strlen($chunk)) {
                throw Failure::of(ErrorCategory::InsufficientDiskSpace, "writing the download of '$id' failed (disk full?)");
            }
            hash_update($hash, $chunk);
            $have += strlen($chunk);
            $received += strlen($chunk);
            $elapsed = (hrtime(true) - $began) / 1e9;
            if ($elapsed > $this->graceSeconds && $received / $elapsed < $this->minBytesPerSecond) {
                throw Failure::of(ErrorCategory::DownloadFailed, sprintf("the transfer of '%s' is too slow (%d bytes in %.0f s, below %d bytes/s): the partial file is kept and the next download resumes it", $id, $received, $elapsed, $this->minBytesPerSecond));
            }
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
        if (! is_string($token) || $token === '') {
            return null;
        }
        if (preg_match('~[\x00-\x20\x7f]~', $token)) {
            throw Failure::of(ErrorCategory::InvalidOptions, 'the Hugging Face token holds whitespace or a control character');
        }

        return $token;
    }

    /** @return array{0: resource, 1: int, 2: array<string, string>} */
    private function open(string $url, int $from): array
    {
        return Http::open($url, $from, $this->token(), 'a model');
    }

    /** @internal */
    public static function assertHop(string $from, string $to): void
    {
        Http::assertHop($from, $to, 'a model');
    }
}
