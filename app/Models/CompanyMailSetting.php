<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CompanyMailSetting extends Model
{
    protected $fillable = ['company_id', 'provider', 'host', 'port', 'encryption', 'username', 'password_encrypted', 'from_name', 'from_address', 'is_enabled'];

    protected $hidden = ['password_encrypted'];

    protected function casts(): array
    {
        return ['password_encrypted' => 'encrypted', 'is_enabled' => 'boolean', 'port' => 'integer', 'last_tested_at' => 'immutable_datetime'];
    }
}
