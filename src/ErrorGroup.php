<?php

declare(strict_types=1);

namespace Sussurrante\Whisper;

/** The specification's six groups of error categories (spec/errors.json). */
enum ErrorGroup: string
{
    case Usage = 'usage';
    case Audio = 'audio';
    case Model = 'model';
    case ModelManagement = 'model_management';
    case NativeCore = 'native_core';
    case RunOutcome = 'run_outcome';
}
