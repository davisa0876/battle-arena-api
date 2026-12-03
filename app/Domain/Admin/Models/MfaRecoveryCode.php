<?php

namespace App\Domain\Admin\Models;

use Illuminate\Database\Eloquent\Model;

class MfaRecoveryCode extends Model
{
    protected $table = 'admin_mfa_recovery_codes';

    protected $fillable = ['admin_user_id', 'code_hash'];

    protected $hidden = ['code_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['used_at' => 'datetime'];
    }
}
