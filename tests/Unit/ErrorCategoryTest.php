<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Sussurrante\Whisper\ErrorCategory;
use Sussurrante\Whisper\ErrorGroup;

final class ErrorCategoryTest extends TestCase
{
    /** @return array{groups: list<array{id: string}>, categories: list<array{code: string, group: string}>} */
    private static function spec(): array
    {
        $path = __DIR__ . '/../../../spec/errors.json';
        if (! is_file($path)) {
            self::markTestSkipped('spec/errors.json is only present in the monorepo');
        }

        return json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_the_enum_has_exactly_the_specs_categories_in_the_specs_groups(): void
    {
        $expected = [];
        foreach (self::spec()['categories'] as $c) {
            $expected[$c['code']] = $c['group'];
        }
        $actual = [];
        foreach (ErrorCategory::cases() as $case) {
            $actual[$case->value] = $case->group()->value;
        }

        $this->assertSame($expected, $actual);
    }

    public function test_the_groups_match_the_specs_groups(): void
    {
        $expected = array_column(self::spec()['groups'], 'id');
        $actual = array_map(fn(ErrorGroup $g) => $g->value, ErrorGroup::cases());

        $this->assertSame($expected, $actual);
    }

    public function test_an_unknown_code_is_not_a_category(): void
    {
        $this->assertNull(ErrorCategory::tryFrom('version_mismatch'));
    }
}
