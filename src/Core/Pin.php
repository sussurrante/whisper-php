<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Core;

use Sussurrante\Whisper\ErrorCategory;
use Sussurrante\Whisper\Exception\Failure;

/**
 * The pin file (ADR 0006, `spec/schemas/core-pin.schema.json`): the Native core version this
 * package pins and, per target, the SHA-256 of the shared archive and of the files inside it.
 * It is a release artefact `cargo xtask release pin-file` generates and the SDK release copies to
 * `resources/core-pin.json`; it is never written by hand. There is no production override: a pin
 * that replaced this one would remove the hash defence (and supply the repository and the tag) for
 * whoever controls the environment. Tests and the conformance driver call `useFile()` in process;
 * a subprocess of a test may name a file through `SUSSURRANTE_WHISPER_TEST_PIN`, honoured only for
 * an existing file under the system temp directory.
 *
 * @internal
 */
final class Pin
{
    public const ENV = 'SUSSURRANTE_WHISPER_TEST_PIN';

    private static ?string $file = null;

    /** @param  array<string, PinnedTarget>  $targets */
    private function __construct(
        public readonly string $coreVersion,
        public readonly string $tag,
        public readonly string $repository,
        private readonly array $targets,
    ) {}

    /**
     * Tests and the conformance driver only: read this file instead of the embedded one (null:
     * back to the embedded one).
     *
     * @internal
     */
    public static function useFile(?string $path): void
    {
        self::$file = $path;
    }

    public static function defaultPath(): string
    {
        if (self::$file !== null) {
            return self::$file;
        }
        $env = getenv(self::ENV);
        if (is_string($env) && $env !== '') {
            $real = realpath($env);
            $temp = realpath(sys_get_temp_dir());
            if ($real !== false && $temp !== false && is_file($real) && str_starts_with($real, rtrim($temp, '/') . '/')) {
                return $real;
            }
        }

        return dirname(__DIR__, 2) . '/resources/core-pin.json';
    }

    public static function load(): self
    {
        return self::fromFile(self::defaultPath());
    }

    public static function fromFile(string $path): self
    {
        $text = @file_get_contents($path);
        if ($text === false) {
            throw Failure::of(ErrorCategory::Internal, "the Native core pin file $path cannot be read: a package release carries one (resources/core-pin.json), a development checkout does not");
        }
        try {
            $data = json_decode($text, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw Failure::of(ErrorCategory::Internal, "the Native core pin file $path is not valid JSON: " . $e->getMessage(), $e);
        }
        $bad = fn(string $why) => Failure::of(ErrorCategory::Internal, "the Native core pin file $path is not a valid pin: $why");
        if (! is_array($data) || ($data['schema'] ?? null) !== 1) {
            throw $bad('schema must be 1');
        }
        $version = $data['core_version'] ?? null;
        $semver = '(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)';
        if (! is_string($version) || ! preg_match("~^$semver\$~D", $version)) {
            throw $bad('core_version must be x.y.z');
        }
        $tag = $data['tag'] ?? null;
        if (! is_string($tag) || ! preg_match("~^core-v$semver\$~D", $tag)) {
            throw $bad('tag must be core-v<x.y.z> (a dry-run tag is never a release)');
        }
        $repository = $data['repository'] ?? null;
        if (! is_string($repository) || ! preg_match('~^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$~D', $repository) || str_contains($repository, '..')) {
            throw $bad('repository must be owner/name');
        }
        if (! is_array($data['targets'] ?? null) || $data['targets'] === []) {
            throw $bad('targets must not be empty');
        }
        $targets = [];
        foreach ($data['targets'] as $id => $target) {
            $shared = is_array($target) ? ($target['shared'] ?? null) : null;
            if (! is_string($id) || ! preg_match('~^[a-z0-9_.-]+$~D', $id) || ! is_array($shared)) {
                throw $bad("target '$id' has no shared archive");
            }
            $targets[$id] = self::archive($id, $shared, $bad);
        }

        return new self($version, $tag, $repository, $targets);
    }

    /** @param  array<string, mixed>  $a */
    private static function archive(string $id, array $a, \Closure $bad): PinnedTarget
    {
        $hash = fn(mixed $v) => is_string($v) && preg_match('~^[0-9a-f]{64}$~D', $v) === 1;
        $asset = $a['asset'] ?? null;
        if (! is_string($asset) || ! preg_match('~^sussurrante-whisper-core-[0-9.]+-[a-z0-9_.-]+\.tar\.gz$~D', $asset) || str_contains($asset, '..')) {
            throw $bad("$id: asset is not a core archive name");
        }
        if (! $hash($a['sha256'] ?? null) || ! is_int($a['size'] ?? null) || $a['size'] < 1) {
            throw $bad("$id: sha256 or size is wrong");
        }
        $files = $a['files'] ?? null;
        if (! is_array($files) || $files === []) {
            throw $bad("$id: files must not be empty");
        }
        foreach ($files as $name => $sha) {
            if (! is_string($name) || ! preg_match('~^[A-Za-z0-9][A-Za-z0-9._-]*$~D', $name) || str_contains($name, '..') || ! $hash($sha)) {
                throw $bad("$id: files has a bad entry '$name'");
            }
        }
        $library = CoreFiles::libraryFor($id);
        if (! isset($files[CoreFiles::CLI]) || ! isset($files[$library])) {
            throw $bad("$id: files must hold the cdylib ($library) and the CLI (" . CoreFiles::CLI . ')');
        }

        return new PinnedTarget($asset, $a['sha256'], $a['size'], $files);
    }

    /** The shared archive's pin for a target; a target the pin lacks is `platform_unsupported`. */
    public function forTarget(string $id): PinnedTarget
    {
        return $this->targets[$id] ?? throw Failure::of(ErrorCategory::PlatformUnsupported, "this package pins no Native core for $id (it pins: " . implode(', ', array_keys($this->targets)) . ')');
    }

    /** `<base>/<repository>/releases/download/<tag>/<asset>`; the base may carry a path. */
    public function assetUrl(string $base, PinnedTarget $target): string
    {
        return rtrim($base, '/') . "/{$this->repository}/releases/download/{$this->tag}/{$target->asset}";
    }
}
