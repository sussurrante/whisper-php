<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Exception;

use Sussurrante\Whisper\ErrorCategory;

final class ModelManagementException extends \RuntimeException implements WhisperException
{
    public function __construct(private readonly ErrorCategory $category, string $message = '', ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public function category(): ErrorCategory
    {
        return $this->category;
    }
}
