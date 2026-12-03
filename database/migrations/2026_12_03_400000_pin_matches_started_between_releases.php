<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Release B data step (idempotent). Matches started after the release A migration and before release B
 * was deployed carry no chart pin. Active ones get the chart they were playing under: the chart of their
 * rules version if it was sealed when the match began, otherwise the neutral one. Finished matches and
 * matches that already have a pin are left alone; nothing else is written.
 */
return new class extends Migration
{
    private const NEUTRAL = 'neutral';

    private const LEGACY_RULES_VERSION = 'pve-0.1';

    public function up(): void
    {
        $sealed = DB::table('type_chart_versions')->pluck('sealed_at', 'version')->all();

        foreach (['pve_battles', 'pvp_battles'] as $table) {
            DB::table($table)->where('status', 'active')->whereNull('type_chart_version')->orderBy('id')
                ->chunk(200, function ($battles) use ($table, $sealed): void {
                    foreach ($battles as $battle) {
                        $snapshot = json_decode((string) $battle->rules_snapshot, true);
                        $version = (string) (is_array($snapshot) ? ($snapshot['rules_version'] ?? self::LEGACY_RULES_VERSION) : self::LEGACY_RULES_VERSION);
                        $sealedAt = $sealed[$version] ?? null;

                        DB::table($table)->where('id', $battle->id)->whereNull('type_chart_version')->update([
                            'type_chart_version' => $sealedAt !== null && $sealedAt <= $battle->created_at ? $version : self::NEUTRAL,
                        ]);
                    }
                });
        }
    }

    public function down(): void
    {
        // Data step only: the pins stay, they describe what the matches were playing under.
    }
};
