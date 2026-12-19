<?php

declare(strict_types=1);

namespace Sussurrante\Whisper;

/**
 * The result of a transcription. `toArray()` and `jsonSerialize()` emit exactly the
 * specification's serialisation (keys in spec order, no Diagnostics).
 */
final readonly class Transcript implements \JsonSerializable
{
    /**
     * @param  list<Segment>  $segments
     * @param  array<string, mixed>  $diagnostics  The Native core's Diagnostics, as the spec's fixed keys.
     */
    public function __construct(
        public string $text,
        public ?string $language,
        public ?float $languageProbability,
        public int $durationMs,
        public array $segments,
        public array $diagnostics = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data  The wire form of a Transcript
     * @param  array<string, mixed>  $diagnostics
     */
    public static function fromArray(array $data, array $diagnostics = []): self
    {
        return new self(
            $data['text'],
            $data['language'],
            $data['language_probability'] === null ? null : (float) $data['language_probability'],
            $data['duration_ms'],
            array_map(Segment::fromArray(...), $data['segments']),
            $diagnostics,
        );
    }

    public function durationSeconds(): float
    {
        return $this->durationMs / 1000;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'text' => $this->text,
            'language' => $this->language,
            'language_probability' => $this->languageProbability,
            'duration_ms' => $this->durationMs,
            'segments' => array_map(fn(Segment $s) => $s->toArray(), $this->segments),
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
