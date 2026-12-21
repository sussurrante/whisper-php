<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Core;

enum CoreState: string
{
    /** The pinned files are there and hash as pinned. */
    case Installed = 'installed';

    /** Nothing at the install directory (or the override directory has no library). */
    case NotInstalled = 'not_installed';

    /** Something is there and it is not what the pin says: replaced, damaged or half-written. */
    case Corrupt = 'corrupt';

    /** The package carries no pin file (a development checkout), so there is nothing to check against. */
    case Unpinned = 'unpinned';

    /** This host has no Native core target (`platform_unsupported` / `cpu_unsupported`). */
    case Unsupported = 'unsupported';
}
