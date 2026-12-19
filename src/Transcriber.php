<?php

declare(strict_types=1);

namespace Sussurrante\Whisper;

interface Transcriber
{
    public function transcribe(string|Audio $audio, ?string $model = null, ?string $language = null, ?string $prompt = null, ?int $threads = null, ?float $timeout = null): Transcript;

    public function preload(?string $model = null): void;

    public function release(): void;
}
