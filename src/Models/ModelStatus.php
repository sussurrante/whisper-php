<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Models;

/** One line of `Models::list()`; `id` and `state` are the wire's `{id, state}`. */
final readonly class ModelStatus
{
    /**
     * @param  ?string  $path  the cached file (absolute); null for a missing model
     * @param  ?int  $bytes  its size on disk
     */
    public function __construct(
        public string $id,
        public ModelState $state,
        public ?string $path = null,
        public ?int $bytes = null,
    ) {}

    /** @return array{id: string, state: string} */
    public function toArray(): array
    {
        return ['id' => $this->id, 'state' => $this->state->value];
    }
}
