<?php

namespace App\Application\GameRules;

/** Leaf-level difference between two ruleset payloads. Lists are compared as one value. */
final class RulesetDiff
{
    /**
     * @param  array<string, mixed>  $from
     * @param  array<string, mixed>  $to
     * @return list<array{path: string, from: mixed, to: mixed}>
     */
    public static function between(array $from, array $to): array
    {
        $a = self::flatten($from);
        $b = self::flatten($to);
        $paths = array_values(array_unique([...array_keys($a), ...array_keys($b)]));
        sort($paths);

        $changes = [];
        foreach ($paths as $path) {
            $old = $a[$path] ?? null;
            $new = $b[$path] ?? null;
            if (! array_key_exists($path, $a) || ! array_key_exists($path, $b) || json_encode($old) !== json_encode($new)) {
                $changes[] = ['path' => $path, 'from' => $old, 'to' => $new];
            }
        }

        return $changes;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<string, mixed>
     */
    public static function flatten(array $values, string $prefix = ''): array
    {
        $flat = [];
        foreach ($values as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            if (is_array($value) && $value !== [] && ! array_is_list($value)) {
                $flat += self::flatten($value, $path);
            } else {
                $flat[$path] = $value;
            }
        }

        return $flat;
    }
}
