<?php

namespace App\Http\Controllers\Api\Admin\Rules;

use App\Application\Admin\Auth\StepUpService;
use App\Application\GameRules\Exceptions\RulesetConflictException;
use App\Application\GameRules\Exceptions\RulesetRuleViolationException;
use App\Application\GameRules\RulesetAdminService;
use App\Domain\Admin\Models\AdminUser;
use App\Domain\GameRules\Enums\RulesetScope;
use App\Domain\GameRules\Models\GameRulesetRecord;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\RulesetChangeRequest;
use App\Http\Requests\Admin\RulesetPublicationRequest;
use App\Http\Resources\Admin\RulesetResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Thin adapter over {@see RulesetAdminService}; permissions are enforced by route middleware. */
class GameRulesController extends Controller
{
    public function __construct(
        private readonly RulesetAdminService $rules,
        private readonly StepUpService $stepUp,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $activeId = (int) $this->rules->active()->ruleset_id;
        $items = GameRulesetRecord::query()->where('scope', RulesetScope::BattleArena->value)->orderByDesc('revision')->limit(100)->get()
            ->map(fn (GameRulesetRecord $r): array => (new RulesetResource($r))->activeIs($activeId)->resolve($request));

        return response()->json(['data' => $items->all()]);
    }

    public function show(GameRulesetRecord $ruleset): RulesetResource
    {
        return (new RulesetResource($ruleset))->detailed((int) $this->rules->active()->ruleset_id);
    }

    public function active(): RulesetResource
    {
        $active = $this->rules->active();

        return (new RulesetResource($active->ruleset))->detailed((int) $active->ruleset_id)
            ->additional(['meta' => ['lock_version' => $active->lock_version]]);
    }

    /** Impact of the draft (or of any revision) against the ruleset in force. */
    public function preview(GameRulesetRecord $ruleset): JsonResponse
    {
        return response()->json(['data' => $this->rules->impact($ruleset)]);
    }

    public function compare(GameRulesetRecord $ruleset, GameRulesetRecord $other): JsonResponse
    {
        return response()->json(['data' => $this->rules->impact($other, $ruleset)]);
    }

    public function createDraft(Request $request): JsonResponse
    {
        $draft = $this->rules->createDraft($this->admin($request));

        return (new RulesetResource($draft))->detailed((int) $this->rules->active()->ruleset_id)->response()->setStatusCode(201);
    }

    public function updateDraft(RulesetChangeRequest $request, GameRulesetRecord $ruleset): JsonResponse
    {
        return $this->guard(function () use ($request, $ruleset): JsonResponse {
            $draft = $this->rules->updateDraft(
                $this->admin($request), $ruleset, $request->changes(),
                (string) $request->validated('base_checksum'), $request->validated('reason'),
            );

            return (new RulesetResource($draft))->detailed((int) $this->rules->active()->ruleset_id)->response();
        });
    }

    public function validateDraft(RulesetChangeRequest $request, GameRulesetRecord $ruleset): JsonResponse
    {
        return response()->json(['data' => $this->rules->check($ruleset, $request->changes())]);
    }

    public function publish(RulesetPublicationRequest $request, GameRulesetRecord $ruleset): JsonResponse
    {
        $admin = $this->admin($request);
        $this->stepUp->require($admin, (string) $request->validated('code'), 'rules.publish');

        return $this->guard(fn (): JsonResponse => (new RulesetResource(
            $this->rules->publish($admin, $ruleset, (string) $request->validated('reason'))
        ))->detailed((int) $this->rules->active()->ruleset_id)->response());
    }

    public function rollback(RulesetPublicationRequest $request, GameRulesetRecord $ruleset): JsonResponse
    {
        $admin = $this->admin($request);
        $this->stepUp->require($admin, (string) $request->validated('code'), 'rules.rollback');

        return $this->guard(fn (): JsonResponse => (new RulesetResource(
            $this->rules->rollback($admin, $ruleset, (string) $request->validated('reason'))
        ))->detailed((int) $this->rules->active()->ruleset_id)->response()->setStatusCode(201));
    }

    private function admin(Request $request): AdminUser
    {
        /** @var AdminUser $admin */
        $admin = $request->user();

        return $admin;
    }

    /** @param  callable(): JsonResponse  $action */
    private function guard(callable $action): JsonResponse
    {
        try {
            return $action();
        } catch (RulesetConflictException) {
            return response()->json(['message' => __('admin.rules_conflict'), 'code' => 'rules_conflict'], 409);
        } catch (RulesetRuleViolationException $e) {
            throw ValidationException::withMessages($e->errors);
        }
    }
}
