<?php

declare(strict_types=1);

namespace App\Domain\Battle;

/**
 * Fingerprint of a type chart, independent of row order and of how a database returns decimals.
 */
final class TypeChartChecksum
{
    /**
     * @param  iterable<array{attacking_type_slug: string, defending_type_slug: string, multiplier: float|int|string}>  $rows
     */
    public static function of(iterable $rows): string
    {
        $lines = [];
        foreach ($rows as $row) {
            $lines[] = $row['attacking_type_slug'].'|'.$row['defending_type_slug'].'|'
                .number_format((float) $row['multiplier'], 2, '.', '');
        }
        sort($lines, SORT_STRING);

        return hash('sha256', implode("\n", $lines));
    }
}
