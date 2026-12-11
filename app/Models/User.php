<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Support\CompanyPermissions;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['driver_licence_class', 'driver_licence_expires_at', 'medical_clearance_expires_at', 'hse_certification_expires_at', 'name', 'email', 'password'])]
#[Hidden(['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'auth_version'])]
class User extends Authenticatable
{
    protected $attributes = ['is_active' => true, 'is_platform_admin' => false];

    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes, \Spatie\Permission\Traits\HasRoles {
        getAllPermissions as private globalPermissions;
    }

    public function getAllPermissions(): Collection
    {
        return CompanyPermissions::effective($this, $this->globalPermissions());
    }

    public function hasPermissionTo($permission, ?string $guardName = null): bool
    {
        $resolved = $this->filterPermission($permission, $guardName);

        return $this->getAllPermissions()->contains('name', $resolved->name);
    }

    public function companies(): BelongsToMany
    {
        return $this->belongsToMany(Company::class)->withPivot('branch_id');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'driver_licence_expires_at' => 'immutable_date', 'medical_clearance_expires_at' => 'immutable_date', 'hse_certification_expires_at' => 'immutable_date', 'email_verified_at' => 'datetime',
            'is_active' => 'boolean',
            'is_platform_admin' => 'boolean',
            'two_factor_secret' => 'encrypted', 'two_factor_recovery_codes' => 'encrypted:array', 'two_factor_confirmed_at' => 'immutable_datetime', 'password' => 'hashed', 'must_change_password' => 'boolean', 'auth_version' => 'integer',
        ];
    }
}
