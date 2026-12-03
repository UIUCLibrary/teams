<?php
/**
 * Reports test coverage of the lines a change adds or modifies.
 *
 * Usage (inside the Omeka container, from the Omeka root):
 *     php modules/Teams/bin/diff-coverage.php <clover.xml> <diff.patch> [min-percent]
 *
 * The patch must be a unified diff with zero context (git diff -U0), as
 * bin/coverage --diff produces. Only lines the clover report marks as
 * executable count; files outside the coverage scope (templates, tests,
 * config) are listed as not measured. Code that runs before the suite
 * starts recording (Module::install(), run once by test/bootstrap.php) is
 * reported as uncovered even when tests assert its effects. Exits 1 if a
 * minimum percentage is given and diff coverage falls below it.
 */
const MODULE_PREFIX = '/var/www/omeka-s/modules/Teams/';

[$script, $cloverPath, $patchPath] = $argv + [null, null, null];
$minPercent = isset($argv[3]) ? (float) $argv[3] : null;
if (!$cloverPath || !$patchPath) {
    fwrite(STDERR, "Usage: php diff-coverage.php <clover.xml> <diff.patch> [min-percent]\n");
    exit(2);
}

// Executable lines per repository-relative path: line number => hit count.
$executable = [];
$clover = simplexml_load_file($cloverPath);
foreach ($clover->xpath('//file') as $file) {
    $path = (string) $file['name'];
    if (strpos($path, MODULE_PREFIX) === 0) {
        $path = substr($path, strlen(MODULE_PREFIX));
    }
    foreach ($file->line as $line) {
        if ((string) $line['type'] === 'stmt') {
            $executable[$path][(int) $line['num']] = (int) $line['count'];
        }
    }
}

// Added or modified lines per path, from a -U0 unified diff.
$changed = [];
$current = null;
$newLine = 0;
foreach (file($patchPath, FILE_IGNORE_NEW_LINES) as $row) {
    if (strpos($row, '+++ ') === 0) {
        $target = substr($row, 4);
        $current = $target === '/dev/null' ? null : preg_replace('~^b/~', '', $target);
    } elseif (preg_match('~^@@ -\d+(?:,\d+)? \+(\d+)(?:,\d+)? @@~', $row, $match)) {
        $newLine = (int) $match[1];
    } elseif ($current !== null && strpos($row, '+') === 0) {
        $changed[$current][] = $newLine++;
    }
}

$totalExecutable = 0;
$totalCovered = 0;
$notMeasured = [];
ksort($changed);
echo "Diff coverage (changed executable lines exercised by the test suite)\n\n";
foreach ($changed as $path => $lines) {
    if (!isset($executable[$path])) {
        $notMeasured[] = $path;
        continue;
    }
    $fileExecutable = array_values(array_filter($lines, fn ($n) => isset($executable[$path][$n])));
    if (!$fileExecutable) {
        continue;
    }
    $uncovered = array_values(array_filter($fileExecutable, fn ($n) => $executable[$path][$n] === 0));
    $covered = count($fileExecutable) - count($uncovered);
    $totalExecutable += count($fileExecutable);
    $totalCovered += $covered;
    printf("  %-60s %3d/%-3d %s\n", $path, $covered, count($fileExecutable),
        $uncovered ? 'uncovered: ' . implode(', ', $uncovered) : '');
}
if ($notMeasured) {
    echo "\nChanged but not measured (outside coverage scope, e.g. templates, tests):\n";
    foreach ($notMeasured as $path) {
        echo "  $path\n";
    }
}
$percent = $totalExecutable ? 100 * $totalCovered / $totalExecutable : 100.0;
printf("\nTotal: %d/%d changed executable lines covered (%.1f%%)\n", $totalCovered, $totalExecutable, $percent);

if ($minPercent !== null && $percent < $minPercent) {
    printf("FAIL: diff coverage %.1f%% is below the required %.1f%%\n", $percent, $minPercent);
    exit(1);
}
