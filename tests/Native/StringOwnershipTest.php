<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Tests\Native;

use PHPUnit\Framework\TestCase;
use Sussurrante\Whisper\Adapter\FfiAdapter;
use Sussurrante\Whisper\Exception\WhisperException;
use Sussurrante\Whisper\Tests\NativeCore;
use Sussurrante\Whisper\Whisper;

/**
 * Proves the SDK's control flow (each returned pointer reaches the one place that frees it), not
 * the C call itself: removing the `wsp_string_free` call inside that method would not fail it.
 *
 * Every string the Native core returns is released through wsp_string_free exactly once
 * (deterministic; RSS cannot see a small leak).
 */
final class StringOwnershipTest extends TestCase
{
    use NativeCore;

    protected function tearDown(): void
    {
        FfiAdapter::trace(null);
    }

    public function test_every_returned_string_is_freed_exactly_once_on_success_and_on_every_failure_path(): void
    {
        self::requireNative();
        $events = [];
        FfiAdapter::trace(function (string $what, int $address) use (&$events): void {
            $events[] = [$what, $address];
        });
        $w = Whisper::create(adapter: 'ffi', model: self::modelPath(), threads: 4, coreDir: self::coreDir());
        $w->transcribe(self::fixture('jfk.wav'));                       // success envelope
        foreach ([
            fn() => $w->transcribe('/nonexistent/x.wav'),               // failure envelope
            fn() => $w->transcribe(self::fixture('jfk.wav'), threads: 0),
            fn() => $w->transcribe(self::fixture('jfk.wav'), model: '/nonexistent/m.bin'), // out-param error envelope
        ] as $failing) {
            try {
                $failing();
                $this->fail('expected a WhisperException');
            } catch (WhisperException) {
            }
        }

        $open = [];
        $returned = 0;
        foreach ($events as [$what, $address]) {
            if ($what === 'returned') {
                $this->assertArrayNotHasKey($address, $open, 'a returned string was never freed');
                $open[$address] = true;
                $returned++;
            } else {
                $this->assertArrayHasKey($address, $open, 'a string was freed twice or was not the core\'s');
                unset($open[$address]);
            }
        }
        $this->assertSame([], $open, 'strings returned but never freed');
        $this->assertGreaterThanOrEqual(4, $returned);
    }
}
