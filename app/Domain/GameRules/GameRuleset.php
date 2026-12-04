<?php

namespace App\Domain\GameRules;

use App\Domain\GameRules\Exceptions\InvalidGameRulesetException;
use App\Domain\GameRules\Schema\GameRulesetSchemaV1;

/**
 * A validated, immutable set of gameplay values.
 *
 * Three versions travel with it and are not interchangeable: the schema version (payload shape),
 * the public rules version (`GET /api/game/rules`) and the combat rules version (snapshots and
 * type chart). The storage revision belongs to the persisted record, not to the values.
 */
final readonly class GameRuleset
{
    /**
     * @param  array<string, mixed>  $payload  canonical order, already validated
     */
    private function __construct(
        public int $schemaVersion,
        public string $publicRulesVersion,
        public string $combatRulesVersion,
        public array $payload,
    ) {}

    /**
     * @param  array<array-key, mixed>  $payload
     *
     * @throws InvalidGameRulesetException
     */
    public static function fromPayload(
        int $schemaVersion,
        string $publicRulesVersion,
        string $combatRulesVersion,
        array $payload,
    ): self {
        if ($schemaVersion !== GameRulesetSchemaV1::VERSION) {
            throw new InvalidGameRulesetException(["schema_version: {$schemaVersion} is not supported"]);
        }
        if (trim($publicRulesVersion) === '' || trim($combatRulesVersion) === '') {
            throw new InvalidGameRulesetException(['rules versions: must not be empty']);
        }

        return new self($schemaVersion, $publicRulesVersion, $combatRulesVersion, GameRulesetSchemaV1::validate($payload));
    }

    /**
     * Captures the gameplay values of a `game` config array, leaving operational keys behind.
     * A new, unclassified config key makes validation fail instead of being silently dropped.
     *
     * @param  array<string, mixed>  $game
     */
    public static function fromGameConfig(array $game): self
    {
        $payload = array_diff_key($game, array_flip([...GameRulesetSchemaV1::OPERATIONAL_KEYS, 'rules_version']));
        $pve = (array) ($payload['pve'] ?? []);
        $payload['pve'] = array_diff_key($pve, array_flip([...GameRulesetSchemaV1::OPERATIONAL_PVE_KEYS, 'rules_version']));

        return self::fromPayload(
            GameRulesetSchemaV1::VERSION,
            (string) ($game['rules_version'] ?? ''),
            (string) ($pve['rules_version'] ?? ''),
            $payload,
        );
    }

    /**
     * The `game` config array as it reads with this ruleset in force: every owned value is
     * replaced, operational values are kept from `$game`.
     *
     * @param  array<string, mixed>  $game
     * @return array<string, mixed>
     */
    public function overlayOn(array $game): array
    {
        $game['rules_version'] = $this->publicRulesVersion;

        foreach ($this->payload as $section => $values) {
            if ($section !== 'pve') {
                $game[$section] = $values;

                continue;
            }

            $pve = (array) ($game['pve'] ?? []);
            $pve['rules_version'] = $this->combatRulesVersion;
            $game['pve'] = array_replace($pve, $values);
        }

        return $game;
    }

    /** Detects any change to values or versions, independently of object key order. */
    public function checksum(): string
    {
        return hash('sha256', json_encode(
            self::sortKeys([$this->schemaVersion, $this->publicRulesVersion, $this->combatRulesVersion, $this->payload]),
            JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION,
        ));
    }

    private static function sortKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::sortKeys(...), $value);
    }
}
