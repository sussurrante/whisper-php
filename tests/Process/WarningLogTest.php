<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Tests\Process;

use PHPUnit\Framework\TestCase;
use Sussurrante\Whisper\Core\Pin;
use Sussurrante\Whisper\Tests\Support\FakeCore;
use Sussurrante\Whisper\Whisper;

/** #19 Q16: Diagnostics warnings also go to the PSR-3 logger at `warning`. */
final class WarningLogTest extends TestCase
{
    private ?FakeCore $core = null;

    protected function tearDown(): void
    {
        Pin::useFile(null);
        putenv('FAKE_RECORD');
        $this->core?->remove();
    }

    public function test_each_diagnostics_warning_is_logged_at_warning_and_stays_in_the_diagnostics(): void
    {
        $envelope = '{"ok":true,"result":{"text":"","language":"en","language_probability":null,"duration_ms":0,"segments":[]},'
            . '"diag":{"warnings":[{"code":"threads_exceed_available_cores","message":"64 threads, 4 cores"},{"code":"multiple_loaded_models","message":"2 models"}]}}';
        $this->core = new FakeCore("echo '$envelope'");
        $logger = new class {
            /** @var list<string> */
            public array $warnings = [];

            public function warning(string $message): void
            {
                $this->warnings[] = $message;
            }
        };

        $t = Whisper::create(adapter: 'process', model: '/m.bin', coreDir: $this->core->dir, logger: $logger)->transcribe('/a.wav');

        $this->assertSame([
            'sussurrante/whisper: threads_exceed_available_cores: 64 threads, 4 cores',
            'sussurrante/whisper: multiple_loaded_models: 2 models',
        ], $logger->warnings);
        $this->assertCount(2, $t->diagnostics['warnings']);
    }
}
