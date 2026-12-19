<?php

declare(strict_types=1);

namespace Sussurrante\Whisper;

final readonly class Segment implements \JsonSerializable
{
    public function __construct(
        public int $startMs,
        public int $endMs,
        public string $text,
    ) {}

    /** @param array{start_ms: int, end_ms: int, text: string} $data */
    public static function fromArray(array $data): self
    {
        return new self($data['start_ms'], $data['end_ms'], $data['text']);
    }

    /** @return array{start_ms: int, end_ms: int, text: string} */
    public function toArray(): array
    {
        return ['start_ms' => $this->startMs, 'end_ms' => $this->endMs, 'text' => $this->text];
    }

    /** @return array{start_ms: int, end_ms: int, text: string} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
