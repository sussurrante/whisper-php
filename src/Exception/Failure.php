<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Exception;

use Sussurrante\Whisper\ErrorCategory;
use Sussurrante\Whisper\ErrorGroup;

/** Builds the exception of a category's group. */
final class Failure
{
    public static function of(ErrorCategory $category, string $message, ?\Throwable $previous = null): WhisperException&\Throwable
    {
        return match ($category->group()) {
            ErrorGroup::Usage => new InvalidUsage($category, $message, $previous),
            ErrorGroup::Audio => new AudioException($category, $message, $previous),
            ErrorGroup::Model => new ModelException($category, $message, $previous),
            ErrorGroup::ModelManagement => new ModelManagementException($category, $message, $previous),
            ErrorGroup::NativeCore => new NativeCoreException($category, $message, $previous),
            ErrorGroup::RunOutcome => new TranscriptionFailed($category, $message, $previous),
        };
    }

    /** A failure envelope's `error` object; a code the spec doesn't know is `internal`. */
    public static function fromWire(mixed $error): WhisperException&\Throwable
    {
        $code = is_array($error) && is_string($error['code'] ?? null) ? $error['code'] : '';
        $message = is_array($error) && is_string($error['message'] ?? null) ? $error['message'] : 'no message';
        $category = ErrorCategory::tryFrom($code);

        return $category === null
            ? self::of(ErrorCategory::Internal, "the Native core returned an unknown error code '$code': $message")
            : self::of($category, $message);
    }
}
