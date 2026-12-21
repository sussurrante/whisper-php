<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Tests\Support;

use Sussurrante\Whisper\Core\CoreFiles;
use Sussurrante\Whisper\Core\Pin;
use Sussurrante\Whisper\Core\Target;

/**
 * A pin for a directory that holds a locally built core (the tests' `target/debug`): the same
 * shape `cargo xtask release pin-file` writes for a release, made from the files that are there.
 * Only for tests: a release's pin comes from the release's archives, never from a directory.
 */
final class DevPin
{
    /** The workspace version the build reports (`core_version`). */
    public static function workspaceVersion(): string
    {
        $manifest = (string) file_get_contents(dirname(__DIR__, 3) . '/Cargo.toml');
        preg_match('~\[workspace\.package\][^\[]*?^version\s*=\s*"([^"]+)"~ms', $manifest, $m);

        return $m[1] ?? throw new \RuntimeException('no workspace version in Cargo.toml');
    }

    /** @return string the pin file's path */
    public static function write(string $directory, ?string $version = null): string
    {
        $version ??= self::workspaceVersion();
        $target = Target::host()->id;
        $files = [CoreFiles::libraryFor($target) => hash_file('sha256', "$directory/" . CoreFiles::libraryFor($target))];
        $cli = "$directory/" . CoreFiles::CLI;
        $files[CoreFiles::CLI] = is_file($cli) ? hash_file('sha256', $cli) : str_repeat('0', 64);
        $asset = "sussurrante-whisper-core-$version-$target.tar.gz";
        $archive = fn(string $a, array $f) => ['asset' => $a, 'sha256' => str_repeat('0', 64), 'size' => 1, 'files' => $f];
        $path = sys_get_temp_dir() . '/whisper-devpin-' . bin2hex(random_bytes(6)) . '.json';
        file_put_contents($path, json_encode([
            'schema' => 1, 'core_version' => $version, 'tag' => "core-v$version", 'repository' => 'sussurrante/whisper',
            'targets' => [$target => ['shared' => $archive($asset, $files), 'static' => $archive(str_replace('.tar.gz', '-static.tar.gz', $asset), ['libwsp_engine.a' => str_repeat('0', 64)])]],
        ], JSON_THROW_ON_ERROR));
        register_shutdown_function(fn() => @unlink($path));

        return $path;
    }

    /** Points the SDK at a pin for `$directory`; returns the previous value to restore. */
    public static function use(string $directory, ?string $version = null): string|false
    {
        $previous = getenv(Pin::ENV);
        putenv(Pin::ENV . '=' . self::write($directory, $version));

        return $previous;
    }
}
