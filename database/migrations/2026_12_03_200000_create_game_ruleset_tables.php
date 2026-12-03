<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Versioned gameplay rulesets and the active pointer. Additive only: no existing table changes,
 * and no ruleset is inserted (see `game-rules:seed-baseline`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('game_rulesets', function (Blueprint $table) {
            $table->id();
            $table->string('scope', 32);
            $table->unsignedInteger('revision');
            $table->unsignedSmallInteger('schema_version');
            $table->string('public_rules_version', 64);
            $table->string('combat_rules_version', 64);
            $table->string('status', 16);
            $table->string('source', 16);
            $table->foreignId('parent_id')->nullable()->constrained('game_rulesets')->restrictOnDelete();
            $table->jsonb('payload');
            $table->char('checksum', 64);
            $table->text('change_reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('admin_users')->restrictOnDelete();
            $table->foreignId('published_by')->nullable()->constrained('admin_users')->restrictOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('retired_at')->nullable();
            $table->timestamps();

            $table->unique(['scope', 'revision']);
            $table->index(['scope', 'status']);
        });

        Schema::create('game_ruleset_active', function (Blueprint $table) {
            $table->string('scope', 32)->primary();
            $table->foreignId('ruleset_id')->constrained('game_rulesets')->restrictOnDelete();
            $table->unsignedInteger('lock_version')->default(1);
            $table->foreignId('activated_by')->nullable()->constrained('admin_users')->restrictOnDelete();
            $table->timestamp('activated_at');
        });

        match (DB::getDriverName()) {
            'pgsql' => $this->guardPostgres(),
            'sqlite' => $this->guardSqlite(),
            default => throw new RuntimeException('Game ruleset immutability is only implemented for pgsql and sqlite.'),
        };
    }

    public function down(): void
    {
        Schema::dropIfExists('game_ruleset_active');
        Schema::dropIfExists('game_rulesets');

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION IF EXISTS game_rulesets_guard(); DROP FUNCTION IF EXISTS game_ruleset_active_guard();');
        }
    }

    private function guardPostgres(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION game_rulesets_guard() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.status = 'draft' THEN
                    IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
                    RETURN NEW;
                END IF;
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'published game rulesets cannot be deleted';
                END IF;
                IF OLD.status <> 'published' OR NEW.status <> 'retired'
                    OR (to_jsonb(NEW) - 'status' - 'retired_at' - 'updated_at')
                        IS DISTINCT FROM (to_jsonb(OLD) - 'status' - 'retired_at' - 'updated_at') THEN
                    RAISE EXCEPTION 'published game rulesets are immutable';
                END IF;
                IF EXISTS (SELECT 1 FROM game_ruleset_active WHERE ruleset_id = OLD.id) THEN
                    RAISE EXCEPTION 'the active game ruleset cannot be retired';
                END IF;
                RETURN NEW;
            END $$;

            CREATE TRIGGER game_rulesets_guard BEFORE UPDATE OR DELETE ON game_rulesets
                FOR EACH ROW EXECUTE FUNCTION game_rulesets_guard();

            CREATE FUNCTION game_ruleset_active_guard() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM 1 FROM game_rulesets
                    WHERE id = NEW.ruleset_id AND scope = NEW.scope AND status = 'published' FOR SHARE;
                IF NOT FOUND THEN
                    RAISE EXCEPTION 'the active pointer must reference a published ruleset of its scope';
                END IF;
                RETURN NEW;
            END $$;

            CREATE TRIGGER game_ruleset_active_guard BEFORE INSERT OR UPDATE ON game_ruleset_active
                FOR EACH ROW EXECUTE FUNCTION game_ruleset_active_guard();
            SQL);
    }

    private function guardSqlite(): void
    {
        $columns = [
            'id', 'scope', 'revision', 'schema_version', 'public_rules_version', 'combat_rules_version', 'source',
            'parent_id', 'payload', 'checksum', 'change_reason', 'created_by', 'published_by', 'published_at', 'created_at',
        ];
        $changed = implode(' OR ', array_map(static fn (string $c): string => "NEW.{$c} IS NOT OLD.{$c}", $columns));

        DB::unprepared("CREATE TRIGGER game_rulesets_immutable BEFORE UPDATE ON game_rulesets
            WHEN OLD.status <> 'draft' AND (OLD.status <> 'published' OR NEW.status <> 'retired' OR {$changed}
                OR EXISTS (SELECT 1 FROM game_ruleset_active WHERE ruleset_id = OLD.id))
            BEGIN SELECT RAISE(ABORT, 'published game rulesets are immutable'); END");

        DB::unprepared("CREATE TRIGGER game_rulesets_undeletable BEFORE DELETE ON game_rulesets
            WHEN OLD.status <> 'draft'
            BEGIN SELECT RAISE(ABORT, 'published game rulesets cannot be deleted'); END");

        foreach (['INSERT', 'UPDATE'] as $operation) {
            $name = 'game_ruleset_active_guard_'.strtolower($operation);
            DB::unprepared("CREATE TRIGGER {$name} BEFORE {$operation} ON game_ruleset_active
                WHEN NOT EXISTS (SELECT 1 FROM game_rulesets WHERE id = NEW.ruleset_id AND scope = NEW.scope AND status = 'published')
                BEGIN SELECT RAISE(ABORT, 'the active pointer must reference a published ruleset of its scope'); END");
        }
    }
};
