<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Core;

/**
 * The CLI after its SHA-256 matched the pin, with the descriptor it was hashed through still
 * open. On Linux a job execs `/proc/self/fd/3` with this descriptor handed to the child as fd 3
 * (`descriptor()`), so replacing the file by name between the check and the exec (a rename, a new
 * symlink) does not change what runs: the process that starts is the file that was hashed. Writing
 * into that very file in the window still can (the kernel refuses writes to a file that is running,
 * not to one about to run); so can a change that keeps the inode, the size and the second of the
 * modification and change times. Both, and the fallback to the path where `/proc/self/fd` is not
 * there (macOS), are in docs/support-matrix.md.
 *
 * Only `Core` makes one.
 *
 * @internal
 */
final class VerifiedCli
{
    /** The descriptor number the child gets the verified file as. */
    public const DESCRIPTOR = 3;

    /** @param  resource  $handle  the CLI, opened for reading and hashed; `$sha256` is the hash the pin lists for it */
    public function __construct(public readonly string $path, private $handle, public readonly string $sha256) {}

    /** What to exec: the descriptor where the platform has one, else the path. */
    public function execPath(): string
    {
        return self::hasProcFd() ? '/proc/self/fd/' . self::DESCRIPTOR : $this->path;
    }

    /** The descriptor to hand the child as `DESCRIPTOR`, or null when `execPath()` is the path. */
    public function descriptor()
    {
        return self::hasProcFd() ? $this->handle : null;
    }

    private static function hasProcFd(): bool
    {
        return PHP_OS_FAMILY === 'Linux' && is_dir('/proc/self/fd');
    }
}
