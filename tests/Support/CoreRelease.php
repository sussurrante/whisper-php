<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Tests\Support;

use Sussurrante\Whisper\Core\CoreFiles;
use Sussurrante\Whisper\Core\Target;

/**
 * A small synthetic core release for the host's target: three files, their archive, and the pin
 * file that pins them, laid out as the fake mirror serves it (`<dir>/<tag>/<asset>`). The bytes
 * are never loaded: they exercise install, verification and extraction. The real cdylib goes
 * through the native suite.
 */
final class CoreRelease
{
    public const VERSION = '7.7.7';

    public string $dir;

    public string $pin;

    public string $tag = 'core-v' . self::VERSION;

    public string $target;

    public string $asset;

    /** @var array<string, string> file name => bytes */
    public array $files;

    public string $archive;

    /** @param  array<string, string>|null  $files  default: a fake cdylib, CLI and licence */
    public function __construct(?array $files = null, ?\Closure $archiveFrom = null, ?string $version = null)
    {
        $version ??= self::VERSION;
        $this->tag = "core-v$version";
        $this->dir = sys_get_temp_dir() . '/whisper-release-' . bin2hex(random_bytes(6));
        $this->target = Target::host()->id;
        $this->asset = "sussurrante-whisper-core-$version-{$this->target}.tar.gz";
        $this->files = $files ?? [
            CoreFiles::libraryFor($this->target) => random_bytes(40_000),
            CoreFiles::CLI => random_bytes(30_000),
            'LICENSE' => 'licence text',
        ];
        mkdir("{$this->dir}/{$this->tag}", 0777, true);
        $this->archive = "{$this->dir}/{$this->tag}/{$this->asset}";
        if ($archiveFrom !== null) {
            $archiveFrom($this->archive, $this);
        } else {
            $tar = new TarBuilder();
            foreach ($this->files as $name => $bytes) {
                $tar->file($name, $bytes, $name === CoreFiles::CLI ? 0755 : 0644);
            }
            $tar->write($this->archive);
        }
        $this->pin = "{$this->dir}/core-pin.json";
        $this->writePin($version);
    }

    /** The pin of the archive as it is now; `$files` is what the pin says is inside. */
    public function writePin(string $version, ?array $pinnedFiles = null): void
    {
        $pinnedFiles ??= array_map(fn(string $b) => hash('sha256', $b), array_diff_key($this->files, array_flip(CoreFiles::TEXTS)));
        $archive = fn(string $asset, string $sha, int $size, array $files) => ['asset' => $asset, 'sha256' => $sha, 'size' => $size, 'files' => $files];
        file_put_contents($this->pin, json_encode([
            'schema' => 1, 'core_version' => $version, 'tag' => "core-v$version", 'repository' => 'sussurrante/whisper',
            'targets' => [$this->target => [
                'shared' => $archive($this->asset, hash_file('sha256', $this->archive), (int) filesize($this->archive), $pinnedFiles),
                'static' => $archive(str_replace('.tar.gz', '-static.tar.gz', $this->asset), str_repeat('0', 64), 1, ['libwsp_engine.a' => str_repeat('0', 64)]),
            ]],
        ], JSON_THROW_ON_ERROR));
    }

    public function size(): int
    {
        return (int) filesize($this->archive);
    }

    public function path(string $name): string
    {
        return "{$this->dir}/$name";
    }

    public function remove(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }
}
