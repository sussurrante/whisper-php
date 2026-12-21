<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Core;

/**
 * The names inside a shared archive (flat; ADR 0006 amendment, #40).
 *
 * @internal
 */
final class CoreFiles
{
    /** The cdylib's file name for a target id (`macos-*` is a dylib, the Linux targets a shared object). */
    public static function libraryFor(string $targetId): string
    {
        return str_starts_with($targetId, 'macos-') ? 'libsussurrante_whisper.dylib' : 'libsussurrante_whisper.so';
    }

    public const CLI = 'sussurrante-whisper';

    /** Shipped but not pinned: texts, never executed. */
    public const TEXTS = ['LICENSE', 'THIRD_PARTY_NOTICES'];
}
