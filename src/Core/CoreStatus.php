<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Core;

use Sussurrante\Whisper\ErrorCategory;

/** What `$whisper->core()->status()` reports; never throws for a state it can describe. */
final class CoreStatus
{
    public function __construct(
        public readonly CoreState $state,
        /** The Native core version this package pins; null when it carries no pin file. */
        public readonly ?string $version,
        /** The host's target id, null when the host has none. */
        public readonly ?string $target,
        /** Where the core is, or would be installed (the override directory when one is set). */
        public readonly ?string $directory,
        /** The error category a load would fail with in this state; null when installed. */
        public readonly ?ErrorCategory $error = null,
        /** What is wrong and what to do about it; null when installed. */
        public readonly ?string $message = null,
    ) {}
}
