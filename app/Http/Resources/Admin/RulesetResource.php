<?php

namespace App\Http\Resources\Admin;

use App\Domain\GameRules\Models\GameRulesetRecord;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @property GameRulesetRecord $resource */
class RulesetResource extends JsonResource
{
    private bool $withPayload = false;

    private ?int $activeId = null;

    public function detailed(?int $activeId): self
    {
        $this->withPayload = true;
        $this->activeId = $activeId;

        return $this;
    }

    public function activeIs(?int $activeId): self
    {
        $this->activeId = $activeId;

        return $this;
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $r = $this->resource;

        return [
            'id' => $r->id,
            'revision' => $r->revision,
            'status' => $r->status->value,
            'source' => $r->source->value,
            'active' => $this->activeId !== null && $r->id === $this->activeId,
            'public_rules_version' => $r->public_rules_version,
            'combat_rules_version' => $r->combat_rules_version,
            'schema_version' => $r->schema_version,
            'parent_id' => $r->parent_id,
            'checksum' => $r->checksum,
            'change_reason' => $r->change_reason,
            'created_by' => $r->created_by,
            'published_by' => $r->published_by,
            'published_at' => $r->published_at?->toIso8601String(),
            'created_at' => $r->created_at?->toIso8601String(),
            'payload' => $this->when($this->withPayload, fn (): array => $r->payload),
        ];
    }
}
