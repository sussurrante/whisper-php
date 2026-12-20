<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Models;

use Sussurrante\Whisper\ErrorCategory;
use Sussurrante\Whisper\Exception\Failure;

/**
 * Model management (#19 Q13, ADR 0003): `download`, `list`, `verify`, `prune` over the Model
 * cache. Custom models (paths) never appear here. Loading a model never downloads; a missing
 * model fails with `model_missing` naming `download()`.
 */
final class Models
{
    public function __construct(
        private readonly ?string $cacheRoot = null,
        private readonly ?string $hfEndpoint = null,
        private readonly ?string $hfToken = null,
        private readonly ?bool $offline = null,
        private readonly ?object $logger = null,
    ) {}

    /** The model cache root in effect (see CacheRoot). */
    public function cacheRoot(): string
    {
        return CacheRoot::resolve($this->cacheRoot);
    }

    /** The cached file of a registry model: present once verified, so its presence is the check. */
    public function path(string $id): string
    {
        $entry = Registry::embedded()->require($id);

        return $this->cacheRoot() . "/models/$id/{$entry['sha256']}.bin";
    }

    /**
     * Downloads a model into the cache: staged as `<sha256>.bin.part`, resumed from there, held
     * under an exclusive flock per model, named `<sha256>.bin` only once its SHA-256 verified.
     * Present already: nothing happens, offline or not. No id: the registry's default.
     *
     * @param  (callable(int, ?int): void)|null  $onProgress  `(bytes done, bytes total)`
     */
    public function download(?string $id = null, ?callable $onProgress = null): void
    {
        $registry = Registry::embedded();
        $entry = $registry->require($id ?? $registry->default());
        (new Downloader($this->cacheRoot(), $this->hfEndpoint, $this->hfToken, $this->offline, $this->logger))
            ->download($entry, $onProgress);
    }

    /**
     * Every registry model as present or missing, then every stale file: an entry the registry no
     * longer lists, or a current file of the wrong size. Loose files in `models/` (the flat
     * layout of `cargo xtask core fetch`, say) are not cache entries and are never listed. A
     * `.part` of the current file is a download in progress, not stale.
     *
     * @return list<ModelStatus>
     */
    public function list(): array
    {
        $root = $this->existingRoot();
        $out = [];
        foreach (Registry::embedded()->all() as $id => $entry) {
            $file = "$root/models/$id/{$entry['sha256']}.bin";
            $present = CacheRoot::isRegular($file) && filesize($file) === $entry['size'];
            $out[] = new ModelStatus($id, $present ? ModelState::Present : ModelState::Missing, $present ? $file : null, $present ? $entry['size'] : null);
        }
        foreach ($this->entries($root) as $e) {
            if ($e['stale'] && $e['kind'] !== 'lock') {
                $out[] = new ModelStatus($e['id'], ModelState::Stale, $e['path'], $e['bytes']);
            }
        }

        return $out;
    }

    /**
     * Checks a cached model against its SHA-256 (a full re-hash, on demand; loading only checks
     * the size), under the model's lock, so it waits for a download in progress instead of judging
     * a half-written cache. A file that fails is removed: ADR 0003's invariant is that a file at
     * its final name was verified, and a corrupt one would otherwise sit there looking verified
     * (a download sees the right size and trusts it). The cache is re-downloadable, so removing
     * is safe. An absent model is `model_missing`.
     */
    public function verify(string $id): void
    {
        $entry = Registry::embedded()->require($id);
        $root = $this->cacheRoot();
        $lock = CacheRoot::lock($root, $id, $entry['sha256'], create: false, optional: true);
        try {
            $path = $this->path($id);
            if ($lock === null || ! CacheRoot::isRegular($path)) {
                throw Failure::of(ErrorCategory::ModelMissing, "model '$id' is not in the cache: run \$whisper->models()->download('$id')");
            }
            if (filesize($path) !== $entry['size'] || hash_file('sha256', $path) !== $entry['sha256']) {
                if ($lock === false) {
                    // No lock (a read-only cache): never delete without it, only report.
                    throw Failure::of(ErrorCategory::VerificationFailed, "model '$id' does not match its SHA-256; the cache is read-only, so the file was left in place: remove it where the cache is writable and download it again");
                }
                if (! @unlink($path)) {
                    throw Failure::of(ErrorCategory::VerificationFailed, "model '$id' does not match its SHA-256; the cache is read-only, so the file was left in place: remove it where the cache is writable and download it again");
                }
                throw Failure::of(ErrorCategory::VerificationFailed, "model '$id' does not match its SHA-256: the file was removed, download it again");
            }
        } finally {
            if (is_resource($lock)) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /**
     * Removes what `list()` calls stale, with the lock files of stale hashes and the model
     * directories that end up empty, and returns the removed paths relative to the cache root.
     * Never touches a current file, a current `.part`, a loose file or a symlink.
     *
     * @return list<string>
     */
    public function prune(): array
    {
        $root = $this->existingRoot();
        $registry = Registry::embedded();
        $removed = [];
        foreach ($this->entries($root) as $e) {
            if (! $e['stale']) {
                continue;
            }
            $current = $registry->find($e['id']);
            $ownsCurrentName = $current !== null && str_ends_with($e['path'], "/{$current['sha256']}.bin");
            if (! $ownsCurrentName) {
                // A stale hash or a removed ID: no downloader works on it.
                @unlink($e['path']) && $removed[] = substr($e['path'], strlen($root) + 1);

                continue;
            }
            // A current name of the wrong size: re-check it under the model's lock.
            $lock = CacheRoot::lock($root, $e['id'], $current['sha256'], create: false, optional: true);
            try {
                // No lock (null: gone, false: read-only cache) means nothing is removed here.
                if (is_resource($lock) && CacheRoot::isRegular($e['path']) && filesize($e['path']) !== $current['size'] && @unlink($e['path'])) {
                    $removed[] = substr($e['path'], strlen($root) + 1);
                }
            } finally {
                if (is_resource($lock)) {
                    flock($lock, LOCK_UN);
                    fclose($lock);
                }
            }
        }
        // rmdir only succeeds on an empty directory; a downloader's mkdir-then-lock is retried.
        foreach ($this->subdirectories("$root/models") as $dir) {
            @rmdir($dir);
        }

        return $removed;
    }

    /** Real subdirectories of `$dir` (symlinks excluded), sorted; scandir, so no pattern characters in a path matter. @return list<string> */
    private function subdirectories(string $dir): array
    {
        $out = [];
        foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $name) {
            if ($name !== '.' && $name !== '..' && ! is_link("$dir/$name") && is_dir("$dir/$name")) {
                $out[] = "$dir/$name";
            }
        }

        return $out;
    }

    private function existingRoot(): string
    {
        $root = $this->cacheRoot();
        if (file_exists($root) && ! is_dir($root)) {
            throw Failure::of(ErrorCategory::CacheUnusable, "the model cache root $root is not a directory: pass another cacheRoot to Whisper::create() or set " . CacheRoot::ENV);
        }

        return $root;
    }

    /**
     * Every `models/<dir>/<64 hex>.(bin|bin.part|lock)` below the root, dirs and files that are
     * symlinks skipped. A `.lock` is stale when its hash isn't the directory's current one.
     *
     * @return list<array{id: string, kind: string, path: string, bytes: int, stale: bool}>
     */
    private function entries(string $root): array
    {
        $registry = Registry::embedded();
        $out = [];
        foreach ($this->subdirectories("$root/models") as $dir) {
            $id = basename($dir);
            $current = $registry->find($id);
            $files = scandir($dir) ?: [];
            foreach ($files as $name) {
                if (! preg_match('~^([0-9a-f]{64})\.(bin\.part|bin|lock)$~', $name, $m)) {
                    continue;
                }
                $path = "$dir/$name";
                if (! CacheRoot::isRegular($path)) {
                    continue;
                }
                $isCurrent = $current !== null && $current['sha256'] === $m[1];
                $kind = $m[2] === 'bin.part' ? 'part' : $m[2];
                $bytes = (int) filesize($path);
                // The current file is stale when its size is wrong; a current .part or .lock never is.
                $stale = ! $isCurrent || ($kind === 'bin' && $bytes !== $current['size']);
                $out[] = ['id' => $id, 'kind' => $kind, 'path' => $path, 'bytes' => $bytes, 'stale' => $stale];
            }
        }

        return $out;
    }
}
