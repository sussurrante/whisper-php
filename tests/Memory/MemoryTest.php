<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Tests\Memory;

use PHPUnit\Framework\TestCase;
use Sussurrante\Whisper\Tests\NativeCore;
use Sussurrante\Whisper\Whisper;

/**
 * #34 Done-when: 200 sequential transcriptions in one process show flat RSS. Its own suite
 * (it takes minutes), so the fast suites report first; CI runs it.
 *
 * What this shows: no per-job growth from the FFI adapter and its string handling. What it does
 * not show: that callbacks are flat. The core has no callback exports yet, so the
 * once-per-process callback rule (#13) is untested here until the abort callback exists (#36).
 * A missed wsp_string_free is too small for RSS to see; StringOwnershipTest covers it.
 */
final class MemoryTest extends TestCase
{
    use NativeCore;

    /** Observed noise is 4 to 16 kB; a leak of a closure trampoline per run would be 300 kB or more. */
    private const BOUND_KB = 512;

    private static function rssKb(): int
    {
        preg_match('/^VmRSS:\s+(\d+) kB/m', (string) file_get_contents('/proc/self/status'), $m);

        return (int) ($m[1] ?? 0);
    }

    private static function requireProc(): void
    {
        if (! is_readable('/proc/self/status')) {
            self::markTestSkipped('needs /proc');
        }
    }

    public function test_200_sequential_transcriptions_keep_rss_flat(): void
    {
        self::requireNative();
        self::requireProc();
        $w = Whisper::create(adapter: 'ffi', model: self::modelPath(), threads: 4, coreDir: self::coreDir());
        $audio = self::fixture('jfk.wav');
        $samples = [];
        for ($i = 1; $i <= 200; $i++) {
            $this->assertNotEmpty($w->transcribe($audio)->segments);
            if ($i % 20 === 0) {
                $samples[$i] = self::rssKb();
            }
        }

        $growth = $samples[200] - $samples[40];
        fwrite(STDERR, "\nRSS kB at runs 20..200: " . implode(' ', $samples) . " (growth after warm-up: $growth kB)\n");
        $this->assertLessThan(self::BOUND_KB, abs($growth), "RSS changed by $growth kB between run 40 and run 200");
    }

    public function test_preload_and_release_in_a_loop_keep_rss_flat(): void
    {
        self::requireNative();
        self::requireProc();
        $w = Whisper::create(adapter: 'ffi', model: self::modelPath(), threads: 4, coreDir: self::coreDir());
        $audio = self::fixture('jfk.wav');
        $samples = [];
        $threads = [];
        for ($i = 1; $i <= 60; $i++) {
            $w->preload();
            $w->transcribe($audio);
            $w->release();
            if ($i % 10 === 0) {
                $samples[$i] = self::rssKb();
                preg_match('/^Threads:\s+(\d+)/m', (string) file_get_contents('/proc/self/status'), $m);
                $threads[$i] = (int) ($m[1] ?? 0);
            }
        }

        // The slope, not one sample: glibc can keep or return a chunk of the heap at the moment of
        // a single sample (one run saw +14 MB at cycle 60 and nothing at the other nine). The
        // median step between consecutive samples from cycle 20 on is what a leak would move.
        $steps = [];
        for ($i = 30; $i <= 60; $i += 10) {
            $steps[] = $samples[$i] - $samples[$i - 10];
        }
        sort($steps);
        $slope = $steps[intdiv(count($steps), 2)];
        fwrite(STDERR, "\nRSS kB at cycles 10..60: " . implode(' ', $samples) . " (median step per 10 cycles: $slope kB)\nThreads at cycles 10..60: " . implode(' ', $threads) . "\n");
        $this->assertLessThan(self::BOUND_KB, abs($slope), "RSS moves $slope kB per 10 cycles");
        $this->assertCount(1, array_unique($threads), 'the thread count moved: ' . implode(' ', $threads));
    }
}
