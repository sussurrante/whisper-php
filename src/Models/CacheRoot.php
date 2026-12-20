<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Models;

use Sussurrante\Whisper\ErrorCategory;
use Sussurrante\Whisper\Exception\Failure;

/**
 * Where the Model cache lives (ADR 0003): an explicit `cacheRoot`, then SUSSURRANTE_WHISPER_CACHE
 * (the cache root, so models land in `$SUSSURRANTE_WHISPER_CACHE/models/<id>/`), then
 * `$XDG_CACHE_HOME/sussurrante-whisper` if set and absolute, then `~/.cache/sussurrante-whisper`
 * (also on macOS). The layout is `<root>/models/<id>/<sha256>.bin`.
 *
 * @internal
 */
final class CacheRoot
{
    public const ENV = 'SUSSURRANTE_WHISPER_CACHE';

    public static function resolve(?string $explicit): string
    {
        if ($explicit !== null) {
            if ($explicit === '' || str_contains($explicit, "\0")) {
                throw Failure::of(ErrorCategory::CacheUnusable, 'the cacheRoot argument is empty or holds a NUL byte');
            }

            return rtrim($explicit, '/') ?: '/';
        }
        $env = getenv(self::ENV);
        if (is_string($env) && $env !== '') {
            return rtrim($env, '/') ?: '/';
        }
        $xdg = getenv('XDG_CACHE_HOME');
        if (is_string($xdg) && str_starts_with($xdg, '/')) {
            return rtrim($xdg, '/') . '/sussurrante-whisper';
        }
        $home = getenv('HOME');
        if (is_string($home) && $home !== '') {
            return rtrim($home, '/') . '/.cache/sussurrante-whisper';
        }
        throw Failure::of(ErrorCategory::CacheUnusable, 'cannot work out the model cache root (no HOME): pass cacheRoot to Whisper::create() or set ' . self::ENV);
    }

    /** `<root>/models/<id>`, created when `$create`; failure is `cache_unusable` naming the override. */
    public static function modelDir(string $root, string $id, bool $create): string
    {
        $dir = "$root/models/$id";
        if ($create && ! is_dir($dir) && ! @mkdir($dir, 0777, true) && ! is_dir($dir)) {
            throw Failure::of(ErrorCategory::CacheUnusable, "cannot create $dir (is the cache root a file, or not writable?): pass another cacheRoot to Whisper::create() or set " . self::ENV);
        }

        return $dir;
    }

    /** A regular file that is not a symlink: ADR 0003 has no symlinks, so one is no cache entry. */
    public static function isRegular(string $path): bool
    {
        return ! is_link($path) && is_file($path);
    }

    /**
     * The per-model exclusive flock(2) on `<dir>/<sha256>.lock` (the kernel drops it on process
     * death; a leftover file is harmless). With `$create` the model directory is made first;
     * without it a missing directory gives null. When the lock would block, `$onWait` is called
     * once before waiting. The directory can vanish between creating it and opening the lock (a
     * `prune()` removing empty directories), so that step is retried.
     *
     * @param  (callable(): void)|null  $onWait
     * With `$optional` (verify and prune, which also have to work on a read-only cache) a lock file
     * that can't be opened for writing gives `false` instead of an error.
     *
     * @return resource|false|null  null: no such model directory
     */
    public static function lock(string $root, string $id, string $sha256, bool $create, ?callable $onWait = null, bool $optional = false)
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $dir = self::modelDir($root, $id, $create);
            if (! is_dir($dir)) {
                return null;
            }
            $path = "$dir/$sha256.lock";
            $handle = @fopen($path, 'c');
            if ($handle === false) {
                if ($optional && is_dir($dir) && ! is_writable($dir) && ! file_exists($path)) {
                    return false;
                }
                if ($optional && is_dir($dir) && file_exists($path) && ! is_writable($path)) {
                    return false;
                }

                continue;
            }
            if (! flock($handle, LOCK_EX | LOCK_NB)) {
                $onWait === null || $onWait();
                flock($handle, LOCK_EX);
            }
            if (is_dir($dir)) {
                return $handle;
            }
            fclose($handle);
        }
        throw Failure::of(ErrorCategory::CacheUnusable, "cannot open the lock file in $root/models/$id: pass another cacheRoot to Whisper::create() or set " . self::ENV);
    }
}
