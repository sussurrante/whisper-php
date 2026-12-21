<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Sussurrante\Whisper\ErrorCategory;

/**
 * spec/errors.json marks 8 categories `package-tested`: conformance cannot provoke them, so each
 * package's own suite must. This fails when a category has no test that asserts it (a test that
 * names `ErrorCategory::X` in an assertion, outside this file).
 */
final class PackageTestedCategoriesTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function categories(): array
    {
        $path = __DIR__ . '/../../../spec/errors.json';
        if (! is_file($path)) {
            self::markTestSkipped('spec/errors.json is only present in the monorepo');
        }
        $out = [];
        foreach (json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR)['categories'] as $c) {
            if ($c['test'] === 'package-tested') {
                $out[$c['code']] = [$c['code']];
            }
        }
        self::assertCount(8, $out, 'the spec marks 8 categories package-tested');

        return $out;
    }

    /** @dataProvider categories */
    #[\PHPUnit\Framework\Attributes\DataProvider('categories')]
    public function test_every_package_tested_category_has_a_test_that_asserts_it(string $code): void
    {
        $case = ErrorCategory::from($code)->name;
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__)));
        foreach ($files as $file) {
            if (! str_ends_with((string) $file, 'Test.php') || $file->getFilename() === basename(__FILE__)) {
                continue;
            }
            if (preg_match('~assert\w*\(\s*ErrorCategory::' . $case . '\b~', (string) file_get_contents((string) $file))) {
                $found[] = $file->getFilename();
            }
        }
        $this->assertNotSame([], $found, "no test asserts $code");
    }
}
