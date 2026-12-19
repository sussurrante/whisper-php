<?php

declare(strict_types=1);

namespace Sussurrante\Whisper;

use Sussurrante\Whisper\Adapter\FfiLibrary;
use Sussurrante\Whisper\Exception\Failure;

/**
 * Local speech-to-text over the Native core. Thin slice (#34): the FFI adapter only, file
 * input only, `model` is a path to a model file (registry IDs arrive with model management,
 * #43), and the Native core is found through `coreDir` or SUSSURRANTE_WHISPER_CORE_DIR
 * (TEMPORARY until core install and target resolution, #42).
 *
 * One loaded model per instance, loaded lazily, swapped when the model changes, freed by
 * `release()` and the destructor.
 */
final class Whisper implements Transcriber
{
    private ?FfiLibrary $library = null;

    private ?\FFI\CData $handle = null;

    private ?string $loadedModel = null;

    private function __construct(
        private readonly string $adapter,
        private readonly ?string $model,
        private readonly ?int $threads,
        private readonly ?string $coreDir,
    ) {}

    /**
     * @param  'auto'|'ffi'|'process'  $adapter
     * @param  ?string  $coreDir  TEMPORARY: the directory holding the built Native core library
     */
    public static function create(
        string $adapter = 'auto',
        ?string $model = null,
        ?int $threads = null,
        ?string $coreDir = null,
    ): self {
        if (! in_array($adapter, ['auto', 'ffi', 'process'], true)) {
            throw Failure::of(ErrorCategory::InvalidOptions, "unknown adapter '$adapter': expected auto, ffi or process");
        }

        return new self($adapter, $model, $threads, $coreDir);
    }

    public function transcribe(
        string|Audio $audio,
        ?string $model = null,
        ?string $language = null,
        ?string $prompt = null,
        ?int $threads = null,
        mixed ...$unknown,
    ): Transcript {
        if ($unknown !== []) {
            throw Failure::of(ErrorCategory::InvalidOptions, 'unknown option(s): ' . implode(', ', array_keys($unknown)));
        }
        $path = is_string($audio) ? Audio::file($audio)->path : $audio->path;
        $options = array_filter([
            'language' => $language,
            'prompt' => $prompt,
            'threads' => $threads ?? $this->threads,
        ], fn($v) => $v !== null);

        $library = $this->load($model);
        $envelope = $library->transcribeFile(
            $this->handle,
            $path,
            $options === [] ? '{}' : json_encode($options, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        );
        if (($envelope['ok'] ?? false) !== true) {
            throw Failure::fromWire($envelope['error'] ?? null);
        }

        return Transcript::fromArray($envelope['result'], $envelope['diag'] ?? []);
    }

    public function preload(?string $model = null): void
    {
        $this->load($model);
    }

    public function release(): void
    {
        if ($this->handle !== null) {
            $this->library?->freeModel($this->handle);
        }
        $this->handle = null;
        $this->loadedModel = null;
    }

    public function __destruct()
    {
        $this->release();
    }

    /** Resolves the adapter and the library lazily, then loads or swaps the model. */
    private function load(?string $model): FfiLibrary
    {
        $model ??= $this->model;
        if ($model === null) {
            throw Failure::of(ErrorCategory::InvalidOptions, 'no model: pass one to create() or transcribe() (the registry default arrives with model management)');
        }
        if (str_contains($model, "\0")) {
            throw Failure::of(ErrorCategory::InvalidOptions, 'the model path contains a NUL byte');
        }
        if ($this->library === null) {
            if ($this->adapter === 'process') {
                throw Failure::of(ErrorCategory::AdapterUnavailable, 'the process adapter is not implemented yet');
            }
            $dir = $this->coreDir ?? (getenv('SUSSURRANTE_WHISPER_CORE_DIR') ?: null);
            if ($dir === null) {
                throw Failure::of(ErrorCategory::CoreNotInstalled, 'the Native core is not installed (set coreDir or SUSSURRANTE_WHISPER_CORE_DIR; the install step arrives with #42)');
            }
            $this->library = FfiLibrary::open($dir);
        }
        if ($this->handle !== null && $this->loadedModel !== $model) {
            $this->release();
        }
        if ($this->handle === null) {
            $this->handle = $this->library->loadModel($model);
            $this->loadedModel = $model;
        }

        return $this->library;
    }
}
