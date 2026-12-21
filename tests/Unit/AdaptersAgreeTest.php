<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Tests\Unit;

use PHPUnit\Framework\TestCase;

/** The script that proves the two adapters agree (`tests/conformance/adapters_agree.php`) can fail, and only for the right reasons. */
final class AdaptersAgreeTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/whisper-agree-' . bin2hex(random_bytes(5));
        mkdir("{$this->dir}/cases", 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private const RESULT = ['text' => 'hi', 'language' => 'en', 'language_probability' => 0.5, 'duration_ms' => 10, 'segments' => []];

    /** @param  array<string, mixed>  $diag */
    private static function ok(string $case, string $adapter, array $diag = []): array
    {
        return ['case' => $case, 'package' => 'php', 'adapter' => $adapter, 'envelope' => ['ok' => true, 'result' => self::RESULT, 'diag' => array_replace(['adapter' => $adapter, 'threads' => 4, 'core_ms' => 10, 'load_ms' => null], $diag)]];
    }

    private static function skip(string $case, string $adapter): array
    {
        return ['case' => $case, 'package' => 'php', 'adapter' => $adapter, 'skipped' => 'environment', 'reason' => 'x'];
    }

    /**
     * @param  list<array<string, mixed>>  $ffi
     * @param  list<array<string, mixed>>  $process
     * @param  array<string, list<string>>  $requires  case id => its `requires`
     * @return array{int, string}
     */
    private function compare(array $ffi, array $process, array $requires = []): array
    {
        foreach ($requires as $id => $tags) {
            file_put_contents("{$this->dir}/cases/$id.json", json_encode(['id' => $id, 'requires' => $tags]));
        }
        foreach (['ffi' => $ffi, 'process' => $process] as $name => $lines) {
            file_put_contents("{$this->dir}/$name.jsonl", implode("\n", array_map('json_encode', $lines)) . "\n");
        }
        $proc = proc_open([PHP_BINARY, dirname(__DIR__) . '/conformance/adapters_agree.php', "{$this->dir}/ffi.jsonl", "{$this->dir}/process.jsonl", '--cases', "{$this->dir}/cases"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);

        return [proc_close($proc), $out];
    }

    public function test_identical_runs_agree(): void
    {
        [$code, $out] = $this->compare([self::ok('a', 'ffi')], [self::ok('a', 'process')]);

        $this->assertSame(0, $code, $out);
    }

    public function test_timings_and_the_adapter_name_in_diagnostics_are_not_compared(): void
    {
        [$code, $out] = $this->compare([self::ok('a', 'ffi', ['core_ms' => 10, 'load_ms' => null])], [self::ok('a', 'process', ['core_ms' => 999, 'load_ms' => 80])]);

        $this->assertSame(0, $code, $out);
    }

    public function test_a_different_non_timing_diagnostics_key_is_a_difference(): void
    {
        [$code, $out] = $this->compare([self::ok('a', 'ffi')], [self::ok('a', 'process', ['threads' => 2])]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('threads', $out);
    }

    public function test_a_success_whose_own_diagnostics_name_the_other_adapter_is_a_difference(): void
    {
        $lie = self::ok('a', 'process');
        $lie['envelope']['diag']['adapter'] = 'ffi';

        [$code] = $this->compare([self::ok('a', 'ffi')], [$lie]);

        $this->assertSame(1, $code);
    }

    public function test_an_environment_skip_on_one_side_is_tolerated_when_the_case_requires_an_adapter_tag(): void
    {
        [$code, $out] = $this->compare([self::ok('only-ffi', 'ffi')], [self::skip('only-ffi', 'process')], ['only-ffi' => ['adapter:ffi']]);

        $this->assertSame(0, $code, $out);
    }

    public function test_the_same_skip_without_an_adapter_tag_is_a_difference(): void
    {
        [$code] = $this->compare([self::ok('a', 'ffi')], [self::skip('a', 'process')], ['a' => ['network:mirror']]);

        $this->assertSame(1, $code);
    }

    public function test_a_case_in_one_run_only_is_a_difference(): void
    {
        [$code] = $this->compare([self::ok('a', 'ffi'), self::ok('b', 'ffi')], [self::ok('a', 'process')]);

        $this->assertSame(1, $code);
    }
}
