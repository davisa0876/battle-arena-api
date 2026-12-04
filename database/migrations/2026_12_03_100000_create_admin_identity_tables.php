<?php

use App\Domain\Admin\Enums\AdminPermission;
use App\Domain\Admin\Enums\AdminRole;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Additive: administrator identity, MFA, RBAC and the append-only audit trail.
 * No player table is touched. Roles and permissions are reference data, so they are seeded
 * here; no administrator account is ever created by a migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_users', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('email')->unique();
            $table->string('password');
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('session_version')->default(1);
            $table->text('mfa_secret')->nullable();
            $table->timestamp('mfa_confirmed_at')->nullable();
            $table->unsignedBigInteger('mfa_last_used_step')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->timestamps();
        });

        Schema::create('admin_mfa_recovery_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('admin_user_id')->constrained('admin_users')->cascadeOnDelete();
            $table->string('code_hash', 64);
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
            $table->unique(['admin_user_id', 'code_hash']);
        });

        Schema::create('admin_roles', function (Blueprint $table) {
            $table->id();
            $table->string('key', 64)->unique();
            $table->timestamps();
        });

        Schema::create('admin_permissions', function (Blueprint $table) {
            $table->id();
            $table->string('key', 64)->unique();
            $table->timestamps();
        });

        Schema::create('admin_permission_role', function (Blueprint $table) {
            $table->foreignId('admin_role_id')->constrained('admin_roles')->cascadeOnDelete();
            $table->foreignId('admin_permission_id')->constrained('admin_permissions')->cascadeOnDelete();
            $table->primary(['admin_role_id', 'admin_permission_id']);
        });

        Schema::create('admin_role_user', function (Blueprint $table) {
            $table->foreignId('admin_user_id')->constrained('admin_users')->cascadeOnDelete();
            $table->foreignId('admin_role_id')->constrained('admin_roles')->restrictOnDelete();
            $table->primary(['admin_user_id', 'admin_role_id']);
        });

        Schema::create('admin_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->uuid('event_id')->unique();
            // No foreign key: audit rows must never be altered by account changes.
            $table->unsignedBigInteger('actor_admin_id')->nullable()->index();
            $table->string('action', 64);
            $table->string('outcome', 16);
            $table->string('target_type', 64)->nullable();
            $table->string('target_id', 64)->nullable();
            $table->json('changes')->nullable();
            $table->string('reason', 500)->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->index();
            $table->index(['action', 'created_at']);
        });

        $this->seedAccessControl();
    }

    public function down(): void
    {
        foreach ([
            'admin_audit_logs', 'admin_role_user', 'admin_permission_role', 'admin_permissions',
            'admin_roles', 'admin_mfa_recovery_codes', 'admin_users',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function seedAccessControl(): void
    {
        $now = now();

        foreach (AdminPermission::cases() as $permission) {
            DB::table('admin_permissions')->insert(['key' => $permission->value, 'created_at' => $now, 'updated_at' => $now]);
        }

        $permissionIds = DB::table('admin_permissions')->pluck('id', 'key');

        foreach (AdminRole::cases() as $role) {
            $roleId = DB::table('admin_roles')->insertGetId(['key' => $role->value, 'created_at' => $now, 'updated_at' => $now]);

            foreach ($role->defaultPermissions() as $permission) {
                DB::table('admin_permission_role')->insert([
                    'admin_role_id' => $roleId,
                    'admin_permission_id' => $permissionIds[$permission->value],
                ]);
            }
        }
    }
};
