<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Tests\Core;

use PHPUnit\Framework\TestCase;
use Sussurrante\Whisper\Core\CoreFiles;
use Sussurrante\Whisper\Core\CoreState;
use Sussurrante\Whisper\ErrorCategory;
use Sussurrante\Whisper\Exception\WhisperException;
use Sussurrante\Whisper\Tests\Support\CoreRelease;
use Sussurrante\Whisper\Tests\Support\FakeMirror;
use Sussurrante\Whisper\Tests\Support\TarBuilder;
use Sussurrante\Whisper\Tests\Support\TempCache;
use Sussurrante\Whisper\Whisper;

/** Core install through the real fake mirror (#41): fetch, verify, unpack, name the directory only once verified. */
final class InstallTest extends TestCase
{
    use TempCache {
        setUp as private setUpCache;
        tearDown as private tearDownCache;
    }

    /** The variables a test changes; each goes back to what the environment had. */
    private const ENVIRONMENT = ['SUSSURRANTE_WHISPER_CORE_DIR', 'SUSSURRANTE_WHISPER_MIRROR', 'SUSSURRANTE_WHISPER_TEST_PIN'];

    /** @var array<string, string|false> */
    private array $saved = [];

    private CoreRelease $release;

    private ?FakeMirror $mirror = null;

    protected function setUp(): void
    {
        $this->setUpCache();
        foreach (self::ENVIRONMENT as $name) {
            $this->saved[$name] = getenv($name);
            putenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $name => $value) {
            putenv($value === false ? $name : "$name=$value");
        }
        isset($this->release) && $this->release->remove();
        $this->mirror = null;
        $this->tearDownCache();
    }

    /** @param  array<string, array<string, mixed>>  $faults */
    private function serve(?CoreRelease $release = null, array $faults = []): void
    {
        $this->release = $release ?? new CoreRelease();
        putenv(\Sussurrante\Whisper\Core\Pin::ENV . '=' . $this->release->pin);
        $this->mirror = FakeMirror::start($faults, coreDir: $this->release->dir);
    }

    private function core(string $case = '', ?string $coreDir = null): \Sussurrante\Whisper\Core\Core
    {
        return Whisper::create(cacheRoot: $this->cache, coreDir: $coreDir, mirror: $this->mirror?->url($case))->core();
    }

    private function installed(): string
    {
        return "{$this->cache}/core/" . CoreRelease::VERSION . "/{$this->release->target}";
    }

    private function category(callable $f): ?ErrorCategory
    {
        try {
            $f();
        } catch (WhisperException $e) {
            return $e->category();
        }

        return null;
    }

    /** @return list<string> everything under the cache root's core/ that is not the final directory's contents */
    private function leftovers(): array
    {
        return array_values(array_filter($this->files(), fn(string $f) => ! str_starts_with($f, 'core/' . CoreRelease::VERSION . "/{$this->release->target}/") && ! str_ends_with($f, '.lock')));
    }

    public function test_status_before_an_install_says_not_installed_and_names_the_command(): void
    {
        $this->serve();

        $status = $this->core()->status();

        $this->assertSame(CoreState::NotInstalled, $status->state);
        $this->assertSame(CoreRelease::VERSION, $status->version);
        $this->assertSame($this->release->target, $status->target);
        $this->assertStringContainsString('sussurrante-whisper install', (string) $status->message);
    }

    public function test_status_of_a_pin_that_lacks_the_hosts_target_describes_it_instead_of_throwing(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            $this->markTestSkipped('needs a second target with the same library name; macOS has one target');
        }
        $this->serve();
        $pin = json_decode((string) file_get_contents($this->release->pin), true);
        // The same entry under another Linux target's id (its library name is the same .so).
        $pin['targets'] = ['linux-x86_64-v3' === $this->release->target ? 'linux-arm64-v8.2' : 'linux-x86_64-v3' => reset($pin['targets'])];
        file_put_contents($this->release->pin, json_encode($pin));

        $status = $this->core()->status();

        $this->assertSame(CoreState::Unsupported, $status->state);
        $this->assertSame(ErrorCategory::PlatformUnsupported, $status->error);
    }

    public function test_install_downloads_verifies_and_unpacks_into_the_versioned_target_directory(): void
    {
        $this->serve();
        $progress = [];

        $status = $this->core()->install(function (int $done, ?int $total) use (&$progress) {
            $progress[] = [$done, $total];
        });

        $this->assertSame(CoreState::Installed, $status->state);
        $this->assertSame($this->installed(), $status->directory);
        foreach ($this->release->files as $name => $bytes) {
            $this->assertSame($bytes, file_get_contents("{$this->installed()}/$name"), $name);
        }
        $this->assertTrue(is_executable($this->installed() . '/' . CoreFiles::CLI), 'the installer sets the CLI exec bit');
        $this->assertFalse(is_executable($this->installed() . '/' . CoreFiles::libraryFor($this->release->target)));
        $this->assertSame([], $this->leftovers(), 'no archive, staging directory or part file stays behind');
        $this->assertSame([$this->release->size(), $this->release->size()], end($progress));
        $requests = $this->mirror->log();
        $this->assertCount(1, $requests);
        $this->assertSame("/sussurrante/whisper/releases/download/{$this->release->tag}/{$this->release->asset}", $requests[0]['path']);
        $this->assertSame(200, $requests[0]['status']);
        $this->assertSame(CoreState::Installed, $this->core()->status()->state);
    }

    public function test_installing_again_is_a_no_op_that_makes_no_request(): void
    {
        $this->serve();
        $this->core()->install();
        $before = $this->mirror->log();

        $this->core()->install();

        $this->assertSame($before, $this->mirror->log());
    }

    public function test_a_corrupt_byte_in_the_download_is_core_verification_failed_and_installs_nothing(): void
    {
        $this->serve(faults: ['flip' => ['corrupt_byte' => 100]]);

        $this->assertSame(ErrorCategory::CoreVerificationFailed, $this->category(fn() => $this->core('flip')->install()));
        $this->assertSame([], $this->leftovers());
        $this->assertSame(CoreState::NotInstalled, $this->core()->status()->state);
    }

    public function test_a_404_is_download_failed(): void
    {
        $this->serve(faults: ['gone' => ['status_404' => true]]);

        $this->assertSame(ErrorCategory::DownloadFailed, $this->category(fn() => $this->core('gone')->install()));
        $this->assertSame([], $this->leftovers());
    }

    public function test_a_cut_connection_is_download_failed_and_leaves_no_part_file(): void
    {
        $this->serve(faults: ['cut' => ['truncate_after' => 5000]]);

        $this->assertSame(ErrorCategory::DownloadFailed, $this->category(fn() => $this->core('cut')->install()));
        $this->assertSame([], $this->leftovers());
        $this->assertDirectoryDoesNotExist($this->installed());
    }

    public function test_a_tampered_library_is_core_verification_failed_not_core_not_installed(): void
    {
        $this->serve();
        $this->core()->install();
        $lib = $this->installed() . '/' . CoreFiles::libraryFor($this->release->target);
        $bytes = (string) file_get_contents($lib);
        file_put_contents($lib, chr(ord($bytes[0]) ^ 0xff) . substr($bytes, 1));

        $status = $this->core()->status();
        $category = $this->category(fn() => $this->core()->libraryDirectory());

        $this->assertSame(CoreState::Corrupt, $status->state);
        $this->assertSame(ErrorCategory::CoreVerificationFailed, $category);
    }

    public function test_a_tampered_cli_is_found_by_status_and_by_the_cli_check(): void
    {
        $this->serve();
        $this->core()->install();
        file_put_contents($this->installed() . '/' . CoreFiles::CLI, 'replaced');

        $this->assertSame(CoreState::Corrupt, $this->core()->status()->state);
        $this->assertSame(ErrorCategory::CoreVerificationFailed, $this->category(fn() => $this->core()->verifiedCli()));
    }

    public function test_a_symlinked_library_is_never_trusted(): void
    {
        $this->serve();
        $this->core()->install();
        $lib = $this->installed() . '/' . CoreFiles::libraryFor($this->release->target);
        $real = $lib . '.real';
        rename($lib, $real);
        symlink($real, $lib);

        $this->assertSame(ErrorCategory::CoreVerificationFailed, $this->category(fn() => $this->core()->libraryDirectory()));
    }

    public function test_a_missing_library_is_core_not_installed_naming_the_command(): void
    {
        $this->serve();

        try {
            $this->core()->libraryDirectory();
            $this->fail('expected core_not_installed');
        } catch (WhisperException $e) {
            $this->assertSame(ErrorCategory::CoreNotInstalled, $e->category());
            $this->assertStringContainsString('sussurrante-whisper install', $e->getMessage());
        }
        $this->assertSame([], $this->mirror->log(), 'a load never downloads');
    }

    public function test_install_repairs_a_tampered_install(): void
    {
        $this->serve();
        $this->core()->install();
        file_put_contents($this->installed() . '/' . CoreFiles::CLI, 'replaced');

        $status = $this->core()->install();

        $this->assertSame(CoreState::Installed, $status->state);
        $this->assertSame($this->release->files[CoreFiles::CLI], file_get_contents($this->installed() . '/' . CoreFiles::CLI));
        $this->assertSame([], $this->leftovers());
    }

    public function test_the_core_directory_override_is_checked_against_the_pin_too(): void
    {
        $this->serve();
        $dir = $this->cache . '/prebuilt';
        mkdir($dir, 0777, true);
        $core = $this->core(coreDir: $dir);
        $this->assertSame(ErrorCategory::CoreNotInstalled, $this->category(fn() => $core->libraryDirectory()));

        $lib = $dir . '/' . CoreFiles::libraryFor($this->release->target);
        file_put_contents($lib, 'some other library');
        $this->assertSame(ErrorCategory::CoreVerificationFailed, $this->category(fn() => $core->libraryDirectory()));
        $this->assertSame(CoreState::Corrupt, $core->status()->state);

        file_put_contents($lib, $this->release->files[CoreFiles::libraryFor($this->release->target)]);
        $this->assertSame($dir, $core->libraryDirectory());
    }

    public function test_the_core_directory_environment_variable_is_checked_too(): void
    {
        $this->serve();
        $dir = $this->cache . '/prebuilt';
        mkdir($dir, 0777, true);
        file_put_contents($dir . '/' . CoreFiles::libraryFor($this->release->target), 'some other library');
        putenv("SUSSURRANTE_WHISPER_CORE_DIR=$dir");
        try {
            $this->assertSame(ErrorCategory::CoreVerificationFailed, $this->category(fn() => $this->core()->libraryDirectory()));
        } finally {
            putenv('SUSSURRANTE_WHISPER_CORE_DIR');
        }
    }

    public function test_install_with_a_core_directory_override_downloads_nothing(): void
    {
        $this->serve();
        $dir = $this->cache . '/prebuilt';
        mkdir($dir, 0777, true);
        foreach ($this->release->files as $name => $bytes) {
            file_put_contents("$dir/$name", $bytes);
        }

        $status = $this->core(coreDir: $dir)->install();

        $this->assertSame(CoreState::Installed, $status->state);
        $this->assertSame([], $this->mirror->log());
    }

    public function test_hostile_archives_that_match_their_pin_are_still_refused(): void
    {
        $hostile = [
            'a traversal' => (new TarBuilder())->file('../escaped', 'x'),
            'a symlink' => (new TarBuilder())->entry('sussurrante-whisper', '2', '', 0777, '/bin/sh'),
        ];
        foreach ($hostile as $why => $tar) {
            $cache = $this->cache . '/' . md5($why);
            $release = new CoreRelease(archiveFrom: fn(string $path) => $tar->write($path));
            $this->release = $release;
            putenv(\Sussurrante\Whisper\Core\Pin::ENV . '=' . $release->pin);
            $this->mirror = FakeMirror::start(coreDir: $release->dir);

            $category = $this->category(fn() => Whisper::create(cacheRoot: $cache, mirror: $this->mirror->url())->core()->install());

            $this->assertSame(ErrorCategory::CoreVerificationFailed, $category, $why);
            $this->assertFileDoesNotExist($cache . '/core/escaped', $why);
            $this->assertFileDoesNotExist($cache . '/escaped', $why);
            $this->assertDirectoryDoesNotExist("$cache/core/" . CoreRelease::VERSION . "/{$release->target}", $why);
            $release->remove();
        }
        unset($this->release);
    }

    public function test_an_archive_whose_files_do_not_match_the_pinned_file_hashes_installs_nothing(): void
    {
        $release = new CoreRelease();
        $release->writePin(CoreRelease::VERSION, [
            CoreFiles::libraryFor($release->target) => str_repeat('1', 64),
            CoreFiles::CLI => hash('sha256', $release->files[CoreFiles::CLI]),
        ]);
        $this->serve($release);

        $this->assertSame(ErrorCategory::CoreVerificationFailed, $this->category(fn() => $this->core()->install()));
        $this->assertSame([], $this->leftovers());
        $this->assertDirectoryDoesNotExist($this->installed());
    }

    public function test_an_archive_with_an_unpinned_extra_file_installs_nothing(): void
    {
        $files = [
            CoreFiles::libraryFor(\Sussurrante\Whisper\Core\Target::host()->id) => random_bytes(1000),
            CoreFiles::CLI => random_bytes(1000),
            'extra.so' => 'unpinned code',
        ];
        $release = new CoreRelease($files);
        $release->writePin(CoreRelease::VERSION, array_map(fn($b) => hash('sha256', $b), array_diff_key($files, ['extra.so' => 1])));
        $this->serve($release);

        $this->assertSame(ErrorCategory::CoreVerificationFailed, $this->category(fn() => $this->core()->install()));
        $this->assertDirectoryDoesNotExist($this->installed());
    }

    public function test_an_archive_missing_a_pinned_file_installs_nothing(): void
    {
        $lib = CoreFiles::libraryFor(\Sussurrante\Whisper\Core\Target::host()->id);
        $release = new CoreRelease([$lib => random_bytes(1000)]);
        $release->writePin(CoreRelease::VERSION, [$lib => hash('sha256', $release->files[$lib]), CoreFiles::CLI => str_repeat('2', 64)]);
        $this->serve($release);

        $this->assertSame(ErrorCategory::CoreVerificationFailed, $this->category(fn() => $this->core()->install()));
        $this->assertDirectoryDoesNotExist($this->installed());
    }

    public function test_an_archive_larger_than_the_pinned_size_is_refused_while_downloading(): void
    {
        $release = new CoreRelease();
        $release->writePin(CoreRelease::VERSION);
        $pin = json_decode((string) file_get_contents($release->pin), true);
        $pin['targets'][$release->target]['shared']['size'] = 1000;
        file_put_contents($release->pin, json_encode($pin));
        $this->serve($release);

        $this->assertSame(ErrorCategory::CoreVerificationFailed, $this->category(fn() => $this->core()->install()));
        $this->assertSame([], $this->leftovers());
    }

    public function test_the_mirror_environment_variable_is_the_download_base(): void
    {
        $this->serve();
        putenv('SUSSURRANTE_WHISPER_MIRROR=' . $this->mirror->url());
        try {
            $status = Whisper::create(cacheRoot: $this->cache)->core()->install();
        } finally {
            putenv('SUSSURRANTE_WHISPER_MIRROR');
        }

        $this->assertSame(CoreState::Installed, $status->state);
    }

    /** @return list<string> the scratch entries (download, staging, old) in the version directory */
    private function scratch(): array
    {
        $dir = dirname($this->installed());

        return array_values(array_filter(is_dir($dir) ? (scandir($dir) ?: []) : [], fn(string $e) => (bool) preg_match('~\.(download|staging|old)-~', $e)));
    }

    public function test_the_download_and_the_staging_directory_are_private_and_the_result_has_its_final_modes_whatever_the_umask(): void
    {
        $this->serve();
        $seen = [];
        $logger = new class ($seen) {
            public function __construct(public array &$seen) {}

            public function info(string $message): void
            {
                if (preg_match('~^(downloading|unpacking) .* (\S*\.(?:download|staging)-\w+)$~', $message, $m)) {
                    $this->seen[$m[1]] = $m[2];
                }
            }
        };
        $core = Whisper::create(cacheRoot: $this->cache, mirror: $this->mirror->url(), logger: $logger)->core();
        $modes = [];
        $before = umask(0);
        try {
            $core->install(function () use (&$seen, &$modes) {
                if (isset($seen['downloading']) && ! isset($modes['download'])) {
                    $modes['download'] = fileperms($seen['downloading']) & 0777;
                }
            });
        } finally {
            umask($before);
        }

        $this->assertSame(0600, $modes['download'] ?? null, 'the download file');
        $this->assertSame(0755, fileperms($this->installed()) & 0777);
        $this->assertSame(0755, fileperms($this->installed() . '/' . CoreFiles::CLI) & 0777);
        $this->assertSame(0644, fileperms($this->installed() . '/' . CoreFiles::libraryFor($this->release->target)) & 0777);
        $this->assertSame(0644, fileperms($this->installed() . '/LICENSE') & 0777);
    }

    public function test_the_staging_directory_is_created_0700_under_umask_0(): void
    {
        $this->serve();
        $staging = null;
        $mode = null;
        $logger = new class (function (string $path) use (&$mode) {
            $mode = fileperms($path) & 0777;
        })
        {
            public function __construct(private \Closure $onStaging) {}

            public function info(string $message): void
            {
                if (preg_match('~^unpacking .* (\S*\.staging-\w+)$~', $message, $m)) {
                    ($this->onStaging)($m[1]);
                }
            }
        };
        $before = umask(0);
        try {
            Whisper::create(cacheRoot: $this->cache, mirror: $this->mirror->url(), logger: $logger)->core()->install();
        } finally {
            umask($before);
        }

        $this->assertSame(0700, $mode);
    }

    public function test_every_failed_install_leaves_no_scratch_entries_and_the_next_install_sweeps_stale_ones(): void
    {
        $this->serve(faults: ['flip' => ['corrupt_byte' => 100], 'cut' => ['truncate_after' => 5000]]);
        foreach (['flip', 'cut'] as $case) {
            $this->category(fn() => $this->core($case)->install());
            $this->assertSame([], $this->scratch(), $case);
        }
        $versionDir = dirname($this->installed());
        $target = $this->release->target;
        mkdir("$versionDir/.$target.staging-dead", 0700, true);
        file_put_contents("$versionDir/.$target.staging-dead/lib", 'x');
        file_put_contents("$versionDir/.$target.download-dead", 'x');
        mkdir("$versionDir/.$target.old-dead");

        $this->core()->install();

        $this->assertSame([], $this->scratch());
    }

    public function test_status_in_a_checkout_with_no_pin_is_a_state_not_an_exception(): void
    {
        $this->serve();
        putenv(\Sussurrante\Whisper\Core\Pin::ENV . '=' . sys_get_temp_dir() . '/no-such-pin-file.json');
        // The test variable ignores a missing file, so the embedded resource (absent in a checkout) is read.
        $present = is_file(dirname(__DIR__, 2) . '/resources/core-pin.json');

        $status = $this->core()->status();

        if ($present) {
            $this->markTestSkipped('this package carries a pin file');
        }
        $this->assertSame(CoreState::Unpinned, $status->state);
        $this->assertNull($status->version);
        $this->assertSame(ErrorCategory::Internal, $status->error);
        $this->assertStringContainsString('core-pin.json', (string) $status->message);
        $this->assertSame(ErrorCategory::Internal, $this->category(fn() => $this->core()->install()), 'install still throws');
        $this->assertSame(ErrorCategory::Internal, $this->category(fn() => $this->core()->libraryDirectory()), 'a load still throws');
    }

    public function test_the_verified_library_is_loaded_through_the_descriptor_that_was_hashed(): void
    {
        if (! is_dir('/proc/self/fd')) {
            $this->markTestSkipped('needs /proc/self/fd');
        }
        $this->serve();
        $core = $this->core();
        $core->install();
        $lib = $this->installed() . '/' . CoreFiles::libraryFor($this->release->target);
        $expected = $this->release->files[CoreFiles::libraryFor($this->release->target)];

        $verified = $core->verifiedLibrary();
        // Replace the file by name after the check: a path-based load would now get this one.
        rename($lib, "$lib.old");
        file_put_contents($lib, 'the attacker\'s library');

        $this->assertStringStartsWith('/proc/self/fd/', $verified->loadPath());
        $this->assertSame($expected, file_get_contents($verified->loadPath()));
    }
}
