<?php

declare(strict_types=1);

namespace Sussurrante\Whisper;

use Sussurrante\Whisper\Exception\Failure;

/**
 * An audio input: a file (`Audio::file()`) or bytes held in memory (`Audio::bytes()`), both
 * recognised by content. The samples input is not public in v1 (#19 Q9).
 */
final readonly class Audio
{
    private function __construct(
        public ?string $path,
        public ?string $bytes,
    ) {}

    public static function file(string $path): self
    {
        if (str_contains($path, "\0")) {
            throw Failure::of(ErrorCategory::InvalidOptions, 'the audio path contains a NUL byte: a string is always a path; pass bytes held in memory as Audio::bytes()');
        }

        return new self($path, null);
    }

    /** A whole audio file held in memory; the Native core reads it from the buffer, nothing is spooled. */
    public static function bytes(string $data): self
    {
        return new self(null, $data);
    }
}
