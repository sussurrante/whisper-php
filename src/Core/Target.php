<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Core;

use Sussurrante\Whisper\ErrorCategory;
use Sussurrante\Whisper\Exception\Failure;

/**
 * A Target (ADR 0005): one OS, CPU architecture and ISA baseline the Native core is built for.
 * Resolved from the host before any load or exec, in plain PHP (no FFI, no native code), so a
 * host with no target is `platform_unsupported` and a CPU below the baseline `cpu_unsupported`
 * instead of a loader failure or a SIGILL. Neither error ever falls back to the process adapter.
 *
 * The table is `core/whisper-sys/src/isa.rs`; a unit test fails when the two differ.
 */
final class Target
{
    /** The glibc floor of the Linux builds (ADR 0005, manylinux_2_28). */
    public const GLIBC_FLOOR = '2.28';

    /** @param  list<string>  $features  The features the CPU must have, by the core's names. */
    private function __construct(
        public readonly string $id,
        public readonly string $os,
        public readonly string $arch,
        public readonly array $features,
    ) {}

    /** @return list<self> */
    public static function all(): array
    {
        return [
            new self('linux-x86_64-v3', 'linux', 'x86_64', ['avx', 'avx2', 'fma', 'f16c', 'bmi2']),
            new self('linux-arm64-v8.2', 'linux', 'aarch64', ['dotprod', 'fp16']),
            new self('macos-arm64', 'macos', 'aarch64', ['dotprod', 'fp16']),
        ];
    }

    /**
     * The target of a host, from its facts: `$os` is PHP_OS_FAMILY, `$machine` php_uname('m'),
     * `$libc` 'glibc', 'musl' or null (not Linux, or unknown), `$glibcVersion` the glibc's
     * version when known, `$cpuinfo` the text of /proc/cpuinfo (Linux only).
     */
    public static function resolve(string $os, string $machine, ?string $libc, ?string $glibcVersion, string $cpuinfo, ?string $hide = null): self
    {
        $arch = match ($machine) {
            'x86_64', 'amd64' => 'x86_64',
            'aarch64', 'arm64' => 'aarch64',
            default => $machine,
        };
        $osName = match ($os) {
            'Linux' => 'linux',
            'Darwin' => 'macos',
            default => strtolower($os),
        };
        $target = null;
        foreach (self::all() as $t) {
            if ($t->os === $osName && $t->arch === $arch) {
                $target = $t;
            }
        }
        if ($target === null) {
            throw Failure::of(ErrorCategory::PlatformUnsupported, "no Native core is built for $os on $machine (v1 targets: " . implode(', ', array_map(fn(self $t) => $t->id, self::all())) . ')');
        }
        if ($target->os === 'linux') {
            if ($libc === 'musl') {
                throw Failure::of(ErrorCategory::PlatformUnsupported, 'the Native core needs glibc ' . self::GLIBC_FLOOR . ' or newer; this host uses musl (Alpine is not supported)');
            }
            if ($glibcVersion !== null && version_compare($glibcVersion, self::GLIBC_FLOOR, '<')) {
                throw Failure::of(ErrorCategory::PlatformUnsupported, "the Native core needs glibc " . self::GLIBC_FLOOR . " or newer; this host has glibc $glibcVersion");
            }
            // Where /proc/cpuinfo has no feature list (open_basedir, a sandbox), there is nothing to
            // check here: the Native core checks the CPU itself, in Rust, before any ggml call, and
            // reports `cpu_unsupported` through the load (ADR 0005). It is not guessed.
            $readable = self::hasFeatureList($arch, $cpuinfo);
            $hidden = self::hidden($hide);
            $missing = array_values(array_filter($target->features, fn(string $f) => in_array($f, $hidden, true) || ($readable && ! self::cpuHas($arch, $cpuinfo, $f))));
            if ($missing !== []) {
                throw Failure::of(ErrorCategory::CpuUnsupported, 'this CPU lacks ' . implode(', ', $missing) . " of the {$target->id} baseline (" . implode(', ', $target->features) . '); a virtual machine needs CPU type `host`, not a generic model');
            }
        }

        // macOS arm64: every Apple Silicon Mac meets the baseline (ADR 0005), so there is no check.
        return $target;
    }

    /**
     * SUSSURRANTE_WHISPER_HIDE_CPU_FEATURES, the core's own test hook (ADR 0005): a comma-separated
     * list of baseline feature names the host is treated as lacking. It only removes features. A
     * name no target has is an error, because a typo would hide nothing and a test would pass
     * for the wrong reason.
     *
     * @return list<string>
     */
    private static function hidden(?string $hide): array
    {
        $names = array_values(array_filter(array_map('trim', explode(',', (string) $hide)), fn(string $n) => $n !== ''));
        $known = array_merge(...array_map(fn(self $t) => $t->features, self::all()));
        foreach ($names as $name) {
            if (! in_array($name, $known, true)) {
                throw Failure::of(ErrorCategory::Internal, "SUSSURRANTE_WHISPER_HIDE_CPU_FEATURES: unknown feature '$name' (known: " . implode(', ', array_unique($known)) . ')');
            }
        }

        return $names;
    }

    /** @var array{string, string, ?string, ?string, string}|null */
    private static ?array $facts = null;

    /**
     * Tests only: pretend the host has these facts (`resolve()`'s arguments), or null for the
     * real host. Nothing sets it in production (as with `Pin::useFile()`: no environment variable).
     *
     * @internal
     */
    public static function useHost(?string $os, ?string $machine = null, ?string $libc = null, ?string $glibcVersion = null, string $cpuinfo = ''): void
    {
        self::$facts = $os === null ? null : [$os, (string) $machine, $libc, $glibcVersion, $cpuinfo];
    }

    /** The host this process runs on. */
    public static function host(): self
    {
        if (self::$facts !== null) {
            [$os, $machine, $libc, $glibc, $cpuinfo] = self::$facts;
            $hide = getenv('SUSSURRANTE_WHISPER_HIDE_CPU_FEATURES');

            return self::resolve($os, $machine, $libc, $glibc, $cpuinfo, is_string($hide) ? $hide : null);
        }
        $os = PHP_OS_FAMILY;
        $cpuinfo = '';
        $libc = null;
        $glibc = null;
        if ($os === 'Linux') {
            $cpuinfo = (string) @file_get_contents('/proc/cpuinfo');
            $libc = self::detectLibc();
            $glibc = $libc === 'glibc' ? self::glibcVersion() : null;
        }

        $hide = getenv('SUSSURRANTE_WHISPER_HIDE_CPU_FEATURES');

        return self::resolve($os, php_uname('m'), $libc, $glibc, $cpuinfo, is_string($hide) ? $hide : null);
    }

    /**
     * A feature is present only if every processor lists it (a big.LITTLE or hybrid CPU runs the
     * code on any core). No processor lines at all means the feature list could not be read.
     */
    private static function hasFeatureList(string $arch, string $cpuinfo): bool
    {
        return preg_match('~^' . ($arch === 'x86_64' ? 'flags' : 'Features') . '\s*:~m', $cpuinfo) === 1;
    }

    private static function cpuHas(string $arch, string $cpuinfo, string $feature): bool
    {
        $key = $arch === 'x86_64' ? 'flags' : 'Features';
        $lists = [];
        foreach (preg_split('~\R~', $cpuinfo) ?: [] as $line) {
            if (preg_match('~^' . $key . '\s*:\s*(.*)$~', $line, $m)) {
                $lists[] = preg_split('~\s+~', trim($m[1])) ?: [];
            }
        }
        if ($lists === []) {
            return false;
        }
        $names = match ($feature) {
            'dotprod' => ['asimddp'],
            'fp16' => ['fphp', 'asimdhp'],
            default => [$feature],
        };
        foreach ($lists as $list) {
            foreach ($names as $name) {
                if (! in_array($name, $list, true)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * `musl` when a loader or libc of musl's is mapped into this process (`ld-musl-<arch>.so.1` or
     * `libc.musl-<arch>.so.1`), else `glibc`. Only those file names count: a path such as
     * `/opt/musl-php/bin/php` says nothing about the C library.
     */
    public static function libcFromMaps(string $maps): string
    {
        return preg_match('~/(?:ld-musl-|libc\.musl-)[^/\s]*\.so~', $maps) === 1 ? 'musl' : 'glibc';
    }

    private static function detectLibc(): ?string
    {
        $maps = @file_get_contents('/proc/self/maps');
        if (is_string($maps) && self::libcFromMaps($maps) === 'musl') {
            return 'musl';
        }
        if (glob('/lib/ld-musl-*') !== [] && glob('/lib*/libc.so.6') === []) {
            return 'musl';
        }

        return 'glibc';
    }

    /** `gnu_get_libc_version()` through FFI when it is there; null when it is not (then no floor check). */
    private static function glibcVersion(): ?string
    {
        if (! extension_loaded('ffi')) {
            return null;
        }
        try {
            $libc = \FFI::cdef('const char *gnu_get_libc_version(void);', 'libc.so.6');

            return (string) $libc->gnu_get_libc_version();
        } catch (\Throwable) {
            return null;
        }
    }
}
