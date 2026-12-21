<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Tests\Models;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sussurrante\Whisper\ErrorCategory;
use Sussurrante\Whisper\Exception\InvalidUsage;
use Sussurrante\Whisper\Exception\ModelManagementException;
use Sussurrante\Whisper\Models\Downloader;
use Sussurrante\Whisper\Models\Registry;
use Sussurrante\Whisper\Tests\Support\FakeMirror;
use Sussurrante\Whisper\Tests\Support\StubServer;
use Sussurrante\Whisper\Tests\Support\TempCache;
use Sussurrante\Whisper\Whisper;

/** `$whisper->models()->download()` against the real fake mirror (#43, ADR 0003). */
final class DownloadTest extends TestCase
{
    use TempCache;

    private const ID = FakeMirror::MODEL;

    private function final(): string
    {
        return 'models/' . self::ID . '/' . FakeMirror::SHA256 . '.bin';
    }

    public function test_a_download_lands_at_models_id_sha256_bin_with_nothing_left_behind(): void
    {
        $mirror = FakeMirror::start();
        $whisper = Whisper::create(cacheRoot: $this->cache, hfEndpoint: $mirror->url());

        $whisper->models()->download(self::ID);

        $this->assertSame(FakeMirror::SIZE, filesize("{$this->cache}/{$this->final()}"));
        $this->assertSame(FakeMirror::SHA256, hash_file('sha256', "{$this->cache}/{$this->final()}"));
        $this->assertSame([$this->final(), 'models/' . self::ID . '/' . FakeMirror::SHA256 . '.lock'], $this->files(), 'the final file and the (harmless) lock file, no .part');
    }

    /** @return list<array<string, mixed>> the GETs of the model file in the mirror's log for a case */
    private function gets(FakeMirror $mirror, string $case): array
    {
        return array_values(array_filter($mirror->log($case), fn($e) => $e['method'] === 'GET'));
    }

    private function seedPart(int $bytes): void
    {
        $dir = "{$this->cache}/models/" . self::ID;
        mkdir($dir, 0777, true);
        $flat = (getenv('SUSSURRANTE_WHISPER_CACHE_DIR') ?: getenv('HOME') . '/.cache/sussurrante-whisper') . '/models/ggml-' . self::ID . '.bin';
        file_put_contents("$dir/" . FakeMirror::SHA256 . '.bin.part', substr((string) file_get_contents($flat), 0, $bytes));
    }

    private function download(string $endpoint, array $extra = []): void
    {
        Whisper::create(...($extra + ['cacheRoot' => $this->cache, 'hfEndpoint' => $endpoint]))->models()->download(self::ID);
    }

    public function test_a_part_file_is_resumed_with_a_ranged_request_not_restarted(): void
    {
        $mirror = FakeMirror::start(['resume' => []]);
        $this->seedPart(300000);

        $this->download($mirror->url('resume'));

        $gets = $this->gets($mirror, 'resume');
        $this->assertCount(1, $gets);
        $this->assertSame('bytes=300000-', $gets[0]['range']);
        $this->assertSame(206, $gets[0]['status']);
        $this->assertSame(FakeMirror::SHA256, hash_file('sha256', "{$this->cache}/{$this->final()}"));
        $this->assertFileDoesNotExist("{$this->cache}/{$this->final()}.part");
    }

    public function test_a_server_that_ignores_the_range_restarts_the_part_from_zero(): void
    {
        $mirror = FakeMirror::start(['norange' => ['ignore_range' => true]]);
        $this->seedPart(300000);

        $this->download($mirror->url('norange'));

        $gets = $this->gets($mirror, 'norange');
        $this->assertSame([200], array_column($gets, 'status'));
        $this->assertSame(FakeMirror::SHA256, hash_file('sha256', "{$this->cache}/{$this->final()}"));
    }

    public function test_an_interrupted_download_keeps_its_part_and_the_next_one_resumes_it(): void
    {
        $mirror = FakeMirror::start(['cut' => ['truncate_after' => 100000]]);

        try {
            $this->download($mirror->url('cut'));
            $this->fail('expected download_failed');
        } catch (ModelManagementException $e) {
            $this->assertSame(ErrorCategory::DownloadFailed, $e->category());
        }
        $this->assertSame(100000, filesize("{$this->cache}/{$this->final()}.part"));
        $this->assertFileDoesNotExist("{$this->cache}/{$this->final()}");

        $this->download($mirror->url('cut')); // served whole from the cut on: the resume succeeds
        $this->assertSame([null, 'bytes=100000-'], array_column($this->gets($mirror, 'cut'), 'range'));
        $this->assertSame(FakeMirror::SHA256, hash_file('sha256', "{$this->cache}/{$this->final()}"));
    }

    public function test_corrupt_bytes_fail_verification_and_leave_neither_part_nor_final(): void
    {
        $mirror = FakeMirror::start(['corrupt' => ['corrupt_byte' => 5000]]);

        try {
            $this->download($mirror->url('corrupt'));
            $this->fail('expected verification_failed');
        } catch (ModelManagementException $e) {
            $this->assertSame(ErrorCategory::VerificationFailed, $e->category());
        }
        $this->assertSame([$this->lock()], $this->files());
        $this->assertCount(1, $this->gets($mirror, 'corrupt'), 'no automatic retry');
    }

    private function lock(): string
    {
        return 'models/' . self::ID . '/' . FakeMirror::SHA256 . '.lock';
    }

    public function test_a_404_is_download_failed(): void
    {
        $mirror = FakeMirror::start(['gone' => ['status_404' => true]]);

        try {
            $this->download($mirror->url('gone'));
            $this->fail('expected download_failed');
        } catch (ModelManagementException $e) {
            $this->assertSame(ErrorCategory::DownloadFailed, $e->category());
        }
        $this->assertNotContains($this->final(), $this->files());
    }

    public function test_offline_fails_fast_without_touching_the_network(): void
    {
        $mirror = FakeMirror::start();
        putenv('HF_HUB_OFFLINE=1');
        try {
            $this->download($mirror->url());
            $this->fail('expected offline');
        } catch (ModelManagementException $e) {
            $this->assertSame(ErrorCategory::Offline, $e->category());
        } finally {
            putenv('HF_HUB_OFFLINE');
        }
        $this->assertSame([], $mirror->log());
        $this->assertSame([], $this->files());
    }

    public function test_an_explicit_offline_setting_beats_the_environment(): void
    {
        $mirror = FakeMirror::start();
        putenv('HF_HUB_OFFLINE=1');
        try {
            $this->download($mirror->url(), ['offline' => false]);
        } finally {
            putenv('HF_HUB_OFFLINE');
        }
        $this->assertContains($this->final(), $this->files());
    }

    public function test_a_model_already_in_the_cache_needs_no_network_even_offline(): void
    {
        $mirror = FakeMirror::start();
        $this->download($mirror->url());
        $before = count($mirror->log());

        $this->download($mirror->url(), ['offline' => true]);

        $this->assertCount($before, $mirror->log());
    }

    public function test_hf_endpoint_from_the_environment_may_carry_a_path(): void
    {
        $mirror = FakeMirror::start(['viaenv' => []]);
        putenv('HF_ENDPOINT=' . $mirror->url('viaenv') . '/');
        try {
            Whisper::create(cacheRoot: $this->cache)->models()->download(self::ID);
        } finally {
            putenv('HF_ENDPOINT');
        }
        $this->assertCount(1, $this->gets($mirror, 'viaenv'));
    }

    public function test_progress_is_reported_up_to_the_whole_file(): void
    {
        $mirror = FakeMirror::start();
        $calls = [];

        Whisper::create(cacheRoot: $this->cache, hfEndpoint: $mirror->url())->models()
            ->download(self::ID, function (int $done, ?int $total) use (&$calls) {
                $calls[] = [$done, $total];
            });

        $this->assertNotEmpty($calls);
        $this->assertSame([FakeMirror::SIZE, FakeMirror::SIZE], end($calls));
        $dones = array_column($calls, 0);
        $sorted = $dones;
        sort($sorted);
        $this->assertSame($sorted, $dones);
    }

    public function test_the_token_goes_to_the_endpoint_and_never_to_the_origin_it_redirects_to(): void
    {
        $mirror = FakeMirror::start();
        $this->download($mirror->url(), ['hfToken' => 'secret']);
        $this->assertTrue($this->gets($mirror, '')[0]['auth']);
        $this->tearDown();
        $this->setUp();

        $redirector = new StubServer(['STUB_MODE' => 'redirect-same', 'REDIRECT_TO' => $mirror->endpoint]);
        $this->download($redirector->url, ['hfToken' => 'secret']);
        $gets = $this->gets($mirror, '');
        $this->assertFalse(end($gets)['auth'], 'the bearer token reached the redirect target');
        $this->assertContains($this->final(), $this->files());
    }

    public function test_a_cache_root_that_is_a_file_is_cache_unusable(): void
    {
        $mirror = FakeMirror::start();
        file_put_contents($this->cache, 'not a directory');

        try {
            $this->download($mirror->url());
            $this->fail('expected cache_unusable');
        } catch (ModelManagementException $e) {
            $this->assertSame(ErrorCategory::CacheUnusable, $e->category());
            $this->assertStringContainsString('SUSSURRANTE_WHISPER_CACHE', $e->getMessage());
        }
        $this->assertSame([], $mirror->log());
    }

    public function test_a_final_file_of_the_wrong_size_is_downloaded_again(): void
    {
        $mirror = FakeMirror::start();
        mkdir("{$this->cache}/models/" . self::ID, 0777, true);
        file_put_contents("{$this->cache}/{$this->final()}", 'truncated');

        $this->download($mirror->url());

        $this->assertSame(FakeMirror::SHA256, hash_file('sha256', "{$this->cache}/{$this->final()}"));
    }

    public function test_an_unknown_id_is_unknown_model_and_a_path_is_never_a_model_id(): void
    {
        $this->expectException(InvalidUsage::class);
        Whisper::create(cacheRoot: $this->cache)->models()->download('./base');
    }

    public function test_two_concurrent_downloaders_the_second_waits_says_so_and_finds_the_file(): void
    {
        $mirror = FakeMirror::start(['slowcase' => ['slow' => true]], slowChunk: 16384, slowDelayMs: 100);
        $procs = [];
        foreach ([0, 1] as $i) {
            $handle = proc_open([PHP_BINARY, __DIR__ . '/../Support/download_worker.php', $this->cache, $mirror->url('slowcase'), self::ID], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $procs[] = [$handle, $pipes];
            if ($i === 0) {
                // The second worker starts only once the first holds the lock and has begun its transfer.
                $part = "{$this->cache}/{$this->final()}.part";
                for ($n = 0; $n < 200 && ! (is_file($part) && filesize($part) > 0); $n++) {
                    usleep(50000);
                }
                $this->assertFileExists($part, 'the first downloader never started');
            }
        }
        $outputs = [];
        foreach ($procs as [$handle, $pipes]) {
            $outputs[] = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            $this->assertSame(0, proc_close($handle), end($outputs));
        }

        $this->assertStringNotContainsString('waiting', $outputs[0]);
        $this->assertStringContainsString('waiting', $outputs[1], 'the second downloader did not say it waited');
        $this->assertStringContainsString('done', $outputs[1]);
        $this->assertCount(1, $this->gets($mirror, 'slowcase'), 'the second downloader fetched too');
        $this->assertSame(FakeMirror::SHA256, hash_file('sha256', "{$this->cache}/{$this->final()}"));
    }

    /** A real full filesystem, not the seam: CI mounts a tmpfs smaller than the model and names it. */
    public function test_a_filesystem_too_small_for_the_model_is_insufficient_disk_space(): void
    {
        $small = getenv('SUSSURRANTE_WHISPER_TEST_SMALL_FS');
        if ($small === false || $small === '') {
            $this->markTestSkipped('set SUSSURRANTE_WHISPER_TEST_SMALL_FS to a mount smaller than the model (CI mounts a tmpfs)');
        }
        $this->assertLessThan(FakeMirror::SIZE, disk_free_space($small), 'the mount is smaller than the model');
        $mirror = FakeMirror::start();

        try {
            Whisper::create(cacheRoot: "$small/cache-" . bin2hex(random_bytes(4)), hfEndpoint: $mirror->url())->models()->download(self::ID);
            $this->fail('expected insufficient_disk_space');
        } catch (ModelManagementException $e) {
            $this->assertSame(ErrorCategory::InsufficientDiskSpace, $e->category());
        }
        $this->assertSame([], $mirror->log(), 'refused before any request');
    }

    public function test_too_little_free_space_for_the_remaining_bytes_is_insufficient_disk_space_before_any_request(): void
    {
        $mirror = FakeMirror::start();
        $this->seedPart(300000);
        $entry = Registry::embedded()->require(self::ID);
        $remaining = FakeMirror::SIZE - 300000;

        $tight = new Downloader($this->cache, $mirror->url(), null, false, null, fn() => (float) ($remaining - 1));
        try {
            $tight->download($entry, null);
            $this->fail('expected insufficient_disk_space');
        } catch (ModelManagementException $e) {
            $this->assertSame(ErrorCategory::InsufficientDiskSpace, $e->category());
        }
        $this->assertSame([], $mirror->log());
        $this->assertSame(300000, filesize("{$this->cache}/{$this->final()}.part"), 'the .part is kept');

        // Exactly enough for the remainder (the .part's bytes are already on disk) is fine.
        (new Downloader($this->cache, $mirror->url(), null, false, null, fn() => (float) $remaining))->download($entry, null);
        $this->assertContains($this->final(), $this->files());
    }

    /** @return list<array{string, string}> */
    public static function forbiddenRedirectTargets(): array
    {
        return [['file:///etc/hostname'], ['ftp://127.0.0.1/model.bin'], ['gopher://127.0.0.1/x'], ['php://filter/resource=/etc/hostname'], ['phar:///tmp/x.phar/model'], ['data:text/plain,hi']];
    }

    #[DataProvider('forbiddenRedirectTargets')]
    public function test_a_redirect_to_anything_but_http_or_https_is_refused(string $target): void
    {
        $stub = new StubServer(['STUB_MODE' => 'redirect', 'REDIRECT_TO' => $target]);

        try {
            $this->download($stub->url);
            $this->fail('expected download_failed');
        } catch (ModelManagementException $e) {
            $this->assertSame(ErrorCategory::DownloadFailed, $e->category());
            $this->assertStringContainsString('scheme', $e->getMessage());
        }
        $this->assertNotContains($this->final(), $this->files());
    }

    public function test_an_endpoint_that_is_not_http_or_https_is_refused(): void
    {
        foreach (['file:///tmp', 'ftp://127.0.0.1', 'php://memory'] as $endpoint) {
            try {
                $this->download($endpoint);
                $this->fail("expected download_failed for $endpoint");
            } catch (ModelManagementException $e) {
                $this->assertSame(ErrorCategory::DownloadFailed, $e->category());
            }
        }
    }

    public function test_https_to_http_is_a_downgrade_and_every_other_hop_between_http_and_https_is_not(): void
    {
        foreach ([['https://h/a', 'http://h/b', false], ['https://h/a', 'https://other/b', true], ['http://h/a', 'https://h/b', true], ['http://h/a', 'http://other/b', true], ['https://h/a', 'file:///x', false], ['https://h/a', 'HTTP://h/b', false]] as [$from, $to, $allowed]) {
            try {
                Downloader::assertHop($from, $to);
                $this->assertTrue($allowed, "$from -> $to was allowed");
            } catch (ModelManagementException $e) {
                $this->assertFalse($allowed, "$from -> $to was refused");
                $this->assertSame(ErrorCategory::DownloadFailed, $e->category());
            }
        }
    }

    public function test_a_drip_feed_is_cut_off_by_a_throughput_floor_and_keeps_its_part(): void
    {
        $mirror = FakeMirror::start(['drip' => ['slow' => true]], slowChunk: 4096, slowDelayMs: 100);
        $entry = Registry::embedded()->require(self::ID);
        $started = microtime(true);

        try {
            // 40 kB/s is all the mirror gives; the floor is 1 MB/s after a half-second grace.
            (new Downloader($this->cache, $mirror->url('drip'), null, false, null, null, minBytesPerSecond: 1_000_000, graceSeconds: 0.5))->download($entry, null);
            $this->fail('expected download_failed');
        } catch (ModelManagementException $e) {
            $this->assertSame(ErrorCategory::DownloadFailed, $e->category());
            $this->assertStringContainsString('too slow', $e->getMessage());
        }
        $this->assertLessThan(5.0, microtime(true) - $started);
        $this->assertFileExists("{$this->cache}/{$this->final()}.part");
    }

    public function test_more_bytes_than_the_registry_lists_discards_the_part_so_a_retry_is_not_stuck(): void
    {
        $stub = new StubServer(['STUB_MODE' => 'big', 'STUB_SIZE' => (string) FakeMirror::SIZE]);

        try {
            $this->download($stub->url);
            $this->fail('expected verification_failed');
        } catch (ModelManagementException $e) {
            $this->assertSame(ErrorCategory::VerificationFailed, $e->category());
        }
        $this->assertSame([$this->lock()], $this->files());
    }

    public function test_a_206_that_starts_elsewhere_than_asked_is_download_failed(): void
    {
        $stub = new StubServer(['STUB_MODE' => 'badrange', 'STUB_SIZE' => (string) FakeMirror::SIZE]);
        $this->seedPart(1000);

        try {
            $this->download($stub->url);
            $this->fail('expected download_failed');
        } catch (ModelManagementException $e) {
            $this->assertSame(ErrorCategory::DownloadFailed, $e->category());
        }
        $this->assertSame(1000, filesize("{$this->cache}/{$this->final()}.part"));
    }

    public function test_a_part_larger_than_the_file_is_dropped_and_the_download_restarts(): void
    {
        $mirror = FakeMirror::start(['bigpart' => []]);
        $this->seedPart(FakeMirror::SIZE);
        file_put_contents("{$this->cache}/{$this->final()}.part", str_repeat('x', 10), FILE_APPEND);

        $this->download($mirror->url('bigpart'));

        $this->assertSame([null], array_column($this->gets($mirror, 'bigpart'), 'range'));
        $this->assertSame(FakeMirror::SHA256, hash_file('sha256', "{$this->cache}/{$this->final()}"));
    }

    public function test_a_symlink_at_the_final_name_is_not_a_cache_entry(): void
    {
        $mirror = FakeMirror::start();
        mkdir("{$this->cache}/models/" . self::ID, 0777, true);
        $target = sys_get_temp_dir() . '/whisper-link-target-' . bin2hex(random_bytes(4));
        file_put_contents($target, str_repeat('y', FakeMirror::SIZE));
        symlink($target, "{$this->cache}/{$this->final()}");

        try {
            $this->download($mirror->url());
        } finally {
            unlink($target);
        }

        $this->assertFalse(is_link("{$this->cache}/{$this->final()}"));
        $this->assertSame(FakeMirror::SHA256, hash_file('sha256', "{$this->cache}/{$this->final()}"));
    }

    public function test_a_token_with_a_line_break_is_invalid_options_never_a_forged_header(): void
    {
        $this->expectException(InvalidUsage::class);
        Whisper::create(cacheRoot: $this->cache, hfToken: "abc\r\nX-Evil: 1");
    }
}
