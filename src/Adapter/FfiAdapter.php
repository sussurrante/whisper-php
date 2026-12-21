<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Adapter;

use Sussurrante\Whisper\Core\VerifiedLibrary;
use Sussurrante\Whisper\ErrorCategory;
use Sussurrante\Whisper\Exception\Failure;

/**
 * The FFI adapter: the Native core's JSON C ABI through ext-ffi. One instance per library file per process: the
 * `FFI` object, and the C callback pointers that arrive with the abort hook (#36), are
 * process-wide statics (#13: a closure converted per job grows a worker's memory without bound,
 * so callbacks are converted once and per-job state goes through `user_data`).
 *
 * @internal
 */
final class FfiAdapter
{
    public const FILE = PHP_OS_FAMILY === 'Darwin' ? 'libsussurrante_whisper.dylib' : 'libsussurrante_whisper.so';

    private const CDEF = <<<'C'
        typedef unsigned long uintptr_t;
        typedef unsigned long size_t;
        typedef struct wsp_model wsp_model;
        char *wsp_info(void);
        wsp_model *wsp_model_load(const char *path, char **error_envelope);
        char *wsp_transcribe_file_run(wsp_model *model, const char *path, const char *options_json,
                                      const char *run_json, int (*abort)(void *), void *user_data);
        char *wsp_transcribe_buffer(wsp_model *model, const char *data, size_t len,
                                    const char *options_json, const char *run_json,
                                    int (*abort)(void *), void *user_data);
        void wsp_model_free(wsp_model *model);
        void wsp_string_free(char *s);
        C;

    /** @var array<string, self> */
    private static array $loaded = [];

    /** @var (callable(string, int): void)|null */
    private static $trace = null;

    /**
     * Test seam: called with ('returned'|'freed', address) for every string the core returns and
     * every string released through wsp_string_free, so ownership can be asserted exactly.
     *
     * @param  (callable(string, int): void)|null  $trace
     */
    public static function trace(?callable $trace): void
    {
        self::$trace = $trace;
    }

    private static bool $forcedUnavailable = false;

    /** Tests only: make `usable()` false, as a PHP with FFI disabled would. */
    public static function forceUnavailable(bool $force): void
    {
        self::$forcedUnavailable = $force;
    }

    /**
     * Whether this PHP can use FFI at all: ext-ffi is loaded and `ffi.enable` lets this SAPI
     * call `FFI::cdef` (`1`, or `preload`, the default, which allows the CLI and nothing else). Says
     * nothing about the Native core loading; that is `open()`.
     */
    public static function usable(): bool
    {
        if (self::$forcedUnavailable || ! extension_loaded('ffi') || ! class_exists(\FFI::class, false)) {
            return false;
        }
        $enable = strtolower((string) ini_get('ffi.enable'));
        if (in_array($enable, ['1', 'true', 'on', 'yes'], true)) {
            return true;
        }

        return $enable === 'preload' && in_array(PHP_SAPI, ['cli', 'phpdbg'], true);
    }

    private function __construct(private readonly \FFI $ffi) {}

    /**
     * Loads the core library `Core` verified, through the descriptor it was hashed through.
     *
     * @internal
     */
    public static function open(VerifiedLibrary $library): self
    {
        $file = $library->path;
        if (isset(self::$loaded[$file])) {
            return self::$loaded[$file];
        }
        if (! self::usable()) {
            throw Failure::of(ErrorCategory::AdapterUnavailable, self::unusableReason());
        }
        try {
            $ffi = \FFI::cdef(self::CDEF, $library->loadPath());
        } catch (\FFI\Exception $e) {
            throw Failure::of(ErrorCategory::AdapterUnavailable, "FFI could not load $file: " . $e->getMessage(), $e);
        }

        return self::$loaded[$file] = new self($ffi);
    }

    /** Why `usable()` is false, in words that name the setting. */
    public static function unusableReason(): string
    {
        return match (true) {
            ! extension_loaded('ffi') => 'the ffi adapter needs ext-ffi, which is not loaded',
            self::$forcedUnavailable => 'the ffi adapter was switched off',
            default => 'the ffi adapter is not allowed here: ffi.enable is "' . ini_get('ffi.enable') . '" and the ' . PHP_SAPI . ' SAPI needs "1" (or "preload", which allows the CLI only)',
        };
    }

    /** The version the loaded Native core reports (`wsp_info`), null when it says none. */
    public function coreVersion(): ?string
    {
        // wire-format.md: `info` is a bare object, not an envelope.
        $info = $this->decode($this->take($this->ffi->wsp_info()));
        $version = $info['core_version'] ?? null;

        return is_string($version) ? $version : null;
    }

    /** Loads a model; the handle must reach `freeModel()`. */
    public function loadModel(string $path): \FFI\CData
    {
        $error = $this->ffi->new('char*');
        $model = $this->ffi->wsp_model_load($path, \FFI::addr($error));
        // FFI turns a NULL pointer return into PHP null.
        if ($model === null) {
            $envelope = \FFI::isNull($error) ? '' : $this->take($error);
            throw Failure::fromWire($this->decode($envelope)['error'] ?? null);
        }

        return $model;
    }

    public function freeModel(\FFI\CData $model): void
    {
        $this->ffi->wsp_model_free($model);
    }

    /** @return array<string, mixed> The decoded envelope */
    public function transcribeFile(\FFI\CData $model, string $path, string $optionsJson, string $runJson = '{}'): array
    {
        // No abort callback and no user_data yet: the abort surface is not declared (#36 added
        // the hook; wiring it is a later ticket).
        return $this->decode($this->take($this->ffi->wsp_transcribe_file_run($model, $path, $optionsJson, $runJson, null, null)));
    }

    /** @return array<string, mixed> The decoded envelope */
    public function transcribeBuffer(\FFI\CData $model, string $bytes, string $optionsJson, string $runJson = '{}'): array
    {
        // The PHP string's own buffer is passed with its length: no copy, embedded NULs are fine.
        return $this->decode($this->take($this->ffi->wsp_transcribe_buffer($model, $bytes, strlen($bytes), $optionsJson, $runJson, null, null)));
    }

    /** Copies a returned C string into PHP and frees it through the ABI. */
    private function take(?\FFI\CData $ptr): string
    {
        if ($ptr === null || \FFI::isNull($ptr)) {
            throw Failure::of(ErrorCategory::Internal, 'the Native core returned a NULL string');
        }
        $address = self::$trace === null ? 0 : $this->ffi->cast('uintptr_t', $ptr)->cdata;
        self::$trace === null || (self::$trace)('returned', $address);
        try {
            return \FFI::string($ptr);
        } finally {
            $this->free($ptr, $address);
        }
    }

    /** The one place a returned string is released through the ABI. */
    private function free(\FFI\CData $ptr, int $address): void
    {
        $this->ffi->wsp_string_free($ptr);
        self::$trace === null || (self::$trace)('freed', $address);
    }

    /** @return array<string, mixed> */
    private function decode(string $json): array
    {
        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw Failure::of(ErrorCategory::Internal, 'the Native core returned invalid JSON: ' . $e->getMessage(), $e);
        }

        return is_array($data) ? $data : throw Failure::of(ErrorCategory::Internal, 'the Native core returned a non-object envelope');
    }
}
