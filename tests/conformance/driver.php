<?php

/**
 * The PHP conformance driver (ADR 0008): runs the cases through the SDK's public API and writes
 * one JSONL line per case, unjudged. `cargo xtask conformance php` runs it and judges the output
 * with the comparator.
 *
 *   php driver.php --cases <dir> --fixtures <dir> --out <file.jsonl> [--adapter ffi|process]
 *                  [--mirror <url> --cache-roots <dir>]
 *   php driver.php --bench <repeats> --jobs <jobs.json> --out <file.jsonl> [--adapter ffi|process]
 *                  [--host <host.json>] [--core-pin <file>] [--queue <W>:<k> --start-at <unix ms>]
 *
 * `--bench` (#48) is the benchmark mode, in bench.php: it times each public call and writes
 * records, judges nothing and is never a conformance run (it refuses every conformance flag).
 *
 * `--adapter` (default `ffi`) is the SDK's `adapter:` for every transcription; the line's `adapter`
 * field says which ran. The two runs are judged the same way and must agree case for case.
 *
 * Reads SUSSURRANTE_WHISPER_CORE_DIR (the run's own core) and takes `--core-pin <file>`, the pin of its
 * archive, which it hands to the SDK in process (`Pin::useFile`: the SDK has no production override) and SUSSURRANTE_WHISPER_CACHE_DIR (the
 * fixture cache of `cargo xtask core fetch`, not the SDK's cache root).
 * The driver translates a case into SDK calls, and the SDK's Transcript, result or exception back
 * into an envelope. With `--mirror` (the fake mirror's URL) and `--cache-roots` it also runs the
 * model-management cases: each op case gets the cache root `<cache-roots>/<case id>`, which the
 * tooling prepared from `cache_before` and judges after the run, and HF_ENDPOINT is
 * `<mirror>/case/<case id>`, so the mirror applies that case's faults. Transcription cases use the
 * model cache `<cache-roots>/_shared`, filled through the SDK's own `models()->download()` from the
 * same mirror: a registry ID goes through the SDK's resolution, never a path the driver builds.
 * A case it cannot run is a hard failure, never a silent skip.
 *
 * A core-install case (it requires `surface:core_install`, which the manifest declares) runs in its
 * own cache root with SUSSURRANTE_WHISPER_MIRROR at `<mirror>/case/<case id>` and no core directory
 * override: `core_install` calls `$whisper->core()->install()`, and a transcribe case there loads the
 * core from that cache root (the tooling put the model and the core there from `cache_before`).
 */

declare(strict_types=1);

use Sussurrante\Whisper\Audio;
use Sussurrante\Whisper\Core\Pin;
use Sussurrante\Whisper\Exception\WhisperException;
use Sussurrante\Whisper\Models\ModelStatus;
use Sussurrante\Whisper\Whisper;

// A host's OpenMP thread caps would move the engine's output, and a conformance run states its own
// `threads`: drop them before the core's runtime reads the environment (spec/conformance.md).
foreach (['OMP_THREAD_LIMIT', 'KMP_ALL_THREADS', 'KMP_DEVICE_THREAD_LIMIT', 'OMP_MAX_ACTIVE_LEVELS'] as $cap) {
    putenv($cap);
}

require __DIR__ . '/../../vendor/autoload.php';

function fail(string $message): never
{
    fwrite(STDERR, "php conformance driver: $message\n");
    exit(1);
}

/** @return array<string, mixed> */
function readJson(string $path): array
{
    $text = @file_get_contents($path);
    if ($text === false) {
        fail("cannot read $path");
    }

    return json_decode($text, true, 512, JSON_THROW_ON_ERROR);
}

$args = getopt('', ['cases:', 'fixtures:', 'out:', 'mirror:', 'cache-roots:', 'core-pin:', 'adapter:', 'bench:', 'jobs:', 'host:', 'queue:', 'start-at:']);
$adapter = $args['adapter'] ?? 'ffi';
in_array($adapter, ['ffi', 'process'], true) || fail("--adapter is ffi or process, not '" . (is_string($adapter) ? $adapter : '') . "'");
if (isset($args['bench'])) {
    foreach (['cases', 'fixtures', 'mirror', 'cache-roots'] as $conformanceFlag) {
        isset($args[$conformanceFlag]) && fail("--bench is not a conformance run: it takes no --$conformanceFlag");
    }
    if (isset($args['core-pin'])) {
        Pin::useFile((string) $args['core-pin']);
    }
    require __DIR__ . '/bench.php';
    exit(runBench($args, $adapter));
}
foreach (['cases', 'fixtures', 'out'] as $k) {
    if (! isset($args[$k]) || ! is_string($args[$k])) {
        fail("--$k is required");
    }
}
if (isset($args['core-pin'])) {
    Pin::useFile((string) $args['core-pin']);
}
$cache = getenv('SUSSURRANTE_WHISPER_CACHE_DIR') ?: (getenv('HOME') . '/.cache/sussurrante-whisper');
$mirror = isset($args['mirror']) ? rtrim((string) $args['mirror'], '/') : null;
$cacheRoots = isset($args['cache-roots']) ? rtrim((string) $args['cache-roots'], '/') : null;
if (($mirror === null) !== ($cacheRoots === null)) {
    fail('--mirror and --cache-roots go together');
}

$declared = readJson(__DIR__ . '/manifest.json')['surfaces'] ?? [];

$files = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($args['cases'], FilesystemIterator::SKIP_DOTS)) as $f) {
    if ($f->getExtension() === 'json') {
        $files[] = $f->getPathname();
    }
}
sort($files);

/** One instance per external-decoder setting (the SDK's `ffmpeg` argument), one model loaded at a time. */
$instances = [];
$current = null;
$whisperFor = function (string|false|null $ffmpeg) use (&$instances, &$current, $cacheRoots, $adapter): Whisper {
    $key = json_encode($ffmpeg);
    if ($current !== null && $current !== $key) {
        $instances[$current]->release();
    }
    $current = $key;

    return $instances[$key] ??= Whisper::create(adapter: $adapter, cacheRoot: $cacheRoots === null ? null : "$cacheRoots/_shared", coreDir: getenv('SUSSURRANTE_WHISPER_CORE_DIR') ?: null, ffmpeg: $ffmpeg);
};

/** The shared cache holds a model only after the SDK downloaded it from the mirror. */
$downloaded = [];
$ensureModel = function (string $id) use (&$downloaded, $mirror, $cacheRoots): void {
    if (isset($downloaded[$id])) {
        return;
    }
    $mirror !== null || fail("model '$id' needs --mirror and --cache-roots: the SDK resolves a model ID from its cache");
    Whisper::create(cacheRoot: "$cacheRoots/_shared", hfEndpoint: $mirror, offline: false)->models()->download($id);
    $downloaded[$id] = true;
};

/**
 * Runs one model-management op through the SDK and returns the wire's operation envelope
 * (wire-format.md: `diag` null; list `{models}`, verify `{id, verified}`, the rest null).
 *
 * @return array<string, mixed>
 */
$runOperation = function (array $case) use ($mirror, $cacheRoots): array {
    $id = $case['id'];
    $env = array_replace(['HF_ENDPOINT' => "$mirror/case/$id", 'HF_HUB_OFFLINE' => false, 'HF_TOKEN' => false], $case['env'] ?? []);
    $previous = [];
    foreach ($env as $name => $value) {
        $previous[$name] = getenv($name);
        putenv($value === false ? $name : "$name=$value");
    }
    try {
        $models = Whisper::create(cacheRoot: "$cacheRoots/$id")->models();
        $model = $case['options']['model'] ?? null;
        $result = match ($case['op']) {
            'download' => $models->download($model),
            'list' => ['models' => array_map(fn(ModelStatus $m) => $m->toArray(), $models->list())],
            'verify' => $models->verify($model) ?? ['id' => $model, 'verified' => true],
            'prune' => $models->prune(),
            default => fail("case '$id': op '{$case['op']}' is not implemented in the PHP driver yet"),
        };
        $result = $case['op'] === 'prune' ? null : (is_array($result) ? $result : null);

        return ['ok' => true, 'result' => $result, 'diag' => null];
    } catch (WhisperException $e) {
        return ['ok' => false, 'error' => ['code' => $e->category()->value, 'message' => $e->getMessage()]];
    } finally {
        foreach ($previous as $name => $value) {
            putenv($value === false ? $name : "$name=$value");
        }
    }
};

/**
 * Runs a core-install case's op in the case's own cache root, against the mirror's per-case URL,
 * with no core directory override: the SDK finds the core only where an install puts it.
 *
 * @return array<string, mixed> the envelope
 */
$runCore = function (array $case, ?string $audio) use ($mirror, $cacheRoots, $adapter): array {
    $id = $case['id'];
    $env = ['SUSSURRANTE_WHISPER_MIRROR' => "$mirror/case/$id", 'SUSSURRANTE_WHISPER_CORE_DIR' => false];
    $previous = [];
    foreach ($env as $name => $value) {
        $previous[$name] = getenv($name);
        putenv($value === false ? $name : "$name=$value");
    }
    try {
        $whisper = Whisper::create(adapter: $adapter, cacheRoot: "$cacheRoots/$id");
        if ($case['op'] === 'core_install') {
            $whisper->core()->install();

            return ['ok' => true, 'result' => null, 'diag' => null];
        }
        $options = $case['options'];
        $model = $options['model'];
        unset($options['model']);
        $transcript = $whisper->transcribe($audio, ...($options + ['model' => $model]));

        return ['ok' => true, 'result' => $transcript->toArray(), 'diag' => $transcript->diagnostics];
    } catch (WhisperException $e) {
        return ['ok' => false, 'error' => ['code' => $e->category()->value, 'message' => $e->getMessage()]];
    } finally {
        foreach ($previous as $name => $value) {
            putenv($value === false ? $name : "$name=$value");
        }
    }
};

/** Whether an external decoder can run: the case's own location, or `ffmpeg` on PATH. */
$decoderAvailable = function (string|false|null $location): bool {
    if (is_string($location)) {
        return is_executable($location);
    }
    foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
        if ($dir !== '' && is_executable($dir . '/ffmpeg')) {
            return true;
        }
    }

    return false;
};
$lines = '';

$emit = function (array $line) use (&$lines, $adapter): void {
    $lines .= json_encode($line + ['package' => 'php', 'adapter' => $adapter], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
};
$line = fn(string $id, array $rest) => ['case' => $id] + $rest;

foreach ($files as $file) {
    $case = readJson($file);
    $id = $case['id'];
    $skip = null;
    $run = $case['run'] ?? [];
    foreach (array_keys($run) as $key) {
        if (! in_array($key, ['timeout_ms', 'external_decoder'], true)) {
            fail("case '$id': run parameter '$key' is not implemented in the PHP driver yet");
        }
    }
    // The wire's `external_decoder`: a path, false (off) or absent (auto). A case that requires
    // `no_external_decoder` runs with it off, whatever is installed (conformance.md).
    $ffmpeg = array_key_exists('external_decoder', $run) ? $run['external_decoder'] : null;
    foreach ($case['requires'] ?? [] as $tag) {
        if ($tag === 'external_decoder') {
            if (! $decoderAvailable($ffmpeg)) {
                $skip = ['skipped' => 'environment', 'reason' => 'no external decoder (ffmpeg) is installed'];
                break;
            }
        } elseif ($tag === 'no_external_decoder') {
            $ffmpeg ??= false;
        } elseif ($tag === 'network:mirror') {
            if ($mirror === null) {
                $skip = ['skipped' => 'environment', 'reason' => 'no fake mirror was given (--mirror)'];
                break;
            }
        } elseif (str_starts_with($tag, 'adapter:')) {
            // An environment tag: unmet when this run uses the other adapter (a reported skip, never silent).
            if (substr($tag, strlen('adapter:')) !== $adapter) {
                $skip = ['skipped' => 'environment', 'reason' => "$tag is unmet in the PHP SDK's $adapter adapter run"];
                break;
            }
        } elseif (str_starts_with($tag, 'surface:')) {
            if (! in_array(substr($tag, strlen('surface:')), $declared, true)) {
                $skip = ['skipped' => 'not_applicable', 'reason' => "the PHP SDK does not declare $tag"];
                break;
            }
        } else {
            fail("case '$id': unknown requirement '$tag'");
        }
    }
    if ($skip !== null) {
        $emit($line($id, $skip));

        continue;
    }
    if (! array_key_exists('op', $case)) {
        $case['op'] = 'transcribe';
    }
    $isCoreCase = in_array('surface:core_install', $case['requires'] ?? [], true);
    if ($case['op'] === 'core_install') {
        $emit($line($id, ['envelope' => $runCore($case, null)]));

        continue;
    }
    if ($case['op'] !== 'transcribe') {
        $emit($line($id, ['envelope' => $runOperation($case)]));

        continue;
    }
    $input = $case['input'];
    if (! in_array($input['kind'], ['file', 'buffer'], true)) {
        // `samples` carries surface:samples and is reported not_applicable above.
        fail("case '$id': input kind '{$input['kind']}' is not implemented in the PHP driver yet");
    }
    if (isset($input['fixture'])) {
        $audio = null;
        foreach ([$args['fixtures'] . '/' . $input['fixture'], $cache . '/fixtures/' . $input['fixture']] as $p) {
            if (is_file($p)) {
                $audio = $p;
                break;
            }
        }
        $audio ?? fail("fixture '{$input['fixture']}' is neither committed nor fetched (cargo xtask core fetch)");
    } else {
        $audio = $input['path'];
    }

    $options = $case['options'];
    $modelId = $options['model'] ?? fail("case '$id' has no model");
    unset($options['model']);
    if (isset($run['timeout_ms'])) {
        // The SDK's timeout is in seconds (#19 Q8); the wire's is milliseconds.
        $options['timeout'] = $run['timeout_ms'] / 1000;
    }
    if ($isCoreCase) {
        $emit($line($id, ['envelope' => $runCore($case, $audio)]));

        continue;
    }
    $ensureModel($modelId);

    try {
        $transcript = $whisperFor($ffmpeg)->transcribe($input['kind'] === 'buffer' ? Audio::bytes((string) file_get_contents($audio)) : $audio, ...($options + ['model' => $modelId]));
        $envelope = ['ok' => true, 'result' => $transcript->toArray(), 'diag' => $transcript->diagnostics];
    } catch (\Error $e) {
        // The driver's translation of a case option the SDK has no parameter for (ADR 0008: option
        // names are not checked by conformance): PHP itself rejects an unknown named parameter, and
        // that is the SDK's `invalid_options`.
        if (! str_starts_with($e->getMessage(), 'Unknown named parameter')) {
            throw $e;
        }
        $envelope = ['ok' => false, 'error' => ['code' => 'invalid_options', 'message' => $e->getMessage()]];
    } catch (WhisperException $e) {
        $envelope = ['ok' => false, 'error' => ['code' => $e->category()->value, 'message' => $e->getMessage()]];
    }
    $emit($line($id, ['envelope' => $envelope]));
}

$dir = dirname($args['out']);
is_dir($dir) || mkdir($dir, 0777, true);
file_put_contents($args['out'], $lines);
