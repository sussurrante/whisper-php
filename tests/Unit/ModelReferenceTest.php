<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Sussurrante\Whisper\ErrorCategory;
use Sussurrante\Whisper\Exception\InvalidUsage;
use Sussurrante\Whisper\Exception\ModelException;
use Sussurrante\Whisper\Exception\WhisperException;
use Sussurrante\Whisper\Tests\Support\TempCache;
use Sussurrante\Whisper\Whisper;

/**
 * A model reference containing '/' is a custom model path; anything else must be a Model ID
 * (#14). Loading checks existence and size only and never downloads. These all fail before the
 * Native core is touched, so no core is needed (the last one reaches the core's own check, which needs only a pin).
 */
final class ModelReferenceTest extends TestCase
{
    use TempCache;

    private function category(callable $call): ErrorCategory
    {
        try {
            $call();
        } catch (WhisperException $e) {
            return $e->category();
        }
        $this->fail('expected a WhisperException');
    }

    public function test_a_model_id_that_is_not_cached_is_model_missing_and_names_the_download_command(): void
    {
        $whisper = Whisper::create(cacheRoot: $this->cache);
        try {
            $whisper->preload('tiny');
            $this->fail('expected model_missing');
        } catch (ModelException $e) {
            $this->assertSame(ErrorCategory::ModelMissing, $e->category());
            $this->assertStringContainsString("models()->download('tiny')", $e->getMessage());
        }
        $this->assertSame([], $this->files(), 'loading never downloads, and never creates the cache');
    }

    public function test_no_model_means_the_registrys_default(): void
    {
        $whisper = Whisper::create(cacheRoot: $this->cache);
        try {
            $whisper->preload();
            $this->fail('expected model_missing');
        } catch (ModelException $e) {
            $this->assertSame(ErrorCategory::ModelMissing, $e->category());
            $this->assertStringContainsString("'base'", $e->getMessage());
        }
    }

    public function test_an_unknown_id_is_unknown_model_and_never_falls_back_to_a_path(): void
    {
        $whisper = Whisper::create(cacheRoot: $this->cache);
        $this->assertSame(ErrorCategory::UnknownModel, $this->category(fn() => $whisper->preload('base-q9')));
    }

    public function test_the_unknown_id_error_suggests_dot_slash_when_such_a_file_exists(): void
    {
        $dir = $this->cache . '-cwd';
        mkdir($dir);
        file_put_contents("$dir/mine.bin", 'x');
        $previous = getcwd();
        chdir($dir);
        try {
            Whisper::create(cacheRoot: $this->cache)->preload('mine.bin');
            $this->fail('expected unknown_model');
        } catch (InvalidUsage $e) {
            $this->assertSame(ErrorCategory::UnknownModel, $e->category());
            $this->assertStringContainsString('./mine.bin', $e->getMessage());
        } finally {
            chdir($previous);
            unlink("$dir/mine.bin");
            rmdir($dir);
        }
    }

    public function test_a_cached_file_of_the_wrong_size_is_model_corrupt(): void
    {
        $registry = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/registry.json'), true);
        $tiny = array_values(array_filter($registry['models'], fn($m) => $m['id'] === 'tiny'))[0];
        mkdir("{$this->cache}/models/tiny", 0777, true);
        file_put_contents("{$this->cache}/models/tiny/{$tiny['sha256']}.bin", 'truncated');

        $this->assertSame(ErrorCategory::ModelCorrupt, $this->category(fn() => Whisper::create(cacheRoot: $this->cache)->preload('tiny')));
    }

    public function test_a_vad_model_is_not_a_transcription_model(): void
    {
        $this->assertSame(ErrorCategory::InvalidOptions, $this->category(fn() => Whisper::create(cacheRoot: $this->cache)->preload('silero-v6.2.0')));
    }

    public function test_a_reference_with_a_slash_is_a_custom_model_path_even_when_it_looks_like_an_id(): void
    {
        // './base' reaches the Native core as a path (which fails there, not as unknown_model).
        $release = new \Sussurrante\Whisper\Tests\Support\CoreRelease();
        putenv(\Sussurrante\Whisper\Core\Pin::ENV . '=' . $release->pin);
        try {
            $category = $this->category(fn() => Whisper::create(model: './base', coreDir: '/nonexistent/core')->preload());
        } finally {
            putenv(\Sussurrante\Whisper\Core\Pin::ENV);
            $release->remove();
        }
        $this->assertSame(ErrorCategory::CoreNotInstalled, $category);
    }
}
