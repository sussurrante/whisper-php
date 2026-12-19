# php/

The PHP Whisper SDK, published to Packagist as `sussurrante/whisper` (provisional name) through a read-only split. Never edit the split repository: change it here.

- Target `php ^8.3` ([support matrix](../docs/support-matrix.md)). The SDK shape is in [#19](https://github.com/sussurrante/whisper/issues/19) and [ADR 0007](../docs/adr/0007-output-semantics-language-predetection-annotation-filter.md).
- Format with Pint (`composer format`), syntax-lint with `composer lint`, from `php/`. CI runs `composer format:check` and `composer lint`.
- The package ships PHP code only. The Native core is fetched by the verified install step ([ADR 0006](../docs/adr/0006-native-core-delivery.md)), never vendored here.
