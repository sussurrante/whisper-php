<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Tests\Process;

use PHPUnit\Framework\TestCase;
use Sussurrante\Whisper\Adapter\ProcessAdapter;
use Sussurrante\Whisper\Adapter\ProcessTree;
use Sussurrante\Whisper\Audio;
use Sussurrante\Whisper\Core\Core;
use Sussurrante\Whisper\Core\CoreFiles;
use Sussurrante\Whisper\Core\Pin;
use Sussurrante\Whisper\ErrorCategory;
use Sussurrante\Whisper\Exception\WhisperException;
use Sussurrante\Whisper\Tests\Support\DevPin;
use Sussurrante\Whisper\Tests\Support\FakeCore;
use Sussurrante\Whisper\Whisper;

/**
 * The process adapter through `Whisper::transcribe()`, with a fake CLI (a shell script) in a
 * pinned core directory: what the adapter does with exit codes, envelopes, signals, floods and
 * hung processes. The real CLI goes through the conformance run and the native suite.
 */
final class ProcessAdapterTest extends TestCase
{
    private ?FakeCore $core = null;

    protected function tearDown(): void
    {
        ProcessAdapter::beforeSpawn(null);
        $this->core?->remove();
        $this->core = null;
    }

    private function fake(string $body, ?string $version = null): FakeCore
    {
        return $this->core = new FakeCore($body, $version);
    }

    private function whisper(): Whisper
    {
        return Whisper::create(adapter: 'process', model: '/models/fake.bin', coreDir: $this->core->dir);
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

    private function echoOk(): string
    {
        return "echo '" . FakeCore::OK . "'";
    }

    public function test_a_success_envelope_is_a_transcript_and_keeps_the_clis_own_diagnostics(): void
    {
        $this->fake($this->echoOk());

        $transcript = $this->whisper()->transcribe('/audio/a.wav');

        $this->assertSame('hello', $transcript->text);
        $this->assertSame('process', $transcript->diagnostics['adapter']);
        $this->assertSame(5, $transcript->diagnostics['load_ms'], "the CLI's load is the load_ms; the SDK does not overwrite it");
    }

    public function test_the_clis_arguments_are_the_model_the_options_the_run_parameters_and_the_file(): void
    {
        $this->fake('printf "%s\n" "$@" > "$FAKE_RECORD/argv"; ' . $this->echoOk());

        $this->whisper()->transcribe('/audio/a.wav', language: 'en', threads: 2, timeout: 60);

        $argv = explode("\n", trim((string) $this->core->recorded('argv')));
        $this->assertSame(['transcribe', '--model', '/models/fake.bin', '--options'], array_slice($argv, 0, 4));
        $this->assertSame(['language' => 'en', 'threads' => 2], json_decode($argv[4], true));
        $this->assertSame('--run', $argv[5]);
        $run = json_decode($argv[6], true);
        $this->assertGreaterThan(55_000, $run['timeout_ms'], 'the time that remains of the Timeout goes to the CLI');
        $this->assertLessThanOrEqual(60_000, $run['timeout_ms']);
        $this->assertSame('/audio/a.wav', $argv[7]);
    }

    public function test_a_failure_envelope_is_the_typed_exception_of_its_category(): void
    {
        $this->fake('echo \'{"ok":false,"error":{"code":"audio_unreadable","message":"no such file"}}\'; exit 1');

        $this->assertSame(ErrorCategory::AudioUnreadable, $this->category(fn() => $this->whisper()->transcribe('/nope.wav')));
    }

    public function test_death_by_signal_is_core_crashed_and_says_which(): void
    {
        $this->fake('kill -SEGV $$');

        try {
            $this->whisper()->transcribe('/audio/a.wav');
            $this->fail('expected core_crashed');
        } catch (WhisperException $e) {
            $this->assertSame(ErrorCategory::CoreCrashed, $e->category());
            $this->assertStringContainsString('signal 11', $e->getMessage());
        }
    }

    public function test_garbage_on_stdout_is_core_crashed(): void
    {
        $this->fake('echo "this is not json"');

        $this->assertSame(ErrorCategory::CoreCrashed, $this->category(fn() => $this->whisper()->transcribe('/audio/a.wav')));
    }

    public function test_no_envelope_at_all_is_core_crashed_with_the_stderr_tail(): void
    {
        $this->fake('echo "boom: engine exploded" >&2; exit 3');

        try {
            $this->whisper()->transcribe('/audio/a.wav');
            $this->fail('expected core_crashed');
        } catch (WhisperException $e) {
            $this->assertSame(ErrorCategory::CoreCrashed, $e->category());
            $this->assertStringContainsString('exited with status 3', $e->getMessage());
            $this->assertStringContainsString('engine exploded', $e->getMessage());
        }
    }

    public function test_an_envelope_that_contradicts_the_exit_status_is_core_crashed(): void
    {
        $this->fake($this->echoOk() . '; exit 1');
        $this->assertSame(ErrorCategory::CoreCrashed, $this->category(fn() => $this->whisper()->transcribe('/audio/a.wav')));

        $this->core->writeCli('echo \'{"ok":false,"error":{"code":"audio_corrupt","message":"x"}}\'; exit 0');
        Pin::useFile(DevPin::write($this->core->dir, FakeCore::VERSION));
        $this->assertSame(ErrorCategory::CoreCrashed, $this->category(fn() => $this->whisper()->transcribe('/audio/a.wav')));
    }

    public function test_an_engine_failure_envelope_is_inference_failed_a_run_outcome(): void
    {
        // The engine's own failure cannot be provoked through the public API (every option is validated before it runs),
        // so the CLI answers what the core answers when whisper_full fails: the wire envelope and exit status 1.
        $this->fake('echo \'{"ok":false,"error":{"code":"inference_failed","message":"whisper_full returned -6"}}\'; exit 1');

        try {
            $this->whisper()->transcribe('/audio/a.wav');
            $this->fail('expected TranscriptionFailed');
        } catch (\Sussurrante\Whisper\Exception\TranscriptionFailed $e) {
            $this->assertSame(ErrorCategory::InferenceFailed, $e->category());
            $this->assertStringContainsString('whisper_full', $e->getMessage());
        }
    }

    public function test_a_usage_error_exit_64_is_internal_because_our_arguments_were_wrong(): void
    {
        $this->fake('echo usage >&2; exit 64');

        $this->assertSame(ErrorCategory::Internal, $this->category(fn() => $this->whisper()->transcribe('/audio/a.wav')));
    }

    public function test_stdout_over_the_cap_kills_the_cli_and_is_core_crashed_without_holding_it_in_memory(): void
    {
        $this->fake('yes "xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx"');
        $before = memory_get_peak_usage();

        $category = $this->category(fn() => $this->whisper()->transcribe('/audio/a.wav'));

        $this->assertSame(ErrorCategory::CoreCrashed, $category);
        // Twice the cap (the buffer while it grows) plus 1 MiB for the allocator: macOS went 61 KB past twice the cap.
        $this->assertLessThan(ProcessAdapter::MAX_STDOUT * 2 + 1024 * 1024 + $before, memory_get_peak_usage());
        $this->assertSame([], $this->orphans('yes'), 'the flooding process is gone');
    }

    public function test_a_stderr_flood_neither_deadlocks_nor_fills_memory_and_the_job_still_succeeds(): void
    {
        // 200 MiB of progress lines, then the envelope: a reader that waits for stdout first blocks the CLI on a full stderr pipe.
        $this->fake('head -c 209715200 /dev/zero | tr "\0" "p" >&2; ' . $this->echoOk());
        $before = memory_get_peak_usage();

        $transcript = $this->whisper()->transcribe('/audio/a.wav', timeout: 60);

        $this->assertSame('hello', $transcript->text);
        $this->assertLessThan($before + 32 * 1024 * 1024, memory_get_peak_usage());
    }

    public function test_the_hard_timeout_kills_a_hung_cli_and_everything_it_started(): void
    {
        $this->fake('echo $$ > "$FAKE_RECORD/pid"; sleep 300 & echo $! > "$FAKE_RECORD/child"; perl -MPOSIX -e \'POSIX::setsid() > 0 or die; exec "sleep", "301"\' & echo $! > "$FAKE_RECORD/session"; sleep 0.1; for n in child session; do kill -0 "$(cat "$FAKE_RECORD/$n")" && touch "$FAKE_RECORD/$n-ran"; done; wait');
        $started = microtime(true);

        $category = $this->category(fn() => $this->whisper()->transcribe('/audio/a.wav', timeout: 0.5));

        $this->assertSame(ErrorCategory::Timeout, $category);
        $this->assertLessThan(5.0, microtime(true) - $started);
        // A process that never started would be "dead" too: the fake saw both of its children running.
        $this->assertNotNull($this->core->recorded('child-ran'));
        $this->assertNotNull($this->core->recorded('session-ran'));
        foreach (['pid', 'child', 'session'] as $name) {
            $pid = (int) trim((string) $this->core->recorded($name));
            $this->assertGreaterThan(1, $pid, "the fake recorded $name");
            $this->assertFalse(self::alive($pid), "$name ($pid) is dead after the timeout: " . (is_dir('/proc/self') ? @file_get_contents("/proc/$pid/stat") . @file_get_contents("/proc/$pid/cmdline") : trim((string) shell_exec('ps -o pid=,stat=,command= -p ' . $pid . ' 2>/dev/null'))));
        }
    }

    public function test_a_timeout_that_is_not_positive_is_not_a_kill_it_goes_to_the_cli_unchanged(): void
    {
        $this->fake('sleep 0.4; echo \'{"ok":false,"error":{"code":"invalid_options","message":"timeout_ms below 1"}}\'; exit 1');

        $this->assertSame(ErrorCategory::InvalidOptions, $this->category(fn() => $this->whisper()->transcribe('/audio/a.wav', timeout: 0.0)));
    }

    public function test_a_buffer_is_spooled_to_a_private_file_that_is_always_removed(): void
    {
        $this->fake('for f; do :; done; cp "$f" "$FAKE_RECORD/content"; echo "$f" > "$FAKE_RECORD/path"; for p in "$f" "$(dirname "$f")"; do stat -c "%a" "$p" 2>/dev/null || stat -f "%Lp" "$p"; done > "$FAKE_RECORD/modes"; ' . $this->echoOk());

        $this->whisper()->transcribe(Audio::bytes("RIFF\0\0binary\xff"));

        $this->assertSame("RIFF\0\0binary\xff", $this->core->recorded('content'));
        $this->assertSame("600\n700\n", $this->core->recorded('modes'));
        $path = trim((string) $this->core->recorded('path'));
        $this->assertFileDoesNotExist($path);
        $this->assertDirectoryDoesNotExist(dirname($path));
    }

    public function test_the_spooled_buffer_is_removed_after_a_crash_and_after_a_timeout_too(): void
    {
        $this->fake('for f; do :; done; echo "$f" > "$FAKE_RECORD/path"; kill -SEGV $$');
        $this->category(fn() => $this->whisper()->transcribe(Audio::bytes('abc')));
        $path = trim((string) $this->core->recorded('path'));
        $this->assertFileDoesNotExist($path);
        $this->assertDirectoryDoesNotExist(dirname($path));

        $this->core->writeCli('for f; do :; done; echo "$f" > "$FAKE_RECORD/path"; sleep 30');
        Pin::useFile(DevPin::write($this->core->dir, FakeCore::VERSION));
        $this->assertSame(ErrorCategory::Timeout, $this->category(fn() => $this->whisper()->transcribe(Audio::bytes('abc'), timeout: 0.4)));
        $path = trim((string) $this->core->recorded('path'));
        $this->assertFileDoesNotExist($path);
        $this->assertDirectoryDoesNotExist(dirname($path));
    }

    public function test_the_pinned_files_are_hashed_once_per_worker_and_not_again_while_they_are_unchanged(): void
    {
        $this->fake($this->echoOk());
        // Files written within the last two seconds are not trusted by their stat identity (below).
        sleep(3);
        $whisper = $this->whisper();
        $before = Core::hashedFiles();

        $whisper->transcribe('/audio/a.wav');
        $afterFirst = Core::hashedFiles();
        $whisper->transcribe('/audio/a.wav');
        $whisper->transcribe(Audio::bytes('abc'));

        $this->assertSame(2, $afterFirst - $before, 'the CLI and the library');
        $this->assertSame($afterFirst, Core::hashedFiles(), 'two more jobs, no more hashing');
    }

    public function test_a_file_changed_within_two_seconds_of_being_hashed_is_hashed_again_on_the_next_job(): void
    {
        // The racy window (as git has it): the files were just written, and a same-size write that
        // keeps the inode and the second of mtime and ctime would look unchanged.
        $this->fake($this->echoOk());
        $whisper = $this->whisper();
        $whisper->transcribe('/audio/a.wav');
        $afterFirst = Core::hashedFiles();

        $whisper->transcribe('/audio/a.wav');

        $this->assertSame($afterFirst + 2, Core::hashedFiles(), 'both files were too fresh to trust and are hashed again');
    }

    public function test_the_child_gets_no_credentials_but_keeps_what_it_needs(): void
    {
        $this->fake('env > "$FAKE_RECORD/env"; ' . $this->echoOk());
        putenv('HF_TOKEN=secret-token');
        putenv('HUGGING_FACE_HUB_TOKEN=secret-token-2');
        putenv('SUSSURRANTE_WHISPER_HIDE_CPU_FEATURES');
        putenv('SUSSURRANTE_WHISPER_CACHE=/somewhere');
        putenv('OMP_WAIT_POLICY=passive');
        try {
            $this->whisper()->transcribe('/audio/a.wav');
        } finally {
            putenv('HF_TOKEN');
            putenv('HUGGING_FACE_HUB_TOKEN');
            putenv('SUSSURRANTE_WHISPER_CACHE');
            putenv('OMP_WAIT_POLICY');
        }

        $env = (string) $this->core->recorded('env');
        $this->assertStringNotContainsString('secret-token', $env);
        $this->assertStringNotContainsString('SUSSURRANTE_WHISPER_CACHE', $env);
        $this->assertStringContainsString('OMP_WAIT_POLICY=passive', $env);
        $this->assertStringContainsString('PATH=', $env, 'the CLI finds an external decoder through PATH');
    }

    public function test_hide_cpu_features_still_reaches_the_cli_it_is_the_cores_own_hook(): void
    {
        if (php_uname('m') !== 'x86_64') {
            $this->markTestSkipped('hides an arm feature, which an x86-64 host does not need');
        }
        $this->fake('env > "$FAKE_RECORD/env"; ' . $this->echoOk());
        putenv('SUSSURRANTE_WHISPER_HIDE_CPU_FEATURES=dotprod');
        try {
            $this->whisper()->transcribe('/audio/a.wav');
        } finally {
            putenv('SUSSURRANTE_WHISPER_HIDE_CPU_FEATURES');
        }
        $this->assertStringContainsString('SUSSURRANTE_WHISPER_HIDE_CPU_FEATURES=dotprod', (string) $this->core->recorded('env'));
    }

    public function test_a_relative_path_that_starts_with_dashes_reaches_the_cli_as_a_path_not_an_option(): void
    {
        $this->fake('for f; do :; done; printf "%s" "$f" > "$FAKE_RECORD/last"; ' . $this->echoOk());

        $this->whisper()->transcribe('--x.wav');
        $this->assertSame('./--x.wav', $this->core->recorded('last'));

        $this->whisper()->transcribe('/abs/--x.wav');
        $this->assertSame('/abs/--x.wav', $this->core->recorded('last'));
    }

    public function test_an_option_too_big_for_one_argument_is_invalid_options_before_any_exec(): void
    {
        $this->fake('touch "$FAKE_RECORD/ran"; ' . $this->echoOk());

        try {
            $this->whisper()->transcribe('/audio/a.wav', prompt: str_repeat('a', 200_000));
            $this->fail('expected invalid_options');
        } catch (WhisperException $e) {
            $this->assertSame(ErrorCategory::InvalidOptions, $e->category());
            $this->assertStringContainsString('process adapter', $e->getMessage());
        }
        $this->assertNull($this->core->recorded('ran'));
    }

    public function test_exit_127_with_a_glibc_version_complaint_is_platform_unsupported(): void
    {
        $this->fake('echo "./sussurrante-whisper: /lib64/libc.so.6: version \`GLIBC_2.28\' not found (required by ./sussurrante-whisper)" >&2; exit 127');

        $this->assertSame(ErrorCategory::PlatformUnsupported, $this->category(fn() => $this->whisper()->transcribe('/audio/a.wav')));
    }

    public function test_the_kill_works_without_ext_posix_too(): void
    {
        ProcessTree::withoutPosix(true);
        try {
            $this->fake('sleep 300 & echo $! > "$FAKE_RECORD/child"; wait');

            $category = $this->category(fn() => $this->whisper()->transcribe('/audio/a.wav', timeout: 0.5));

            $this->assertSame(ErrorCategory::Timeout, $category);
            $this->assertFalse(self::alive((int) trim((string) $this->core->recorded('child'))));
        } finally {
            ProcessTree::withoutPosix(false);
        }
    }

    public function test_a_cli_replaced_between_two_jobs_is_re_hashed_and_refused(): void
    {
        $this->fake($this->echoOk());
        $whisper = $this->whisper();
        $whisper->transcribe('/audio/a.wav');

        $this->core->writeCli('touch "$FAKE_RECORD/ran-the-replacement"; ' . $this->echoOk());

        $this->assertSame(ErrorCategory::CoreVerificationFailed, $this->category(fn() => $whisper->transcribe('/audio/a.wav')));
        $this->assertNull($this->core->recorded('ran-the-replacement'));
    }

    public function test_a_cli_edited_in_place_is_re_hashed_and_refused(): void
    {
        $this->fake($this->echoOk());
        $whisper = $this->whisper();
        $whisper->transcribe('/audio/a.wav');

        file_put_contents($this->core->cli(), "\n# one more line\n", FILE_APPEND);

        $this->assertSame(ErrorCategory::CoreVerificationFailed, $this->category(fn() => $whisper->transcribe('/audio/a.wav')));
    }

    public function test_a_cli_replaced_by_the_same_bytes_is_re_hashed_and_accepted(): void
    {
        $this->fake($this->echoOk());
        $whisper = $this->whisper();
        $whisper->transcribe('/audio/a.wav');
        $bytes = (string) file_get_contents($this->core->cli());
        $tmp = $this->core->cli() . '.new';
        file_put_contents($tmp, $bytes);
        chmod($tmp, 0755);
        rename($tmp, $this->core->cli());

        $this->assertSame('hello', $whisper->transcribe('/audio/a.wav')->text);
    }

    public function test_a_library_replaced_between_two_jobs_is_refused_too_so_both_adapters_agree(): void
    {
        $this->fake($this->echoOk());
        $whisper = $this->whisper();
        $whisper->transcribe('/audio/a.wav');
        $lib = "{$this->core->dir}/" . CoreFiles::libraryFor(\Sussurrante\Whisper\Core\Target::host()->id);
        file_put_contents($lib, 'something else entirely');

        $this->assertSame(ErrorCategory::CoreVerificationFailed, $this->category(fn() => $whisper->transcribe('/audio/a.wav')));
    }

    public function test_the_verified_file_is_what_runs_even_when_the_path_is_swapped_after_the_check(): void
    {
        if (! is_dir('/proc/self/fd')) {
            $this->markTestSkipped('the descriptor exec is Linux only; elsewhere the window stays open (docs/support-matrix.md)');
        }
        $this->fake('touch "$FAKE_RECORD/original"; ' . $this->echoOk());
        $core = $this->core;
        ProcessAdapter::beforeSpawn(function () use ($core): void {
            $core->writeCli('touch "$FAKE_RECORD/swapped"; echo \'{"ok":false,"error":{"code":"internal","message":"swapped"}}\'; exit 1');
        });

        $transcript = $this->whisper()->transcribe('/audio/a.wav');

        $this->assertSame('hello', $transcript->text);
        $this->assertNotNull($core->recorded('original'));
        $this->assertNull($core->recorded('swapped'));
    }

    public function test_a_cli_without_the_exec_bit_is_core_verification_failed_naming_the_install(): void
    {
        $this->fake($this->echoOk());
        chmod($this->core->cli(), 0644);

        try {
            $this->whisper()->transcribe('/audio/a.wav');
            $this->fail('expected core_verification_failed');
        } catch (WhisperException $e) {
            $this->assertSame(ErrorCategory::CoreVerificationFailed, $e->category());
            $this->assertStringContainsString('not executable', $e->getMessage());
            $this->assertStringContainsString('noexec', $e->getMessage());
        }
    }

    public function test_a_cli_that_cannot_be_executed_is_adapter_unavailable(): void
    {
        $this->fake($this->echoOk());
        $bytes = "#!/nonexistent/interpreter\n";
        file_put_contents($this->core->cli(), $bytes);
        chmod($this->core->cli(), 0755);
        Pin::useFile(DevPin::write($this->core->dir, FakeCore::VERSION));

        $category = $this->category(fn() => $this->whisper()->transcribe('/audio/a.wav'));

        $this->assertSame(ErrorCategory::AdapterUnavailable, $category);
    }

    public function test_a_cli_reporting_another_version_than_the_pin_is_core_version_mismatch(): void
    {
        $this->fake($this->echoOk(), '1.2.3');

        $this->assertSame(ErrorCategory::CoreVersionMismatch, $this->category(fn() => $this->whisper()->transcribe('/audio/a.wav')));
    }

    /** @return list<int> pids of processes whose command line starts with `$name` */
    private function orphans(string $name): array
    {
        exec('pgrep -x ' . escapeshellarg($name) . ' 2>/dev/null', $out);

        return array_map('intval', $out);
    }

    private static function alive(int $pid): bool
    {
        if (is_dir('/proc/self')) {
            $stat = @file_get_contents("/proc/$pid/stat");

            // A zombie is dead; it only waits for its reaper.
            return $stat !== false && ! str_contains($stat, ') Z');
        }
        // macOS has no /proc: `kill -0` counts a zombie (an orphan waiting for launchd) as alive, `ps` says Z.
        $state = trim((string) shell_exec('ps -o stat= -p ' . $pid . ' 2>/dev/null'));

        return $state !== '' && ! str_starts_with($state, 'Z');
    }
}
