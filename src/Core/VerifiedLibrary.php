<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Core;

/**
 * The core library after its SHA-256 matched the pin, with the descriptor it was hashed through
 * still open. On Linux `loadPath()` names that descriptor (`/proc/self/fd/N`), so replacing the
 * file by name between the check and the `dlopen` (a rename or a new symlink) does not change
 * what is loaded. Writing into the very same file still can; that window, and the fallback to the
 * plain path where `/proc/self/fd` is not there, are in docs/support-matrix.md.
 *
 * Only `Core` makes one: the FFI adapter loads nothing else.
 *
 * @internal
 */
final class VerifiedLibrary
{
    private string $loadPath;

    /** @param  resource  $handle  the library, opened for reading and hashed */
    public function __construct(public readonly string $path, private $handle)
    {
        $this->loadPath = self::descriptorPath($handle) ?? $path;
    }

    /** What to hand to `dlopen`. */
    public function loadPath(): string
    {
        return $this->loadPath;
    }

    public function __destruct()
    {
        is_resource($this->handle) && fclose($this->handle);
    }

    /** @param  resource  $handle */
    private static function descriptorPath($handle): ?string
    {
        if (PHP_OS_FAMILY !== 'Linux' || ! is_dir('/proc/self/fd')) {
            return null;
        }
        $want = fstat($handle);
        foreach (scandir('/proc/self/fd') ?: [] as $entry) {
            if (preg_match('~^\d+$~', $entry) !== 1) {
                continue;
            }
            $have = @stat("/proc/self/fd/$entry");
            if ($have !== false && $have['ino'] === $want['ino'] && $have['dev'] === $want['dev']) {
                return "/proc/self/fd/$entry";
            }
        }

        return null;
    }
}
