<?php

namespace App\Console\Commands;

use App\Application\GameRules\BaselineRulesetSeeder;
use App\Application\GameRules\BaselineSeedResult;
use App\Application\GameRules\Enums\BaselineSeedStatus;
use Illuminate\Console\Command;

class SeedBaselineRulesetCommand extends Command
{
    protected $signature = 'game-rules:seed-baseline {--check : Compare the active ruleset with config without writing}';

    protected $description = 'Store the configured gameplay values as the initial ruleset; never replaces an active one.';

    public function handle(BaselineRulesetSeeder $seeder): int
    {
        if ($this->option('check')) {
            $result = $seeder->compare($seeder->fromConfig());
            if ($result === null) {
                $this->error('No active ruleset.');

                return self::FAILURE;
            }
            $this->report($result);

            return $result->status === BaselineSeedStatus::AlreadyActive ? self::SUCCESS : self::FAILURE;
        }

        $this->report($seeder->seed());

        return self::SUCCESS;
    }

    private function report(BaselineSeedResult $result): void
    {
        $label = "revision {$result->record->revision} (public {$result->record->public_rules_version}, "
            ."combat {$result->record->combat_rules_version})";

        match ($result->status) {
            BaselineSeedStatus::Created => $this->info("Baseline stored and activated: {$label}."),
            BaselineSeedStatus::AlreadyActive => $this->info("Active ruleset matches config: {$label}. Nothing changed."),
            BaselineSeedStatus::DiffersFromConfig => $this->warn("Active ruleset differs from config: {$label}. Left untouched."),
        };
    }
}
