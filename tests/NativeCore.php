<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Where the model-backed tests find the Native core, the `base` model and a fixture. They are
 * skipped when any is missing (`cargo build -p sussurrante-whisper-cdylib` and
 * `cargo xtask core fetch` provide them; CI runs them).
 */
trait NativeCore
{
    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    private static function cacheRoot(): string
    {
        return getenv('SUSSURRANTE_WHISPER_CACHE_DIR') ?: (getenv('HOME') . '/.cache/sussurrante-whisper');
    }

    /** The directory holding the built cdylib (the SDK verifies it against a pin made from its own files, see DevPin). */
    private static function coreDir(): string
    {
        return getenv('SUSSURRANTE_WHISPER_CORE_DIR') ?: self::root() . '/target/debug';
    }

    private static function requireNative(): void
    {
        if (! extension_loaded('ffi')) {
            TestCase::markTestSkipped('ext-ffi is not loaded');
        }
        if (is_file(self::coreDir() . '/' . \Sussurrante\Whisper\Adapter\FfiAdapter::FILE) && getenv(\Sussurrante\Whisper\Core\Pin::ENV) === false) {
            \Sussurrante\Whisper\Tests\Support\DevPin::use(self::coreDir());
        }
        foreach ([self::coreDir() . '/' . \Sussurrante\Whisper\Adapter\FfiAdapter::FILE, self::modelPath(), self::fixture('jfk.wav')] as $f) {
            if (! is_file($f)) {
                TestCase::markTestSkipped("$f is missing");
            }
        }
    }

    private static function modelPath(): string
    {
        return self::cacheRoot() . '/models/ggml-base.bin';
    }

    private static function fixture(string $name): string
    {
        foreach ([self::root() . '/spec/conformance/fixtures/' . $name, self::cacheRoot() . '/fixtures/' . $name] as $p) {
            if (is_file($p)) {
                return $p;
            }
        }

        return self::cacheRoot() . '/fixtures/' . $name;
    }
}
