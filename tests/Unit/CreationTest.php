<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Sussurrante\Whisper\ErrorCategory;
use Sussurrante\Whisper\Exception\InvalidUsage;
use Sussurrante\Whisper\Exception\NativeCoreException;
use Sussurrante\Whisper\Whisper;

final class CreationTest extends TestCase
{
    public function test_a_missing_native_core_is_core_not_installed_and_names_the_directory(): void
    {
        $whisper = Whisper::create(adapter: 'ffi', model: '/m.bin', coreDir: '/nonexistent/core');

        try {
            $whisper->preload();
            $this->fail('expected NativeCoreException');
        } catch (NativeCoreException $e) {
            $this->assertSame(ErrorCategory::CoreNotInstalled, $e->category());
            $this->assertStringContainsString('/nonexistent/core', $e->getMessage());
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
}
