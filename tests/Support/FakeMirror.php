<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Tests\Support;

use PHPUnit\Framework\TestCase;

/**
 * The real fake mirror (#41) as a child process: no test hook in the SDK, which reaches it
 * through `HF_ENDPOINT` like any user would. Skips the test when the mirror binary (`cargo build
 * -p sussurrante-whisper-conformance --bin mirror`, or SUSSURRANTE_WHISPER_MIRROR_BIN) or the
 * `silero-v6.2.0` file in the flat cache (`cargo xtask core fetch`) is missing.
 *
 * `silero-v6.2.0` (885 098 bytes) is the one real registry model the tests download: the
 * embedded registry's hashes are the real ones, and a cut or `slow` transfer of `base` would
 * take minutes.
 */
final class FakeMirror
{
    public const MODEL = 'silero-v6.2.0';

    public const SIZE = 885098;

    public const SHA256 = '2aa269b785eeb53a82983a20501ddf7c1d9c48e33ab63a41391ac6c9f7fb6987';

    private mixed $process = null;

    private string $casesDir;

    public string $endpoint = '';

    /** @param  array<string, array<string, mixed>>  $faults  case id => `mirror` block */
    public static function start(array $faults = [], int $slowChunk = 65536, int $slowDelayMs = 100, ?string $coreDir = null): self
    {
        $root = dirname(__DIR__, 3);
        $bin = getenv('SUSSURRANTE_WHISPER_MIRROR_BIN') ?: $root . '/target/debug/mirror';
        $flat = (getenv('SUSSURRANTE_WHISPER_CACHE_DIR') ?: getenv('HOME') . '/.cache/sussurrante-whisper') . '/models';
        foreach ([$bin, $flat . '/ggml-' . self::MODEL . '.bin'] as $needed) {
            if (! is_file($needed)) {
                $why = "$needed is missing (cargo build -p sussurrante-whisper-conformance --bin mirror; cargo xtask core fetch)";
                // CI must run these tests: a missing mirror there is a broken job, not a skip.
                getenv('CI') === 'true' ? TestCase::fail($why) : TestCase::markTestSkipped($why);
            }
        }
        $m = new self();
        $m->casesDir = sys_get_temp_dir() . '/whisper-mirror-cases-' . bin2hex(random_bytes(4));
        mkdir($m->casesDir . '/models', 0777, true);
        foreach ($faults as $id => $block) {
            file_put_contents("{$m->casesDir}/models/$id.json", json_encode([
                'id' => $id, 'spec' => 'conformance.md#the-fake-mirror', 'since' => '1.0', 'op' => 'download',
                'options' => ['model' => self::MODEL], 'mirror' => (object) $block, 'expect' => ['ok' => true],
            ], JSON_THROW_ON_ERROR));
        }
        $m->process = proc_open(
            [$bin, '--port', '0', '--registry', $root . '/spec/registry.json', '--models', $flat, '--cases', $m->casesDir,
                '--slow-chunk', (string) $slowChunk, '--slow-delay-ms', (string) $slowDelayMs,
                ...($coreDir === null ? [] : ['--core-dir', $coreDir])],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        stream_set_timeout($pipes[1], 15);
        $line = fgets($pipes[1]);
        if ($line === false || ! preg_match('~^listening (http://\S+)~', $line, $mm)) {
            proc_terminate($m->process);
            throw new \RuntimeException('the mirror did not start (or took over 15 s): ' . var_export($line, true));
        }
        $m->endpoint = $mm[1];

        return $m;
    }

    /** The base URL for one case: the mirror's fault prefix on the endpoint. */
    public function url(string $case = ''): string
    {
        return $case === '' ? $this->endpoint : "{$this->endpoint}/case/$case";
    }

    /** @return list<array<string, mixed>> */
    public function log(string $case = ''): array
    {
        $text = (string) file_get_contents($case === '' ? "{$this->endpoint}/_log" : "{$this->endpoint}/_log/$case");

        return array_map(fn(string $l) => json_decode($l, true), array_values(array_filter(explode("\n", $text))));
    }

    public function __destruct()
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        if (isset($this->casesDir)) {
            foreach (glob($this->casesDir . '/models/*') ?: [] as $f) {
                unlink($f);
            }
            @rmdir($this->casesDir . '/models');
            @rmdir($this->casesDir);
        }
    }
}
