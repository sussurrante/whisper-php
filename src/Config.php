<?php

declare(strict_types=1);

namespace Sussurrante\Whisper;

/**
 * The settings of a `Whisper` as one value (#19 Q8, Q25): the same names and order as
 * `Whisper::create()`, which is `Whisper::fromConfig(new Config(...))`. A null connection setting
 * (`mirror`, `hfEndpoint`, `hfToken`, `offline`) means "read the environment, as the spec says"
 * (`SUSSURRANTE_WHISPER_MIRROR`, `HF_ENDPOINT`, `HF_TOKEN`, `HF_HUB_OFFLINE`); a value given here
 * wins, so a framework can pass them explicitly and they survive `config:cache`.
 */
final readonly class Config
{
    /**
     * @param  'auto'|'ffi'|'process'  $adapter
     * @param  ?float  $timeout  seconds
     * @param  string|false|null  $ffmpeg  null = auto-detect, false = off, string = path
     * @param  ?object  $logger  any object with a PSR-3-style `info()`
     */
    public function __construct(
        public string $adapter = 'auto',
        public ?string $model = null,
        public ?int $threads = null,
        public ?float $timeout = null,
        public ?string $cacheRoot = null,
        public ?string $coreDir = null,
        public string|false|null $ffmpeg = null,
        public ?object $logger = null,
        public ?string $hfEndpoint = null,
        public ?string $hfToken = null,
        public ?bool $offline = null,
        public ?string $mirror = null,
    ) {}
}
