<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sussurrante\Whisper\Core\Target;
use Sussurrante\Whisper\ErrorCategory;
use Sussurrante\Whisper\Exception\WhisperException;

/** Target resolution (ADR 0005) from OS, architecture, libc and the CPU's feature list, before any load or exec. */
final class TargetTest extends TestCase
{
    private static function cpuinfo(string $name): string
    {
        return (string) file_get_contents(__DIR__ . "/../fixtures/cpuinfo/$name.txt");
    }

    private static function category(callable $resolve): ?ErrorCategory
    {
        try {
            $resolve();
        } catch (WhisperException $e) {
            return $e->category();
        }

        return null;
    }

    public function test_an_x86_64_glibc_host_with_the_baseline_is_linux_x86_64_v3(): void
    {
        $target = Target::resolve('Linux', 'x86_64', 'glibc', '2.39', self::cpuinfo('x86_64-v3'));

        $this->assertSame('linux-x86_64-v3', $target->id);
    }

    /** @return iterable<string, array{string}> */
    public static function x86WithoutAFeature(): iterable
    {
        foreach (['no-avx', 'no-avx2', 'no-fma', 'no-f16c', 'no-bmi2', 'second-core-no-avx2'] as $name) {
            yield $name => ["x86_64-$name"];
        }
    }

    #[DataProvider('x86WithoutAFeature')]
    public function test_an_x86_64_cpu_below_the_baseline_is_cpu_unsupported(string $fixture): void
    {
        $category = self::category(fn() => Target::resolve('Linux', 'x86_64', 'glibc', '2.39', self::cpuinfo($fixture)));

        $this->assertSame(ErrorCategory::CpuUnsupported, $category);
    }

    public function test_cpu_unsupported_names_the_missing_features(): void
    {
        try {
            Target::resolve('Linux', 'x86_64', 'glibc', '2.39', self::cpuinfo('x86_64-no-avx2'));
            $this->fail('expected cpu_unsupported');
        } catch (WhisperException $e) {
            $this->assertStringContainsString('lacks avx2 of', $e->getMessage());
        }
    }

    public function test_an_arm64_linux_host_with_dotprod_and_fp16_is_linux_arm64_v8_2(): void
    {
        foreach (['aarch64', 'arm64'] as $machine) {
            $this->assertSame('linux-arm64-v8.2', Target::resolve('Linux', $machine, 'glibc', '2.35', self::cpuinfo('arm64-v8.2'))->id);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function arm64WithoutAFeature(): iterable
    {
        yield 'no dotprod' => ['arm64-no-dotprod'];
        yield 'no fp16' => ['arm64-no-fp16'];
        yield 'fphp without asimdhp is not fp16' => ['arm64-fphp-only'];
    }

    #[DataProvider('arm64WithoutAFeature')]
    public function test_an_arm64_cpu_below_the_baseline_is_cpu_unsupported(string $fixture): void
    {
        $category = self::category(fn() => Target::resolve('Linux', 'aarch64', 'glibc', '2.35', self::cpuinfo($fixture)));

        $this->assertSame(ErrorCategory::CpuUnsupported, $category);
    }

    public function test_macos_arm64_is_macos_arm64_and_needs_no_cpuinfo(): void
    {
        $this->assertSame('macos-arm64', Target::resolve('Darwin', 'arm64', null, null, '')->id);
    }

    public function test_musl_is_platform_unsupported_even_on_a_cpu_that_meets_the_baseline(): void
    {
        $category = self::category(fn() => Target::resolve('Linux', 'x86_64', 'musl', null, self::cpuinfo('x86_64-v3')));

        $this->assertSame(ErrorCategory::PlatformUnsupported, $category);
    }

    public function test_a_glibc_older_than_2_28_is_platform_unsupported_and_an_unknown_one_is_not(): void
    {
        $this->assertSame(ErrorCategory::PlatformUnsupported, self::category(fn() => Target::resolve('Linux', 'x86_64', 'glibc', '2.27', self::cpuinfo('x86_64-v3'))));
        $this->assertSame('linux-x86_64-v3', Target::resolve('Linux', 'x86_64', 'glibc', '2.28', self::cpuinfo('x86_64-v3'))->id);
        $this->assertSame('linux-x86_64-v3', Target::resolve('Linux', 'x86_64', 'glibc', null, self::cpuinfo('x86_64-v3'))->id);
        $this->assertSame(ErrorCategory::PlatformUnsupported, self::category(fn() => Target::resolve('Linux', 'x86_64', 'glibc', '1.9', self::cpuinfo('x86_64-v3'))));
    }

    /** @return iterable<string, array{string, string}> */
    public static function hostsWithNoTarget(): iterable
    {
        yield 'Windows' => ['Windows', 'x86_64'];
        yield 'macOS on Intel' => ['Darwin', 'x86_64'];
        yield 'Linux on 32-bit ARM' => ['Linux', 'armv7l'];
        yield 'FreeBSD' => ['BSD', 'x86_64'];
        yield 'Linux on riscv64' => ['Linux', 'riscv64'];
    }

    #[DataProvider('hostsWithNoTarget')]
    public function test_a_host_with_no_target_is_platform_unsupported(string $os, string $machine): void
    {
        $category = self::category(fn() => Target::resolve($os, $machine, 'glibc', '2.39', self::cpuinfo('x86_64-v3')));

        $this->assertSame(ErrorCategory::PlatformUnsupported, $category);
    }

    public function test_an_unreadable_cpuinfo_leaves_the_check_to_the_core_which_checks_the_cpu_itself(): void
    {
        // The core checks the CPU in Rust before any ggml call and reports cpu_unsupported through
        // `Model::load` (ADR 0005); the PHP pre-check cannot answer, so it does not guess.
        $this->assertSame('linux-x86_64-v3', Target::resolve('Linux', 'x86_64', 'glibc', '2.39', self::cpuinfo('empty'))->id);
        $this->assertSame('linux-arm64-v8.2', Target::resolve('Linux', 'aarch64', 'glibc', '2.39', '')->id);
    }

    public function test_hidden_features_still_apply_when_cpuinfo_is_unreadable(): void
    {
        $this->assertSame(ErrorCategory::CpuUnsupported, self::category(fn() => Target::resolve('Linux', 'x86_64', 'glibc', '2.39', '', hide: 'bmi2')));
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function mapsFixtures(): iterable
    {
        yield 'glibc, with an unrelated path that says musl' => ['glibc-with-a-musl-path', 'glibc'];
        yield 'musl' => ['musl', 'musl'];
        yield 'a libc.musl file name' => ['musl-libc-name', 'musl'];
    }

    #[DataProvider('mapsFixtures')]
    public function test_the_libc_comes_from_the_loaders_in_the_process_maps_not_from_any_path_that_says_musl(string $fixture, string $expected): void
    {
        $maps = (string) file_get_contents(__DIR__ . "/../fixtures/maps/$fixture.txt");

        $this->assertSame($expected, Target::libcFromMaps($maps));
    }

    public function test_the_hide_variable_the_core_honours_removes_features_from_a_cpu_that_has_them(): void
    {
        $info = self::cpuinfo('x86_64-v3');

        $this->assertSame(ErrorCategory::CpuUnsupported, self::category(fn() => Target::resolve('Linux', 'x86_64', 'glibc', '2.39', $info, hide: 'avx2')));
        $this->assertSame('linux-x86_64-v3', Target::resolve('Linux', 'x86_64', 'glibc', '2.39', $info, hide: 'dotprod')->id, 'another target\'s feature name has no effect here');
        $this->assertSame(ErrorCategory::Internal, self::category(fn() => Target::resolve('Linux', 'x86_64', 'glibc', '2.39', $info, hide: 'avx3')), 'a typo would hide nothing');
    }

    public function test_the_feature_lists_are_the_cores_isa_table(): void
    {
        $isa = dirname(__DIR__, 3) . '/core/whisper-sys/src/isa.rs';
        if (! is_file($isa)) {
            $this->markTestSkipped('core/whisper-sys/src/isa.rs is not next to this package (a split checkout)');
        }
        $source = (string) file_get_contents($isa);
        preg_match_all('~id: "([^"]+)",\s*os: "([^"]+)",\s*arch: "([^"]+)",(?:\s*//[^\n]*)*\s*features: &\[([^\]]*)\]~s', $source, $m, PREG_SET_ORDER);
        $this->assertCount(3, $m);
        $fromRust = [];
        foreach ($m as [, $id, $os, $arch, $features]) {
            preg_match_all('~"([^"]+)"~', $features, $f);
            $fromRust[$id] = [$os, $arch, $f[1]];
        }
        $fromPhp = [];
        foreach (Target::all() as $t) {
            $fromPhp[$t->id] = [$t->os, $t->arch, $t->features];
        }
        $this->assertEquals($fromRust, $fromPhp);
    }
}
