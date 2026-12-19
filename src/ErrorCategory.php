<?php

declare(strict_types=1);

namespace Sussurrante\Whisper;

/**
 * The specification's 26 error categories. The category is the contract; messages are not.
 * Kept equal to spec/errors.json by a test.
 */
enum ErrorCategory: string
{
    case InvalidOptions = 'invalid_options';
    case UnknownModel = 'unknown_model';
    case AudioUnreadable = 'audio_unreadable';
    case AudioUnsupported = 'audio_unsupported';
    case AudioCorrupt = 'audio_corrupt';
    case DecoderFailed = 'decoder_failed';
    case ModelMissing = 'model_missing';
    case ModelCorrupt = 'model_corrupt';
    case ModelFormatUnsupported = 'model_format_unsupported';
    case ModelLoadFailed = 'model_load_failed';
    case DownloadFailed = 'download_failed';
    case VerificationFailed = 'verification_failed';
    case InsufficientDiskSpace = 'insufficient_disk_space';
    case Offline = 'offline';
    case CacheUnusable = 'cache_unusable';
    case CoreNotInstalled = 'core_not_installed';
    case CoreVerificationFailed = 'core_verification_failed';
    case CoreVersionMismatch = 'core_version_mismatch';
    case PlatformUnsupported = 'platform_unsupported';
    case CpuUnsupported = 'cpu_unsupported';
    case AdapterUnavailable = 'adapter_unavailable';
    case Aborted = 'aborted';
    case Timeout = 'timeout';
    case InferenceFailed = 'inference_failed';
    case CoreCrashed = 'core_crashed';
    case Internal = 'internal';

    public function group(): ErrorGroup
    {
        return match ($this) {
            self::InvalidOptions,
            self::UnknownModel => ErrorGroup::Usage,
            self::AudioUnreadable,
            self::AudioUnsupported,
            self::AudioCorrupt,
            self::DecoderFailed => ErrorGroup::Audio,
            self::ModelMissing,
            self::ModelCorrupt,
            self::ModelFormatUnsupported,
            self::ModelLoadFailed => ErrorGroup::Model,
            self::DownloadFailed,
            self::VerificationFailed,
            self::InsufficientDiskSpace,
            self::Offline,
            self::CacheUnusable => ErrorGroup::ModelManagement,
            self::CoreNotInstalled,
            self::CoreVerificationFailed,
            self::CoreVersionMismatch,
            self::PlatformUnsupported,
            self::CpuUnsupported,
            self::AdapterUnavailable => ErrorGroup::NativeCore,
            self::Aborted,
            self::Timeout,
            self::InferenceFailed,
            self::CoreCrashed,
            self::Internal => ErrorGroup::RunOutcome,
        };
    }
}
