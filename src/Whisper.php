<?php

declare(strict_types=1);

namespace Sussurrante\Whisper;

use Sussurrante\Whisper\Adapter\FfiAdapter;
use Sussurrante\Whisper\Adapter\ProcessAdapter;
use Sussurrante\Whisper\Core\Core;
use Sussurrante\Whisper\Core\Target;
use Sussurrante\Whisper\Exception\Failure;
use Sussurrante\Whisper\Exception\WhisperException;
use Sussurrante\Whisper\Models\CacheRoot;
use Sussurrante\Whisper\Models\Models;
use Sussurrante\Whisper\Models\Registry;

/**
 * Local speech-to-text over the Native core, through the FFI adapter or the process adapter (#44).
 * The Native core is resolved, verified against the pin and version-checked by `Core` (#42) before
 * the first load or exec; `coreDir` or SUSSURRANTE_WHISPER_CORE_DIR name a pre-built directory,
 * which is verified too.
 *
 * `adapter: 'auto'` (the default) is the FFI adapter where PHP can use FFI and the Native core
 * loads, and the process adapter otherwise. Only an `adapter_unavailable` from the FFI side moves
 * it to the process adapter: `platform_unsupported`, `cpu_unsupported`, a core that is not
 * installed or does not verify, and a version mismatch all surface (neither adapter could run
 * that core; a tampered library does not become a CLI run). `'ffi'` and `'process'` fail with
 * `adapter_unavailable` when that adapter cannot work, and never become the other.
 *
 * Under the FFI adapter: one loaded model per instance, loaded lazily, swapped when the model
 * changes, freed by `release()` and the destructor. Under the process adapter the model loads in
 * every job's own process, so `preload()` and `release()` have nothing to hold.
 */
final class Whisper implements Transcriber
{
    /** Logged at most once per process (the choice `auto` made). */
    private static bool $announced = false;

    private ?FfiAdapter $ffi = null;

    private ?ProcessAdapter $process = null;

    /** 'ffi' or 'process', once the adapter is resolved. */
    private ?string $chosen = null;

    private readonly ?object $logger;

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
        ?object $logger = null,
    ) {
        $this->logger = $logger;
    }

    /** A clone would share the model handle, and both objects would free it. */
    private function __clone() {}

    /**
     * The argument order is #19 Q8's. `logger` is any object with an `info()` method.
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
        if (is_string($ffmpeg) && ! preg_match('//u', $ffmpeg)) {
            throw Failure::of(ErrorCategory::InvalidOptions, 'the ffmpeg path is not valid UTF-8');
        }
        if ($ffmpeg === '') {
            throw Failure::of(ErrorCategory::InvalidOptions, "ffmpeg must be a path, false (off) or null (auto-detect), not ''");
        }
        if ($hfToken !== null && preg_match('~[\x00-\x20\x7f]~', $hfToken)) {
            throw Failure::of(ErrorCategory::InvalidOptions, 'hfToken holds whitespace or a control character');
        }

        return new self($adapter, $model, $threads, $timeout, $ffmpeg, new Models($cacheRoot, $hfEndpoint, $hfToken, $offline, $logger), new Core($cacheRoot, $mirror, $coreDir, $logger), $logger);
    }

    /** The same as `create()`, from a `Config`. */
    public static function fromConfig(Config $config): self
    {
        return self::create(
            $config->adapter,
            $config->model,
            $config->threads,
            $config->timeout,
            $config->cacheRoot,
            $config->coreDir,
            $config->ffmpeg,
            $config->logger,
            $config->hfEndpoint,
            $config->hfToken,
            $config->offline,
            $config->mirror,
        );
    }

    /** The Native core install: `install(?onProgress)` and `status()` (#19 Q13, ADR 0006). */
    public function core(): Core
    {
        return $this->core;
    }

    /** The target, the adapter `auto` would pick and why, and the core's install state. No side effect, never throws for them. */
    public function environment(): Environment
    {
        try {
            $target = Target::host()->id;
        } catch (WhisperException) {
            $target = null; // `core` carries the category and the message
        }
        $ffi = FfiAdapter::usable();
        $process = ProcessAdapter::usable();
        [$adapter, $reason] = match (true) {
            $this->adapter === 'ffi' => $ffi ? ['ffi', 'configured'] : [null, FfiAdapter::unusableReason()],
            $this->adapter === 'process' => $process ? ['process', 'configured'] : [null, ProcessAdapter::unusableReason()],
            $ffi => ['ffi', 'auto: PHP can use FFI here'],
            $process => ['process', 'auto: ' . FfiAdapter::unusableReason()],
            default => [null, 'neither adapter can work here: ' . FfiAdapter::unusableReason() . '; and ' . ProcessAdapter::unusableReason()],
        };

        return new Environment($target, $adapter, $reason, $this->core->status());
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
        if (! function_exists('hrtime')) {
            // Both adapters time the call with it.
            throw Failure::of(ErrorCategory::AdapterUnavailable, 'hrtime is disabled in this PHP (`disable_functions`): neither adapter can time a transcription without it');
        }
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
        $path = $this->load($model);
        $run = [];
        // `external_decoder`: a path, false (off) or absent (auto-detect), as the wire has it.
        if ($this->ffmpeg !== null) {
            $run['external_decoder'] = $this->ffmpeg;
        }
        if ($this->chosen === 'process') {
            // The adapter counts what it does before the exec (spooling a buffer, verifying the CLI) against the Timeout.
            $envelope = $this->processAdapter()->transcribe($path, $audio, $optionsJson, $run, $total, $started);
            if (($envelope['ok'] ?? false) !== true) {
                throw Failure::fromWire($envelope['error'] ?? null);
            }

            // The CLI's own Diagnostics, `load_ms` included: it loaded the model inside this call.
            $this->logWarnings($envelope['diag'] ?? []);

            return Transcript::fromArray($envelope['result'], $envelope['diag'] ?? []);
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
            ? $this->ffi->transcribeBuffer($this->handle, $audio->bytes, $optionsJson, $runJson)
            : $this->ffi->transcribeFile($this->handle, (string) $audio->path, $optionsJson, $runJson);
        if (($envelope['ok'] ?? false) !== true) {
            throw Failure::fromWire($envelope['error'] ?? null);
        }

        // The SDK loads the model before the call, so the core sees it as already loaded: the
        // spec's load_ms (null if already loaded) is the SDK's own measurement.
        $diagnostics = array_replace($envelope['diag'] ?? [], ['load_ms' => $this->loadMs]);

        $this->logWarnings($diagnostics);

        return Transcript::fromArray($envelope['result'], $diagnostics);
    }

    /** #19 Q16: the Diagnostics warnings also go to the logger, at `warning`. */
    private function logWarnings(array $diagnostics): void
    {
        if ($this->logger === null || ! method_exists($this->logger, 'warning')) {
            return;
        }
        foreach ($diagnostics['warnings'] ?? [] as $warning) {
            $this->logger->warning("sussurrante/whisper: {$warning['code']}: {$warning['message']}");
        }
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

    /**
     * The adapter in use, `'ffi'` or `'process'` (public API, kept in 1.x): what `auto` picks is decided here, the first
     * time, and checks the Native core as that adapter's first use does. Throws what the first
     * transcription would throw (never a fallback for the errors above).
     *
     * @return 'ffi'|'process'
     */
    public function adapter(): string
    {
        return $this->chosen ?? $this->resolveAdapter();
    }

    /** Resolves the model and the adapter lazily, then (FFI) loads or swaps the model. Returns the model's path. */
    private function load(?string $model): string
    {
        $this->loadMs = null;
        $model = $this->resolveModel($model ?? $this->model);
        $this->adapter();
        if ($this->chosen === 'ffi') {
            if ($this->handle !== null && $this->loadedModel !== $model) {
                $this->release();
            }
            if ($this->handle === null) {
                $loadStarted = hrtime(true);
                $this->handle = $this->ffi->loadModel($model);
                $this->loadedModel = $model;
                $this->loadMs = intdiv((int) (hrtime(true) - $loadStarted), 1_000_000);
            }
        }

        return $model;
    }

    /** @return 'ffi'|'process' */
    private function resolveAdapter(): string
    {
        if ($this->adapter === 'ffi') {
            $this->openFfi();

            return $this->chosen = 'ffi';
        }
        if ($this->adapter === 'process') {
            $this->processAdapter()->check();

            return $this->chosen = 'process';
        }
        // auto
        if (FfiAdapter::usable()) {
            try {
                $this->openFfi();
                $this->announce('using the ffi adapter');

                return $this->chosen = 'ffi';
            } catch (WhisperException $e) {
                // Only "FFI cannot work here" moves to the process adapter. Anything else (an unsupported
                // platform or CPU, a core that is missing, tampered or of another version) is the answer.
                if ($e->category() !== ErrorCategory::AdapterUnavailable) {
                    throw $e;
                }
                $why = $e->getMessage();
            }
        } else {
            $why = FfiAdapter::unusableReason();
        }
        if (! ProcessAdapter::usable()) {
            throw Failure::of(ErrorCategory::AdapterUnavailable, "neither adapter can work here: $why; and " . ProcessAdapter::unusableReason());
        }
        $this->processAdapter()->check();
        $this->announce("using the process adapter: $why");

        return $this->chosen = 'process';
    }

    private function openFfi(): void
    {
        if ($this->ffi !== null) {
            return;
        }
        if (! FfiAdapter::usable()) {
            throw Failure::of(ErrorCategory::AdapterUnavailable, FfiAdapter::unusableReason());
        }
        // Target resolution, the install and the pinned hash come before any dlopen; nothing
        // here ever falls back to another adapter (platform_unsupported, cpu_unsupported).
        $ffi = FfiAdapter::open($this->core->verifiedLibrary());
        $pinned = $this->core->pinnedVersion();
        $reported = $ffi->coreVersion();
        if ($reported !== $pinned) {
            throw Failure::of(ErrorCategory::CoreVersionMismatch, 'the Native core reports version ' . ($reported ?? 'none') . " but this package pins $pinned: run `vendor/bin/sussurrante-whisper install` to install the pinned core");
        }
        $this->ffi = $ffi;
    }

    private function processAdapter(): ProcessAdapter
    {
        return $this->process ??= new ProcessAdapter($this->core);
    }

    /** The adapter `auto` chose, once per process (#10 item 9). */
    private function announce(string $message): void
    {
        if (self::$announced || $this->logger === null || ! method_exists($this->logger, 'info')) {
            return;
        }
        self::$announced = true;
        $this->logger->info("sussurrante/whisper: $message");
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
