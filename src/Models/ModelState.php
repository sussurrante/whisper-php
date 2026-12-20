<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Models;

/** The three states `list()` reports (#14): the wire's `present`, `missing` and `stale`. */
enum ModelState: string
{
    /** The registry's file for the ID is in the cache under its final name, at the registry's size. */
    case Present = 'present';

    /** It is not. */
    case Missing = 'missing';

    /** A file the registry no longer lists (an old SHA-256, a removed ID) or one of the wrong size; `prune()` removes it. */
    case Stale = 'stale';
}
