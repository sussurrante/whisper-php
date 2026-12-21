<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Sussurrante\Whisper\Config;
use Sussurrante\Whisper\ErrorCategory;
use Sussurrante\Whisper\Exception\InvalidUsage;
use Sussurrante\Whisper\Whisper;

final class ConfigTest extends TestCase
{
    public function test_every_field_is_optional_and_defaults_to_the_creation_defaults(): void
    {
        $c = new Config();

        $this->assertSame('auto', $c->adapter);
        foreach (['model', 'threads', 'timeout', 'cacheRoot', 'coreDir', 'ffmpeg', 'logger', 'mirror', 'hfEndpoint', 'hfToken', 'offline'] as $field) {
            $this->assertNull($c->$field, $field);
        }
    }

    public function test_it_has_exactly_the_parameters_of_create(): void
    {
        $config = array_map(fn(\ReflectionParameter $p) => $p->getName(), (new \ReflectionMethod(Config::class, '__construct'))->getParameters());
        $create = array_map(fn(\ReflectionParameter $p) => $p->getName(), (new \ReflectionMethod(Whisper::class, 'create'))->getParameters());

        $this->assertSame($create, $config);
        // #19 Q25: the Laravel provider passes these explicitly so they survive config:cache.
        foreach (['mirror', 'hfEndpoint', 'hfToken', 'offline'] as $field) {
            $this->assertContains($field, $config);
        }
    }

    public function test_whisper_is_made_from_a_config_with_the_same_validation_as_create(): void
    {
        $whisper = Whisper::fromConfig(new Config(adapter: 'process', offline: true, hfToken: 'x'));
        $this->assertInstanceOf(Whisper::class, $whisper);

        try {
            Whisper::fromConfig(new Config(adapter: 'carrier-pigeon'));
            $this->fail('expected InvalidUsage');
        } catch (InvalidUsage $e) {
            $this->assertSame(ErrorCategory::InvalidOptions, $e->category());
        }
    }

    public function test_a_config_value_reaches_the_sdk(): void
    {
        $dir = sys_get_temp_dir() . '/whisper-config-' . bin2hex(random_bytes(4));
        $whisper = Whisper::fromConfig(new Config(cacheRoot: $dir));

        $this->assertSame($dir, $whisper->models()->cacheRoot());
    }
}
