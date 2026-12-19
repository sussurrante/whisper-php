<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Tests\Native;

use PHPUnit\Framework\TestCase;
use Sussurrante\Whisper\Audio;
use Sussurrante\Whisper\ErrorCategory;
use Sussurrante\Whisper\Exception\AudioException;
use Sussurrante\Whisper\Exception\InvalidUsage;
use Sussurrante\Whisper\Exception\ModelException;
use Sussurrante\Whisper\Exception\WhisperException;
use Sussurrante\Whisper\Tests\NativeCore;
use Sussurrante\Whisper\Whisper;

final class TranscribeTest extends TestCase
{
    use NativeCore;

    private function whisper(): Whisper
    {
        self::requireNative();

        return Whisper::create(adapter: 'ffi', model: self::modelPath(), threads: 4, coreDir: self::coreDir());
    }

    public function test_it_transcribes_a_wav_file_into_a_transcript(): void
    {
        $t = $this->whisper()->transcribe(self::fixture('jfk.wav'));

        $this->assertStringContainsString('ask not what your country can do for you', strtolower($t->text));
        $this->assertSame('en', $t->language);
        $this->assertGreaterThan(0.5, $t->languageProbability);
        $this->assertGreaterThan(10000, $t->durationMs);
        $this->assertNotEmpty($t->segments);
        $this->assertSame('ffi', $t->diagnostics['adapter']);
    }

    public function test_an_audio_object_is_accepted_like_a_path(): void
    {
        $w = $this->whisper();

        $this->assertEquals(
            $w->transcribe(self::fixture('jfk.wav'))->toArray(),
            $w->transcribe(Audio::file(self::fixture('jfk.wav')))->toArray(),
        );
    }

    public function test_the_model_loads_once_and_is_reused_until_released(): void
    {
        $w = $this->whisper();
        $first = $w->transcribe(self::fixture('jfk.wav'));
        $second = $w->transcribe(self::fixture('jfk.wav'));
        $w->release();
        $third = $w->transcribe(self::fixture('jfk.wav'));

        $this->assertNotNull($first->diagnostics['load_ms']);
        $this->assertNull($second->diagnostics['load_ms']);
        $this->assertNotNull($third->diagnostics['load_ms']);
    }

    public function test_preload_loads_eagerly_and_is_idempotent(): void
    {
        $w = $this->whisper();
        $w->preload();
        $w->preload();
        $this->assertSame('en', $w->transcribe(self::fixture('jfk.wav'))->language);

        $this->expectException(ModelException::class);
        $this->whisper()->preload('/nonexistent/m.bin');
    }

    public function test_load_ms_is_null_on_the_first_transcription_after_an_explicit_preload(): void
    {
        $this->markTestSkipped('core bug, routed to #36: load_ms is non-null on the first transcription after preload(); enable when fixed');

        $w = $this->whisper();
        $w->preload();
        $this->assertNull($w->transcribe(self::fixture('jfk.wav'))->diagnostics['load_ms']);
    }

    public function test_a_missing_audio_file_is_an_audio_exception(): void
    {
        try {
            $this->whisper()->transcribe('/nonexistent/x.wav');
            $this->fail('expected AudioException');
        } catch (AudioException $e) {
            $this->assertSame(ErrorCategory::AudioUnreadable, $e->category());
            $this->assertInstanceOf(WhisperException::class, $e);
        }
    }

    public function test_a_missing_model_is_a_model_exception(): void
    {
        self::requireNative();
        $w = Whisper::create(adapter: 'ffi', model: '/nonexistent/m.bin', coreDir: self::coreDir());

        try {
            $w->transcribe(self::fixture('jfk.wav'));
            $this->fail('expected ModelException');
        } catch (ModelException $e) {
            $this->assertSame(ErrorCategory::ModelMissing, $e->category());
        }
    }

    public function test_no_model_at_all_is_invalid_options(): void
    {
        self::requireNative();
        $w = Whisper::create(adapter: 'ffi', coreDir: self::coreDir());

        $this->expectException(InvalidUsage::class);
        $w->transcribe(self::fixture('jfk.wav'));
    }

    public function test_a_core_side_option_error_is_invalid_usage(): void
    {
        try {
            $this->whisper()->transcribe(self::fixture('jfk.wav'), threads: 0);
            $this->fail('expected InvalidUsage');
        } catch (InvalidUsage $e) {
            $this->assertSame(ErrorCategory::InvalidOptions, $e->category());
        }
    }

    public function test_a_path_with_a_nul_byte_is_invalid_options(): void
    {
        $this->expectException(InvalidUsage::class);
        $this->whisper()->transcribe("a\0b.wav");
    }

    public function test_a_per_call_language_is_forced_and_reports_no_probability(): void
    {
        $t = $this->whisper()->transcribe(self::fixture('jfk.wav'), language: 'en');

        $this->assertSame('en', $t->language);
        $this->assertNull($t->languageProbability);
    }
}
