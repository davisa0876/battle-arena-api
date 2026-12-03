<?php

namespace Tests\Feature\Characterization;

use App\Domain\Creatures\Models\Creature;
use App\Domain\OwnedCreatures\Models\OwnedCreature;
use App\Domain\Progression\Models\PlayerXpEvent;
use App\Domain\Pvp\Models\PvpBattle;
use App\Domain\Pvp\Models\PvpBattleEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\ComparesGoldenFiles;
use Tests\Support\EnablesPvp;
use Tests\Support\FakesRealtimeRedis;
use Tests\Support\MakesPlayers;
use Tests\Support\SeedsCombatCatalog;
use Tests\TestCase;

/**
 * Replays a whole PvP match from a fixed RNG seed with two scripted players.
 */
class PvpReplayTest extends TestCase
{
    use ComparesGoldenFiles;
    use EnablesPvp;
    use FakesRealtimeRedis;
    use MakesPlayers;
    use RefreshDatabase;
    use SeedsCombatCatalog;

    /** Hook for the database-source twin of this test; config is the source here. */
    protected function prepareRulesSource(): void {}

    public function test_seeded_match_replays_identically(): void
    {
        $this->seedCombatCatalog();
        $this->prepareRulesSource();
        $this->fakeRedisPublish();
        [$host, $guest, $battleId] = $this->startMatch('charmander', 'bulbasaur');

        // The seed and coin flip are random at start; fix both. The flip is the first draw.
        PvpBattle::query()->whereKey($battleId)->update([
            'rng_seed' => 'characterization-pvp',
            'rng_cursor' => 1,
            'current_attacker_user_id' => $host->id,
            'current_defender_user_id' => $guest->id,
        ]);

        $defenses = ['endure', 'block', 'dodge'];
        for ($turn = 0; $turn < 100; $turn++) {
            $state = $this->asPlayer($host)->getJson("/api/pvp/battles/{$battleId}")->assertOk()->json('data');
            if ($state['status'] === 'finished') {
                break;
            }
            $attacking = $state['phase'] === 'awaiting_attack';
            $actorId = (int) $state[$attacking ? 'current_attacker_user_id' : 'current_defender_user_id'];
            $actor = $actorId === $host->id ? $host : $guest;
            $view = $this->asPlayer($actor)->getJson("/api/pvp/battles/{$battleId}")->assertOk()->json('data');

            if ($attacking) {
                $usable = collect($view['me']['moves'])->firstWhere('can_use', true);
                $payload = $usable !== null ? ['move_id' => $usable['id']] : ['recover' => true];
                $path = 'attack';
            } else {
                $payload = ['defense' => $defenses[$turn % 3]];
                $path = 'defend';
            }

            $response = $this->asPlayer($actor, 'turn-'.$turn)
                ->postJson("/api/pvp/battles/{$battleId}/{$path}", $payload + ['expected_version' => $view['version']]);
            if (! $attacking && ! $response->isOk()) {
                $response = $this->asPlayer($actor, 'fallback-'.$turn)
                    ->postJson("/api/pvp/battles/{$battleId}/{$path}", ['defense' => 'endure', 'expected_version' => $view['version']]);
            }
            $response->assertOk();
        }

        $battle = PvpBattle::query()->findOrFail($battleId);
        $this->assertSame(PvpBattle::STATUS_FINISHED, $battle->status);
        $side = fn (?int $id): ?string => match ($id) {
            $host->id => 'host',
            $guest->id => 'guest',
            default => null,
        };

        $this->assertMatchesGolden('pvp_replay.json', $this->goldenJson([
            'events' => PvpBattleEvent::query()->where('battle_id', $battleId)->orderBy('sequence')->get()
                ->map(fn (PvpBattleEvent $e): array => [
                    'sequence' => $e->sequence, 'type' => $e->type, 'actor' => $e->actor, 'target' => $e->target, 'payload' => $e->payload,
                ])->all(),
            'winner' => $side($battle->winner_user_id),
            'rng_cursor' => $battle->rng_cursor,
            'rules_snapshot' => $battle->rules_snapshot,
            'reward_snapshot' => $battle->reward_snapshot,
            'host_xp' => PlayerXpEvent::query()->where('user_id', $host->id)->pluck('amount')->all(),
            'guest_xp' => PlayerXpEvent::query()->where('user_id', $guest->id)->pluck('amount')->all(),
        ]));
    }

    /**
     * Runs the whole lobby flow over HTTP.
     *
     * @return array{User, User, string}
     */
    private function startMatch(string $hostSlug, string $guestSlug): array
    {
        $host = $this->makePlayer(['handle' => 'hostsix'], [], ['level' => 6, 'total_xp' => 1500]);
        $guest = $this->makePlayer(['handle' => 'guestsix'], [], ['level' => 6, 'total_xp' => 1500]);
        $owned = [];
        foreach ([[$host, $hostSlug], [$guest, $guestSlug]] as [$user, $slug]) {
            $owned[$user->id] = OwnedCreature::factory()->create([
                'user_id' => $user->id,
                'creature_id' => Creature::query()->where('slug', $slug)->value('id'),
                'level' => 5,
                'is_active' => true,
            ]);
        }

        $created = $this->asPlayer($host)->postJson('/api/pvp/rooms', ['invitee_handle' => 'guestsix'])->assertCreated();
        $roomId = $created->json('data.room.id') ?? $created->json('data.id');
        $this->asPlayer($guest)->postJson('/api/pvp/invitations/'.$created->json('data.invitation.id').'/accept')->assertOk();

        $room = $this->asPlayer($host)->getJson("/api/pvp/rooms/{$roomId}")->assertOk();
        $version = (int) ($room->json('data.version') ?? $room->json('data.room.version') ?? 1);
        foreach ([$host, $guest] as $user) {
            $this->asPlayer($user)->putJson("/api/pvp/rooms/{$roomId}/selection", [
                'owned_creature_id' => $owned[$user->id]->id,
                'expected_room_version' => $version++,
            ])->assertOk();
        }
        foreach ([$host, $guest] as $user) {
            $ready = $this->asPlayer($user)->postJson("/api/pvp/rooms/{$roomId}/ready", ['expected_room_version' => $version++])->assertOk();
        }

        return [$host, $guest, (string) ($ready->json('data.battle.id') ?? $ready->json('data.battle_id'))];
    }

    private function asPlayer(User $user, ?string $idempotencyKey = null): static
    {
        $this->app['auth']->forgetGuards();

        return $this->flushHeaders()->withHeaders($this->bearerFor($user) + ['Idempotency-Key' => $idempotencyKey ?? (string) Str::uuid()]);
    }
}
