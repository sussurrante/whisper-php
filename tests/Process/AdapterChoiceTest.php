<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Tests\Process;

use PHPUnit\Framework\TestCase;
use Sussurrante\Whisper\Adapter\FfiAdapter;
use Sussurrante\Whisper\Core\Pin;
use Sussurrante\Whisper\Core\Target;
use Sussurrante\Whisper\ErrorCategory;
use Sussurrante\Whisper\Exception\WhisperException;
use Sussurrante\Whisper\Tests\Support\FakeCore;
use Sussurrante\Whisper\Whisper;

/**
 * `adapter: auto | ffi | process`. Each test that needs the FFI side to be unusable runs a real
 * PHP with `-d ffi.enable=0` (or `disable_functions=proc_open`) over a fake pinned core, so the
 * answer comes from the PHP configuration and not from a test seam; the seam
 * (`FfiAdapter::forceUnavailable`) only lets the in-process cases reach the same fork in the road.
 */
final class AdapterChoiceTest extends TestCase
{
    private ?FakeCore $core = null;

    protected function tearDown(): void
    {
        FfiAdapter::forceUnavailable(false);
        Target::useHost(null);
        putenv('SUSSURRANTE_WHISPER_HIDE_CPU_FEATURES');
        $this->core?->remove();
        $this->core = null;
    }

    private function fake(?string $body = null): FakeCore
    {
        // The marker says the CLI was exec'd at all, whatever the job did.
        return $this->core = new FakeCore($body ?? 'touch "$FAKE_RECORD/exec-ed"; echo \'' . FakeCore::OK . '\'');
    }

    /**
     * Runs a script in a fresh PHP, in the pinned fake core. With `$bare` it is `php -n` (no
     * configuration, so no ext-ffi), given only what the SDK needs.
     *
     * @param  list<string>  $ini
     * @param  array<string, string>  $env
     * @return array{int, string} exit code and everything it printed
     */
    private function php(array $ini, string $script, array $env = [], bool $bare = false, int $limit = 0): array
    {
        $file = sys_get_temp_dir() . '/whisper-choice-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($file, '<?php require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ";\n"
            . 'Sussurrante\Whisper\Core\Pin::useFile(' . var_export(Pin::defaultPath(), true) . ");\n" . $script);
        $command = [PHP_BINARY, '-d', 'display_errors=0'];
        if ($bare) {
            $command[] = '-n';
            $builtIn = trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' -n -r \'echo extension_loaded("mbstring") ? 1 : 0;\''));
            if ($builtIn !== '1') {
                array_push($command, '-d', 'extension_dir=' . ini_get('extension_dir'), '-d', 'extension=mbstring');
            }
        }
        foreach ($ini as $setting) {
            array_push($command, '-d', $setting);
        }
        $command[] = $file;
        $proc = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env + getenv());
        if ($limit > 0) {
            // A subprocess that hangs (the very thing under test) must fail the test, not the suite.
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);
            $out = '';
            $until = microtime(true) + $limit;
            while (proc_get_status($proc)['running'] && microtime(true) < $until) {
                $out .= (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
                usleep(20000);
            }
            $out .= (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
            if (proc_get_status($proc)['running']) {
                proc_terminate($proc, 9);
                $out .= '[the subprocess hung and was killed]';
            }
        } else {
            $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        }
        $code = proc_close($proc);
        @unlink($file);

        return [$code, $out];
    }

    private function create(string $adapter): string
    {
        return "\$w = Sussurrante\\Whisper\\Whisper::create(adapter: '$adapter', model: '/models/fake.bin', coreDir: " . var_export($this->core->dir, true) . ");\n";
    }

    public function test_auto_picks_the_process_adapter_when_ffi_is_disabled(): void
    {
        $this->fake();

        [$code, $out] = $this->php(['ffi.enable=0'], $this->create('auto') . 'echo $w->adapter(), "|", $w->transcribe("/a.wav")->text;');

        $this->assertSame(0, $code, $out);
        $this->assertSame('process|hello', $out);
        $this->assertNotNull($this->core->recorded('exec-ed'));
    }

    public function test_auto_picks_the_process_adapter_when_ext_ffi_is_not_loaded_at_all(): void
    {
        $this->fake();

        [$code, $out] = $this->php([], $this->create('auto') . 'var_dump(extension_loaded("ffi")); echo $w->adapter(), "|", $w->transcribe("/a.wav")->text;', bare: true);

        $this->assertSame(0, $code, $out);
        if (str_contains($out, 'bool(true)')) {
            // setup-php's macOS builds compile ext-ffi into the binary: `-n` cannot unload it.
            $this->markTestSkipped('ext-ffi is built into this PHP; the `ffi.enable=0` test covers the same choice');
        }
        $this->assertStringContainsString('bool(false)', $out, 'ext-ffi is not loaded');
        $this->assertStringEndsWith('process|hello', $out);
    }

    public function test_a_timeout_kills_the_cli_and_its_child_in_a_php_with_only_the_core_extensions(): void
    {
        // `php -n` has no ctype, posix or mbstring-less surprises: the kill path must not need them.
        $this->fake('sleep 300 & echo $! > "$FAKE_RECORD/child"; wait');

        [$code, $out] = $this->php([], $this->create('process') . 'try { $w->transcribe("/a.wav", timeout: 0.5); } catch (Sussurrante\Whisper\Exception\WhisperException $e) { echo $e->category()->value; }', bare: true);

        $this->assertSame('timeout', $out, "exit $code");
        $child = (int) trim((string) $this->core->recorded('child'));
        $this->assertGreaterThan(1, $child);
        if (is_dir('/proc/self')) {
            $this->assertFileDoesNotExist("/proc/$child/exe", 'the child is gone');
        } else {
            // macOS has no /proc: signal 0 asks whether the pid exists (launchd reaps the orphan a moment later).
            for ($try = 0; $try < 100 && posix_kill($child, 0); $try++) {
                usleep(20000);
            }
            $this->assertFalse(posix_kill($child, 0), 'the child is gone');
        }
    }

    public function test_an_explicit_ffi_with_ffi_disabled_says_which_setting_is_off(): void
    {
        if (! extension_loaded('ffi')) {
            $this->markTestSkipped('with no ext-ffi the message names the extension instead');
        }
        $this->fake();

        [, $out] = $this->php(['ffi.enable=0'], $this->create('ffi') . 'try { $w->transcribe("/a.wav"); } catch (Sussurrante\Whisper\Exception\WhisperException $e) { echo $e->getMessage(); }');

        $this->assertStringContainsString('ffi.enable is "0"', $out);
        $this->assertStringNotContainsString('(it is', $out);
    }

    /** @return iterable<string, array{string}> */
    public static function functionsTheAdapterCalls(): iterable
    {
        foreach (['proc_open', 'proc_get_status', 'proc_close', 'proc_terminate', 'stream_select', 'stream_set_blocking', 'hrtime'] as $function) {
            yield $function => [$function];
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('functionsTheAdapterCalls')]
    public function test_a_function_the_process_adapter_needs_being_disabled_is_adapter_unavailable_naming_it(string $function): void
    {
        $this->fake();

        [$code, $out] = $this->php(['disable_functions=' . $function], $this->create('process') . 'try { $w->transcribe("/a.wav"); echo "transcribed"; } catch (Sussurrante\Whisper\Exception\WhisperException $e) { echo $e->category()->value, ": ", $e->getMessage(); }');

        $this->assertStringStartsWith('adapter_unavailable: ', $out, "exit $code: $out");
        $this->assertStringContainsString($function, $out);
        $this->assertNull($this->core->recorded('exec-ed'));
    }

    public function test_the_hard_timeout_holds_with_posix_kill_scandir_and_the_kill_binary_unavailable(): void
    {
        // No posix_kill, no way to list processes, and no PATH to find `kill` by: only proc_terminate is left.
        $this->fake('/bin/sleep 300 & echo $! > "$FAKE_RECORD/child"; wait');
        $started = microtime(true);

        [$code, $out] = $this->php(['disable_functions=posix_kill,scandir'], $this->create('process') . 'try { $w->transcribe("/a.wav", timeout: 0.5); } catch (Sussurrante\Whisper\Exception\WhisperException $e) { echo $e->category()->value; }', ['PATH' => ''], bare: false, limit: 20);

        $this->assertSame('timeout', $out, "exit $code");
        $this->assertLessThan(10.0, microtime(true) - $started);
        $child = (int) trim((string) $this->core->recorded('child'));
        $child > 1 && @posix_kill($child, 9);
    }

    public function test_the_choice_is_logged_once_per_process(): void
    {
        $this->fake();
        $logger = "\$l = new class { public array \$lines = []; public function info(string \$m): void { \$this->lines[] = \$m; } };\n";

        [$code, $out] = $this->php(['ffi.enable=0'], $logger
            . "\$w = Sussurrante\\Whisper\\Whisper::create(adapter: 'auto', model: '/m.bin', coreDir: " . var_export($this->core->dir, true) . ', logger: $l);'
            . '$w->transcribe("/a.wav"); $w->transcribe("/a.wav"); echo count(array_filter($l->lines, fn($m) => str_contains($m, "adapter"))), "|", implode(";", $l->lines);');

        $this->assertSame(0, $code, $out);
        $this->assertStringStartsWith('1|', $out);
        $this->assertStringContainsString('process', $out);
    }

    public function test_an_explicit_ffi_with_ffi_disabled_is_adapter_unavailable(): void
    {
        $this->fake();

        [$code, $out] = $this->php(['ffi.enable=0'], $this->create('ffi') . 'try { $w->transcribe("/a.wav"); } catch (Sussurrante\Whisper\Exception\WhisperException $e) { echo $e->category()->value; }');

        $this->assertSame('adapter_unavailable', $out, "exit $code");
        $this->assertNull($this->core->recorded('exec-ed'), 'an explicit ffi never becomes the process adapter');
    }

    public function test_an_explicit_process_with_proc_open_disabled_is_adapter_unavailable(): void
    {
        $this->fake();

        [$code, $out] = $this->php(['disable_functions=proc_open'], $this->create('process') . 'try { $w->transcribe("/a.wav"); } catch (Sussurrante\Whisper\Exception\WhisperException $e) { echo $e->category()->value; }');

        $this->assertSame('adapter_unavailable', $out, "exit $code");
    }

    public function test_auto_with_ffi_disabled_and_proc_open_disabled_is_adapter_unavailable_for_both(): void
    {
        $this->fake();

        [$code, $out] = $this->php(['ffi.enable=0', 'disable_functions=proc_open'], $this->create('auto') . 'try { $w->transcribe("/a.wav"); } catch (Sussurrante\Whisper\Exception\WhisperException $e) { echo $e->category()->value; }');

        $this->assertSame('adapter_unavailable', $out, "exit $code");
    }

    public function test_auto_never_falls_back_to_the_process_adapter_on_cpu_unsupported_even_where_ffi_is_off(): void
    {
        if (PHP_OS_FAMILY !== 'Linux' || php_uname('m') !== 'x86_64') {
            $this->markTestSkipped('hides an x86-64 feature');
        }
        $this->fake();

        [$code, $out] = $this->php(['ffi.enable=0'], $this->create('auto') . 'try { $w->transcribe("/a.wav"); } catch (Sussurrante\Whisper\Exception\WhisperException $e) { echo $e->category()->value; }', ['SUSSURRANTE_WHISPER_HIDE_CPU_FEATURES' => 'avx2']);

        $this->assertSame('cpu_unsupported', $out, "exit $code");
        $this->assertNull($this->core->recorded('exec-ed'));
    }

    public function test_auto_never_falls_back_on_cpu_unsupported_from_the_cpuinfo(): void
    {
        $this->fake();
        FfiAdapter::forceUnavailable(true);
        $cpuinfo = (string) file_get_contents(__DIR__ . '/../fixtures/cpuinfo/x86_64-no-avx2.txt');
        Target::useHost('Linux', 'x86_64', 'glibc', '2.35', $cpuinfo);
        $whisper = Whisper::create(adapter: 'auto', model: '/m.bin', coreDir: $this->core->dir);

        $category = $this->category(fn() => $whisper->transcribe('/a.wav'));

        $this->assertSame(ErrorCategory::CpuUnsupported, $category);
        $this->assertNull($this->core->recorded('exec-ed'));
    }

    public function test_auto_never_falls_back_on_platform_unsupported(): void
    {
        $this->fake();
        FfiAdapter::forceUnavailable(true);
        Target::useHost('Linux', 'x86_64', 'musl', null, '');
        $whisper = Whisper::create(adapter: 'auto', model: '/m.bin', coreDir: $this->core->dir);

        $this->assertSame(ErrorCategory::PlatformUnsupported, $this->category(fn() => $whisper->transcribe('/a.wav')));
        $this->assertNull($this->core->recorded('exec-ed'));

        Target::useHost('Plan9', 'mips', null, null, '');
        $this->assertSame(ErrorCategory::PlatformUnsupported, $this->category(fn() => $whisper->transcribe('/a.wav')));
        $this->assertNull($this->core->recorded('exec-ed'));
    }

    public function test_an_explicit_process_adapter_refuses_cpu_unsupported_before_any_exec_too(): void
    {
        $this->fake();
        Target::useHost('Linux', 'x86_64', 'glibc', '2.35', (string) file_get_contents(__DIR__ . '/../fixtures/cpuinfo/x86_64-no-avx2.txt'));
        $whisper = Whisper::create(adapter: 'process', model: '/m.bin', coreDir: $this->core->dir);

        $this->assertSame(ErrorCategory::CpuUnsupported, $this->category(fn() => $whisper->transcribe('/a.wav')));
        $this->assertNull($this->core->recorded('exec-ed'));
    }

    public function test_auto_does_not_hide_a_tampered_library_behind_the_process_adapter(): void
    {
        $this->fake();
        FfiAdapter::forceUnavailable(false);
        $lib = $this->core->dir . '/' . \Sussurrante\Whisper\Core\CoreFiles::libraryFor(Target::host()->id);
        file_put_contents($lib, 'tampered');
        $whisper = Whisper::create(adapter: 'auto', model: '/m.bin', coreDir: $this->core->dir);

        $this->assertSame(ErrorCategory::CoreVerificationFailed, $this->category(fn() => $whisper->transcribe('/a.wav')));
        $this->assertNull($this->core->recorded('exec-ed'));
    }

    public function test_auto_falls_back_to_the_process_adapter_only_when_the_library_will_not_load(): void
    {
        if (! extension_loaded('ffi') || ! FfiAdapter::usable()) {
            $this->markTestSkipped('needs a PHP where FFI is usable, to see it fail to load the fake library');
        }
        $this->fake();
        $whisper = Whisper::create(adapter: 'auto', model: '/m.bin', coreDir: $this->core->dir);

        $this->assertSame('hello', $whisper->transcribe('/a.wav')->text, 'the fake library is not a shared object: dlopen fails, which is adapter_unavailable');
        $this->assertSame('process', $whisper->adapter());
    }

    private function category(callable $call): ErrorCategory
    {
        try {
            $call();
        } catch (WhisperException $e) {
            return $e->category();
        }
        $this->fail('expected a WhisperException');
    }
}
