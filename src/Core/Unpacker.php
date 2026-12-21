<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Core;

use Sussurrante\Whisper\ErrorCategory;
use Sussurrante\Whisper\Exception\Failure;

/**
 * Extracts a Native core archive (ADR 0006). The archive's SHA-256 is checked before this runs,
 * so this is defence in depth, and it is strict: the archives are flat tarballs of regular files,
 * and anything else is refused, not skipped. No path traversal, no absolute or nested name, no
 * symlink, hard link, device, fifo, directory or extended header, no duplicate name, and caps on
 * the size of a file, the total and the entry count (a decompression bomb stops at the cap).
 * Files are created 0600 whatever the archive or the umask says (the installer sets the final
 * modes), never through a path entry that already exists (a planted symlink), and the data must
 * end at the end marker: zero padding only, so a second gzip member or appended bytes are refused.
 * A refusal removes what was written.
 *
 * @internal
 */
final class Unpacker
{
    private const BLOCK = 512;

    private const REFUSED_TYPES = [
        '1' => 'a hard link',
        '2' => 'a symlink',
        '3' => 'a device',
        '4' => 'a device',
        '5' => 'a directory',
        '6' => 'a fifo',
        'x' => 'an extended header',
        'g' => 'an extended header',
        'L' => 'an extended header',
        'K' => 'an extended header',
        'S' => 'a sparse file',
    ];

    /** More zero padding than this after the end marker is not a tar's block padding. */
    private const MAX_PADDING = 1024 * 1024;

    public function __construct(
        private readonly int $maxFileBytes = 256 * 1024 * 1024,
        private readonly int $maxTotalBytes = 512 * 1024 * 1024,
        private readonly int $maxEntries = 16,
    ) {}

    /**
     * @param  string  $dest  an existing, empty directory
     * @return list<string> the names written, sorted
     */
    public function unpack(string $archive, string $dest): array
    {
        $written = [];
        $stream = null;
        try {
            $magic = @file_get_contents($archive, false, null, 0, 2);
            if ($magic !== "\x1f\x8b") {
                throw $this->refuse("$archive is not a gzip file");
            }
            $stream = @gzopen($archive, 'rb');
            if ($stream === false) {
                throw $this->refuse("$archive cannot be opened as gzip");
            }
            $seen = [];
            $total = 0;
            while (true) {
                $header = $this->read($stream, self::BLOCK);
                if ($header === null) {
                    throw $this->refuse('the archive is truncated: it has no end marker');
                }
                if (strspn($header, "\0") === self::BLOCK) {
                    $this->requireNothingAfterTheEnd($stream);
                    if ($seen === []) {
                        throw $this->refuse('the archive has no entries');
                    }
                    break;
                }
                if (count($seen) >= $this->maxEntries) {
                    throw $this->refuse("the archive has more than {$this->maxEntries} entries");
                }
                [$name, $type, $size] = $this->parse($header);
                $label = $name === '' ? '(empty name)' : $name;
                if (isset(self::REFUSED_TYPES[$type])) {
                    throw $this->refuse("entry '$label' is " . self::REFUSED_TYPES[$type] . ': only regular files are accepted');
                }
                if ($type !== '0') {
                    throw $this->refuse("entry '$label' has the unsupported type '" . bin2hex($type) . "'");
                }
                if (! preg_match('~^[A-Za-z0-9][A-Za-z0-9._-]*$~D', $name) || str_contains($name, '..')) {
                    throw $this->refuse("entry '$label' is not a flat file name (no path, no traversal)");
                }
                $folded = strtolower($name);
                if (isset($seen[$folded])) {
                    throw $this->refuse("entry '$name' appears twice (names are compared without case: a case-insensitive filesystem would merge them)");
                }
                $seen[$folded] = true;
                if ($size > $this->maxFileBytes || $total + $size > $this->maxTotalBytes) {
                    throw $this->refuse("entry '$name' ($size bytes) is over the size cap");
                }
                $total += $size;
                // Never through an existing entry: PHP's 'x' mode would follow a dangling symlink.
                if (file_exists("$dest/$name") || is_link("$dest/$name")) {
                    throw Failure::of(ErrorCategory::CacheUnusable, "$dest/$name already exists: the staging directory must be empty");
                }
                $mask = umask(0077);
                try {
                    $out = @fopen("$dest/$name", 'xb');
                } finally {
                    umask($mask);
                }
                if ($out === false) {
                    throw Failure::of(ErrorCategory::CacheUnusable, "cannot create $dest/$name");
                }
                $written[] = $name;
                try {
                    for ($left = $size; $left > 0; $left -= self::BLOCK) {
                        $block = $this->read($stream, self::BLOCK);
                        if ($block === null) {
                            throw $this->refuse("the archive is truncated inside '$name'");
                        }
                        $part = substr($block, 0, min($left, self::BLOCK));
                        if (fwrite($out, $part) !== strlen($part)) {
                            throw Failure::of(ErrorCategory::InsufficientDiskSpace, "writing $dest/$name failed (disk full?)");
                        }
                    }
                } finally {
                    fclose($out);
                }
            }
        } catch (\Throwable $e) {
            foreach ($written as $name) {
                @unlink("$dest/$name");
            }
            throw $e;
        } finally {
            $stream === null || $stream === false || gzclose($stream);
        }
        sort($written);

        return $written;
    }

    /** Past the end marker only zero padding is allowed, and not much of it. */
    private function requireNothingAfterTheEnd(mixed $stream): void
    {
        $seen = 0;
        while (! gzeof($stream)) {
            $chunk = gzread($stream, 8192);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $seen += strlen($chunk);
            if (strspn($chunk, "\0") !== strlen($chunk) || $seen > self::MAX_PADDING) {
                throw $this->refuse('there is data after the end marker (another gzip member, or bytes appended)');
            }
        }
    }

    private function refuse(string $why): \Throwable
    {
        return Failure::of(ErrorCategory::CoreVerificationFailed, "the Native core archive is refused: $why");
    }

    /** A whole block, or null at end of data; a partial block is a truncation. */
    private function read(mixed $stream, int $length): ?string
    {
        $data = '';
        while (strlen($data) < $length && ! gzeof($stream)) {
            $chunk = gzread($stream, $length - strlen($data));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $data .= $chunk;
        }
        if ($data === '') {
            return null;
        }
        if (strlen($data) < $length) {
            throw $this->refuse('the archive is truncated inside a block');
        }

        return $data;
    }

    /** @return array{0: string, 1: string, 2: int} name, type flag, size */
    private function parse(string $header): array
    {
        $stored = octdec(rtrim(substr($header, 148, 8), "\0 "));
        $sum = 0;
        for ($i = 0; $i < self::BLOCK; $i++) {
            $sum += ($i >= 148 && $i < 156) ? 32 : ord($header[$i]);
        }
        if (! preg_match('~^[0-7]*[\0 ]*$~', substr($header, 148, 8)) || $stored !== $sum) {
            throw $this->refuse('a header has a bad checksum');
        }
        $name = rtrim(substr($header, 0, 100), "\0");
        if (strlen($name) === 100) {
            throw $this->refuse('an entry name fills the whole 100-byte field: it may be cut');
        }
        if (strspn(substr($header, 345, 155), "\0") !== 155) {
            throw $this->refuse("entry '$name' has a ustar name prefix: names must be flat");
        }
        $sizeField = rtrim(substr($header, 124, 12), "\0 ");
        if ($sizeField === '' || ! preg_match('~^[0-7]+$~', $sizeField)) {
            throw $this->refuse("entry '$name' has a size field that is not plain octal");
        }

        return [$name, $header[156], (int) octdec($sizeField)];
    }
}
