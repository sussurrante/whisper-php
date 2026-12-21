<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Adapter;

use Sussurrante\Whisper\Audio;
use Sussurrante\Whisper\Core\Core;
use Sussurrante\Whisper\Core\VerifiedCli;
use Sussurrante\Whisper\ErrorCategory;
use Sussurrante\Whisper\Exception\Failure;

/**
 * The process adapter: the Native core's CLI executable, run once per transcription (ADR 0002).
 *
 * - **Verification.** `Core::verifiedCli()` before every job: a full hash once per worker, then an
 *   identity check per job (see there); the verified file is what runs (`VerifiedCli`).
 * - **No shell.** `proc_open` with an argument array. stdin is `/dev/null`.
 * - **Environment.** Inherited, unchanged. The CLI needs `PATH` to find an external decoder,
 *   `SUSSURRANTE_WHISPER_HIDE_CPU_FEATURES` is the core's own hook, and the host's OpenMP settings
 *   mean to apply to the process adapter as they do to FFI (ADR 0004). Nothing secret is added.
 * - **Buffer input.** The CLI takes a file path only (no stdin, no buffer flag), so a buffer is
 *   written to a file in a private directory (0700, the file 0600, never named by the caller) that
 *   is removed in a `finally`. Only a PHP fatal error or a SIGKILL of the worker leaves it behind.
 *   The spooling counts against the Timeout.
 * - **Timeout.** A positive Timeout is a hard limit: when it expires the CLI and every process it
 *   started are killed (`ProcessTree`) and the outcome is `timeout`. The remaining time also goes to
 *   the CLI as `timeout_ms`, which the core counts from its own start. A non-positive Timeout is
 *   not a kill: it goes to the CLI, which rejects it as `invalid_options`.
 * - **Output.** stdout and stderr are read together (`stream_select`, so a full stderr pipe never
 *   blocks the CLI). stdout is capped at `MAX_STDOUT` (past it the CLI is killed: `core_crashed`);
 *   of stderr only the last `STDERR_TAIL` bytes are kept, for messages.
 * - **Outcomes.** A success or failure envelope on stdout with the exit status the CLI documents (0
 *   and 1) is the answer. Death by signal, no or unparseable envelope, or an envelope that
 *   contradicts the status is `core_crashed`. Exit 64 (usage: our arguments were wrong) is
 *   `internal`; 126 and 127 with no envelope (the file could not be executed) are `adapter_unavailable`.
 *
 * @internal
 */
final class ProcessAdapter
{
    /** A transcript of many hours is a few MB of JSON; ten times that is not an envelope. */
    public const MAX_STDOUT = 64 * 1024 * 1024;

    public const STDERR_TAIL = 8 * 1024;

    /** @var (callable(): void)|null */
    private static $beforeSpawn = null;

    /** @var array<string, true> the CLIs (path and pinned hash) whose reported version matched */
    private static array $versionChecked = [];

    /** Tests only: runs after a job's verification and before the spawn, to swap a file in the window. */
    public static function beforeSpawn(?callable $hook): void
    {
        self::$beforeSpawn = $hook;
    }

    public function __construct(private readonly Core $core, private readonly int $maxStdout = self::MAX_STDOUT) {}

    public static function usable(): bool
    {
        return function_exists('proc_open');
    }

    public static function unusableReason(): string
    {
        return 'the process adapter needs proc_open, which is disabled in this PHP (`disable_functions`)';
    }

    /**
     * Runs one transcription. `$run` holds the run parameters but the Timeout: `$totalMs` is the
     * Timeout in milliseconds as the caller gave it (null: none) and `$startedNs` when the call
     * began (`hrtime(true)`), so everything done here before the CLI starts is counted.
     *
     * @param  array<string, mixed>  $run
     * @return array<string, mixed> the envelope
     */
    public function transcribe(string $model, Audio $audio, string $optionsJson, array $run, ?int $totalMs, int $startedNs): array
    {
        if (! self::usable()) {
            throw Failure::of(ErrorCategory::AdapterUnavailable, self::unusableReason());
        }
        $spool = null;
        try {
            $cli = $this->cli();
            if ($audio->bytes !== null) {
                $spool = self::spool($audio->bytes);
            }
            $file = $spool ?? (string) $audio->path;
            $deadlineNs = null;
            if ($totalMs !== null) {
                $remaining = $totalMs >= 1 ? $totalMs - intdiv(hrtime(true) - $startedNs, 1_000_000) : $totalMs;
                if ($totalMs >= 1 && $remaining < 1) {
                    throw Failure::of(ErrorCategory::Timeout, 'the timeout elapsed before the transcription started');
                }
                $run['timeout_ms'] = $remaining;
                $deadlineNs = $totalMs >= 1 ? hrtime(true) + $remaining * 1_000_000 : null;
            }
            $runJson = $run === [] ? '{}' : json_encode($run, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            self::$beforeSpawn === null || (self::$beforeSpawn)();

            return $this->envelope($this->run($cli, ['transcribe', '--model', $model, '--options', $optionsJson, '--run', $runJson, $file], $deadlineNs));
        } finally {
            $spool === null || self::unspool($spool);
        }
    }

    /** Verifies the CLI and its version now (a job does it anyway): `preload()` and `Whisper::adapter()`. */
    public function check(): void
    {
        self::usable() || throw Failure::of(ErrorCategory::AdapterUnavailable, self::unusableReason());
        $this->cli();
    }

    /** The verified CLI; once per worker its reported version is compared with the pin's. */
    private function cli(): VerifiedCli
    {
        $cli = $this->core->verifiedCli();
        $key = $cli->path . '|' . $cli->sha256;
        if (! isset(self::$versionChecked[$key])) {
            $result = $this->run($cli, ['info'], hrtime(true) + 30_000_000_000);
            $info = json_decode($result['stdout'], true);
            $reported = is_array($info) && is_string($info['core_version'] ?? null) ? $info['core_version'] : null;
            if ($result['exit'] !== 0 || $reported === null) {
                $this->fail($result, 'the CLI did not answer `info`');
            }
            $pinned = $this->core->pinnedVersion();
            if ($reported !== $pinned) {
                throw Failure::of(ErrorCategory::CoreVersionMismatch, "the Native core's CLI reports version $reported but this package pins $pinned: run `vendor/bin/sussurrante-whisper install` to install the pinned core");
            }
            self::$versionChecked[$key] = true;
        }

        return $cli;
    }

    /**
     * @param  array{stdout: string, stderr: string, exit: ?int, signal: ?int, timedOut: bool, overflow: bool}  $result
     * @return array<string, mixed>
     */
    private function envelope(array $result): array
    {
        if ($result['timedOut']) {
            throw Failure::of(ErrorCategory::Timeout, 'the Timeout expired: the CLI and the processes it started were killed');
        }
        $envelope = json_decode(trim($result['stdout']), true);
        $hasEnvelope = ! $result['overflow'] && $result['signal'] === null && is_array($envelope) && is_bool($envelope['ok'] ?? null);
        if (! $hasEnvelope) {
            $this->fail($result, 'the CLI gave no envelope');
        }
        $ok = $envelope['ok'];
        if ($result['exit'] !== ($ok ? 0 : 1) || ($ok && ! is_array($envelope['result'] ?? null))) {
            $this->fail($result, 'the CLI gave an envelope that contradicts its exit status');
        }

        return $envelope;
    }

    /**
     * @param  array{stdout: string, stderr: string, exit: ?int, signal: ?int, timedOut: bool, overflow: bool}  $result
     */
    private function fail(array $result, string $what): never
    {
        $tail = trim($result['stderr']);
        $tail = $tail === '' ? '' : ' (stderr ends: ' . substr(str_replace("\n", ' | ', $tail), -400) . ')';
        if ($result['overflow']) {
            throw Failure::of(ErrorCategory::CoreCrashed, "the CLI wrote more than {$this->maxStdout} bytes to stdout and was killed$tail");
        }
        if ($result['signal'] !== null) {
            throw Failure::of(ErrorCategory::CoreCrashed, "the Native core's CLI died from signal {$result['signal']}$tail");
        }
        $exit = $result['exit'];
        if (in_array($exit, [126, 127], true) && trim($result['stdout']) === '') {
            throw Failure::of(ErrorCategory::AdapterUnavailable, "the Native core's CLI could not be executed (exit $exit)$tail");
        }
        if ($exit === 64 && trim($result['stdout']) === '') {
            throw Failure::of(ErrorCategory::Internal, "the CLI rejected the adapter's arguments (exit 64)$tail");
        }

        throw Failure::of(ErrorCategory::CoreCrashed, "$what: it exited with status " . ($exit ?? 'unknown') . $tail);
    }

    /**
     * One CLI exec. Returns when the process has ended, the deadline passed (it is killed) or stdout
     * went over the cap (it is killed).
     *
     * @param  list<string>  $args
     * @return array{stdout: string, stderr: string, exit: ?int, signal: ?int, timedOut: bool, overflow: bool}
     */
    private function run(VerifiedCli $cli, array $args, ?int $deadlineNs): array
    {
        $spec = [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $descriptor = $cli->descriptor();
        if ($descriptor !== null) {
            $spec[VerifiedCli::DESCRIPTOR] = $descriptor;
        }
        $proc = @proc_open([$cli->execPath(), ...$args], $spec, $pipes);
        if (! is_resource($proc)) {
            throw Failure::of(ErrorCategory::AdapterUnavailable, "the Native core's CLI could not be started: proc_open failed on {$cli->path}");
        }
        $pid = (int) (proc_get_status($proc)['pid'] ?? 0);
        $open = [1 => $pipes[1], 2 => $pipes[2]];
        foreach ($open as $pipe) {
            stream_set_blocking($pipe, false);
        }
        $stdout = '';
        $stderr = '';
        $exit = null;
        $signal = null;
        $timedOut = false;
        $overflow = false;
        $take = function (int $which, string $chunk) use (&$stdout, &$stderr, &$overflow): void {
            if ($which === 1) {
                $stdout .= $chunk;
                $overflow = $overflow || strlen($stdout) > $this->maxStdout;
            } else {
                $stderr = substr($stderr . $chunk, -self::STDERR_TAIL);
            }
        };
        try {
            while (true) {
                $status = proc_get_status($proc);
                if (! $status['running']) {
                    $signal = $status['signaled'] ? (int) $status['termsig'] : null;
                    $exit = $status['signaled'] ? null : (int) $status['exitcode'];
                    // What the CLI wrote before it ended is in the pipes; a grandchild that still holds one open must not hold us.
                    foreach ($open as $which => $pipe) {
                        while (($chunk = fread($pipe, 65536)) !== false && $chunk !== '' && ! $overflow) {
                            $take($which, $chunk);
                        }
                    }
                    break;
                }
                if ($overflow) {
                    ProcessTree::kill($pid);
                    break;
                }
                $now = hrtime(true);
                if ($deadlineNs !== null && $now >= $deadlineNs) {
                    $timedOut = true;
                    ProcessTree::kill($pid);
                    break;
                }
                $waitUs = 100_000;
                $deadlineNs === null || $waitUs = max(0, min($waitUs, intdiv($deadlineNs - $now, 1000)));
                if ($open === []) {
                    usleep(min($waitUs, 5000));

                    continue;
                }
                $read = array_values($open);
                $write = $except = null;
                if (@stream_select($read, $write, $except, 0, $waitUs) === false) {
                    continue;
                }
                foreach ($open as $which => $pipe) {
                    if (! in_array($pipe, $read, true)) {
                        continue;
                    }
                    $chunk = fread($pipe, 65536);
                    if ($chunk === false || ($chunk === '' && feof($pipe))) {
                        fclose($pipe);
                        unset($open[$which]);
                    } elseif ($chunk !== '') {
                        $take($which, $chunk);
                    }
                }
            }
        } finally {
            foreach ($open as $pipe) {
                is_resource($pipe) && fclose($pipe);
            }
            // A closed child's status was read above (proc_close would answer -1 for it).
            proc_close($proc);
        }

        return ['stdout' => $stdout, 'stderr' => $stderr, 'exit' => $exit, 'signal' => $signal, 'timedOut' => $timedOut, 'overflow' => $overflow];
    }

    /** Writes the buffer to a new file in a new private directory; returns the file's path. */
    private static function spool(string $bytes): string
    {
        $mask = umask(0077);
        $dir = rtrim(sys_get_temp_dir(), '/') . '/sussurrante-whisper-' . bin2hex(random_bytes(8));
        try {
            if (! @mkdir($dir, 0700)) {
                throw Failure::of(ErrorCategory::Internal, "cannot create $dir to hand the audio buffer to the CLI");
            }
            $file = "$dir/audio";
            $handle = @fopen($file, 'xb');
            if ($handle === false || fwrite($handle, $bytes) !== strlen($bytes) || ! fclose($handle)) {
                self::unspool($file);

                throw Failure::of(ErrorCategory::Internal, "cannot write the audio buffer to $file (disk full?)");
            }
        } finally {
            umask($mask);
        }

        return $file;
    }

    private static function unspool(string $file): void
    {
        @unlink($file);
        @rmdir(dirname($file));
    }
}
