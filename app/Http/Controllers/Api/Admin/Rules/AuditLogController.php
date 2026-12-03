<?php

namespace App\Http\Controllers\Api\Admin\Rules;

use App\Domain\Admin\Models\AuditLog;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuditLogController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $page = AuditLog::query()
            ->when($request->query('action'), fn ($q, $action) => $q->where('action', (string) $action))
            ->latest('id')
            ->paginate(25);

        return response()->json([
            'data' => $page->getCollection()->map(fn (AuditLog $l): array => [
                'id' => $l->id,
                'event_id' => $l->event_id,
                'action' => $l->action->value,
                'outcome' => $l->outcome->value,
                'actor_admin_id' => $l->actor_admin_id,
                'reason' => $l->reason,
                'changes' => $l->changes,
                'created_at' => $l->created_at?->toIso8601String(),
            ])->all(),
            'meta' => ['page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }
}
