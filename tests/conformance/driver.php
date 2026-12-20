<?php

/**
 * The PHP conformance driver (ADR 0008): runs the cases through the SDK's public API and writes
 * one JSONL line per case, unjudged. `cargo xtask conformance php` runs it and judges the output
 * with the comparator.
 *
 *   php driver.php --cases <dir> --fixtures <dir> --registry <registry.json> --out <file.jsonl>
 *
 * Reads SUSSURRANTE_WHISPER_CORE_DIR (TEMPORARY until #42) and SUSSURRANTE_WHISPER_CACHE_DIR.
 * The driver translates a case into SDK calls, and the SDK's Transcript or exception back into an
 * envelope. Registry ID -> model file is a driver-side mapping until model management (#43).
 * A case it cannot run is a hard failure, never a silent skip.
 */

declare(strict_types=1);

use Sussurrante\Whisper\Audio;
use Sussurrante\Whisper\Exception\WhisperException;
use Sussurrante\Whisper\Whisper;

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

$args = getopt('', ['cases:', 'fixtures:', 'registry:', 'out:']);
foreach (['cases', 'fixtures', 'registry', 'out'] as $k) {
    if (! isset($args[$k]) || ! is_string($args[$k])) {
        fail("--$k is required");
    }
}
$cache = getenv('SUSSURRANTE_WHISPER_CACHE_DIR') ?: (getenv('HOME') . '/.cache/sussurrante-whisper');
$registry = readJson($args['registry']);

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
$whisperFor = function (string|false|null $ffmpeg) use (&$instances, &$current): Whisper {
    $key = json_encode($ffmpeg);
    if ($current !== null && $current !== $key) {
        $instances[$current]->release();
    }
    $current = $key;

    return $instances[$key] ??= Whisper::create(adapter: 'ffi', coreDir: getenv('SUSSURRANTE_WHISPER_CORE_DIR') ?: null, ffmpeg: $ffmpeg);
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
$verified = [];
$lines = '';

$emit = function (array $line) use (&$lines): void {
    $lines .= json_encode($line + ['package' => 'php', 'adapter' => 'ffi'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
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
        } elseif (in_array($tag, ['adapter:process', 'network:mirror'], true)) {
            $skip = ['skipped' => 'environment', 'reason' => "$tag is unmet in the PHP SDK's ffi adapter run"];
            break;
        } elseif (str_starts_with($tag, 'surface:')) {
            $skip = ['skipped' => 'not_applicable', 'reason' => "the PHP SDK does not declare $tag"];
            break;
        } elseif ($tag !== 'adapter:ffi') {
            fail("case '$id': unknown requirement '$tag'");
        }
    }
    if ($skip !== null) {
        $emit($line($id, $skip));

        continue;
    }
    if (($case['op'] ?? 'transcribe') !== 'transcribe') {
        fail("case '$id': op '{$case['op']}' is not implemented in the PHP driver yet");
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
    $entry = null;
    foreach ($registry['models'] as $m) {
        if ($m['id'] === $modelId) {
            $entry = $m;
        }
    }
    $entry ?? fail("model '$modelId' is not in the registry");
    $modelPath = $cache . '/models/' . $entry['source']['file'];
    if (! isset($verified[$modelPath])) {
        $actual = is_file($modelPath) ? hash_file('sha256', $modelPath) : 'missing';
        if ($actual !== $entry['sha256']) {
            fail("model '$modelId' at $modelPath has SHA-256 $actual, but the registry says {$entry['sha256']} (cargo xtask core fetch)");
        }
        $verified[$modelPath] = true;
    }

    try {
        $transcript = $whisperFor($ffmpeg)->transcribe($input['kind'] === 'buffer' ? Audio::bytes((string) file_get_contents($audio)) : $audio, ...($options + ['model' => $modelPath]));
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
