<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Sussurrante\Whisper\Audio;
use Sussurrante\Whisper\ErrorCategory;
use Sussurrante\Whisper\Exception\InvalidUsage;
use Sussurrante\Whisper\Exception\NativeCoreException;
use Sussurrante\Whisper\Tests\Support\CoreRelease;
use Sussurrante\Whisper\Whisper;

final class CreationTest extends TestCase
{
    public function test_a_missing_native_core_is_core_not_installed_and_names_the_directory(): void
    {
        $release = new CoreRelease();
        putenv(\Sussurrante\Whisper\Core\Pin::ENV . '=' . $release->pin);
        $whisper = Whisper::create(adapter: 'ffi', model: '/m.bin', coreDir: '/nonexistent/core');

        try {
            $whisper->preload();
            $this->fail('expected NativeCoreException');
        } catch (NativeCoreException $e) {
            $this->assertSame(ErrorCategory::CoreNotInstalled, $e->category());
            $this->assertStringContainsString('/nonexistent/core', $e->getMessage());
        } finally {
            putenv(\Sussurrante\Whisper\Core\Pin::ENV);
            $release->remove();
        }
    }

    public function test_the_process_adapter_is_not_available_yet(): void
    {
        $whisper = Whisper::create(adapter: 'process', model: '/m.bin');

        $this->expectException(NativeCoreException::class);
        $whisper->preload();
    }

    public function test_an_unknown_adapter_name_is_invalid_options(): void
    {
        try {
            Whisper::create(adapter: 'carrier-pigeon');
            $this->fail('expected InvalidUsage');
        } catch (InvalidUsage $e) {
            $this->assertSame(ErrorCategory::InvalidOptions, $e->category());
            $this->assertInstanceOf(\InvalidArgumentException::class, $e);
        }
    }

    public function test_create_follows_the_specs_argument_order_then_the_connection_settings(): void
    {
        $names = array_map(fn(\ReflectionParameter $p) => $p->getName(), (new \ReflectionMethod(Whisper::class, 'create'))->getParameters());
        // #19 Q8's order, then #19 Q25's explicit overrides of HF_ENDPOINT, HF_TOKEN, HF_HUB_OFFLINE and SUSSURRANTE_WHISPER_MIRROR.
        $this->assertSame(['adapter', 'model', 'threads', 'timeout', 'cacheRoot', 'coreDir', 'ffmpeg', 'logger', 'hfEndpoint', 'hfToken', 'offline', 'mirror'], $names);
    }

    public function test_transcribe_has_the_specs_signature(): void
    {
        $names = array_map(fn(\ReflectionParameter $p) => $p->getName(), (new \ReflectionMethod(Whisper::class, 'transcribe'))->getParameters());
        $this->assertSame(['audio', 'model', 'language', 'prompt', 'threads', 'timeout'], $names);
    }

    public function test_the_process_adapter_error_names_its_ticket(): void
    {
        try {
            Whisper::create(adapter: 'process', model: '/m.bin')->preload();
            $this->fail('expected NativeCoreException');
        } catch (NativeCoreException $e) {
            $this->assertSame(ErrorCategory::AdapterUnavailable, $e->category());
            $this->assertStringContainsString('#44', $e->getMessage());
        }
    }

    public function test_a_whisper_cannot_be_cloned_because_a_clone_would_share_the_model_handle(): void
    {
        $whisper = Whisper::create(model: '/m.bin');

        $this->expectException(\Error::class);
        clone $whisper;
    }

    public function test_the_audio_nul_byte_message_does_not_point_to_something_that_does_not_exist(): void
    {
        try {
            Audio::file("a\0b");
            $this->fail('expected InvalidUsage');
        } catch (InvalidUsage $e) {
            $this->assertStringNotContainsString('Audio::bytes', $e->getMessage());
        }
    }

    public function test_a_timeout_that_is_not_finite_is_invalid_options(): void
    {
        $whisper = Whisper::create(model: '/m.bin');
        foreach ([INF, -INF, NAN] as $timeout) {
            try {
                $whisper->transcribe('/a.wav', timeout: $timeout);
                $this->fail('expected InvalidUsage');
            } catch (InvalidUsage $e) {
                $this->assertSame(ErrorCategory::InvalidOptions, $e->category());
            }
        }
    }

    public function test_audio_bytes_holds_the_buffer_and_has_no_path(): void
    {
        $audio = Audio::bytes("RIFF\0\0data");

        $this->assertSame("RIFF\0\0data", $audio->bytes);
        $this->assertNull($audio->path);
        $this->assertNull(Audio::file('/a.wav')->bytes);
    }

    public function test_ffmpeg_is_validated_when_the_instance_is_created(): void
    {
        $this->expectException(InvalidUsage::class);
        Whisper::create(ffmpeg: '');
    }

    public function test_an_ffmpeg_path_that_is_not_utf8_is_invalid_options_at_creation(): void
    {
        try {
            Whisper::create(ffmpeg: "/x\xff");
            $this->fail('expected InvalidUsage');
        } catch (InvalidUsage $e) {
            $this->assertSame(ErrorCategory::InvalidOptions, $e->category());
        }
    }

    public function test_a_string_option_that_is_not_utf8_is_invalid_options_never_a_json_exception(): void
    {
        $whisper = Whisper::create(model: '/m.bin');

        foreach (['prompt', 'language'] as $option) {
            try {
                $whisper->transcribe('/a.wav', ...[$option => "caf\xe9"]);
                $this->fail('expected InvalidUsage');
            } catch (InvalidUsage $e) {
                $this->assertSame(ErrorCategory::InvalidOptions, $e->category());
            }
        }
    }
}
