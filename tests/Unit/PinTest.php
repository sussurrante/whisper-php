<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sussurrante\Whisper\Core\Pin;
use Sussurrante\Whisper\ErrorCategory;
use Sussurrante\Whisper\Exception\WhisperException;

/** The pin file (#40, spec/schemas/core-pin.schema.json): what the SDK pins, per target. */
final class PinTest extends TestCase
{
    private const HASH_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const HASH_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    /** @return array<string, mixed> */
    private static function valid(): array
    {
        $archive = fn(string $asset, array $files) => ['asset' => $asset, 'sha256' => self::HASH_A, 'size' => 10, 'files' => $files];

        return [
            'schema' => 1, 'core_version' => '1.2.3', 'tag' => 'core-v1.2.3', 'repository' => 'sussurrante/whisper',
            'targets' => ['linux-x86_64-v3' => [
                'shared' => $archive('sussurrante-whisper-core-1.2.3-linux-x86_64-v3.tar.gz', ['libsussurrante_whisper.so' => self::HASH_A, 'sussurrante-whisper' => self::HASH_B]),
                'static' => $archive('sussurrante-whisper-core-1.2.3-linux-x86_64-v3-static.tar.gz', ['libwsp_engine.a' => self::HASH_B]),
            ]],
        ];
    }

    private function write(array $pin): string
    {
        $path = tempnam(sys_get_temp_dir(), 'pin');
        file_put_contents($path, json_encode($pin));
        $this->beforeDelete[] = $path;

        return $path;
    }

    /** @var list<string> */
    private array $beforeDelete = [];

    protected function tearDown(): void
    {
        array_map('unlink', $this->beforeDelete);
    }

    public function test_it_reads_the_version_the_asset_url_and_the_hashes_of_a_target(): void
    {
        $pin = Pin::fromFile($this->write(self::valid()));
        $target = $pin->forTarget('linux-x86_64-v3');

        $this->assertSame('1.2.3', $pin->coreVersion);
        $this->assertSame('https://mirror.test/sussurrante/whisper/releases/download/core-v1.2.3/sussurrante-whisper-core-1.2.3-linux-x86_64-v3.tar.gz', $pin->assetUrl('https://mirror.test', $target));
        $this->assertSame(self::HASH_A, $target->archiveSha256);
        $this->assertSame(10, $target->archiveSize);
        $this->assertSame(['libsussurrante_whisper.so' => self::HASH_A, 'sussurrante-whisper' => self::HASH_B], $target->files);
    }

    public function test_the_mirror_may_carry_a_path(): void
    {
        $pin = Pin::fromFile($this->write(self::valid()));

        $this->assertStringStartsWith('http://127.0.0.1:1/case/x/sussurrante/whisper/releases/download/core-v1.2.3/', $pin->assetUrl('http://127.0.0.1:1/case/x/', $pin->forTarget('linux-x86_64-v3')));
    }

    public function test_a_target_the_pin_does_not_list_is_platform_unsupported(): void
    {
        $pin = Pin::fromFile($this->write(self::valid()));

        $this->expectException(WhisperException::class);
        try {
            $pin->forTarget('macos-arm64');
        } catch (WhisperException $e) {
            $this->assertSame(ErrorCategory::PlatformUnsupported, $e->category());
            throw $e;
        }
    }

    /** @return iterable<string, array{callable(array<string, mixed>): array<string, mixed>}> */
    public static function brokenPins(): iterable
    {
        yield 'a dry-run tag' => [fn($p) => ['tag' => 'core-v1.2.3-dryrun'] + $p];
        yield 'a tag that is not core-v<version>' => [fn($p) => ['tag' => '../v1'] + $p];
        yield 'a version that is not semver' => [fn($p) => ['core_version' => '1.2'] + $p];
        yield 'an unknown schema' => [fn($p) => ['schema' => 2] + $p];
        yield 'a repository that escapes' => [fn($p) => ['repository' => '../../evil'] + $p];
        yield 'a short hash' => [function ($p) {
            $p['targets']['linux-x86_64-v3']['shared']['sha256'] = 'abc';

            return $p;
        }];
        yield 'an asset name with a slash' => [function ($p) {
            $p['targets']['linux-x86_64-v3']['shared']['asset'] = '../x.tar.gz';

            return $p;
        }];
        yield 'no cdylib hash' => [function ($p) {
            unset($p['targets']['linux-x86_64-v3']['shared']['files']['libsussurrante_whisper.so']);

            return $p;
        }];
        yield 'no CLI hash' => [function ($p) {
            unset($p['targets']['linux-x86_64-v3']['shared']['files']['sussurrante-whisper']);

            return $p;
        }];
        yield 'a file name that is a path' => [function ($p) {
            $p['targets']['linux-x86_64-v3']['shared']['files']['../etc'] = self::HASH_A;

            return $p;
        }];
    }

    /** @param  callable(array<string, mixed>): array<string, mixed>  $break */
    #[DataProvider('brokenPins')]
    public function test_a_pin_that_breaks_the_schema_is_refused(callable $break): void
    {
        try {
            Pin::fromFile($this->write($break(self::valid())));
            $this->fail('the pin should have been refused');
        } catch (WhisperException $e) {
            $this->assertSame(ErrorCategory::Internal, $e->category());
        }
    }

    public function test_a_missing_or_unparseable_pin_file_is_refused_naming_the_file(): void
    {
        foreach ([sys_get_temp_dir() . '/no-such-pin.json', $this->write(['x' => 1]), (function () {
            $p = tempnam(sys_get_temp_dir(), 'pin');
            file_put_contents($p, '{not json');
            $this->beforeDelete[] = $p;

            return $p;
        })()] as $path) {
            try {
                Pin::fromFile($path);
                $this->fail('expected a refusal');
            } catch (WhisperException $e) {
                $this->assertSame(ErrorCategory::Internal, $e->category());
                $this->assertStringContainsString($path, $e->getMessage());
            }
        }
    }

    public function test_the_package_default_is_the_embedded_resource(): void
    {
        $this->assertStringEndsWith('/resources/core-pin.json', Pin::defaultPath());
    }

    public function test_the_production_environment_variable_is_not_a_pin_override(): void
    {
        // A pin that replaces the pinned hashes (and the repository and tag) must not be reachable
        // from the environment of a production process.
        putenv('SUSSURRANTE_WHISPER_CORE_PIN=/tmp/evil.json');
        try {
            $this->assertStringEndsWith('/resources/core-pin.json', Pin::defaultPath());
        } finally {
            putenv('SUSSURRANTE_WHISPER_CORE_PIN');
        }
    }

    public function test_the_test_variable_is_honoured_only_for_a_file_under_the_temp_directory(): void
    {
        $inTemp = $this->write(self::valid());
        putenv(Pin::ENV . "=$inTemp");
        try {
            $this->assertSame($inTemp, Pin::defaultPath());
            putenv(Pin::ENV . '=' . dirname(__DIR__, 2) . '/composer.json');
            $this->assertStringEndsWith('/resources/core-pin.json', Pin::defaultPath(), 'a file outside the temp directory is ignored');
            putenv(Pin::ENV . "=" . sys_get_temp_dir() . '/../etc/passwd');
            $this->assertStringEndsWith('/resources/core-pin.json', Pin::defaultPath(), 'a path that climbs out of it is ignored');
            putenv(Pin::ENV . '=' . sys_get_temp_dir() . '/no-such-pin-file.json');
            $this->assertStringEndsWith('/resources/core-pin.json', Pin::defaultPath(), 'a file that does not exist is ignored');
        } finally {
            putenv(Pin::ENV);
        }
    }

    public function test_the_in_process_hook_replaces_the_pin_until_cleared(): void
    {
        $path = $this->write(self::valid());
        Pin::useFile($path);
        try {
            $this->assertSame('1.2.3', Pin::load()->coreVersion);
        } finally {
            Pin::useFile(null);
        }
        $this->assertStringEndsWith('/resources/core-pin.json', Pin::defaultPath());
    }
}
