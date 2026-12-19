<?php

declare(strict_types=1);

namespace Sussurrante\Whisper;

use Sussurrante\Whisper\Exception\Failure;

/** An audio input. Only files in this slice. */
final readonly class Audio
{
    private function __construct(public string $path) {}

    public static function file(string $path): self
    {
        if (str_contains($path, "\0")) {
            throw Failure::of(ErrorCategory::InvalidOptions, 'the audio path contains a NUL byte');
        }

        return new self($path);
    }
}
