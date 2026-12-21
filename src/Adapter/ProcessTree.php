<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Adapter;

/**
 * Ends a process and everything it started. PHP's `proc_open` cannot put the child in a group of
 * its own (no `setsid`, no `setpgid`: upstream.md), so `kill(-pid)` is not available and the
 * tree is found by walking parent pids: freeze every member (SIGSTOP, so none forks on while it is
 * counted), repeat until no new member appears (at most 5 rounds), then SIGKILL all of them. Limits,
 * also in ADR 0002: a pid can be reused between the walk and the signal, and a process can fork
 * between a round and its freeze. A process that was
 * started and then left the tree (a daemon whose parent died first) is out of reach; the CLI's
 * external decoder is in its own group and reads a pipe the CLI owned, so it ends on EPIPE.
 *
 * @internal
 */
final class ProcessTree
{
    private static bool $withoutPosix = false;

    /** Tests only: take the `kill` binary route that a PHP without ext-posix takes. */
    public static function withoutPosix(bool $without): void
    {
        self::$withoutPosix = $without;
    }

    /**
     * Best effort, and never throws: a PHP with `scandir` or `posix_kill` disabled, or no `kill`
     * binary, kills less of the tree, and the caller ends the root itself with `proc_terminate`.
     */
    public static function kill(int $root): void
    {
        try {
            self::killTree($root);
        } catch (\Throwable) {
        }
    }

    private static function killTree(int $root): void
    {
        $members = [$root];
        for ($round = 0; $round < 5; $round++) {
            $tree = array_values(array_unique([$root, ...self::descendants($root)]));
            $new = array_diff($tree, $members);
            $members = array_values(array_unique([...$members, ...$tree]));
            foreach ($tree as $pid) {
                self::signal($pid, 'STOP');
            }
            if ($new === [] && $round > 0) {
                break;
            }
        }
        foreach ($members as $pid) {
            self::signal($pid, 'KILL');
        }
        self::awaitGone($members);
    }

    /**
     * SIGKILL is delivered at once but the process is gone a moment later; a caller that checks right
     * after `kill()` returns should find it gone. Linux only (a zombie, which its reaper has yet to
     * collect, counts as gone); elsewhere there is nothing cheap to ask, and this returns.
     *
     * @param  list<int>  $pids
     */
    private static function awaitGone(array $pids): void
    {
        if (! is_dir('/proc/self')) {
            return;
        }
        for ($try = 0; $try < 200; $try++) {
            $alive = array_filter($pids, function (int $pid): bool {
                $stat = @file_get_contents("/proc/$pid/stat");

                return $stat !== false && ! str_contains($stat, ') Z') && ! str_contains($stat, ') X');
            });
            if ($alive === []) {
                return;
            }
            usleep(5000);
        }
    }

    /** @return list<int> every descendant of `$root`, children first */
    public static function descendants(int $root): array
    {
        $parents = self::parents();
        $found = [];
        $queue = [$root];
        while ($queue !== []) {
            $pid = array_shift($queue);
            foreach ($parents as $child => $parent) {
                if ($parent === $pid && ! in_array($child, $found, true) && $child !== $root) {
                    $found[] = $child;
                    $queue[] = $child;
                }
            }
        }

        return $found;
    }

    /** @return array<int, int> pid => parent pid, for every process we can see */
    private static function parents(): array
    {
        $map = [];
        if (is_dir('/proc/self')) {
            foreach (scandir('/proc') ?: [] as $entry) {
                if (preg_match('~^\d+$~', $entry) !== 1) {
                    continue;
                }
                $stat = @file_get_contents("/proc/$entry/stat");
                // "pid (comm) S ppid ...": comm may hold spaces and parentheses, so cut at the last ')'.
                if ($stat !== false && ($end = strrpos($stat, ')')) !== false && preg_match('~^\s\S\s(\d+)~', substr($stat, $end + 1), $m)) {
                    $map[(int) $entry] = (int) $m[1];
                }
            }

            return $map;
        }
        $ps = self::capture(['ps', '-A', '-o', 'pid=,ppid=']);
        foreach (explode("\n", $ps) as $line) {
            if (preg_match('~^\s*(\d+)\s+(\d+)\s*$~', $line, $m)) {
                $map[(int) $m[1]] = (int) $m[2];
            }
        }

        return $map;
    }

    private static function signal(int $pid, string $name): void
    {
        if (! self::$withoutPosix && function_exists('posix_kill')) {
            $numbers = ['KILL' => 9, 'STOP' => PHP_OS_FAMILY === 'Darwin' ? 17 : 19];
            @posix_kill($pid, $numbers[$name]);

            return;
        }
        foreach (['/bin/kill', '/usr/bin/kill'] as $kill) {
            if (is_executable($kill)) {
                self::capture([$kill, "-$name", (string) $pid]);

                return;
            }
        }
    }

    /** @param  list<string>  $command */
    private static function capture(array $command): string
    {
        if (! function_exists('proc_open')) {
            return '';
        }
        $proc = @proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (! is_resource($proc)) {
            return '';
        }
        $out = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($proc);

        return $out;
    }
}
