<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

// Read only. Ranges represent elapsed minutes of sequential lots.
function estimate(string $path, array $register): array
{
    $lots = json_decode(file_get_contents($path), false, 32, JSON_THROW_ON_ERROR);
    if (!is_array($lots) || !$lots) {
        throw new InvalidArgumentException('Expected an array of lots.');
    }
    $min = $max = 0;
    $names = $added = [];
    foreach ($lots as $lot) {
        if (!is_string($lot->name ?? null) || trim($lot->name) === '' || isset($names[$lot->name])
            || !is_array($lot->minutes ?? null) || count($lot->minutes) !== 2
            || !is_int($lot->minutes[0]) || !is_int($lot->minutes[1])
            || $lot->minutes[0] < 0 || $lot->minutes[1] < $lot->minutes[0]
            || !is_array($lot->outcomes ?? null)) {
            throw new InvalidArgumentException('Check lot name, minute range and outcomes.');
        }
        $names[$lot->name] = true;
        $min += $lot->minutes[0];
        $max += $lot->minutes[1];
        foreach ($lot->outcomes as $key) {
            if (!is_string($key) || !isset($register[$key]) || $register[$key] || isset($added[$key])) {
                throw new InvalidArgumentException('Unknown, completed or repeated outcome in '.$lot->name);
            }
            $added[$key] = $lot->name;
        }
    }
    return [$min, $max, $added];
}

try {
    if ($argc > 3) {
        throw new InvalidArgumentException('Usage: php scripts/dev/plan.php [proposal.json [previous.json]]');
    }
    $register = [];
    foreach (file(__DIR__.'/../../docs/governance/v1.md') as $line) {
        if (!str_starts_with($line, '- [')) {
            continue;
        }
        if (!preg_match('/^- \[([x ])\] `([a-z.]+)` .+/', $line, $match) || isset($register[$match[2]])) {
            throw new InvalidArgumentException('Invalid or repeated register entry.');
        }
        $register[$match[2]] = $match[1] === 'x';
    }
    $total = count($register);
    if (!$total) {
        throw new InvalidArgumentException('Empty register.');
    }
    $done = count(array_filter($register));
    printf("V1 %d/%d (%.1f%%)\n", $done, $total, 100 * $done / $total);
    if ($argc === 1) {
        exit(0);
    }
    [$min, $max, $added] = estimate($argv[1], $register);
    if (isset($argv[2])) {
        [$low, $high, $previous] = estimate($argv[2], $register);
        $new = array_diff_key($added, $previous);
        $removed = array_diff_key($previous, $added);
        printf("Retained %d, added %d, removed %d. Previous %d–%d min.\n",
            count($added) - count($new), count($new), count($removed), $low, $high);
        if (count($added) > count($previous) && $min <= $low && $max <= $high) {
            echo "Review: more outcomes with no additional time. Explain the evidence.\n";
        }
    }
    if ($added && count($added) * 100 < 5 * $total) {
        echo "Review: below the minimum development target.\n";
    }
    printf("%d–%d min · V1 %.1f%% → %.1f%% (%d of %d)\n", $min, $max, 100 * $done / $total,
        100 * ($done + count($added)) / $total, $done + count($added), $total);
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage()."\n");
    exit(2);
}
