<?php
declare(strict_types=1);

namespace Componenta\Notification\Tests\ReportModel;

use Componenta\Notification\{DeliveryGroupResult, DeliveryReport, RouteResult, SubmissionResult};
use InvalidArgumentException;
use LogicException;

require __DIR__ . '/bootstrap.php';

/** @return list<string> */
function negatives(int $length): array
{
    if ($length === 0) {
        return [''];
    }
    $out = [];
    foreach (negatives($length - 1) as $prefix) {
        $out[] = $prefix . 'r';
        $out[] = $prefix . 'v';
    }
    return $out;
}

// Generate valid traces declaratively: a sequence of definite negatives,
// optionally terminated by acceptance, uncertainty or interruption.
/** @return list<string> */
function groupLanguage(int $length): array
{
    $valid = negatives($length);
    for ($i = 0; $i < $length; ++$i) {
        foreach (negatives($i) as $prefix) {
            foreach (['a', 'u', 'x'] as $terminal) {
                $valid[] = $prefix . $terminal . str_repeat('-', $length - $i - 1);
            }
        }
    }
    return $valid;
}

/**
 * @param list<int> $lengths
 * @return list<string>
 */
function reportLanguage(array $lengths): array
{
    if ($lengths === []) {
        return [''];
    }
    $length = array_shift($lengths);
    $tail = reportLanguage($lengths);
    $out = [];
    foreach (groupLanguage($length) as $prefix) {
        if (str_contains($prefix, 'x')) {
            $out[] = $prefix . str_repeat('-', array_sum($lengths));
            continue;
        }
        foreach ($tail as $suffix) {
            $out[] = $prefix . $suffix;
        }
    }
    return $out;
}

/** @return iterable<list<int>> */
function compositions(int $length): iterable
{
    if ($length === 0) {
        yield [];
        return;
    }
    for ($i = 1; $i <= $length; ++$i) {
        foreach (compositions($length - $i) as $rest) {
            yield [$i, ...$rest];
        }
    }
}

/** @return iterable<string> */
function traces(int $length): iterable
{
    if ($length === 0) {
        yield '';
        return;
    }
    foreach (traces($length - 1) as $prefix) {
        foreach (str_split('arvux-') as $symbol) {
            yield $prefix . $symbol;
        }
    }
}

/**
 * @param list<int> $lengths
 * @return list<array<string, RouteResult>>
 */
function routes(array $lengths): array
{
    $outcomes = [
        'a' => SubmissionResult::accepted(),
        'r' => SubmissionResult::rejected('no'),
        'v' => SubmissionResult::unavailable('offline'),
        'u' => SubmissionResult::unknown('timeout'),
        'x' => SubmissionResult::unknown('channel_exception'),
        '-' => null,
    ];
    $routes = [];
    $offset = 0;
    foreach ($lengths as $group => $length) {
        for ($i = 0; $i < $length; ++$i) {
            $id = 'r' . $offset;
            $hash = hash('sha256', implode("\0", ['componenta.notification.v1', 'type', 'notification', 'recipient', $id, 'mail']));
            $map = [];
            foreach ($outcomes as $symbol => $outcome) {
                $map[$symbol] = new RouteResult($group, $id, 'mail', $hash, $outcome, $symbol === 'x');
            }
            $routes[] = $map;
            ++$offset;
        }
    }
    return $routes;
}

function projection(string $trace): string
{
    if (str_contains($trace, 'a')) {
        return 'accepted';
    }
    if (str_contains($trace, 'u') || str_contains($trace, 'x')) {
        return 'unknown';
    }
    return $trace === str_repeat('-', strlen($trace)) ? 'not_attempted' : 'exhausted';
}

/** @return array{group: array{int, int}, report: array{int, int}} */
function verify(int $max): array
{
    $stats = ['group' => [0, 0], 'report' => [0, 0]];
    for ($length = 1; $length <= $max; ++$length) {
        foreach (compositions($length) as $lengths) {
            $valid = array_fill_keys(reportLanguage($lengths), true);
            $map = routes($lengths);
            foreach (traces($length) as $trace) {
                $input = [];
                foreach (str_split($trace) as $index => $symbol) {
                    $input[] = $map[$index][$symbol];
                }
                $expected = isset($valid[$trace]);
                $label = implode(',', $lengths) . ' ' . $trace;
                try {
                    $report = new DeliveryReport('notification', 'type', 'recipient', ...$input);
                    if (!$expected) {
                        throw new LogicException('Invalid report accepted: ' . $label);
                    }
                    if ($report->routes !== $input || count($report->groups) !== count($lengths)) {
                        throw new LogicException('Incorrect report structure: ' . $label);
                    }
                    $offset = 0;
                    foreach ($lengths as $group => $size) {
                        $result = $report->groups[$group];
                        if ($result->index !== $group || $result->routes !== array_slice($input, $offset, $size)
                            || $result->status->value !== projection(substr($trace, $offset, $size))) {
                            throw new LogicException('Incorrect group status: ' . $label);
                        }
                        $offset += $size;
                    }
                    $interrupted = strpos($trace, 'x');
                    if ($report->interruptedRouteId !== ($interrupted === false ? null : 'r' . $interrupted)) {
                        throw new LogicException('Incorrect interrupted route: ' . $label);
                    }
                    ++$stats['report'][0];
                } catch (InvalidArgumentException $error) {
                    if ($expected) {
                        throw new LogicException('Valid report rejected: ' . $label, 0, $error);
                    }
                    ++$stats['report'][1];
                }
                if (count($lengths) === 1) {
                    $expectedGroup = $expected || $trace === str_repeat('-', $length);
                    try {
                        $group = new DeliveryGroupResult(...$input);
                        if (!$expectedGroup || $group->index !== 0 || $group->routes !== $input || $group->status->value !== projection($trace)) {
                            throw new LogicException('Invalid group acceptance or status: ' . $trace);
                        }
                        ++$stats['group'][0];
                    } catch (InvalidArgumentException $error) {
                        if ($expectedGroup) {
                            throw new LogicException('Valid group rejected: ' . $trace, 0, $error);
                        }
                        ++$stats['group'][1];
                    }
                }
            }
        }
    }
    return $stats;
}

$max = ($argv[1] ?? null) === '--extended' ? 6 : 5;
$stats = verify($max);
// Independent counts: a length-n group has 4*2^n-2 valid traces
// (including entirely skipped). Across all partitions, use F(0)=1 and
// F(n)=sum_k ((3*2^k-2)*F(n-k)+(2^k-1)*C(n-k)), where C counts
// compositions, C(0)=1 and C(n)=2^(n-1). Sum through the chosen bound.
$expected = $max === 5
    ? ['group' => [238, 9092], 'report' => [10651, 125075]]
    : ['group' => [492, 55494], 'report' => [67923, 1560795]];
if ($stats !== $expected) {
    throw new LogicException('Model enumeration count changed: ' . json_encode($stats, JSON_THROW_ON_ERROR));
}
printf("Model through %d routes: %d reports and %d groups, no mismatches.\n", $max, array_sum($stats['report']), array_sum($stats['group']));
