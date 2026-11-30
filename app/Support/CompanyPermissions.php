<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

final class CompanyPermissions
{
    public static function selectedCompany(): ?int
    {
        if (! app()->bound('request')) {
            return null;
        }
        $r = request();
        $id = $r->input('company_id');
        if ($r->is('api/v1/companies/*')) {
            $id = $r->segment(4);
        }

        return filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
    }

    public static function role(string $name, int $companyId): array
    {
        $override = DB::table('company_role_permissions')->where('company_id', $companyId)->where('role_name', $name)->value('permissions_json');

        return $override !== null ? json_decode($override, true) : Role::findByName($name, 'web')->permissions->pluck('name')->all();
    }

    public static function forCompany(User $user, int $companyId): Collection
    {
        if (! $user->is_platform_admin && ! $user->companies()->whereKey($companyId)->exists()) {
            return collect();
        }
        $names = $user->getRoleNames()->flatMap(fn (string $role) => self::role($role, $companyId))->merge($user->getDirectPermissions()->pluck('name'))->unique();

        return Permission::where('guard_name', 'web')->whereIn('name', $names)->get();
    }

    public static function effective(User $user, Collection $defaults): Collection
    {
        if ($user->is_platform_admin) {
            return $defaults;
        }
        if ($companyId = self::selectedCompany()) {
            return self::forCompany($user, $companyId);
        }
        $ids = $user->companies()->pluck('companies.id');
        if ($ids->isEmpty() || ! DB::table('company_role_permissions')->whereIn('company_id', $ids)->whereIn('role_name', $user->getRoleNames())->exists()) {
            return $defaults;
        }
        // A request spanning companies receives only permissions shared by all of them.
        $effective = null;
        foreach ($ids as $id) {
            $permissions = self::forCompany($user, $id);
            $effective = $effective === null ? $permissions : $effective->whereIn('name', $permissions->pluck('name'));
        }

        return $effective ?? collect();
    }
}
