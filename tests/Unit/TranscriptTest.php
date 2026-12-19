<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Sussurrante\Whisper\Segment;
use Sussurrante\Whisper\Transcript;

final class TranscriptTest extends TestCase
{
    private const WIRE = '{"text":"Ask not.","language":"en","language_probability":0.97,"duration_ms":11000,'
        . '"segments":[{"start_ms":0,"end_ms":2500,"text":"Ask not."}]}';

    public function test_it_round_trips_the_specs_serialisation_without_diagnostics(): void
    {
        $t = Transcript::fromArray(json_decode(self::WIRE, true), ['adapter' => 'ffi']);

        $this->assertSame(self::WIRE, json_encode($t));
        $this->assertSame(['adapter' => 'ffi'], $t->diagnostics);
    }

    public function test_it_exposes_camel_case_readonly_fields_and_seconds(): void
    {
        $t = Transcript::fromArray(json_decode(self::WIRE, true));

        $this->assertSame('Ask not.', $t->text);
        $this->assertSame(0.97, $t->languageProbability);
        $this->assertSame(11000, $t->durationMs);
        $this->assertEquals([new Segment(0, 2500, 'Ask not.')], $t->segments);
        $this->assertSame(11.0, $t->durationSeconds());
    }

    public function test_an_empty_transcript_keeps_null_language_and_an_empty_list(): void
    {
        $wire = '{"text":"","language":null,"language_probability":null,"duration_ms":0,"segments":[]}';

        $this->assertSame($wire, json_encode(Transcript::fromArray(json_decode($wire, true))));
    }
}
