# php/

The PHP Whisper SDK, published to Packagist as `sussurrante/whisper` (provisional name) through a read-only split. Never edit the split repository: change it here.

- Target `php ^8.3` ([support matrix](../docs/support-matrix.md)). The SDK shape is in [#19](https://github.com/sussurrante/whisper/issues/19) and [ADR 0007](../docs/adr/0007-output-semantics-language-predetection-annotation-filter.md).
- Format with Pint (`composer format`), syntax-lint with `composer lint`, from `php/`. CI runs `composer format:check` and `composer lint`.
- The package ships PHP code only. The Native core is fetched by the verified install step ([ADR 0006](../docs/adr/0006-native-core-delivery.md)), never vendored here.

## Tests and the temporary core path

- `composer test` runs PHPUnit from `php/` (needs ext-ffi for the `native` suite; the `php` on some dev machines has none, so run `/usr/bin/php vendor/bin/phpunit`). `tests/Unit` needs nothing; `tests/Native` needs the built Native core (`cargo build -p sussurrante-whisper-cdylib`) and the model and fixture (`cargo xtask core fetch`), and skips itself without them. It includes the 200-transcription RSS check (about 5 minutes in a debug build).
- **Temporary (until core install and target resolution, #42):** the SDK finds the Native core through `Whisper::create(coreDir: ...)` or the `SUSSURRANTE_WHISPER_CORE_DIR` environment variable (a directory holding `libsussurrante_whisper.so`/`.dylib`; the cdylib build puts it in `target/debug`). Neither is the final API. There is no verification, version check or target resolution yet.
- Conformance: `cargo xtask conformance php` runs `tests/conformance/driver.php` (the PHP conformance driver) and judges its JSONL with the comparator. `tests/conformance/manifest.json` is the SDK's conformance manifest. Until model management (#43) the driver maps a registry model ID to the cached file and the SDK takes `model` as a path.
- **Slice limits (#34):** `Whisper::create` follows #19 Q8's argument order `(adapter, model, threads, timeout, cacheRoot, coreDir, ffmpeg, logger)`, but `cacheRoot`, `ffmpeg` and `logger` raise `invalid_options` ("not implemented in this slice") when set. `timeout` (seconds) is wired through `wsp_transcribe_file_run` as `timeout_ms`, the time remaining after any lazy model load; abort is not wired (the manifest declares no `surface:abort`). `adapter: 'process'` is accepted and fails with `adapter_unavailable` (#44). `transcribe()` has #19 Q9's signature; it does not accept unknown options. The conformance driver translates a case option the SDK has no parameter for (`temperature`) from PHP's own `Unknown named parameter` error into an `invalid_options` envelope (ADR 0008: option names are not checked by conformance).
- Test suites: `unit`, `native` and `memory` (the 200-run and preload/release RSS checks, minutes long). `composer test:fast` skips `memory`; `composer test` and CI run all.
