<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Tests\Support;

use Sussurrante\Whisper\Core\CoreFiles;
use Sussurrante\Whisper\Core\Pin;
use Sussurrante\Whisper\Core\Target;

/**
 * A core directory whose CLI is a shell script the test writes, pinned like a real one (the pin
 * is made from the files, see DevPin; the library is random bytes and is never loaded). The
 * script answers `info` with the pinned version; the body runs for `transcribe`, with the
 * environment variable FAKE_RECORD naming a directory the script may write into.
 */
final class FakeCore
{
    public const VERSION = '7.7.7';

    public const OK = '{"ok":true,"result":{"text":"hello","language":"en","language_probability":0.5,"duration_ms":1000,"segments":[]},"diag":{"adapter":"process","load_ms":5}}';

    public string $dir;

    public string $record;

    public function __construct(string $transcribeBody, ?string $version = null)
    {
        $this->dir = sys_get_temp_dir() . '/whisper-fakecore-' . bin2hex(random_bytes(6));
        $this->record = "{$this->dir}/record";
        mkdir($this->record, 0777, true);
        $target = Target::host()->id;
        file_put_contents("{$this->dir}/" . CoreFiles::libraryFor($target), random_bytes(2000));
        $this->writeCli($transcribeBody, $version);
        Pin::useFile(DevPin::write($this->dir, self::VERSION));
        putenv('FAKE_RECORD=' . $this->record);
    }

    /** Replaces the CLI (by rename, a new inode) without touching the pin. */
    public function writeCli(string $transcribeBody, ?string $reportedVersion = null): void
    {
        $version = $reportedVersion ?? self::VERSION;
        $script = "#!/bin/sh\nif [ \"\$1\" = info ]; then echo '{\"core_version\":\"$version\"}'; exit 0; fi\n$transcribeBody\n";
        $tmp = "{$this->dir}/.cli-" . bin2hex(random_bytes(4));
        file_put_contents($tmp, $script);
        chmod($tmp, 0755);
        rename($tmp, $this->cli());
    }

    public function cli(): string
    {
        return "{$this->dir}/" . CoreFiles::CLI;
    }

    /** What the fake wrote to its record directory, by file name. */
    public function recorded(string $name): ?string
    {
        $text = @file_get_contents("{$this->record}/$name");

        return $text === false ? null : $text;
    }

    public function remove(): void
    {
        Pin::useFile(null);
        putenv('FAKE_RECORD');
        exec('rm -rf ' . escapeshellarg($this->dir));
    }
}
