<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Tests\Native;

use PHPUnit\Framework\TestCase;
use Sussurrante\Whisper\Tests\NativeCore;
use Sussurrante\Whisper\Whisper;

/** #34 Done-when: 200 sequential transcriptions in one process show flat RSS. */
final class MemoryTest extends TestCase
{
    use NativeCore;

    private static function rssKb(): int
    {
        preg_match('/^VmRSS:\s+(\d+) kB/m', (string) file_get_contents('/proc/self/status'), $m);

        return (int) ($m[1] ?? 0);
    }

    public function test_200_sequential_transcriptions_keep_rss_flat(): void
    {
        self::requireNative();
        if (! is_readable('/proc/self/status')) {
            $this->markTestSkipped('needs /proc');
        }
        $w = Whisper::create(adapter: 'ffi', model: self::modelPath(), threads: 4, coreDir: self::coreDir());
        $audio = self::fixture('silence_5s.wav');
        $samples = [];
        for ($i = 1; $i <= 200; $i++) {
            $w->transcribe($audio);
            if ($i % 20 === 0) {
                $samples[$i] = self::rssKb();
            }
        }

        // After a warm-up of 40 runs the allocator has settled: the last sample may not exceed
        // the 40-run sample by more than 4 MiB (a leak of even 1 KiB per run would be 160 KiB;
        // a closure trampoline per run, the failure this guards, would be ~300 KiB to 1.8 MiB).
        $growth = $samples[200] - $samples[40];
        fwrite(STDERR, "\nRSS kB at runs 20..200: " . implode(' ', $samples) . " (growth after warm-up: $growth kB)\n");
        $this->assertLessThan(4096, $growth, 'RSS grew by ' . $growth . ' kB between run 40 and run 200');
    }
}
