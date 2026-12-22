<?php

/**
 * The PHP conformance driver's bench mode (#48, #22 Q4): `driver.php --bench <repeats> ...`.
 *
 * It times each public call from outside and writes one JSONL record per call (the timings, the CPU
 * time, the peak RSS and the Diagnostics the SDK returned), judging nothing. The summariser
 * (`bench/`) reads the records. One process serves one model and one adapter, so that
 * `ru_maxrss`, a process-lifetime maximum, is that model's peak: under FFI it is the host's own
 * (with the host's RSS before the load in `rss_before_load_kb`); under the process adapter it is the
 * largest child's, `getrusage(RUSAGE_CHILDREN)`, which is the CLI that held the model.
 *
 * Per job (a fixture and a thread count):
 *  - FFI: `repeats` First transcriptions (the model is released before each, so the SDK loads it
 *    inside the timed call and `load_ms` is its own measurement), then one discarded call on a Loaded
 *    model (the beam-5 key-value cache is rebuilt on a model's first call, ADR 0010), then `repeats`
 *    transcriptions on the Loaded model;
 *  - process: the CLI loads the model on every call, so every call is a First transcription; one
 *    discarded call first primes the CLI binary and the model file in the page cache.
 * With `--queue <W>:<k>[:<run>] --sync <dir>` (`run` numbers the independent window: each repeat of a shape starts all workers afresh) (FFI only) the process is worker k of W: it loads the model,
 * makes one discarded call, writes `<dir>/ready.<k>`, waits for the file `<dir>/go` (the tool writes
 * it once all W workers are ready, so they overlap), then makes `repeats` Loaded-model
 * transcriptions tagged with its place. The external decoder is never used.
 */

declare(strict_types=1);

use Sussurrante\Whisper\Whisper;

function benchFail(string $message): never
{
    fwrite(STDERR, "php conformance driver --bench: $message\n");
    exit(1);
}

/** KiB: PHP reports `ru_maxrss` as the OS does (KiB on Linux, bytes on macOS). */
function benchMaxRssKb(int $who): int
{
    $v = (int) (getrusage($who)['ru_maxrss'] ?? 0);

    return PHP_OS_FAMILY === 'Darwin' ? intdiv($v, 1024) : $v;
}

function benchCurrentRssKb(): int
{
    $status = @file_get_contents('/proc/self/status');
    if ($status !== false && preg_match('~^VmRSS:\s+(\d+)~m', $status, $m)) {
        return (int) $m[1];
    }

    return benchMaxRssKb(0);
}

function benchCpuMs(): float
{
    $ms = 0.0;
    foreach ([0, 1] as $who) {
        $u = getrusage($who);
        foreach (['ru_utime', 'ru_stime'] as $k) {
            $ms += ($u["$k.tv_sec"] ?? 0) * 1000 + ($u["$k.tv_usec"] ?? 0) / 1000;
        }
    }

    return $ms;
}

function benchUnixMs(): int
{
    return (int) floor(microtime(true) * 1000);
}

/** @param  array<string, mixed>  $args */
function runBench(array $args, string $adapter): int
{
    $repeats = (int) $args['bench'];
    $repeats >= 1 || benchFail('--bench needs at least 1 repeat');
    foreach (['jobs', 'out'] as $k) {
        isset($args[$k]) && is_string($args[$k]) || benchFail("--bench needs --$k");
    }
    $spec = json_decode((string) @file_get_contents($args['jobs']), true);
    is_array($spec) && isset($spec['model'], $spec['model_path'], $spec['jobs']) || benchFail("{$args['jobs']} is not a jobs file (model, model_path, jobs)");
    $host = [];
    if (isset($args['host'])) {
        $host = json_decode((string) @file_get_contents($args['host']), true);
        is_array($host) || benchFail("{$args['host']} is not JSON");
    }
    unset($host['runtime_rust']);
    $host += ['indicative' => true];
    $host['runtime'] = 'PHP ' . PHP_VERSION . ' (' . PHP_SAPI . ')';

    $queue = null;
    if (isset($args['queue'])) {
        $adapter === 'ffi' || benchFail('--queue needs the ffi adapter: a queue worker holds a Loaded model');
        preg_match('~^(\d+):(\d+)(?::(\d+))?$~', (string) $args['queue'], $m) || benchFail('--queue is <workers>:<worker>[:<run>]');
        $queue = ['workers' => (int) $m[1], 'worker' => (int) $m[2], 'run' => (int) ($m[3] ?? 0)];
    }
    $sync = isset($args['sync']) ? rtrim((string) $args['sync'], '/') : null;
    $queue === null || $sync !== null || benchFail('--queue needs --sync <dir>');

    $whisper = Whisper::create(adapter: $adapter, coreDir: getenv('SUSSURRANTE_WHISPER_CORE_DIR') ?: null, ffmpeg: false);
    $who = $adapter === 'process' ? 1 : 0;
    $rssBeforeLoad = benchCurrentRssKb();
    $modelPath = (string) $spec['model_path'];
    $lines = [];

    foreach ($spec['jobs'] as $job) {
        $options = array_filter(['language' => $job['language'] ?? null, 'threads' => (int) $job['threads']], fn($v) => $v !== null);
        $record = function (string $mode, int $repeat, ?array $queueTag) use (&$whisper, $spec, $job, $options, $modelPath, $adapter, $who, $rssBeforeLoad, $host): array {
            $cpu0 = benchCpuMs();
            $startMs = benchUnixMs();
            $t0 = hrtime(true);
            try {
                $transcript = $whisper->transcribe(...(['audio' => (string) $job['path'], 'model' => $modelPath] + $options));
            } catch (\Throwable $e) {
                benchFail("{$job['fixture']}: the transcription failed: " . $e->getMessage());
            }
            $wall = (hrtime(true) - $t0) / 1e6;

            return array_filter([
                'kind' => 'bench', 'package' => 'php', 'adapter' => $adapter, 'mode' => $mode,
                'model' => $spec['model'], 'model_sha256' => $spec['model_sha256'] ?? null,
                'fixture' => $job['fixture'], 'fixture_sha256' => $job['fixture_sha256'] ?? null,
                'duration_ms' => $job['duration_ms'], 'threads' => (int) $job['threads'], 'repeat' => $repeat,
                'wall_ms' => $wall, 'cpu_ms' => benchCpuMs() - $cpu0,
                'peak_rss_kb' => benchMaxRssKb($who), 'rss_before_load_kb' => $rssBeforeLoad,
                'start_unix_ms' => $startMs, 'end_unix_ms' => benchUnixMs(),
                'diag' => $transcript->diagnostics, 'text' => $transcript->text, 'queue' => $queueTag, 'host' => $host,
            ], fn($v) => $v !== null);
        };

        if ($adapter === 'process') {
            $record('first', 0, null); // discarded: primes the CLI binary and the model in the page cache
            for ($i = 0; $i < $repeats; $i++) {
                $lines[] = $record('first', $i, null);
            }

            continue;
        }
        if ($queue !== null) {
            $whisper->preload($modelPath);
            $record('loaded', 0, null); // discarded
            touch("$sync/ready.{$queue['worker']}");
            while (! is_file("$sync/go")) {
                usleep(1000);
            }
            for ($i = 0; $i < $repeats; $i++) {
                $lines[] = $record('loaded', $i, $queue);
            }

            continue;
        }
        if ($lines === []) {
            // The library and the model file are in the page cache before the first timed load.
            $whisper->preload($modelPath);
        }
        for ($i = 0; $i < $repeats; $i++) {
            $whisper->release();
            $lines[] = $record('first', $i, null);
        }
        $whisper->release();
        $whisper->preload($modelPath);
        $record('loaded', 0, null); // discarded: the first call on a model rebuilds the key-value cache
        for ($i = 0; $i < $repeats; $i++) {
            $lines[] = $record('loaded', $i, null);
        }
    }

    $dir = dirname((string) $args['out']);
    is_dir($dir) || mkdir($dir, 0777, true);
    file_put_contents((string) $args['out'], implode("\n", array_map(fn($l) => json_encode($l, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $lines)) . "\n");

    return 0;
}
