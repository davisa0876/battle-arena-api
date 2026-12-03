<?php

namespace App\Domain\GameRules\Schema;

use App\Domain\GameRules\Exceptions\InvalidGameRulesetException;

/**
 * Shape and invariants of a schema-version-1 ruleset payload.
 *
 * Payload keys deliberately equal the `config/game.php` keys, so no translation table can drift.
 * Not part of a ruleset (operational or import controls that stay in config/env):
 * `features`, `avatar`, `frontend`, `rate_limits`, `pve.version_group`, `pve.learn_methods`
 * and `pve.mvp_move_slugs`. `rules_version` and `pve.rules_version` are stored in their own
 * columns because they version different things than the schema or the revision.
 *
 * Declaration order is significant: {@see validate()} returns keys in this order, because
 * PostgreSQL JSONB does not preserve object key order and the public API must not change.
 */
final class GameRulesetSchemaV1
{
    public const VERSION = 1;

    /** Config keys under `game` that a ruleset never owns. */
    public const OPERATIONAL_KEYS = ['features', 'avatar', 'frontend', 'rate_limits'];

    /** Keys under `game.pve` that control catalog imports and stay in config. */
    public const OPERATIONAL_PVE_KEYS = ['version_group', 'learn_methods', 'mvp_move_slugs'];

    /**
     * Validates a payload and returns it in canonical key order. Values are never coerced.
     *
     * @param  array<array-key, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws InvalidGameRulesetException
     */
    public static function validate(array $payload): array
    {
        $errors = [];
        $normalized = self::walk(self::definition(), $payload, '', $errors);

        if ($errors === []) {
            self::crossChecks($normalized, $errors);
        }

        if ($errors !== []) {
            throw new InvalidGameRulesetException($errors);
        }

        return $normalized;
    }

    /**
     * Nodes: a keyed array is an object with exactly those keys; a string is a leaf rule
     * `type[:min[:max]]`, where a leading `?` allows null.
     *
     * @return array<string, mixed>
     */
    public static function definition(): array
    {
        $reward = ['win' => 'int:1', 'loss' => 'int:1'];
        $plainDefense = ['stamina_cost' => 'int:0', 'damage_multiplier' => 'number:0'];

        return [
            'progression' => [
                'starting_level' => 'int:1',
                'starting_xp' => 'int:0',
                'xp_increment_per_level' => 'int:1',
                'max_level' => 'int:1',
                'formula' => 'string',
                'curve_sample_levels' => 'int:1',
            ],
            'selection' => [
                'stage_1' => ['unlock_level' => 'int:1', 'allowance_cap' => 'int:0'],
                'stage_2' => [
                    'unlock_level' => 'int:1',
                    'allowance_at_unlock' => 'int:0',
                    'increment_per_level' => 'int:0',
                    'defined_through_level' => 'int:1',
                ],
                'stage_3' => ['unlock_level' => '?int:1'],
            ],
            'battle' => [
                'pve_min_trainer_level' => 'int:1',
                'pvp_min_trainer_level' => 'int:1',
                'pvp_online_presence' => [
                    'while_authenticated' => 'bool',
                    'requires_pvp_min_level' => 'bool',
                    'requires_pvp_screen' => 'bool',
                ],
                'rewards' => ['pve' => $reward, 'pvp' => $reward],
            ],
            'pve' => [
                'max_moves' => '?int:0',
                'stamina_max' => 'int:1',
                'stab' => 'number:0',
                'random_damage_min' => 'number:0',
                'random_damage_max' => 'number:0',
                'stamina_cost' => ['base' => 'int:0', 'per_ten_power' => 'int:0', 'min' => 'int:0', 'max' => 'int:0'],
                'defense' => [
                    'endure' => $plainDefense,
                    'block' => $plainDefense,
                    'dodge' => ['stamina_cost' => 'int:0', 'success_chance' => 'number:0:1', 'damage_multiplier' => 'number:0'],
                    'recover' => ['stamina_cost' => 'int:0', 'stamina_restore' => 'int:0', 'damage_multiplier' => 'number:0'],
                    'heal' => ['stamina_cost' => 'int:0', 'hp_restore' => 'int:0', 'damage_multiplier' => 'number:0'],
                ],
                'basic_strike' => [
                    'slug' => 'string',
                    'name' => 'string',
                    'power' => 'int:0',
                    'accuracy' => 'int:0:100',
                    'pp_max' => 'int:0',
                    'stamina_cost' => 'int:0',
                    'damage_class' => 'string',
                    'type_slug' => 'string',
                    'priority' => 'int',
                ],
                'effective_stats' => ['formula' => 'string'],
                'difficulties' => 'strings',
                'default_difficulty' => 'string',
                'opponent_creature_slugs' => 'strings',
                'max_concurrent_active' => 'int:1',
            ],
            'starters' => ['creature_slugs' => 'strings'],
        ];
    }

    /**
     * @param  array<string, mixed>  $definition
     * @param  list<string>  $errors
     * @return array<string, mixed>
     */
    private static function walk(array $definition, mixed $value, string $path, array &$errors): array
    {
        if (! is_array($value)) {
            $errors[] = ($path === '' ? 'payload' : $path).': must be an object';

            return [];
        }

        foreach (array_diff(array_keys($value), array_keys($definition)) as $unknown) {
            $errors[] = ltrim("{$path}.{$unknown}", '.').': unknown key';
        }

        $result = [];
        foreach ($definition as $key => $rule) {
            $childPath = ltrim("{$path}.{$key}", '.');

            if (! array_key_exists($key, $value)) {
                $errors[] = "{$childPath}: missing";

                continue;
            }

            if (is_array($rule)) {
                $result[$key] = self::walk($rule, $value[$key], $childPath, $errors);

                continue;
            }

            if (! self::satisfies($rule, $value[$key])) {
                $errors[] = "{$childPath}: must satisfy {$rule}";
            }
            $result[$key] = $value[$key];
        }

        return $result;
    }

    private static function satisfies(string $rule, mixed $value): bool
    {
        if (str_starts_with($rule, '?')) {
            if ($value === null) {
                return true;
            }
            $rule = substr($rule, 1);
        }

        $parts = explode(':', $rule);
        $min = isset($parts[1]) ? (float) $parts[1] : null;
        $max = isset($parts[2]) ? (float) $parts[2] : null;
        $inRange = static fn (int|float $n): bool => ($min === null || $n >= $min) && ($max === null || $n <= $max);

        return match ($parts[0]) {
            'int' => is_int($value) && $inRange($value),
            'number' => (is_int($value) || is_float($value)) && is_finite((float) $value) && $inRange($value),
            'bool' => is_bool($value),
            'string' => is_string($value) && trim($value) !== '',
            'strings' => self::isUniqueStringList($value),
            default => false,
        };
    }

    private static function isUniqueStringList(mixed $value): bool
    {
        if (! is_array($value) || $value === [] || ! array_is_list($value)) {
            return false;
        }

        foreach ($value as $item) {
            if (! is_string($item) || trim($item) === '') {
                return false;
            }
        }

        return count(array_unique($value)) === count($value);
    }

    /**
     * Invariants between fields; only run once every field has the right type.
     *
     * @param  array<string, mixed>  $p
     * @param  list<string>  $errors
     */
    private static function crossChecks(array $p, array &$errors): void
    {
        if ($p['progression']['max_level'] < $p['progression']['starting_level']) {
            $errors[] = 'progression.max_level: must not be below starting_level';
        }
        if ($p['pve']['random_damage_min'] > $p['pve']['random_damage_max']) {
            $errors[] = 'pve.random_damage_min: must not exceed random_damage_max';
        }
        if ($p['pve']['stamina_cost']['min'] > $p['pve']['stamina_cost']['max']) {
            $errors[] = 'pve.stamina_cost.min: must not exceed max';
        }
        if (! in_array($p['pve']['default_difficulty'], $p['pve']['difficulties'], true)) {
            $errors[] = 'pve.default_difficulty: must be one of difficulties';
        }
    }
}
