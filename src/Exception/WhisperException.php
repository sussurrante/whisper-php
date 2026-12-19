<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Exception;

use Sussurrante\Whisper\ErrorCategory;

/** Every exception the SDK throws on purpose. The category is the contract, the message is not. */
interface WhisperException extends \Throwable
{
    public function category(): ErrorCategory;
}
