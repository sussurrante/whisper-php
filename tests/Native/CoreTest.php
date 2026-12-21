<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Tests\Native;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Sussurrante\Whisper\Core\CoreFiles;
use Sussurrante\Whisper\Core\CoreState;
use Sussurrante\Whisper\Core\Pin;
use Sussurrante\Whisper\Core\Target;
use Sussurrante\Whisper\ErrorCategory;
use Sussurrante\Whisper\Exception\WhisperException;
use Sussurrante\Whisper\Tests\NativeCore;
use Sussurrante\Whisper\Tests\Support\CoreRelease;
use Sussurrante\Whisper\Tests\Support\DevPin;
use Sussurrante\Whisper\Tests\Support\FakeMirror;
use Sussurrante\Whisper\Tests\Support\TempCache;
use Sussurrante\Whisper\Whisper;

/** The real cdylib through the install, the pin and the version check. */
final class CoreTest extends TestCase
{
    use NativeCore;
    use TempCache {
        setUp as private setUpCache;
        tearDown as private tearDownCache;
    }

    protected function setUp(): void
    {
        $this->setUpCache();
        self::requireNative();
    }

    protected function tearDown(): void
    {
        putenv('SUSSURRANTE_WHISPER_HIDE_CPU_FEATURES');
        $this->tearDownCache();
    }

    private function category(callable $f): ?ErrorCategory
    {
        try {
            $f();
        } catch (WhisperException $e) {
            return $e->category();
        }

        return null;
    }

    public function test_a_core_that_reports_another_version_than_the_pin_is_core_version_mismatch(): void
    {
        // The pin lists the real files' hashes, so verification passes; only the version differs.
        $previous = DevPin::use(self::coreDir(), '9.9.9');
        try {
            $whisper = Whisper::create(model: self::modelPath(), coreDir: self::coreDir());
            try {
                $whisper->preload();
                $this->fail('expected core_version_mismatch');
            } catch (WhisperException $e) {
                $this->assertSame(ErrorCategory::CoreVersionMismatch, $e->category());
                $this->assertStringContainsString('9.9.9', $e->getMessage());
                $this->assertStringContainsString(DevPin::workspaceVersion(), $e->getMessage());
            }
        } finally {
            putenv(Pin::ENV . ($previous === false ? '' : "=$previous"));
        }
    }

    public function test_a_mismatch_is_a_different_error_from_not_installed_and_from_a_failed_verification(): void
    {
        $categories = [ErrorCategory::CoreVersionMismatch, ErrorCategory::CoreNotInstalled, ErrorCategory::CoreVerificationFailed];

        $this->assertCount(3, array_unique(array_map(fn($c) => $c->value, $categories)));
    }

    public function test_a_cpu_below_the_baseline_is_cpu_unsupported_before_any_load_and_never_falls_back(): void
    {
        $hide = Target::host()->features[0];
        putenv("SUSSURRANTE_WHISPER_HIDE_CPU_FEATURES=$hide");

        foreach (['auto', 'ffi'] as $adapter) {
            $whisper = Whisper::create(adapter: $adapter, model: self::modelPath(), coreDir: '/nonexistent/never/looked/at');
            $this->assertSame(ErrorCategory::CpuUnsupported, $this->category(fn() => $whisper->transcribe(self::fixture('jfk.wav'))), $adapter);
        }
        $this->assertSame(CoreState::Unsupported, Whisper::create(coreDir: self::coreDir())->core()->status()->state);
    }

    /** A separate process: a second copy of the cdylib at another path would load a second libomp next to the first (OMP Error #15). */
    #[RunInSeparateProcess]
    public function test_the_real_core_installed_from_the_mirror_transcribes(): void
    {
        $lib = CoreFiles::libraryFor(Target::host()->id);
        $cli = self::coreDir() . '/' . CoreFiles::CLI;
        $release = new CoreRelease([
            $lib => (string) file_get_contents(self::coreDir() . "/$lib"),
            CoreFiles::CLI => is_file($cli) ? (string) file_get_contents($cli) : 'cli stand-in',
            'LICENSE' => 'licence',
        ], version: DevPin::workspaceVersion());
        $previous = getenv(Pin::ENV);
        putenv(Pin::ENV . '=' . $release->pin);
        try {
            $mirror = FakeMirror::start(coreDir: $release->dir);
            $whisper = Whisper::create(model: self::modelPath(), cacheRoot: $this->cache, mirror: $mirror->url());

            $this->assertSame(ErrorCategory::CoreNotInstalled, $this->category(fn() => $whisper->transcribe(self::fixture('jfk.wav'))), 'a transcription never installs');
            $status = $whisper->core()->install();
            $text = $whisper->transcribe(self::fixture('jfk.wav'))->text;
        } finally {
            putenv(Pin::ENV . ($previous === false ? '' : "=$previous"));
            $release->remove();
        }

        $this->assertSame(CoreState::Installed, $status->state);
        $this->assertStringContainsString('ask not what your country can do for you', strtolower($text));
    }
}
