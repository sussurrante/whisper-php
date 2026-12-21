<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Core;

use Sussurrante\Whisper\ErrorCategory;
use Sussurrante\Whisper\Exception\Failure;
use Sussurrante\Whisper\Exception\WhisperException;
use Sussurrante\Whisper\Models\CacheRoot;
use Sussurrante\Whisper\Net\Http;

/**
 * The Native core install (ADR 0006, #42): resolve the host's target, fetch the pinned shared
 * archive, verify it, unpack it to `<cache>/core/<version>/<target>/`, and verify the pinned
 * files again before every load. Executable code in a writable directory gets no
 * presence-means-verified rule (unlike a model, ADR 0003): a replaced library can report any
 * version, so the files are re-hashed against the pin (FFI: once per process before `dlopen`;
 * the process adapter, #44: once per worker, then an identity check per job). The window between the check and
 * the load stays open and is documented. Nothing is ever fetched during a transcription.
 *
 * `$coreDir` or SUSSURRANTE_WHISPER_CORE_DIR name a pre-built directory (a read-only image): it
 * is checked against the same pin, and `install()` downloads nothing into it.
 */
final class Core
{
    public const MIRROR_ENV = 'SUSSURRANTE_WHISPER_MIRROR';

    public const DIR_ENV = 'SUSSURRANTE_WHISPER_CORE_DIR';

    private const DEFAULT_BASE = 'https://github.com';

    private const COMMAND = 'vendor/bin/sussurrante-whisper install';

    public function __construct(
        private readonly ?string $cacheRoot = null,
        private readonly ?string $mirror = null,
        private readonly ?string $coreDir = null,
        private readonly ?object $logger = null,
    ) {}

    /** The state of the Native core for this host, without throwing for anything it can describe. */
    public function status(): CoreStatus
    {
        try {
            $pin = Pin::load();
        } catch (WhisperException $e) {
            // A development checkout has no pin file: that is a state to report (`whisper:doctor`), not a crash.
            return new CoreStatus(CoreState::Unpinned, null, null, null, $e->category(), $e->getMessage());
        }
        try {
            $target = Target::host();
        } catch (WhisperException $e) {
            return new CoreStatus(CoreState::Unsupported, $pin->coreVersion, null, null, $e->category(), $e->getMessage());
        }
        $dir = $this->directory($pin, $target);
        try {
            $pinned = $pin->forTarget($target->id);
            foreach (array_keys($pinned->files) as $name) {
                $this->verifyFile($dir, $name, $pinned);
            }
        } catch (WhisperException $e) {
            $state = match ($e->category()) {
                ErrorCategory::CoreNotInstalled => CoreState::NotInstalled,
                ErrorCategory::PlatformUnsupported => CoreState::Unsupported,
                default => CoreState::Corrupt,
            };

            return new CoreStatus($state, $pin->coreVersion, $target->id, $dir, $e->category(), $e->getMessage());
        }

        return new CoreStatus(CoreState::Installed, $pin->coreVersion, $target->id, $dir);
    }

    /**
     * Fetches, verifies and unpacks the pinned core for this host. Idempotent: an install that
     * verifies makes no request. A directory that does not verify is replaced. With a core
     * directory override nothing is downloaded: the directory is verified.
     *
     * @param  (callable(int, ?int): void)|null  $onProgress  `(bytes done, bytes total)` of the download
     */
    public function install(?callable $onProgress = null): CoreStatus
    {
        $target = Target::host();
        $pin = Pin::load();
        $pinned = $pin->forTarget($target->id);
        if ($this->override() !== null) {
            $status = $this->status();
            if ($status->state !== CoreState::Installed) {
                throw Failure::of($status->error ?? ErrorCategory::Internal, (string) $status->message);
            }

            return $status;
        }
        $final = $this->directory($pin, $target);
        $versionDir = dirname($final);
        if (! is_dir($versionDir) && ! @mkdir($versionDir, 0777, true) && ! is_dir($versionDir)) {
            throw Failure::of(ErrorCategory::CacheUnusable, "cannot create $versionDir (is the cache root a file, or not writable?): pass another cacheRoot to Whisper::create() or set " . CacheRoot::ENV);
        }
        $lock = @fopen("$versionDir/.{$target->id}.lock", 'c');
        if ($lock === false) {
            throw Failure::of(ErrorCategory::CacheUnusable, "cannot open the install lock in $versionDir");
        }
        if (! flock($lock, LOCK_EX)) {
            fclose($lock);
            throw Failure::of(ErrorCategory::CacheUnusable, "cannot take the install lock in $versionDir");
        }
        $scratch = [];
        // Everything written while installing is private until it is verified and named.
        $mask = umask(0077);
        try {
            // Under the lock: a second installer that waited finds the first one's result.
            $status = $this->status();
            if ($status->state === CoreState::Installed) {
                $this->ensureCliBit($final);

                return $status;
            }
            $this->sweep($versionDir, $target->id);
            $suffix = bin2hex(random_bytes(4));
            $archive = "$versionDir/.{$target->id}.download-$suffix";
            $staging = "$versionDir/.{$target->id}.staging-$suffix";
            $scratch = [$archive, $staging];
            $this->say("downloading {$pinned->asset} to $archive");
            $this->download($pin->assetUrl($this->base(), $pinned), $pinned, $archive, $onProgress);
            if (! @mkdir($staging, 0700)) {
                throw Failure::of(ErrorCategory::CacheUnusable, "cannot create $staging");
            }
            $this->say("unpacking into $staging");
            $names = (new Unpacker())->unpack($archive, $staging);
            $this->checkUnpacked($staging, $names, $pinned);
            // Verified: now the modes a shared install has, whatever the umask was.
            foreach ($names as $name) {
                @chmod("$staging/$name", $name === CoreFiles::CLI ? 0755 : 0644);
            }
            @chmod($staging, 0755);
            if (file_exists($final) || is_link($final)) {
                // Something is there and did not verify: move it aside, never merge into it.
                $old = "$versionDir/.{$target->id}.old-$suffix";
                $scratch[] = $old;
                if (! @rename($final, $old)) {
                    throw Failure::of(ErrorCategory::CacheUnusable, "cannot replace $final");
                }
            }
            if (! @rename($staging, $final)) {
                throw Failure::of(ErrorCategory::CacheUnusable, "cannot move $staging to $final");
            }
            $this->say("installed the Native core {$pin->coreVersion} for {$target->id} in $final");
        } finally {
            umask($mask);
            foreach ($scratch as $path) {
                self::remove($path);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return $this->status();
    }

    /**
     * The core library, hashed against the pin through a descriptor that stays open (see
     * `VerifiedLibrary`). Resolves the target first, so `platform_unsupported` and `cpu_unsupported`
     * come before anything is opened. The FFI adapter calls this when a `Whisper` first loads.
     */
    public function verifiedLibrary(): VerifiedLibrary
    {
        $target = Target::host();
        $pin = Pin::load();
        $pinned = $pin->forTarget($target->id);
        $dir = $this->directory($pin, $target);
        $name = CoreFiles::libraryFor($target->id);
        $path = "$dir/$name";
        $this->requireRegularFile($dir, $name);
        $handle = @fopen($path, 'rb');
        if ($handle === false || ! (($stat = fstat($handle)) !== false && ($stat['mode'] & 0170000) === 0100000)) {
            throw Failure::of(ErrorCategory::CoreVerificationFailed, "$path cannot be opened to verify it");
        }
        $hash = hash_init('sha256');
        hash_update_stream($hash, $handle);
        if (! hash_equals($pinned->files[$name], hash_final($hash))) {
            fclose($handle);
            throw Failure::of(ErrorCategory::CoreVerificationFailed, "$path does not match the SHA-256 this package pins for the Native core: it was replaced or damaged; run `" . self::COMMAND . '` to replace it');
        }

        return new VerifiedLibrary($path, $handle);
    }

    /** The directory of the verified core library (the library is hashed; nothing stays open). */
    public function libraryDirectory(): string
    {
        return dirname($this->verifiedLibrary()->path);
    }

    /**
     * The CLI for one job (the process adapter, #44). Every file the pin lists for the target is
     * hashed once per worker, the cheap way thereafter: a job compares each file's device, inode,
     * size, and modification and change times (and, for the CLI, the open descriptor's) with what
     * was hashed, and re-hashes a file the moment any of them differs, so a replaced or edited file
     * is `core_verification_failed` and a reinstalled one passes again. The library is checked too,
     * though this adapter never loads it: the two adapters answer the same for the same directory
     * (conformance's `load_tampered_library`).
     */
    public function verifiedCli(): VerifiedCli
    {
        $target = Target::host();
        $pin = Pin::load();
        $pinned = $pin->forTarget($target->id);
        $dir = $this->directory($pin, $target);
        $cli = null;
        foreach (array_keys($pinned->files) as $name) {
            $handle = $this->checkedFile($dir, $name, $pinned, $name === CoreFiles::CLI);
            $name === CoreFiles::CLI && $cli = $handle;
        }
        if ($cli === null) {
            throw Failure::of(ErrorCategory::Internal, 'the pin lists no CLI for ' . $target->id);
        }
        clearstatcache();
        if (! is_executable("$dir/" . CoreFiles::CLI)) {
            throw Failure::of(ErrorCategory::CoreVerificationFailed, "$dir/" . CoreFiles::CLI . ' is not executable (is the cache directory on a `noexec` mount, or did the exec bit get lost?): run `' . self::COMMAND . '`, or point coreDir at a directory that allows execution');
        }

        return new VerifiedCli("$dir/" . CoreFiles::CLI, $cli, $pinned->files[CoreFiles::CLI]);
    }

    /**
     * What this worker has verified, by directory and file: the identity of the hashed file, the
     * hash it matched and, for the CLI, the descriptor it was hashed through.
     *
     * @var array<string, array<string, array{id: string, sha: string, handle: resource|null, racy: bool}>>
     */
    private static array $verified = [];

    /** @var int how many files `checkedFile()` has hashed in this process (tests assert the per-job check does not) */
    private static int $hashed = 0;

    /** @internal */
    public static function hashedFiles(): int
    {
        return self::$hashed;
    }

    /**
     * Verifies one pinned file for this job: unchanged since it was hashed, or hashed again. Returns
     * the descriptor it was hashed through when `$keepOpen`.
     *
     * @return resource|null
     */
    private function checkedFile(string $dir, string $name, PinnedTarget $pinned, bool $keepOpen)
    {
        $path = "$dir/$name";
        $expected = $pinned->files[$name] ?? throw Failure::of(ErrorCategory::Internal, "the pin has no hash for $name");
        $this->requireRegularFile($dir, $name);
        clearstatcache(true, $path);
        $known = self::$verified[$dir][$name] ?? null;
        $now = self::identity(@stat($path));
        if ($known !== null && ! $known['racy'] && $known['sha'] === $expected && $known['id'] === $now
            && ($known['handle'] === null || self::identity(@fstat($known['handle'])) === $now)) {
            return $known['handle'];
        }
        // Not seen before, or changed since (or the pin changed): hash it again, through one descriptor.
        unset(self::$verified[$dir][$name]);
        $hashedAt = time();
        $handle = @fopen($path, 'rb');
        $stat = $handle === false ? false : fstat($handle);
        if ($handle === false || $stat === false || ($stat['mode'] & 0170000) !== 0100000) {
            throw Failure::of(ErrorCategory::CoreVerificationFailed, "$path cannot be opened to verify it");
        }
        $hash = hash_init('sha256');
        hash_update_stream($hash, $handle);
        self::$hashed++;
        if (! hash_equals($expected, hash_final($hash))) {
            fclose($handle);

            throw Failure::of(ErrorCategory::CoreVerificationFailed, "$path does not match the SHA-256 this package pins for the Native core: it was replaced or damaged; run `" . self::COMMAND . '` to replace it');
        }
        // The identity of what was hashed (the descriptor's), so a swap since shows at the next job.
        // Racy, as git has it: a file written within two seconds of being hashed could be written
        // again, with the same size, inside the same second of mtime and ctime, and look unchanged.
        // Its identity is not trusted; the next job hashes it again, until it has aged.
        $racy = max($stat['mtime'], $stat['ctime']) >= $hashedAt - 2;
        self::$verified[$dir][$name] = ['id' => self::identity($stat), 'sha' => $expected, 'handle' => $keepOpen ? $handle : null, 'racy' => $racy];
        $keepOpen || fclose($handle);

        return $keepOpen ? $handle : null;
    }

    /** @param  array<string, int>|false  $stat */
    private static function identity(array|false $stat): string
    {
        return $stat === false ? '' : implode(':', [$stat['dev'], $stat['ino'], $stat['size'], $stat['mtime'], $stat['ctime']]);
    }

    /** The core version this package pins. */
    public function pinnedVersion(): string
    {
        return Pin::load()->coreVersion;
    }

    private function override(): ?string
    {
        $dir = $this->coreDir ?? (getenv(self::DIR_ENV) ?: null);

        return $dir === null ? null : (rtrim($dir, '/') ?: '/');
    }

    private function directory(Pin $pin, Target $target): string
    {
        return $this->override() ?? CacheRoot::resolve($this->cacheRoot) . "/core/{$pin->coreVersion}/{$target->id}";
    }

    private function base(): string
    {
        $base = $this->mirror ?? getenv(self::MIRROR_ENV);

        return is_string($base) && $base !== '' ? $base : self::DEFAULT_BASE;
    }

    /** Hashes one pinned file: `core_not_installed` when absent, `core_verification_failed` when not what the pin says. */
    private function requireRegularFile(string $dir, string $name): void
    {
        $path = "$dir/$name";
        if (! file_exists($path) && ! is_link($path)) {
            $where = $this->override() !== null ? "$dir (SUSSURRANTE_WHISPER_CORE_DIR or coreDir)" : $dir;

            throw Failure::of(ErrorCategory::CoreNotInstalled, "the Native core is not installed: $path does not exist; run `" . self::COMMAND . "` (the core goes to $where)");
        }
        if (is_link($path) || ! is_file($path)) {
            throw Failure::of(ErrorCategory::CoreVerificationFailed, "$path is not a regular file (a symlink or something else): it is never trusted; run `" . self::COMMAND . '`');
        }
    }

    private function verifyFile(string $dir, string $name, PinnedTarget $pinned): void
    {
        $path = "$dir/$name";
        $expected = $pinned->files[$name] ?? throw Failure::of(ErrorCategory::Internal, "the pin has no hash for $name");
        $this->requireRegularFile($dir, $name);
        $actual = @hash_file('sha256', $path);
        if ($actual === false) {
            throw Failure::of(ErrorCategory::CoreVerificationFailed, "$path cannot be read to verify it");
        }
        if (! hash_equals($expected, $actual)) {
            throw Failure::of(ErrorCategory::CoreVerificationFailed, "$path does not match the SHA-256 this package pins for the Native core: it was replaced or damaged; run `" . self::COMMAND . '` to replace it');
        }
    }

    /** Scratch left by an installer that died: we hold the lock, so nothing else is working here. */
    private function sweep(string $versionDir, string $targetId): void
    {
        foreach (scandir($versionDir) ?: [] as $entry) {
            if (preg_match('~^\.' . preg_quote($targetId, '~') . '\.(download|staging|old)-[0-9a-f]+$~', $entry)) {
                self::remove("$versionDir/$entry");
            }
        }
    }

    /** @param  list<string>  $names */
    private function checkUnpacked(string $dir, array $names, PinnedTarget $pinned): void
    {
        foreach ($names as $name) {
            if (! isset($pinned->files[$name]) && ! in_array($name, CoreFiles::TEXTS, true)) {
                throw Failure::of(ErrorCategory::CoreVerificationFailed, "the archive holds '$name', which the pin does not list: nothing was installed");
            }
        }
        foreach ($pinned->files as $name => $sha) {
            if (! in_array($name, $names, true)) {
                throw Failure::of(ErrorCategory::CoreVerificationFailed, "the archive lacks '$name', which the pin lists: nothing was installed");
            }
            if (! hash_equals($sha, (string) hash_file('sha256', "$dir/$name"))) {
                throw Failure::of(ErrorCategory::CoreVerificationFailed, "'$name' in the archive does not match the SHA-256 the pin lists: nothing was installed");
            }
        }
    }

    private function ensureCliBit(string $dir): void
    {
        $cli = "$dir/" . CoreFiles::CLI;
        is_executable($cli) || @chmod($cli, 0755);
    }

    /** @param  (callable(int, ?int): void)|null  $onProgress */
    private function download(string $url, PinnedTarget $pinned, string $to, ?callable $onProgress): void
    {
        $size = $pinned->archiveSize;
        [$body, , ] = Http::open($url, 0, null, 'the Native core');
        $out = @fopen($to, 'xb');
        if ($out === false) {
            fclose($body);
            throw Failure::of(ErrorCategory::CacheUnusable, "cannot write $to: pass another cacheRoot to Whisper::create() or set " . CacheRoot::ENV);
        }
        $hash = hash_init('sha256');
        $have = 0;
        try {
            while (! feof($body)) {
                $chunk = fread($body, 65536);
                if ($chunk === false || $chunk === '') {
                    if (feof($body)) {
                        break;
                    }
                    throw Failure::of(ErrorCategory::DownloadFailed, "the connection for the Native core failed after $have of $size bytes");
                }
                $have += strlen($chunk);
                if ($have > $size) {
                    throw Failure::of(ErrorCategory::CoreVerificationFailed, "the server sent more than the $size bytes the pin lists for {$pinned->asset}: the download was discarded");
                }
                if (fwrite($out, $chunk) !== strlen($chunk)) {
                    throw Failure::of(ErrorCategory::InsufficientDiskSpace, "writing $to failed (disk full?)");
                }
                hash_update($hash, $chunk);
                $onProgress === null || $onProgress($have, $size);
            }
        } finally {
            fclose($body);
            fclose($out);
        }
        if ($have < $size) {
            throw Failure::of(ErrorCategory::DownloadFailed, "the connection for the Native core closed after $have of $size bytes");
        }
        if (! hash_equals($pinned->archiveSha256, hash_final($hash))) {
            throw Failure::of(ErrorCategory::CoreVerificationFailed, "{$pinned->asset} does not match the SHA-256 this package pins: the download was discarded");
        }
    }

    private function say(string $message): void
    {
        if ($this->logger !== null && method_exists($this->logger, 'info')) {
            $this->logger->info($message);
        }
    }

    private static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }
        foreach (is_dir($path) ? (scandir($path) ?: []) : [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::remove("$path/$entry");
            }
        }
        @rmdir($path);
    }
}
