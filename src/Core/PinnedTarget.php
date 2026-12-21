<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Core;

/**
 * One target's shared archive as the pin lists it.
 *
 * @internal
 */
final class PinnedTarget
{
    /** @param  array<string, string>  $files  unpacked file name => SHA-256 (the cdylib and the CLI) */
    public function __construct(
        public readonly string $asset,
        public readonly string $archiveSha256,
        public readonly int $archiveSize,
        public readonly array $files,
    ) {}
}
