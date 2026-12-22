<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Sussurrante\Whisper\Tests\Support\DevPin;
use Sussurrante\Whisper\Tests\Support\FakeCore;

/**
 * The PHP conformance driver's bench mode (#48, #22 Q4): `driver.php --bench <repeats>` times each
 * public call from outside and writes JSONL records, judging nothing. These tests run it over a
 * fake pinned core whose CLI is a shell script, so the process adapter's records are checked with
 * no engine (the FFI records and the real numbers come from `cargo xtask bench`).
 */
final class BenchDriverTest extends TestCase
{
    private string $dir;

    private ?FakeCore $core = null;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/whisper-bench-' . bin2hex(random_bytes(5));
        mkdir($this->dir, 0777, true);
        file_put_contents("{$this->dir}/model.bin", 'not a model');
        file_put_contents("{$this->dir}/a.wav", 'not audio');
        file_put_contents("{$this->dir}/jobs.json", json_encode([
            'model' => 'tiny',
            'model_path' => "{$this->dir}/model.bin",
            'model_sha256' => str_repeat('a', 64),
            'jobs' => [['fixture' => 'en_clean', 'path' => "{$this->dir}/a.wav", 'fixture_sha256' => str_repeat('b', 64), 'duration_ms' => 11000, 'language' => 'en', 'threads' => 2]],
        ]));
        file_put_contents("{$this->dir}/host.json", json_encode([
            'machine' => null, 'indicative' => true, 'cpu_model' => 'X', 'os' => 'Linux', 'kernel' => 'k', 'cores' => 4,
            'load1_before' => 0.1, 'target' => 't', 'core_version' => FakeCore::VERSION, 'engine_commit' => 'e',
        ]));
    }

    protected function tearDown(): void
    {
        $this->core?->remove();
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private const ENVELOPE = '{"ok":true,"result":{"text":"hello","language":"en","language_probability":0.5,"duration_ms":11000,"segments":[]},"diag":{"adapter":"process","target":"t","core_version":"7.7.7","engine_commit":"e","threads":2,"available_cores":4,"load_ms":5,"decode_ms":1,"inference_ms":3,"core_ms":10,"decoder":"wav","filtered_segments":0,"warnings":[]}}';

    /** @param  list<string>  $extra @return array{int, string, list<array<string, mixed>>} */
    private function bench(string $repeats, array $extra = [], string $adapter = 'process'): array
    {
        $this->core = new FakeCore("echo \"\$\$\" >> \"\$FAKE_RECORD/calls\"; echo '" . self::ENVELOPE . "'");
        $pin = DevPin::write($this->core->dir, FakeCore::VERSION);
        $command = [PHP_BINARY, '-d', 'display_errors=0', dirname(__DIR__) . '/conformance/driver.php', '--bench', $repeats,
            '--jobs', "{$this->dir}/jobs.json", '--host', "{$this->dir}/host.json", '--out', "{$this->dir}/out.jsonl",
            '--adapter', $adapter, '--core-pin', $pin, ...$extra];
        $proc = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['SUSSURRANTE_WHISPER_CORE_DIR' => $this->core->dir, 'FAKE_RECORD' => $this->core->record] + getenv());
        $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        $code = proc_close($proc);
        $records = is_file("{$this->dir}/out.jsonl") ? array_map(fn($l) => json_decode($l, true, 512, JSON_THROW_ON_ERROR), array_filter(explode("\n", (string) file_get_contents("{$this->dir}/out.jsonl")))) : [];

        return [$code, $out, array_values($records)];
    }

    public function test_the_process_adapter_records_every_call_as_a_first_transcription(): void
    {
        [$code, $out, $records] = $this->bench('3');

        $this->assertSame(0, $code, $out);
        $this->assertCount(3, $records);
        // One discarded call primes the CLI binary and the model in the page cache: 4 execs, 3 records.
        $this->assertCount(4, array_filter(explode("\n", (string) $this->core->recorded('calls'))));
        foreach ($records as $i => $r) {
            $this->assertSame('first', $r['mode'], 'the process adapter loads the model on every call');
            $this->assertSame('process', $r['adapter']);
            $this->assertSame('php', $r['package']);
            $this->assertSame('tiny', $r['model']);
            $this->assertSame('en_clean', $r['fixture']);
            $this->assertSame(11000, $r['duration_ms']);
            $this->assertSame(2, $r['threads']);
            $this->assertSame($i, $r['repeat']);
            $this->assertSame(10, $r['diag']['core_ms']);
            $this->assertSame('hello', $r['text']);
            $this->assertGreaterThan(0, $r['wall_ms']);
            $this->assertIsInt($r['peak_rss_kb'], 'the child\'s peak RSS, from RUSAGE_CHILDREN');
            $this->assertSame('X', $r['host']['cpu_model']);
            $this->assertStringStartsWith('PHP ' . PHP_VERSION, $r['host']['runtime']);
            $this->assertGreaterThanOrEqual($r['start_unix_ms'], $r['end_unix_ms']);
        }
    }

    public function test_a_core_failure_is_a_hard_error_not_a_record(): void
    {
        $this->core = new FakeCore('echo \'{"ok":false,"error":{"code":"model_load_failed","message":"x"}}\'');
        $pin = DevPin::write($this->core->dir, FakeCore::VERSION);
        $proc = proc_open([PHP_BINARY, '-d', 'display_errors=0', dirname(__DIR__) . '/conformance/driver.php', '--bench', '1', '--jobs', "{$this->dir}/jobs.json", '--out', "{$this->dir}/out.jsonl", '--adapter', 'process', '--core-pin', $pin], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['SUSSURRANTE_WHISPER_CORE_DIR' => $this->core->dir] + getenv());
        stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        $this->assertNotSame(0, proc_close($proc));
        $this->assertFileDoesNotExist("{$this->dir}/out.jsonl");
        $this->assertStringContainsString('bench', $err);
    }

    public function test_bench_is_not_a_conformance_run(): void
    {
        [$code, $out] = $this->bench('1', ['--cases', "{$this->dir}/nothing"]);

        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('--bench', $out);
    }
}
