<?php

/**
 * Proves that the two adapters give identical results (#44): compares the JSONL of
 * `cargo xtask conformance php` (FFI) and `cargo xtask conformance php --adapter process`
 * case for case, with the same cases and nothing else different.
 *
 *   php adapters_agree.php target/conformance/php.jsonl target/conformance/php-process.jsonl [--cases <dir>]
 *
 * Per case it compares the skip kind (`environment` or `not_applicable`), or `ok` with the whole
 * `result` (the Transcript, byte for byte as canonical JSON) and the `diag` without what is
 * run-dependent by definition (the timings: every `*_ms` key, `load_ms` included), or the error
 * category (not its message). The `adapter` field must differ (it is how the two files are told
 * apart), and a success's own `diag.adapter` must say the adapter its file claims (so a run that
 * quietly used the other one fails). A case whose own `requires` names an `adapter:*` tag may be
 * an environment skip under the other adapter: that is the tag working, not a difference (the
 * cases come from `--cases`, default spec/conformance/cases). Exit 1 on any difference,
 * a case in one file only, or a duplicate.
 */

declare(strict_types=1);

$args = array_slice($argv, 1);
$casesDir = dirname(__DIR__, 3) . '/spec/conformance/cases';
if (($at = array_search('--cases', $args, true)) !== false) {
    $casesDir = $args[$at + 1] ?? '';
    array_splice($args, $at, 2);
}
if (count($args) !== 2) {
    fwrite(STDERR, "usage: adapters_agree.php <ffi.jsonl> <process.jsonl> [--cases <dir>]\n");
    exit(2);
}

/** @return array<string, list<string>> case id => its `requires` */
function requirements(string $dir): array
{
    $requires = [];
    foreach (is_dir($dir) ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) : [] as $file) {
        if ($file->getExtension() === 'json' && is_array($case = json_decode((string) file_get_contents($file->getPathname()), true)) && isset($case['id'])) {
            $requires[$case['id']] = $case['requires'] ?? [];
        }
    }

    return $requires;
}
$requires = requirements($casesDir);

/** @return array{array<string, array<string, mixed>>, string} cases by id, and the adapter the file says */
function load(string $path): array
{
    $text = @file_get_contents($path) ?: throw new RuntimeException("cannot read $path");
    $cases = [];
    $adapters = [];
    foreach (explode("\n", trim($text)) as $n => $line) {
        $row = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        $id = $row['case'] ?? throw new RuntimeException("$path:" . ($n + 1) . ' has no case');
        isset($cases[$id]) && throw new RuntimeException("$path: case $id twice");
        $cases[$id] = $row;
        $adapters[$row['adapter'] ?? '?'] = true;
    }
    count($adapters) === 1 || throw new RuntimeException("$path mixes adapters: " . implode(',', array_keys($adapters)));

    return [$cases, (string) array_key_first($adapters)];
}

/** What a line means, without what varies from run to run. */
function outcome(array $row): string
{
    if (isset($row['skipped'])) {
        return 'skip:' . $row['skipped'];
    }
    $envelope = $row['envelope'];
    if (($envelope['ok'] ?? false) === true) {
        // The adapter's name was checked above; the timings are what differs by nature.
        $diag = is_array($envelope['diag'] ?? null) ? array_filter($envelope['diag'], fn($v, $k) => $k !== 'adapter' && ! str_ends_with((string) $k, '_ms'), ARRAY_FILTER_USE_BOTH) : null;
        $diag === null || ksort($diag);

        return 'ok:' . json_encode([$envelope['result'], $diag], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    return 'error:' . ($envelope['error']['code'] ?? '?');
}

[$a, $nameA] = load($args[0]);
[$b, $nameB] = load($args[1]);
$nameA !== $nameB || throw new RuntimeException("both files are the '$nameA' adapter");

$differences = [];
$tolerated = 0;
// The `adapter` field of a line is only what the driver was told. A transcript's own Diagnostics say
// which adapter ran: the core writes `ffi` or `process` into them (the CLI itself, for the process one).
foreach ([$nameA => $a, $nameB => $b] as $name => $cases) {
    foreach ($cases as $id => $row) {
        $ran = $row['envelope']['diag']['adapter'] ?? null;
        if (($row['envelope']['ok'] ?? false) === true && is_array($row['envelope']['diag'] ?? null) && $ran !== $name) {
            $differences[] = "$id: the $name run's own diag says it ran through " . json_encode($ran);
        }
    }
}
foreach (array_unique([...array_keys($a), ...array_keys($b)]) as $id) {
    if (! isset($a[$id]) || ! isset($b[$id])) {
        $differences[] = "$id: only in the " . (isset($a[$id]) ? $nameA : $nameB) . ' run';

        continue;
    }
    [$x, $y] = [outcome($a[$id]), outcome($b[$id])];
    $tagged = array_filter($requires[$id] ?? [], fn($t) => str_starts_with((string) $t, 'adapter:')) !== [];
    if ($tagged && (isset($a[$id]['skipped']) xor isset($b[$id]['skipped'])) && ($a[$id]['skipped'] ?? $b[$id]['skipped']) === 'environment') {
        $tolerated++;

        continue;
    }
    if ($x !== $y) {
        $differences[] = "$id:\n    $nameA: " . substr($x, 0, 300) . "\n    $nameB: " . substr($y, 0, 300);
    }
}

$tally = function (array $cases): string {
    $count = ['ok' => 0, 'error' => 0, 'skip:environment' => 0, 'skip:not_applicable' => 0];
    foreach ($cases as $row) {
        $count[explode(':', outcome($row), 3)[0] === 'skip' ? 'skip:' . $row['skipped'] : explode(':', outcome($row))[0]]++;
    }

    return sprintf('%d ok, %d error, %d environment skips, %d not applicable', ...array_values($count));
};
printf("%-8s %3d cases: %s\n%-8s %3d cases: %s\n", $nameA, count($a), $tally($a), $nameB, count($b), $tally($b));
if ($differences !== []) {
    echo count($differences), " difference(s):\n  ", implode("\n  ", $differences), "\n";
    exit(1);
}
echo 'the two runs agree on all ', count($a), ' cases (timings and messages are not compared', $tolerated > 0 ? "; $tolerated skipped by an adapter tag" : '', ")\n";
