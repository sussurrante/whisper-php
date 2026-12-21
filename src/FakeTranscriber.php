<?php

declare(strict_types=1);

namespace Sussurrante\Whisper;

use PHPUnit\Framework\AssertionFailedError;
use Sussurrante\Whisper\Exception\Failure;

/**
 * A `Transcriber` for your own tests: no model, no Native core, no audio is read.
 *
 * **What it answers.** Each `transcribe()` takes the next entry of the queue you gave to
 * `queue()`, in order:
 *
 * - a `Transcript` is returned;
 * - a `Throwable` is thrown (to fake a failure, queue the exception the real thing would throw:
 *   `Failure::of(ErrorCategory::Timeout, 'too slow')`);
 * - a `callable(Audio $audio, array $options): Transcript` is called, and its Transcript returned
 *   (a callable may throw too; one that returns anything else is a `LogicException`, a mistake in
 *   the test). `$options` always has the keys `model`, `language`, `prompt`, `threads` and
 *   `timeout`, `null` where the call left one out.
 *
 * With the queue empty it answers a default Transcript: text `''`, language `en`, no segments,
 * `duration_ms` 0. A queued entry is used once.
 *
 * **What it records.** Every `transcribe()` call, the one that threw included, as
 * `['audio' => Audio, 'options' => array]` (`calls()`), and every `preload()` (`preloads()`) and
 * `release()` (`releases()`). A string audio is checked like the real thing: a NUL byte is
 * `invalid_options`. Nothing else is validated (it does not know the registry).
 *
 * **Assertions.** `assertTranscribed(callable(Audio, array): bool)` passes when a recorded call
 * satisfies the predicate; `assertNothingTranscribed()` when there is none. They fail with
 * PHPUnit's `AssertionFailedError` when PHPUnit is loaded, and `\AssertionError` otherwise; this
 * package does not depend on PHPUnit.
 *
 * `models()` and `core()` are not faked in v1 (#19 Q15).
 */
final class FakeTranscriber implements Transcriber
{
    /** @var list<Transcript|\Throwable|callable> */
    private array $queue = [];

    /** @var list<array{audio: Audio, options: array{model: ?string, language: ?string, prompt: ?string, threads: ?int, timeout: ?float}}> */
    private array $calls = [];

    /** @var list<?string> */
    private array $preloads = [];

    private int $releases = 0;

    /** Appends to the queue. @param  Transcript|\Throwable|callable(Audio, array<string, mixed>): Transcript  ...$responses */
    public function queue(Transcript|\Throwable|callable ...$responses): static
    {
        foreach ($responses as $response) {
            $this->queue[] = $response;
        }

        return $this;
    }

    public function transcribe(
        string|Audio $audio,
        ?string $model = null,
        ?string $language = null,
        ?string $prompt = null,
        ?int $threads = null,
        ?float $timeout = null,
    ): Transcript {
        $audio = is_string($audio) ? Audio::file($audio) : $audio;
        $options = ['model' => $model, 'language' => $language, 'prompt' => $prompt, 'threads' => $threads, 'timeout' => $timeout];
        $this->calls[] = ['audio' => $audio, 'options' => $options];

        if ($this->queue === []) {
            return new Transcript('', 'en', null, 0, []);
        }
        $next = array_shift($this->queue);
        if ($next instanceof \Throwable) {
            throw $next;
        }
        if ($next instanceof Transcript) {
            return $next;
        }
        $result = $next($audio, $options);
        if (! $result instanceof Transcript) {
            throw new \LogicException('a FakeTranscriber callable must return a Transcript, it returned ' . get_debug_type($result));
        }

        return $result;
    }

    public function preload(?string $model = null): void
    {
        $this->preloads[] = $model;
    }

    public function release(): void
    {
        $this->releases++;
    }

    /** @return list<array{audio: Audio, options: array{model: ?string, language: ?string, prompt: ?string, threads: ?int, timeout: ?float}}> */
    public function calls(): array
    {
        return $this->calls;
    }

    /** @return list<?string> the model argument of each preload() */
    public function preloads(): array
    {
        return $this->preloads;
    }

    public function releases(): int
    {
        return $this->releases;
    }

    /** @param  callable(Audio, array<string, mixed>): bool  $predicate */
    public function assertTranscribed(callable $predicate): void
    {
        foreach ($this->calls as $call) {
            if ($predicate($call['audio'], $call['options'])) {
                return;
            }
        }
        self::fail('no transcription matched the predicate (' . count($this->calls) . ' recorded)');
    }

    public function assertNothingTranscribed(): void
    {
        if ($this->calls !== []) {
            self::fail(count($this->calls) . ' transcription(s) were recorded, none expected');
        }
    }

    private static function fail(string $message): never
    {
        throw class_exists(AssertionFailedError::class) ? new AssertionFailedError($message) : new \AssertionError($message);
    }
}
