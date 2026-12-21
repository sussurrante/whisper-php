<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Tests\Unit;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use Sussurrante\Whisper\Audio;
use Sussurrante\Whisper\ErrorCategory;
use Sussurrante\Whisper\Exception\Failure;
use Sussurrante\Whisper\Exception\InvalidUsage;
use Sussurrante\Whisper\FakeTranscriber;
use Sussurrante\Whisper\Segment;
use Sussurrante\Whisper\Transcriber;
use Sussurrante\Whisper\Transcript;
use Sussurrante\Whisper\Whisper;

final class FakeTranscriberTest extends TestCase
{
    private static function transcript(string $text, string $language = 'en'): Transcript
    {
        return new Transcript($text, $language, 0.99, 1500, [new Segment(0, 1500, $text)]);
    }

    public function test_it_is_a_transcriber_like_whisper(): void
    {
        $this->assertInstanceOf(Transcriber::class, new FakeTranscriber());
        $this->assertInstanceOf(Transcriber::class, (new \ReflectionClass(Whisper::class))->newInstanceWithoutConstructor());
    }

    public function test_it_has_the_transcribers_signatures(): void
    {
        foreach (['transcribe', 'preload', 'release'] as $method) {
            $fake = new \ReflectionMethod(FakeTranscriber::class, $method);
            $real = new \ReflectionMethod(Transcriber::class, $method);
            $this->assertSame(
                array_map(fn($p) => $p->getName() . ':' . $p->getType(), $real->getParameters()),
                array_map(fn($p) => $p->getName() . ':' . $p->getType(), $fake->getParameters()),
                $method,
            );
        }
    }

    public function test_an_empty_queue_answers_the_default_transcript(): void
    {
        $result = (new FakeTranscriber())->transcribe('/audio/a.wav');

        $this->assertSame('', $result->text);
        $this->assertSame('en', $result->language);
        $this->assertSame([], $result->segments);
    }

    public function test_queued_transcripts_are_answered_in_order_then_the_default(): void
    {
        $fake = (new FakeTranscriber())->queue(self::transcript('one'), self::transcript('two', 'de'));

        $this->assertSame('one', $fake->transcribe('/a.wav')->text);
        $this->assertSame('de', $fake->transcribe('/b.wav')->language);
        $this->assertSame('', $fake->transcribe('/c.wav')->text);
    }

    public function test_a_queued_throwable_is_thrown_once_and_the_queue_goes_on(): void
    {
        $fake = (new FakeTranscriber())->queue(Failure::of(ErrorCategory::Timeout, 'too slow'), self::transcript('after'));

        try {
            $fake->transcribe('/a.wav');
            $this->fail('expected the queued exception');
        } catch (\Throwable $e) {
            $this->assertSame(ErrorCategory::Timeout, $e->category());
        }
        $this->assertSame('after', $fake->transcribe('/a.wav')->text);
        $this->assertCount(2, $fake->calls(), 'the call that threw is recorded too');
    }

    public function test_a_queued_callable_gets_the_audio_and_the_options(): void
    {
        $seen = [];
        $fake = (new FakeTranscriber())->queue(function (Audio $audio, array $options) use (&$seen) {
            $seen = [$audio, $options];

            return self::transcript('from callable', $options['language'] ?? 'en');
        });

        $result = $fake->transcribe('/audio/a.wav', model: 'tiny', language: 'it', threads: 2, timeout: 1.5);

        $this->assertSame('from callable', $result->text);
        $this->assertSame('it', $result->language);
        $this->assertSame('/audio/a.wav', $seen[0]->path);
        $this->assertSame(['model' => 'tiny', 'language' => 'it', 'prompt' => null, 'threads' => 2, 'timeout' => 1.5], $seen[1]);
    }

    public function test_a_callable_that_does_not_return_a_transcript_is_a_usage_error_of_the_test(): void
    {
        $fake = (new FakeTranscriber())->queue(fn() => 'not a transcript');

        $this->expectException(\LogicException::class);
        $fake->transcribe('/a.wav');
    }

    public function test_calls_are_recorded_with_their_audio_and_options(): void
    {
        $fake = new FakeTranscriber();
        $fake->transcribe('/a.wav', language: 'de');
        $fake->transcribe(Audio::bytes('RIFF'), prompt: 'names');

        $calls = $fake->calls();
        $this->assertCount(2, $calls);
        $this->assertSame('/a.wav', $calls[0]['audio']->path);
        $this->assertSame('de', $calls[0]['options']['language']);
        $this->assertSame('RIFF', $calls[1]['audio']->bytes);
        $this->assertSame('names', $calls[1]['options']['prompt']);
    }

    public function test_assert_transcribed_passes_when_a_call_matches_and_fails_when_none_does(): void
    {
        $fake = new FakeTranscriber();
        $fake->transcribe('/a.wav', language: 'de');

        $fake->assertTranscribed(fn(Audio $a, array $o) => $a->path === '/a.wav' && $o['language'] === 'de');
        $this->expectException(AssertionFailedError::class);
        $fake->assertTranscribed(fn(Audio $a, array $o) => $o['language'] === 'fr');
    }

    public function test_assert_nothing_transcribed(): void
    {
        $fake = new FakeTranscriber();
        $fake->assertNothingTranscribed();
        $fake->transcribe('/a.wav');

        $this->expectException(AssertionFailedError::class);
        $fake->assertNothingTranscribed();
    }

    public function test_a_path_with_a_nul_byte_is_invalid_options_as_in_the_real_thing(): void
    {
        $this->expectException(InvalidUsage::class);
        $this->expectExceptionMessage('Audio::bytes()');
        (new FakeTranscriber())->transcribe("/a\0.wav");
    }

    public function test_preload_and_release_are_recorded(): void
    {
        $fake = new FakeTranscriber();
        $fake->preload('tiny');
        $fake->preload();
        $fake->release();

        $this->assertSame(['tiny', null], $fake->preloads());
        $this->assertSame(1, $fake->releases());
    }
}
