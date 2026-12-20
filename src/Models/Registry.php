<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Models;

use Sussurrante\Whisper\ErrorCategory;
use Sussurrante\Whisper\Exception\Failure;

/**
 * The Model registry embedded in this package (ADR 0003): `resources/registry.json`, a copy that
 * `cargo xtask registry sync` generates from `spec/registry.json`. Never fetched, never extended.
 *
 * @internal
 *
 * @phpstan-type Entry array{id: string, kind: string, family: string, format: string, quantisation: string, multilingual?: bool, source: array{repo: string, revision: string, file: string}, size: int, sha256: string, licence: string}
 */
final class Registry
{
    private static ?self $embedded = null;

    /** @param  array<string, Entry>  $models */
    private function __construct(private readonly string $default, private readonly array $models) {}

    public static function embedded(): self
    {
        if (self::$embedded !== null) {
            return self::$embedded;
        }
        $file = dirname(__DIR__, 2) . '/resources/registry.json';
        $text = @file_get_contents($file);
        if ($text === false) {
            throw Failure::of(ErrorCategory::Internal, "the embedded model registry is missing: $file (run `cargo xtask registry sync`)");
        }
        $data = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        $models = [];
        foreach ($data['models'] as $entry) {
            $models[$entry['id']] = $entry;
        }

        return self::$embedded = new self($data['default'], $models);
    }

    public function default(): string
    {
        return $this->default;
    }

    /** @return array<string, Entry> */
    public function all(): array
    {
        return $this->models;
    }

    /** @return Entry|null */
    public function find(string $id): ?array
    {
        return $this->models[$id] ?? null;
    }

    /** The entry for a Model ID, or `unknown_model` (with a `./<name>` hint when such a file exists). @return Entry */
    public function require(string $id): array
    {
        $entry = $this->find($id);
        if ($entry !== null) {
            return $entry;
        }
        $hint = is_file($id) ? " A file named '$id' exists here: pass './$id' to use it as a custom model." : '';
        throw Failure::of(ErrorCategory::UnknownModel, "'$id' is not a model ID in the registry (a custom model is a path containing '/').$hint");
    }
}
