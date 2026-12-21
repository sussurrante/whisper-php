<?php

declare(strict_types=1);

namespace Sussurrante\Whisper;

use Sussurrante\Whisper\Adapter\FfiAdapter;
use Sussurrante\Whisper\Core\Core;
use Sussurrante\Whisper\Exception\Failure;
use Sussurrante\Whisper\Models\CacheRoot;
use Sussurrante\Whisper\Models\Models;
use Sussurrante\Whisper\Models\Registry;

/**
 * Local speech-to-text over the Native core. Thin slice (#34): the FFI adapter only, file
 * input only. The Native core is resolved, verified against the pin and version-checked by
 * `Core` (#42) before the first load; `coreDir` or SUSSURRANTE_WHISPER_CORE_DIR name a pre-built
 * directory, which is verified too.
 *
 * One loaded model per instance, loaded lazily, swapped when the model changes, freed by
 * `release()` and the destructor.
 */
final class Whisper implements Transcriber
{
    private ?FfiAdapter $ffi = null;

    private ?\FFI\CData $handle = null;

    private ?string $loadedModel = null;

    /** Milliseconds the last load() spent loading a model; null when it was already loaded. */
    private ?int $loadMs = null;

    private function __construct(
        private readonly string $adapter,
        private readonly ?string $model,
        private readonly ?int $threads,
        private readonly ?float $timeout,
        private readonly string|false|null $ffmpeg,
        private readonly Models $models,
        private readonly Core $core,
    ) {}

    /** A clone would share the model handle, and both objects would free it. */
    private function __clone() {}

    /**
     * The argument order is #19 Q8's. Not built in this slice: `cacheRoot`
     * and `logger` are accepted as null and raise InvalidUsage when set. `adapter: 'process'`
     * is accepted and fails with `adapter_unavailable` when first used (#44).
     *
     * @param  'auto'|'ffi'|'process'  $adapter
     * @param  ?string  $coreDir  a pre-built Native core directory (also SUSSURRANTE_WHISPER_CORE_DIR): checked against the pin like an install
     * @param  ?string  $mirror  the base URL core archives come from (also SUSSURRANTE_WHISPER_MIRROR; default https://github.com)
     * @param  string|false|null  $ffmpeg
     */
    public static function create(
        string $adapter = 'auto',
        ?string $model = null,
        ?int $threads = null,
        ?float $timeout = null,
        ?string $cacheRoot = null,
        ?string $coreDir = null,
        string|false|null $ffmpeg = null,
        ?object $logger = null,
        ?string $hfEndpoint = null,
        ?string $hfToken = null,
        ?bool $offline = null,
        ?string $mirror = null,
    ): self {
        if (! in_array($adapter, ['auto', 'ffi', 'process'], true)) {
            throw Failure::of(ErrorCategory::InvalidOptions, "unknown adapter '$adapter': expected auto, ffi or process");
        }
        if (is_string($ffmpeg) && ! mb_check_encoding($ffmpeg, 'UTF-8')) {
            throw Failure::of(ErrorCategory::InvalidOptions, 'the ffmpeg path is not valid UTF-8');
        }
        if ($ffmpeg === '') {
            throw Failure::of(ErrorCategory::InvalidOptions, "ffmpeg must be a path, false (off) or null (auto-detect), not ''");
        }
        if ($hfToken !== null && preg_match('~[\x00-\x20\x7f]~', $hfToken)) {
            throw Failure::of(ErrorCategory::InvalidOptions, 'hfToken holds whitespace or a control character');
        }

        return new self($adapter, $model, $threads, $timeout, $ffmpeg, new Models($cacheRoot, $hfEndpoint, $hfToken, $offline, $logger), new Core($cacheRoot, $mirror, $coreDir, $logger));
    }

    /** The Native core install: `install(?onProgress)` and `status()` (#19 Q13, ADR 0006). */
    public function core(): Core
    {
        return $this->core;
    }

    /** Model management: download, list, verify, prune (#19 Q13). */
    public function models(): Models
    {
        return $this->models;
    }

    public function transcribe(
        string|Audio $audio,
        ?string $model = null,
        ?string $language = null,
        ?string $prompt = null,
        ?int $threads = null,
        ?float $timeout = null,
    ): Transcript {
        $started = hrtime(true);
        $timeout ??= $this->timeout;
        $audio = is_string($audio) ? Audio::file($audio) : $audio;
        $options = array_filter([
            'language' => $language,
            'prompt' => $prompt,
            'threads' => $threads ?? $this->threads,
        ], fn($v) => $v !== null);

        $optionsJson = self::encode($options);
        $total = $timeout === null ? null : self::milliseconds($timeout);
        $ffi = $this->load($model);
        $run = [];
        // `external_decoder`: a path, false (off) or absent (auto-detect), as the wire has it.
        if ($this->ffmpeg !== null) {
            $run['external_decoder'] = $this->ffmpeg;
        }
        if ($total !== null) {
            // Hand-off (wire-format.md): the core gets the time that remains, so a lazy model load
            // inside this call counts against the Timeout. A non-positive Timeout goes through
            // unchanged: the core rejects it as invalid_options.
            $remaining = $total >= 1 ? $total - intdiv((int) (hrtime(true) - $started), 1_000_000) : $total;
            if ($total >= 1 && $remaining < 1) {
                throw Failure::of(ErrorCategory::Timeout, 'the timeout elapsed before the transcription started');
            }
            $run['timeout_ms'] = $remaining;
        }
        $runJson = self::encode($run);
        $envelope = $audio->bytes !== null
            ? $ffi->transcribeBuffer($this->handle, $audio->bytes, $optionsJson, $runJson)
            : $ffi->transcribeFile($this->handle, (string) $audio->path, $optionsJson, $runJson);
        if (($envelope['ok'] ?? false) !== true) {
            throw Failure::fromWire($envelope['error'] ?? null);
        }

        // The SDK loads the model before the call, so the core sees it as already loaded: the
        // spec's load_ms (null if already loaded) is the SDK's own measurement.
        $diagnostics = array_replace($envelope['diag'] ?? [], ['load_ms' => $this->loadMs]);

        return Transcript::fromArray($envelope['result'], $diagnostics);
    }

    /** @param  array<string, mixed>  $values */
    private static function encode(array $values): string
    {
        if ($values === []) {
            return '{}';
        }
        try {
            return json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (\JsonException $e) {
            throw Failure::of(ErrorCategory::InvalidOptions, 'an option is not valid UTF-8 text: ' . $e->getMessage(), $e);
        }
    }

    /** Seconds to whole milliseconds, rounding a positive fraction up so it never becomes 0. */
    private static function milliseconds(float $seconds): int
    {
        if (! is_finite($seconds)) {
            throw Failure::of(ErrorCategory::InvalidOptions, 'timeout must be a finite number of seconds');
        }

        return (int) ceil(round($seconds * 1000, 6));
    }

    public function preload(?string $model = null): void
    {
        $this->load($model);
    }

    public function release(): void
    {
        if ($this->handle !== null) {
            $this->ffi?->freeModel($this->handle);
        }
        $this->handle = null;
        $this->loadedModel = null;
    }

    public function __destruct()
    {
        $this->release();
    }

    /** Resolves the adapter and the library lazily, then loads or swaps the model. */
    private function load(?string $model): FfiAdapter
    {
        $this->loadMs = null;
        $model = $this->resolveModel($model ?? $this->model);
        if ($this->ffi === null) {
            if ($this->adapter === 'process') {
                throw Failure::of(ErrorCategory::AdapterUnavailable, 'the process adapter is not implemented yet (#44)');
            }
            // Target resolution, the install and the pinned hash come before any dlopen; nothing
            // here ever falls back to another adapter (platform_unsupported, cpu_unsupported).
            $ffi = FfiAdapter::open($this->core->libraryDirectory());
            $pinned = $this->core->pinnedVersion();
            $reported = $ffi->coreVersion();
            if ($reported !== $pinned) {
                throw Failure::of(ErrorCategory::CoreVersionMismatch, "the Native core reports version " . ($reported ?? 'none') . " but this package pins $pinned: run `vendor/bin/sussurrante-whisper install` to install the pinned core");
            }
            $this->ffi = $ffi;
        }
        if ($this->handle !== null && $this->loadedModel !== $model) {
            $this->release();
        }
        if ($this->handle === null) {
            $loadStarted = hrtime(true);
            $this->handle = $this->ffi->loadModel($model);
            $this->loadedModel = $model;
            $this->loadMs = intdiv((int) (hrtime(true) - $loadStarted), 1_000_000);
        }

        return $this->ffi;
    }

    /**
     * A model reference to the file to load (#14). Containing '/' it is a custom model path, left
     * to the Native core. Otherwise it is a Model ID (none given: the registry's default): it
     * must be in the registry, and its cached file must exist at the registry's size. Never
     * downloads.
     */
    private function resolveModel(?string $reference): string
    {
        $registry = Registry::embedded();
        $reference ??= $registry->default();
        if (str_contains($reference, "\0")) {
            throw Failure::of(ErrorCategory::InvalidOptions, 'the model reference contains a NUL byte');
        }
        if (str_contains($reference, '/')) {
            return $reference;
        }
        $entry = $registry->require($reference);
        if ($entry['kind'] !== 'transcription') {
            throw Failure::of(ErrorCategory::InvalidOptions, "'$reference' is a {$entry['kind']} model, not a transcription model");
        }
        $path = $this->models->path($reference);
        if (! CacheRoot::isRegular($path)) {
            throw Failure::of(ErrorCategory::ModelMissing, "model '$reference' is not in the cache ({$this->models->cacheRoot()}): run \$whisper->models()->download('$reference')");
        }
        if (filesize($path) !== $entry['size']) {
            throw Failure::of(ErrorCategory::ModelCorrupt, "$path is " . filesize($path) . " bytes, the registry says {$entry['size']}: remove it and run \$whisper->models()->download('$reference')");
        }

        return $path;
    }
}
