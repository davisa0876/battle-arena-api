<?php

namespace Tests\Feature\Pvp;

use App\Application\Battles\BattleRewardService;
use App\Application\Pvp\Exceptions\PvpLobbyException;
use App\Application\Pvp\IssueRoomSubscriptionGrantService;
use App\Application\Pvp\PvpActionDeadlineService;
use App\Application\Pvp\PvpBattleTerminalService;
use App\Application\Pvp\PvpCombatService;
use App\Application\Pvp\PvpFeatureGate;
use App\Application\Pvp\PvpLobbyService;
use App\Application\Pvp\PvpOnlineOpponentsService;
use App\Application\Pvp\PvpRealtimePublisher;
use App\Domain\Pvp\Models\PvpBattle;
use App\Http\Middleware\EnsurePvpEnabled;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Mockery;
use Tests\TestCase;

class PvpFeatureGateTest extends TestCase
{
    use RefreshDatabase;

    private const UUID = '00000000-0000-4000-8000-000000000000';

    public function test_pvp_is_disabled_by_default_and_public_rules_say_so(): void
    {
        $this->assertFalse(config('game.features.pvp'));
        $this->assertFalse(PvpFeatureGate::enabled());
        $this->getJson('/api/game/rules')->assertOk()->assertJsonPath('data.features.pvp', false);
    }

    public function test_every_pvp_route_returns_403_with_the_error_envelope(): void
    {
        $this->actingAs(User::factory()->create(), 'sanctum');
        $routes = $this->pvpRoutes();
        $this->assertCount(17, $routes);

        foreach ($routes as $route) {
            $method = $route->methods()[0];
            $uri = '/'.preg_replace('/\{[^}]+\}/', self::UUID, $route->uri());

            $this->json($method, $uri)
                ->assertStatus(403)
                ->assertExactJson(['message' => __('api.pvp.disabled'), 'code' => 'PVP_DISABLED']);
        }
    }

    public function test_the_refusal_is_localized(): void
    {
        $this->actingAs(User::factory()->create(), 'sanctum');

        foreach (['en' => 'en', 'pt-BR' => 'pt_BR', 'es' => 'es', 'fr' => 'fr', 'it' => 'it'] as $header => $locale) {
            $expected = trans('api.pvp.disabled', locale: $locale);
            $this->assertNotSame('api.pvp.disabled', $expected);

            $this->getJson('/api/pvp/lobby', ['Accept-Language' => $header])
                ->assertStatus(403)
                ->assertJsonPath('message', $expected);
        }
    }

    public function test_guests_still_receive_401(): void
    {
        $this->getJson('/api/pvp/lobby')->assertStatus(401);
    }

    public function test_release_markers_cannot_bypass_the_master_switch(): void
    {
        config(['pvp.public_enabled' => true, 'pvp.preview_enabled' => true]);
        $this->actingAs(User::factory()->create(), 'sanctum');

        $this->getJson('/api/pvp/lobby')->assertStatus(403)->assertJsonPath('code', 'PVP_DISABLED');
    }

    public function test_only_a_strict_boolean_true_opens_the_gate(): void
    {
        foreach ([false, null, 1, '1', 'true', 'yes'] as $value) {
            config(['game.features.pvp' => $value]);
            $this->assertFalse(PvpFeatureGate::enabled());
        }

        config(['game.features.pvp' => true]);
        $this->assertTrue(PvpFeatureGate::enabled());
    }

    public function test_enabled_gate_lets_requests_through(): void
    {
        config(['game.features.pvp' => true]);
        $this->actingAs(User::factory()->create(), 'sanctum');

        $this->getJson('/api/pvp/lobby')->assertOk();
    }

    public function test_application_services_refuse_non_http_callers(): void
    {
        $user = User::factory()->create();
        $lobby = app(PvpLobbyService::class);
        $combat = app(PvpCombatService::class);
        $terminal = app(PvpBattleTerminalService::class);

        $calls = [
            fn () => $lobby->createRoom($user, 'someone', null),
            fn () => $lobby->listInvitations($user, 'received'),
            fn () => $lobby->currentLobby($user),
            fn () => $lobby->acceptInvitation($user, self::UUID, null),
            fn () => $lobby->declineInvitation($user, self::UUID, null),
            fn () => $lobby->cancelInvitation($user, self::UUID, null),
            fn () => $lobby->getRoom($user, self::UUID),
            fn () => $lobby->leaveRoom($user, self::UUID, null),
            fn () => $combat->selectCreature($user, self::UUID, 1, 1, null),
            fn () => $combat->ready($user, self::UUID, 1, null),
            fn () => $combat->getBattle($user, self::UUID),
            fn () => $combat->listEvents($user, self::UUID),
            fn () => $combat->attack($user, self::UUID, null, true, false, 1, 'key'),
            fn () => $combat->defend($user, self::UUID, 'endure', 1, 'key'),
            fn () => $combat->forfeit($user, self::UUID, 1, 'key'),
            fn () => app(IssueRoomSubscriptionGrantService::class)->issue($user, self::UUID),
            fn () => app(PvpOnlineOpponentsService::class)->listFor($user),
            fn () => $terminal->finalizeCombatRewards(new PvpBattle),
            fn () => $terminal->finalizeNonCombat(new PvpBattle, PvpBattle::END_REASON_FORFEIT, 1, 2),
            fn () => app(BattleRewardService::class)->awardForCompletedMatch($user, [
                'match_id' => 'm1', 'mode' => 'pvp', 'outcome' => 'win', 'verified' => true,
            ]),
        ];

        foreach ($calls as $index => $call) {
            $this->assertRefused($call, "service call #{$index}");
        }

        $this->assertDatabaseCount('pvp_rooms', 0);
        $this->assertDatabaseCount('player_xp_events', 0);
    }

    public function test_scheduler_adjudication_does_nothing_while_disabled(): void
    {
        config(['pvp.turn_timeout.enabled' => true]);

        $deadlines = app(PvpActionDeadlineService::class);
        $this->assertFalse($deadlines->adjudicationEnabled());
        $this->assertSame(['processed' => 0, 'timed_out' => 0, 'skipped' => 0], $deadlines->adjudicateDueBatch());

        $this->artisan('pvp:adjudicate-action-deadlines')
            ->expectsOutputToContain('PvP is disabled')
            ->assertSuccessful();
    }

    public function test_no_realtime_hint_is_published_while_disabled(): void
    {
        $redis = Mockery::mock(RedisFactory::class);
        $redis->shouldNotReceive('connection');
        $this->app->instance(RedisFactory::class, $redis);
        config(['pvp.realtime.driver' => 'redis']);

        app(PvpRealtimePublisher::class)->publish('pvp.room.changed', ['room_id' => self::UUID, 'version' => 1]);
    }

    public function test_pve_and_realtime_tickets_are_not_behind_the_gate(): void
    {
        $gated = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RoutingRoute $route): bool => in_array(EnsurePvpEnabled::class, $route->gatherMiddleware(), true))
            ->map(fn (RoutingRoute $route): string => $route->uri())
            ->values();

        $this->assertSame([], $gated->reject(fn (string $uri): bool => str_starts_with($uri, 'api/pvp/'))->all());
    }

    /**
     * @return list<RoutingRoute>
     */
    private function pvpRoutes(): array
    {
        return collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RoutingRoute $route): bool => str_starts_with($route->uri(), 'api/pvp/'))
            ->values()
            ->all();
    }

    private function assertRefused(Closure $call, string $label): void
    {
        try {
            $call();
            $this->fail("{$label} was not refused");
        } catch (PvpLobbyException $e) {
            $this->assertSame('PVP_DISABLED', $e->errorCode, $label);
            $this->assertSame(403, $e->status, $label);
        }
    }
}
