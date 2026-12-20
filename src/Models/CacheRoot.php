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
}
