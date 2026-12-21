<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Tests\Process;

use PHPUnit\Framework\TestCase;
use Sussurrante\Whisper\Adapter\FfiAdapter;
use Sussurrante\Whisper\Core\CoreState;
use Sussurrante\Whisper\Core\Pin;
use Sussurrante\Whisper\Core\Target;
use Sussurrante\Whisper\ErrorCategory;
use Sussurrante\Whisper\Tests\Support\FakeCore;
use Sussurrante\Whisper\Whisper;

/** `environment()` (#19 Q10): what a transcription would meet, without doing any of it. */
final class EnvironmentTest extends TestCase
{
    private ?FakeCore $core = null;

    protected function tearDown(): void
    {
        FfiAdapter::forceUnavailable(false);
        Target::useHost(null);
        Pin::useFile(null);
        putenv('FAKE_RECORD');
        $this->core?->remove();
    }

    private function fake(): FakeCore
    {
        return $this->core = new FakeCore('touch "$FAKE_RECORD/exec-ed"; echo \'' . FakeCore::OK . '\'');
    }

    public function test_it_reports_target_adapter_and_core_state_without_executing_anything(): void
    {
        $core = $this->fake();
        FfiAdapter::forceUnavailable(true);

        $env = Whisper::create(coreDir: $core->dir)->environment();

        $this->assertSame(Target::host()->id, $env->target);
        $this->assertSame('process', $env->adapter);
        $this->assertStringContainsString('ffi', $env->adapterReason);
        $this->assertSame(CoreState::Installed, $env->core->state);
        $this->assertNull($core->recorded('exec-ed'));
    }

    public function test_auto_reports_ffi_where_ffi_is_usable(): void
    {
        if (! FfiAdapter::usable()) {
            $this->markTestSkipped('needs ext-ffi');
        }
        $core = $this->fake();

        $this->assertSame('ffi', Whisper::create(coreDir: $core->dir)->environment()->adapter);
    }

    public function test_an_explicit_adapter_that_cannot_work_is_reported_not_thrown_and_never_replaced(): void
    {
        $core = $this->fake();
        FfiAdapter::forceUnavailable(true);

        $env = Whisper::create(adapter: 'ffi', coreDir: $core->dir)->environment();

        $this->assertNull($env->adapter);
        $this->assertStringContainsString('ffi', $env->adapterReason);
    }

    public function test_a_missing_core_is_a_state_not_an_exception(): void
    {
        $this->fake();

        $env = Whisper::create(coreDir: '/nonexistent/core')->environment();

        $this->assertSame(CoreState::NotInstalled, $env->core->state);
        $this->assertSame(ErrorCategory::CoreNotInstalled, $env->core->error);
    }

    public function test_an_unsupported_host_has_no_target(): void
    {
        $this->fake();
        Target::useHost('Linux', 'riscv64', 'glibc', '2.39');

        $env = Whisper::create(coreDir: '/nonexistent/core')->environment();

        $this->assertNull($env->target);
        $this->assertSame(CoreState::Unsupported, $env->core->state);
        $this->assertSame(ErrorCategory::PlatformUnsupported, $env->core->error);
    }
}
