<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Tests\Core;

use PHPUnit\Framework\TestCase;
use Sussurrante\Whisper\Console\Cli;
use Sussurrante\Whisper\Core\Pin;
use Sussurrante\Whisper\Tests\Support\CoreRelease;
use Sussurrante\Whisper\Tests\Support\FakeMirror;
use Sussurrante\Whisper\Tests\Support\TempCache;

/** `vendor/bin/sussurrante-whisper install`: a thin layer over `$whisper->core()`. */
final class CliTest extends TestCase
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

    protected function setUp(): void
    {
        $this->setUpCache();
        foreach (self::ENVIRONMENT as $name) {
            $this->saved[$name] = getenv($name);
            putenv($name);
        }
        $this->release = new CoreRelease();
        putenv(Pin::ENV . '=' . $this->release->pin);
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $name => $value) {
            putenv($value === false ? $name : "$name=$value");
        }
        $this->release->remove();
        $this->tearDownCache();
    }

    /** @param  list<string>  $args @return array{int, string, string} */
    private function cli(array $args): array
    {
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        $code = (new Cli())->run(['sussurrante-whisper', ...$args], $out, $err);
        rewind($out);
        rewind($err);

        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }

    public function test_install_fetches_the_core_and_status_then_says_installed(): void
    {
        $mirror = FakeMirror::start(coreDir: $this->release->dir);

        [$code, $out, $err] = $this->cli(['install', '--cache-root=' . $this->cache, '--mirror=' . $mirror->url()]);
        [$statusCode, $statusOut] = $this->cli(['status', '--cache-root=' . $this->cache]);

        $this->assertSame(0, $code, $err);
        $this->assertStringContainsString('installed', $out);
        $this->assertStringContainsString($this->cache . '/core/' . CoreRelease::VERSION, $out);
        $this->assertSame(0, $statusCode);
        $this->assertStringContainsString('installed', $statusOut);
        $this->assertFileExists($this->cache . '/core/' . CoreRelease::VERSION . "/{$this->release->target}/sussurrante-whisper");
    }

    public function test_a_failed_install_exits_non_zero_and_names_the_category(): void
    {
        $mirror = FakeMirror::start(['gone' => ['status_404' => true]], coreDir: $this->release->dir);

        [$code, , $err] = $this->cli(['install', '--cache-root=' . $this->cache, '--mirror=' . $mirror->url('gone')]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('download_failed', $err);
    }

    public function test_status_of_a_missing_core_exits_non_zero(): void
    {
        [$code, $out] = $this->cli(['status', '--cache-root=' . $this->cache]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('not_installed', $out);
    }

    public function test_usage_errors_exit_2(): void
    {
        $this->assertSame(2, $this->cli([])[0]);
        $this->assertSame(2, $this->cli(['frobnicate'])[0]);
        $this->assertSame(2, $this->cli(['install', '--bogus'])[0]);
    }
}
