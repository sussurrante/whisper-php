<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Tests\Models;

use PHPUnit\Framework\TestCase;
use Sussurrante\Whisper\ErrorCategory;
use Sussurrante\Whisper\Exception\ModelException;
use Sussurrante\Whisper\Exception\ModelManagementException;
use Sussurrante\Whisper\Models\ModelState;
use Sussurrante\Whisper\Tests\Support\FakeMirror;
use Sussurrante\Whisper\Tests\Support\TempCache;
use Sussurrante\Whisper\Whisper;

/** `list`, `verify` and `prune` over a cache laid out as ADR 0003 says. */
final class ManageTest extends TestCase
{
    use TempCache;

    private const ID = FakeMirror::MODEL;

    private function whisper(?string $endpoint = null): Whisper
    {
        return Whisper::create(cacheRoot: $this->cache, hfEndpoint: $endpoint);
    }

    private function put(string $relative, string $bytes = 'x'): void
    {
        $path = "{$this->cache}/$relative";
        is_dir(dirname($path)) || mkdir(dirname($path), 0777, true);
        file_put_contents($path, $bytes);
    }

    /** @return array<string, string> id (or id#n) => state for the entries that are not simply missing */
    private function states(): array
    {
        $out = [];
        foreach ($this->whisper()->models()->list() as $m) {
            if ($m->state !== ModelState::Missing) {
                $out[$m->id . ($m->state === ModelState::Stale ? '#stale' : '')] = $m->state->value;
            }
        }

        return $out;
    }

    public function test_list_reports_every_registry_model_missing_in_an_empty_cache_and_creates_nothing(): void
    {
        $list = $this->whisper()->models()->list();

        $this->assertCount(35, $list);
        $this->assertSame(['base', 'missing'], [$list[array_search('base', array_column($list, 'id'), true)]->id, $list[array_search('base', array_column($list, 'id'), true)]->state->value]);
        $this->assertSame([], $this->files());
        $this->assertDirectoryDoesNotExist($this->cache);
    }

    public function test_list_shows_a_downloaded_model_present(): void
    {
        $mirror = FakeMirror::start();
        $this->whisper($mirror->url())->models()->download(self::ID);

        $this->assertSame([self::ID => 'present'], $this->states());
    }

    public function test_list_shows_old_hashes_and_removed_ids_as_stale_and_a_stale_part_too(): void
    {
        $zeros = str_repeat('0', 64);
        $this->put('models/' . self::ID . "/$zeros.bin");
        $this->put('models/' . self::ID . "/$zeros.bin.part");
        $this->put("models/removed-id/$zeros.bin");

        $stale = array_filter($this->whisper()->models()->list(), fn($m) => $m->state === ModelState::Stale);

        $this->assertEqualsCanonicalizing([self::ID, self::ID, 'removed-id'], array_map(fn($m) => $m->id, array_values($stale)));
    }

    public function test_a_current_file_of_the_wrong_size_is_not_present(): void
    {
        $this->put('models/' . self::ID . '/' . FakeMirror::SHA256 . '.bin', 'short');

        $this->assertSame([self::ID . '#stale' => 'stale'], $this->states());
    }

    public function test_prune_removes_stale_entries_only_and_reports_them(): void
    {
        $mirror = FakeMirror::start();
        $this->whisper($mirror->url())->models()->download(self::ID);
        $zeros = str_repeat('0', 64);
        $this->put('models/' . self::ID . "/$zeros.bin");
        $this->put('models/' . self::ID . "/$zeros.lock");
        $this->put("models/removed-id/$zeros.bin");
        $this->put('models/' . self::ID . '/notes.txt', 'mine');
        $current = 'models/' . self::ID . '/' . FakeMirror::SHA256;

        $removed = $this->whisper()->models()->prune();

        $this->assertEqualsCanonicalizing(['models/' . self::ID . "/$zeros.bin", 'models/' . self::ID . "/$zeros.lock", "models/removed-id/$zeros.bin"], $removed);
        $this->assertEqualsCanonicalizing(['models/' . self::ID . '/notes.txt', "$current.bin", "$current.lock"], $this->files());
    }

    public function test_prune_leaves_a_current_part_file_alone_and_a_second_prune_has_nothing_to_do(): void
    {
        $part = 'models/' . self::ID . '/' . FakeMirror::SHA256 . '.bin.part';
        $this->put($part, 'half');

        $this->assertSame([], $this->whisper()->models()->prune());
        $this->assertSame([$part], $this->files());
    }

    public function test_list_and_prune_ignore_loose_files_in_models_such_as_the_flat_fetch_cache(): void
    {
        $this->put('models/ggml-base.bin', 'the flat cache of `cargo xtask core fetch`');

        $this->assertSame([], $this->states());
        $this->assertSame([], $this->whisper()->models()->prune());
        $this->assertSame(['models/ggml-base.bin'], $this->files());
    }

    public function test_verify_passes_a_good_file(): void
    {
        $mirror = FakeMirror::start();
        $whisper = $this->whisper($mirror->url());
        $whisper->models()->download(self::ID);

        $whisper->models()->verify(self::ID);

        $this->addToAssertionCount(1);
    }

    public function test_verify_of_a_flipped_byte_is_verification_failed_and_discards_the_file(): void
    {
        $mirror = FakeMirror::start();
        $whisper = $this->whisper($mirror->url());
        $whisper->models()->download(self::ID);
        $path = $whisper->models()->path(self::ID);
        $bytes = (string) file_get_contents($path);
        $bytes[1000] = chr(ord($bytes[1000]) ^ 0xff);
        file_put_contents($path, $bytes); // same size: only a re-hash notices

        try {
            $whisper->models()->verify(self::ID);
            $this->fail('expected verification_failed');
        } catch (ModelManagementException $e) {
            $this->assertSame(ErrorCategory::VerificationFailed, $e->category());
        }
        $this->assertFileDoesNotExist($path);
    }

    public function test_verify_of_an_absent_model_is_model_missing_naming_download(): void
    {
        try {
            $this->whisper()->models()->verify(self::ID);
            $this->fail('expected model_missing');
        } catch (ModelException $e) {
            $this->assertSame(ErrorCategory::ModelMissing, $e->category());
            $this->assertStringContainsString('download', $e->getMessage());
        }
    }

    public function test_a_cache_root_that_is_a_file_is_cache_unusable_for_list_too(): void
    {
        file_put_contents($this->cache, 'x');

        $this->expectException(ModelManagementException::class);
        $this->whisper()->models()->list();
    }

    public function test_a_cache_root_with_glob_metacharacters_is_listed_and_pruned(): void
    {
        $this->cache .= '/my[cache]*?';
        $zeros = str_repeat('0', 64);
        $this->put("models/removed-id/$zeros.bin");

        $stale = array_filter($this->whisper()->models()->list(), fn($m) => $m->state === ModelState::Stale);
        $this->assertSame(['removed-id'], array_map(fn($m) => $m->id, array_values($stale)));
        $this->assertSame(["models/removed-id/$zeros.bin"], $this->whisper()->models()->prune());
    }

    public function test_a_symlink_is_not_a_cache_entry_for_list_or_prune(): void
    {
        $target = sys_get_temp_dir() . '/whisper-link-' . bin2hex(random_bytes(4));
        file_put_contents($target, str_repeat('y', FakeMirror::SIZE));
        mkdir("{$this->cache}/models/" . self::ID, 0777, true);
        symlink($target, "{$this->cache}/models/" . self::ID . '/' . FakeMirror::SHA256 . '.bin');
        try {
            $this->assertSame([], $this->states());
            $this->assertSame([], $this->whisper()->models()->prune());
            $this->assertFileExists($target, 'prune followed a symlink');
        } finally {
            unlink($target);
        }
    }

    /** Starts a slow download in another process and returns once it holds the lock and has written bytes. */
    private function startSlowDownload(FakeMirror $mirror): array
    {
        $handle = proc_open([PHP_BINARY, __DIR__ . '/../Support/download_worker.php', $this->cache, $mirror->url('slowcase'), self::ID], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $part = "{$this->cache}/models/" . self::ID . '/' . FakeMirror::SHA256 . '.bin.part';
        for ($n = 0; $n < 200 && ! (is_file($part) && filesize($part) > 0); $n++) {
            usleep(50000);
        }
        $this->assertFileExists($part, 'the download never started');

        return [$handle, $pipes];
    }

    private function finish(array $worker): void
    {
        [$handle, $pipes] = $worker;
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        $this->assertSame(0, proc_close($handle), $out);
    }

    public function test_verify_during_a_download_waits_for_it_instead_of_reporting_the_model_missing(): void
    {
        $mirror = FakeMirror::start(['slowcase' => ['slow' => true]], slowChunk: 32768, slowDelayMs: 100);
        $worker = $this->startSlowDownload($mirror);

        $this->whisper()->models()->verify(self::ID); // blocks on the per-model lock, then finds the verified file

        $this->finish($worker);
        $this->assertSame(FakeMirror::SHA256, hash_file('sha256', $this->whisper()->models()->path(self::ID)));
    }

    public function test_prune_during_a_download_leaves_its_part_and_lock_and_the_download_completes(): void
    {
        $mirror = FakeMirror::start(['slowcase' => ['slow' => true]], slowChunk: 32768, slowDelayMs: 100);
        $worker = $this->startSlowDownload($mirror);

        $this->assertSame([], $this->whisper()->models()->prune());

        $this->finish($worker);
        $this->assertSame(FakeMirror::SHA256, hash_file('sha256', $this->whisper()->models()->path(self::ID)));
    }

    /** A read-only model directory (a read-only image layer, a shared cache): skips where permissions don't bind. */
    private function readOnlyModelDir(): string
    {
        $dir = "{$this->cache}/models/" . self::ID;
        chmod($dir, 0555);
        if (is_writable($dir)) {
            chmod($dir, 0755);
            $this->markTestSkipped('this user ignores directory permissions (root?): the read-only cases cannot run');
        }

        return $dir;
    }

    protected function tearDown(): void
    {
        foreach (glob("{$this->cache}/models/*") ?: [] as $dir) {
            @chmod($dir, 0755);
        }
        self::remove($this->cache);
    }

    public function test_verify_works_on_a_read_only_cache(): void
    {
        $mirror = FakeMirror::start();
        $whisper = $this->whisper($mirror->url());
        $whisper->models()->download(self::ID);
        $this->readOnlyModelDir();

        $whisper->models()->verify(self::ID);

        $this->addToAssertionCount(1);
    }

    public function test_verify_of_a_corrupt_file_on_a_read_only_cache_reports_it_and_deletes_nothing(): void
    {
        $mirror = FakeMirror::start();
        $whisper = $this->whisper($mirror->url());
        $whisper->models()->download(self::ID);
        $path = $whisper->models()->path(self::ID);
        $bytes = (string) file_get_contents($path);
        $bytes[7] = chr(ord($bytes[7]) ^ 0xff);
        file_put_contents($path, $bytes);
        $this->readOnlyModelDir();

        try {
            $whisper->models()->verify(self::ID);
            $this->fail('expected verification_failed');
        } catch (ModelManagementException $e) {
            $this->assertSame(ErrorCategory::VerificationFailed, $e->category());
            $this->assertStringContainsString('read-only', $e->getMessage());
        }
        $this->assertFileExists($path);
    }

    public function test_verify_with_no_lock_file_yet_on_a_read_only_cache_still_checks(): void
    {
        $mirror = FakeMirror::start();
        $whisper = $this->whisper($mirror->url());
        $whisper->models()->download(self::ID);
        unlink("{$this->cache}/models/" . self::ID . '/' . FakeMirror::SHA256 . '.lock');
        $this->readOnlyModelDir();

        $whisper->models()->verify(self::ID);

        $this->addToAssertionCount(1);
    }

    public function test_prune_skips_what_it_cannot_lock_on_a_read_only_cache(): void
    {
        $this->put('models/' . self::ID . '/' . FakeMirror::SHA256 . '.bin', 'short'); // current name, wrong size
        $this->readOnlyModelDir();

        $this->assertSame([], $this->whisper()->models()->prune());
        $this->assertFileExists("{$this->cache}/models/" . self::ID . '/' . FakeMirror::SHA256 . '.bin');
    }
}
