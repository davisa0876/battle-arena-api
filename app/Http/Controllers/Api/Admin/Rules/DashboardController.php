<?php

namespace App\Http\Controllers\Api\Admin\Rules;

use App\Application\GameRules\RulesetAdminService;
use App\Domain\Admin\Models\AuditLog;
use App\Domain\Battle\Models\PveBattle;
use App\Domain\GameRules\Enums\RulesetStatus;
use App\Domain\GameRules\Models\GameRulesetRecord;
use App\Domain\Progression\Models\PlayerProgress;
use App\Domain\Pvp\Models\PvpBattle;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

class DashboardController extends Controller
{
    public function __invoke(RulesetAdminService $rules): JsonResponse
    {
        $active = $rules->active()->ruleset;

        return response()->json(['data' => [
            'rules' => [
                'revision' => $active->revision,
                'public_rules_version' => $active->public_rules_version,
                'combat_rules_version' => $active->combat_rules_version,
                'published_at' => $active->published_at?->toIso8601String(),
                'drafts' => GameRulesetRecord::query()->where('status', RulesetStatus::Draft->value)->count(),
                'source' => (string) config('game_rules.source'),
            ],
            'players' => PlayerProgress::query()->count(),
            'active_matches' => [
                'pve' => PveBattle::query()->where('status', PveBattle::STATUS_ACTIVE)->count(),
                'pvp' => PvpBattle::query()->where('status', PvpBattle::STATUS_ACTIVE)->count(),
            ],
            'features' => ['pvp' => (bool) config('game.features.pvp')],
            'recent_audit' => AuditLog::query()->latest('id')->limit(5)->get(['event_id', 'action', 'outcome', 'created_at'])
                ->map(fn (AuditLog $l): array => [
                    'event_id' => $l->event_id, 'action' => $l->action->value, 'outcome' => $l->outcome->value,
                    'created_at' => $l->created_at?->toIso8601String(),
                ])->all(),
        ]]);
    }
}
