<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Console;

use Sussurrante\Whisper\Core\CoreState;
use Sussurrante\Whisper\Exception\WhisperException;
use Sussurrante\Whisper\Whisper;

/**
 * `vendor/bin/sussurrante-whisper`: a thin layer over `$whisper->core()` and `models()` (#19 Q13).
 *
 *   install [--model[=ID]]   fetch, verify and unpack the pinned Native core (and a model)
 *   status                   say whether the core is installed and verified
 *
 * Options: `--cache-root=DIR`, `--mirror=URL`, `--core-dir=DIR`. Exit 0 on success, 1 on a failure
 * (the error category is printed), 2 on a usage error.
 *
 * @internal
 */
final class Cli
{
    private const USAGE = <<<'TXT'
        usage: sussurrante-whisper <command> [options]

        commands:
          install [--model[=ID]]  fetch, verify and unpack the Native core for this host
                                  (--model also downloads a model: the registry default, or ID)
          status                  report whether the Native core is installed and verified

        options:
          --cache-root=DIR   the cache root (default: SUSSURRANTE_WHISPER_CACHE, then the user cache)
          --mirror=URL       where core archives come from (default: SUSSURRANTE_WHISPER_MIRROR, then GitHub)
          --core-dir=DIR     a pre-built core directory to verify (default: SUSSURRANTE_WHISPER_CORE_DIR)

        TXT;

    /**
     * @param  list<string>  $argv
     * @param  resource  $out
     * @param  resource  $err
     */
    public function run(array $argv, $out, $err): int
    {
        array_shift($argv);
        $command = array_shift($argv);
        $options = [];
        foreach ($argv as $arg) {
            if (! preg_match('~^--(cache-root|mirror|core-dir|model)(?:=(.*))?$~s', $arg, $m) || (isset($m[2]) && $m[1] === 'model' && $m[2] === '')) {
                fwrite($err, "unknown option '$arg'\n\n" . self::USAGE);

                return 2;
            }
            if ($m[1] !== 'model' && ! isset($m[2])) {
                fwrite($err, "--{$m[1]} needs a value: --{$m[1]}=...\n");

                return 2;
            }
            $options[$m[1]] = $m[2] ?? true;
        }
        if (! in_array($command, ['install', 'status'], true) || ($command === 'status' && isset($options['model']))) {
            fwrite($command === null || $command === '--help' || $command === 'help' ? $out : $err, self::USAGE);

            return $command === '--help' || $command === 'help' ? 0 : 2;
        }
        $whisper = Whisper::create(
            cacheRoot: is_string($options['cache-root'] ?? null) ? $options['cache-root'] : null,
            coreDir: is_string($options['core-dir'] ?? null) ? $options['core-dir'] : null,
            mirror: is_string($options['mirror'] ?? null) ? $options['mirror'] : null,
        );
        try {
            if ($command === 'status') {
                $status = $whisper->core()->status();
            } else {
                $last = -1;
                $status = $whisper->core()->install(function (int $done, ?int $total) use ($err, &$last) {
                    $percent = $total ? intdiv($done * 100, $total) : 0;
                    if ($percent !== $last && $percent % 10 === 0) {
                        fwrite($err, "downloading the Native core: $percent%\n");
                        $last = $percent;
                    }
                });
                if (isset($options['model'])) {
                    $id = is_string($options['model']) ? $options['model'] : null;
                    $whisper->models()->download($id, null);
                    fwrite($out, 'model ' . ($id ?? '(the registry default)') . " is in the cache\n");
                }
            }
        } catch (WhisperException $e) {
            fwrite($err, "{$e->category()->value}: {$e->getMessage()}\n");

            return 1;
        }
        fwrite($out, "Native core " . ($status->version ?? '(no pin)') . " for " . ($status->target ?? 'this host') . ": {$status->state->value}\n");
        $status->directory === null || fwrite($out, "directory: {$status->directory}\n");
        if ($status->message !== null) {
            fwrite($out, "{$status->error?->value}: {$status->message}\n");
        }

        return $status->state === CoreState::Installed ? 0 : 1;
    }
}
