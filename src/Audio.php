<?php

declare(strict_types=1);

namespace Sussurrante\Whisper;

use Sussurrante\Whisper\Exception\Failure;

/** An audio input. Only files for now; `Audio::bytes()` arrives with the buffer input. */
final readonly class Audio
{
    private function __construct(public string $path) {}

    public static function file(string $path): self
    {
        if (str_contains($path, "\0")) {
            throw Failure::of(ErrorCategory::InvalidOptions, 'the audio path contains a NUL byte; pass in-memory audio with Audio::bytes()');
        }

        return new self($path);
    }
}
