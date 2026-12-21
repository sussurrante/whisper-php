<?php

declare(strict_types=1);

namespace Sussurrante\Whisper;

use Sussurrante\Whisper\Core\CoreStatus;

/**
 * What `Whisper::environment()` reports (#19 Q10, for `whisper:doctor`): found out without loading
 * a library, running the CLI, fetching or writing anything.
 */
final readonly class Environment
{
    public function __construct(
        /** The host's target id, null when no Native core is built for it (`core` says why). */
        public ?string $target,
        /**
         * The adapter the first transcription would use, `'ffi'` or `'process'`; null when the
         * configured choice cannot work here. `auto` can still move from `'ffi'` to `'process'`
         * if loading the library fails as `adapter_unavailable`, which only a load can show.
         *
         * @var 'ffi'|'process'|null
         */
        public ?string $adapter,
        /** Why that adapter (or why none), for a person. */
        public string $adapterReason,
        /** The Native core install state. */
        public CoreStatus $core,
    ) {}
}
