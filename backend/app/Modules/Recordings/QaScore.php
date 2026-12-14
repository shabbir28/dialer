<?php

declare(strict_types=1);

namespace App\Modules\Recordings;

/** Turns criterion scores (0-5) into a 0-100 weighted result and a separate critical-compliance flag. */
final class QaScore
{
    public const MAX = 5;

    /**
     * @param list<string> $criteria
     * @param array<string,int>|null $weights criterion => weight, summing to 100
     * @param list<string>|null $critical criteria where a score of 0 is a compliance failure
     * @param array<string,int> $scores
     * @return array{weighted_score:float,critical_failed:bool,critical_failures:list<string>}
     */
    public static function evaluate(array $criteria, ?array $weights, ?array $critical, array $scores): array
    {
        $count = max(1, count($criteria));
        $total = 0.0;
        foreach ($criteria as $key) {
            $weight = $weights[$key] ?? 100 / $count;
            $total += $weight * (($scores[$key] ?? 0) / self::MAX);
        }
        $failures = array_values(array_filter($critical ?? [], fn (string $key): bool => ($scores[$key] ?? 0) === 0));
        return ['weighted_score' => round($total, 1), 'critical_failed' => $failures !== [], 'critical_failures' => $failures];
    }
}
