<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Tests\Support;

/** A throwaway cache root for one test. */
trait TempCache
{
    private string $cache = '';

    protected function setUp(): void
    {
        $this->cache = sys_get_temp_dir() . '/whisper-cache-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        self::remove($this->cache);
    }

    private static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }
        foreach (is_dir($path) ? (scandir($path) ?: []) : [] as $e) {
            if ($e !== '.' && $e !== '..') {
                self::remove("$path/$e");
            }
        }
        @rmdir($path);
    }

    /** @return list<string> every file under the cache, relative, sorted */
    private function files(): array
    {
        $out = [];
        $it = is_dir($this->cache) ? new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->cache, \FilesystemIterator::SKIP_DOTS)) : [];
        foreach ($it as $f) {
            $out[] = substr($f->getPathname(), strlen($this->cache) + 1);
        }
        sort($out);

        return $out;
    }
}
