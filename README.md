# Whisper for PHP

Local Whisper speech-to-text for PHP 8.3 and later: the framework-agnostic PHP Whisper SDK, over the project's Native core. Nothing leaves the machine and there is no API key. Using Laravel? Start with the [Laravel provider](https://github.com/sussurrante/whisper/blob/main/laravel/README.md).

**Status: nothing is released yet.** The package name `sussurrante/whisper` is provisional. The Native core is fetched from a GitHub Release by an explicit install step, and no core release exists, so there is nothing to download yet: the embedded pin file is added at the first release, and until then `install` fails with `internal` (naming the missing file) and `status()` reports `unpinned`. See [releasing](https://github.com/sussurrante/whisper/blob/main/docs/releasing.md). The environments and targets the project stands behind are in the [support matrix](https://github.com/sussurrante/whisper/blob/main/docs/support-matrix.md): Linux x86-64, Linux arm64 and macOS arm64.

```bash
composer require sussurrante/whisper
vendor/bin/sussurrante-whisper install --model     # the verified Native core, and the default model
```

```php
use Sussurrante\Whisper\Whisper;

$whisper = Whisper::create();                       // adapter: 'auto'
$transcript = $whisper->transcribe('/path/to/audio.mp3');

$transcript->text;                  // the whole text
$transcript->language;              // 'en': the Detected language, or the one you set
$transcript->languageProbability;   // null when you set the language yourself
$transcript->durationMs;
foreach ($transcript->segments as $segment) {
    echo "{$segment->startMs}-{$segment->endMs} ms: {$segment->text}\n";
}
$transcript->diagnostics['inference_ms'];   // run-dependent facts: timings, threads, adapter, warnings
```

`install` and `status` are also `$whisper->core()->install()` and `->status()`; models are `$whisper->models()->download()`, `list()`, `verify($id)` and `prune()`. **Loading never downloads**: a missing model is `model_missing`, a missing Native core `core_not_installed`. Install first, in a deploy step, never during a request.

## Creating a `Whisper`

`Whisper::create()` takes these named arguments, in this order; `Whisper::fromConfig(new Config(...))` is the same call with the settings held as one value. Every one is optional.

| Argument | Default | Meaning |
|---|---|---|
| `adapter` | `'auto'` | `'auto'`, `'ffi'` or `'process'` ([Adapters](#adapters)) |
| `model` | the registry default, `base` | A model ID, or a path (a string containing `/` is a custom model, never downloaded or verified) |
| `threads` | `min(4, available cores)` | Default thread count |
| `timeout` | none | Default Timeout, in seconds (a float) |
| `cacheRoot` | `SUSSURRANTE_WHISPER_CACHE`, then `$XDG_CACHE_HOME/sussurrante-whisper`, then `~/.cache/sussurrante-whisper` | Where the Native core and the models live |
| `coreDir` | `SUSSURRANTE_WHISPER_CORE_DIR` | A pre-built Native core directory, checked against the pin file like an install |
| `ffmpeg` | `null`: auto-detect | The external decoder: a path, or `false` to never use it |
| `logger` | none | Any object with an `info()` method |
| `hfEndpoint`, `hfToken`, `offline` | `HF_ENDPOINT`, `HF_TOKEN`, `HF_HUB_OFFLINE` | Where models come from, the token for it, whether to refuse any download |
| `mirror` | `SUSSURRANTE_WHISPER_MIRROR`, then `https://github.com` | The base URL the Native core archive is fetched from |

`transcribe(string|Audio $audio, ?string $model, ?string $language, ?string $prompt, ?int $threads, ?float $timeout)`: a string is a path; `Audio::file($path)` and `Audio::bytes($data)` are the explicit forms. Both are recognised by content, not by extension. The built-in formats are WAV (PCM), MP3, FLAC and OGG/Vorbis; M4A/AAC, Opus and audio from video need a user-installed ffmpeg. `language` is one of the engine's language codes; `null` (the default) detects it.

`$whisper->preload()` loads a model ahead of the first call and `release()` frees it. `$whisper->environment()` says which target, adapter and install state this host has, without loading or fetching anything.

## API names and wire names

The SDK's names are PHP's; the Native core and the [specification](https://github.com/sussurrante/whisper/blob/main/spec/wire-format.md) use snake_case wire names. You meet them in JSON (`json_encode($transcript)` emits the specification's serialisation exactly, in its key order, without the Diagnostics), in the error categories and in the Diagnostics keys.

| PHP | Wire |
|---|---|
| `transcribe(language:, prompt:, threads:)` | the transcription options `language`, `prompt`, `threads` |
| `transcribe(timeout:)` (seconds) | the run parameter `timeout_ms` (the time that remains of it when the call reaches the core) |
| `create(ffmpeg:)` | the run parameter `external_decoder` (a path, or `false`) |
| `Audio::file()` / `Audio::bytes()` | a file input / a buffer input |
| `Transcript::$text`, `$language` | `text`, `language` |
| `Transcript::$languageProbability` | `language_probability` |
| `Transcript::$durationMs` | `duration_ms` |
| `Transcript::$segments` (`Segment::$startMs`, `$endMs`, `$text`) | `segments` (`start_ms`, `end_ms`, `text`) |
| `Transcript::$diagnostics` | the envelope's `diag`: `adapter`, `target`, `core_version`, `engine_commit`, `threads`, `available_cores`, `load_ms`, `decode_ms`, `inference_ms`, `core_ms`, `decoder`, `filtered_segments`, `warnings` |
| `ErrorCategory::ModelMissing` (an enum case in PascalCase) | the category `model_missing` (`->value`) |
| `Models::list()` states | `present`, `missing`, `stale` |

Annotation-only segments (`[BLANK_AUDIO]`, `(music)`) are dropped from the Transcript and counted in `filtered_segments` ([ADR 0007](https://github.com/sussurrante/whisper/blob/main/docs/adr/0007-output-semantics-language-predetection-annotation-filter.md)).

## Errors

Every error the SDK throws on purpose implements `WhisperException`, whose `category()` returns an `ErrorCategory`: **the category is the contract; messages are not**. The class says which of six groups the category belongs to:

| Class | Group | Categories |
|---|---|---|
| `InvalidUsage` | usage | `invalid_options`, `unknown_model` |
| `AudioException` | audio | `audio_unreadable`, `audio_unsupported`, `audio_corrupt`, `decoder_failed` |
| `ModelException` | model | `model_missing`, `model_corrupt`, `model_format_unsupported`, `model_load_failed` |
| `ModelManagementException` | model management | `download_failed`, `verification_failed`, `insufficient_disk_space`, `offline`, `cache_unusable` |
| `NativeCoreException` | Native core | `core_not_installed`, `core_verification_failed`, `core_version_mismatch`, `platform_unsupported`, `cpu_unsupported`, `adapter_unavailable` |
| `TranscriptionFailed` | run outcome | `aborted`, `timeout`, `inference_failed`, `core_crashed`, `internal` |

```php
try {
    $transcript = $whisper->transcribe($path, timeout: 120);
} catch (WhisperException $e) {
    match ($e->category()) {
        ErrorCategory::Timeout => retryLater(),
        ErrorCategory::AudioUnsupported => askForAnotherFormat(),
        default => throw $e,
    };
}
```

Switch over categories with a `default` branch: a later specification minor may add one.

## Adapters

An **adapter** is how the SDK reaches the Native core.

- **FFI adapter:** loads the core in-process through ext-ffi. The model stays loaded between calls (one loaded model per `Whisper`, swapped when the model changes). The Timeout is **best effort**: a transcription can run on for up to one encoder pass after the Timeout.
- **Process adapter:** runs the core's CLI once per transcription with `proc_open`; it needs no ext-ffi. The model loads in every call, and the Timeout is a **hard limit**: the CLI and everything it started are killed. The options and the audio path are command-line arguments, visible to other local users unless `/proc` is mounted with `hidepid`.
- **`auto`** (the default) is FFI where PHP can use it and the core loads, and the process adapter where FFI is unavailable. A host with no Native core for it, a CPU below the baseline, or a core that is missing or fails verification is reported as such, never run through the other adapter. `$whisper->adapter()` says which one is in use.

A table by environment is in the [Laravel README](https://github.com/sussurrante/whisper/blob/main/laravel/README.md#choosing-an-adapter), and sizing, `threads × workers` and timeouts in the [operations guide](https://github.com/sussurrante/whisper/blob/main/docs/operations.md). Conformance runs the same cases through both adapters and checks that they agree; both are judged against goldens made for one target and one Native core version. Results are byte-identical within one target, core version and C library (libm); another glibc can change them (v1's promise, decided in [ADR 0005](https://github.com/sussurrante/whisper/blob/main/docs/adr/0005-v1-targets.md)).

`$whisper->adapter()` returns `'ffi'` or `'process'`, the adapter in use (it decides on the first call under `auto`, and throws what `auto` would throw when none can work). It is public API and stays in 1.x: `whisper:doctor` and your own health checks may call it. `$whisper->environment()->adapter` predicts it without loading anything, but cannot foresee the fallback `auto` makes when the core fails to load.

**macOS and `fork`:** a forked child that uses the Native core completes with the right Transcript; a child forked after the parent had already run a transcription ran about 7× slower on one 3-core `macos-15` runner (#38's probe); `KMP_BLOCKTIME=0` for the whole process removed it in that run; forking before the first use of the Native core is expected to avoid it but is not measured. Slowness was observed on macOS only; Linux fork timing was not measured ([ADR 0004](https://github.com/sussurrante/whisper/blob/main/docs/adr/0004-openmp-on-in-native-core.md)). Accepted for v1.

## Testing your own code

`FakeTranscriber` implements `Transcriber` with no native code: queue `Transcript`s, exceptions or callables, then assert.

```php
$fake = (new FakeTranscriber())->queue(new Transcript('Hello', 'en', 0.98, 1000, []));
$text = $fake->transcribe('x.wav')->text;
$fake->assertTranscribed(fn (Audio $a, array $options) => $options['language'] === null);
```

Type-hint `Transcriber`, not `Whisper`, so a test can swap it.

## Known gaps and licences

The workarounds this SDK carries for PHP itself (redirect handling in the stream wrapper, tar extraction, process groups, the C library's identity) are in the [upstream gap register](https://github.com/sussurrante/whisper/blob/main/docs/upstream.md). The Native core is fetched from a GitHub Release and checked against a pin file embedded in this package.

This package is MIT. The Native core it downloads bundles, among others, whisper.cpp and ggml (MIT), Symphonia (MPL-2.0), LLVM libomp (Apache-2.0 with LLVM exception) and libstdc++ and libgcc (GPL-3.0-or-later with the GCC Runtime Library Exception), besides Rust crates under permissive licences; its `THIRD_PARTY_NOTICES` file is the complete list, with the texts.

Contributing: [CONTRIBUTING.md](https://github.com/sussurrante/whisper/blob/main/CONTRIBUTING.md). Once the split repository `whisper-php` is created (see [governance/README.md](https://github.com/sussurrante/whisper/blob/main/governance/README.md)) it will be a read-only split of `php/` in the monorepo `sussurrante/whisper`; until then, work in the monorepo.
