<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Tests\Native;

use PHPUnit\Framework\TestCase;
use Sussurrante\Whisper\Audio;
use Sussurrante\Whisper\ErrorCategory;
use Sussurrante\Whisper\Exception\AudioException;
use Sussurrante\Whisper\Exception\InvalidUsage;
use Sussurrante\Whisper\Exception\ModelException;
use Sussurrante\Whisper\Exception\TranscriptionFailed;
use Sussurrante\Whisper\Exception\WhisperException;
use Sussurrante\Whisper\Tests\NativeCore;
use Sussurrante\Whisper\Tests\Support\FakeMirror;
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

    public function test_no_model_at_all_means_the_registry_default_which_loading_never_downloads(): void
    {
        self::requireNative();
        $empty = sys_get_temp_dir() . '/whisper-empty-' . bin2hex(random_bytes(4));
        $w = Whisper::create(adapter: 'ffi', cacheRoot: $empty, coreDir: self::coreDir());

        try {
            $w->transcribe(self::fixture('jfk.wav'));
            $this->fail('expected ModelException');
        } catch (ModelException $e) {
            $this->assertSame(ErrorCategory::ModelMissing, $e->category());
            $this->assertStringContainsString("download('base')", $e->getMessage());
        }
        $this->assertDirectoryDoesNotExist($empty);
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

    public function test_a_per_call_timeout_that_expires_is_the_timeout_category(): void
    {
        try {
            $this->whisper()->transcribe(self::fixture('silence_5s.wav'), timeout: 0.001);
            $this->fail('expected TranscriptionFailed');
        } catch (TranscriptionFailed $e) {
            $this->assertSame(ErrorCategory::Timeout, $e->category());
        }
    }

    public function test_the_create_default_timeout_applies_and_a_call_can_override_it(): void
    {
        self::requireNative();
        $w = Whisper::create(adapter: 'ffi', model: self::modelPath(), threads: 4, timeout: 0.001, coreDir: self::coreDir());

        try {
            $w->transcribe(self::fixture('silence_5s.wav'));
            $this->fail('expected TranscriptionFailed');
        } catch (TranscriptionFailed $e) {
            $this->assertSame(ErrorCategory::Timeout, $e->category());
        }
        $this->assertSame('en', $w->transcribe(self::fixture('jfk.wav'), timeout: 600.0)->language);
    }

    public function test_a_timeout_of_zero_is_invalid_options(): void
    {
        $this->expectException(InvalidUsage::class);
        $this->whisper()->transcribe(self::fixture('silence_5s.wav'), timeout: 0.0);
    }

    public function test_the_time_a_lazy_load_takes_counts_against_the_timeout(): void
    {
        self::requireNative();
        // A fresh instance loads the model inside the call; 1 ms is gone before the engine starts.
        $w = Whisper::create(adapter: 'ffi', model: self::modelPath(), coreDir: self::coreDir());

        $this->expectException(TranscriptionFailed::class);
        $w->transcribe(self::fixture('jfk.wav'), timeout: 0.001);
    }

    public function test_load_ms_keeps_its_position_in_the_diagnostics(): void
    {
        $keys = array_keys($this->whisper()->transcribe(self::fixture('silence_5s.wav'))->diagnostics);

        $this->assertSame(
            ['adapter', 'target', 'core_version', 'engine_commit', 'threads', 'available_cores', 'load_ms', 'decode_ms', 'inference_ms', 'core_ms', 'decoder', 'filtered_segments', 'warnings'],
            $keys,
        );
    }

    public function test_a_buffer_gives_the_same_transcript_as_the_file(): void
    {
        $w = $this->whisper();
        $path = self::fixture('jfk.wav');

        $this->assertEquals(
            $w->transcribe($path)->toArray(),
            $w->transcribe(Audio::bytes((string) file_get_contents($path)))->toArray(),
        );
    }

    public function test_a_zero_length_wav_buffer_is_an_empty_transcript(): void
    {
        $t = $this->whisper()->transcribe(Audio::bytes((string) file_get_contents(self::fixture('zero_length.wav'))));

        $this->assertSame('', $t->text);
        $this->assertSame([], $t->segments);
    }

    public function test_a_buffer_of_junk_is_audio_unsupported_with_the_external_decoder_off(): void
    {
        self::requireNative();
        $w = Whisper::create(adapter: 'ffi', model: self::modelPath(), coreDir: self::coreDir(), ffmpeg: false);

        try {
            $w->transcribe(Audio::bytes('this is not audio at all'));
            $this->fail('expected AudioException');
        } catch (AudioException $e) {
            $this->assertSame(ErrorCategory::AudioUnsupported, $e->category());
        }
    }

    public function test_a_missing_external_decoder_binary_is_decoder_failed(): void
    {
        self::requireNative();
        $w = Whisper::create(adapter: 'ffi', model: self::modelPath(), coreDir: self::coreDir(), ffmpeg: '/nonexistent/ffmpeg');

        try {
            $w->transcribe(self::fixture('junk.bin'));
            $this->fail('expected AudioException');
        } catch (AudioException $e) {
            $this->assertSame(ErrorCategory::DecoderFailed, $e->category());
        }
    }

    public function test_an_audio_nul_byte_in_a_buffer_is_fine_and_does_not_truncate(): void
    {
        $bytes = (string) file_get_contents(self::fixture('jfk.wav'));
        $this->assertStringContainsString("\0", $bytes);

        $this->assertGreaterThan(10000, $this->whisper()->transcribe(Audio::bytes($bytes))->durationMs);
    }

    public function test_an_empty_buffer_is_an_audio_error_not_a_crash(): void
    {
        self::requireNative();
        $w = Whisper::create(adapter: 'ffi', model: self::modelPath(), coreDir: self::coreDir(), ffmpeg: false);

        $this->expectException(AudioException::class);
        $w->transcribe(Audio::bytes(''));
    }

    public function test_ffmpeg_false_turns_the_external_decoder_off_for_files_too(): void
    {
        self::requireNative();
        $off = Whisper::create(adapter: 'ffi', model: self::modelPath(), coreDir: self::coreDir(), ffmpeg: false);

        try {
            $off->transcribe(self::fixture('junk.bin'));
            $this->fail('expected AudioException');
        } catch (AudioException $e) {
            $this->assertSame(ErrorCategory::AudioUnsupported, $e->category());
        }
    }

    public function test_a_model_id_downloaded_through_the_mirror_transcribes_like_its_file(): void
    {
        self::requireNative();
        $mirror = FakeMirror::start();
        $cache = sys_get_temp_dir() . '/whisper-id-' . bin2hex(random_bytes(4));
        try {
            $whisper = Whisper::create(adapter: 'ffi', model: 'base', threads: 4, cacheRoot: $cache, coreDir: self::coreDir(), hfEndpoint: $mirror->url());
            $whisper->models()->download('base');

            $byId = $whisper->transcribe(self::fixture('jfk.wav'));

            $byPath = $this->whisper()->transcribe(self::fixture('jfk.wav'));
            $this->assertSame($byPath->toArray(), $byId->toArray());
            $this->assertSame(1, count(glob("$cache/models/base/*.bin")));
        } finally {
            array_map('unlink', glob("$cache/models/base/*") ?: []);
            @rmdir("$cache/models/base");
            @rmdir("$cache/models");
            @rmdir($cache);
        }
    }
}
