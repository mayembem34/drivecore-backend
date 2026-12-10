<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\RecordAudit;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Support\CompanyAccess;
use App\Support\CompanyPermissions;
use App\Support\RoleCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;

class RolePermissionController extends Controller
{
    private function company(Request $r, string $roleName): Company
    {
        $r->validate(['company_id' => ['required', 'integer', 'min:1']]);
        $c = CompanyAccess::company($r->user(), $r->integer('company_id'));
        abort_unless($r->user()->is_platform_admin || ($c->pivot->branch_id === null && $r->user()->hasAnyRole(['system-administrator', 'company-admin'])), 403);
        abort_unless(in_array($roleName, RoleCatalog::all(), true), 404);

        return $c;
    }

    public function update(Request $r, string $roleName): JsonResponse
    {
        $c = $this->company($r, $roleName);
        $d = $r->validate(['permissions' => ['present', 'array', 'max:150'], 'permissions.*' => ['required', 'string', 'distinct', Rule::in(Permission::where('guard_name', 'web')->pluck('name')->all())]]);
        if ($roleName === 'internal-auditor' && collect($d['permissions'])->contains(fn ($permission) => ! str_ends_with($permission, '.view'))) {
            throw ValidationException::withMessages(['permissions' => 'Internal auditors must retain read-only access.']);
        }
        if (in_array($roleName, ['system-administrator', 'company-admin'], true) && array_diff(['users.manage', 'roles.view', 'settings.manage'], $d['permissions'])) {
            throw ValidationException::withMessages(['permissions' => 'Administrator roles require users.manage, roles.view and settings.manage.']);
        }

        return DB::transaction(function () use ($r, $c, $roleName, $d): JsonResponse {
            Company::whereKey($c->id)->lockForUpdate()->firstOrFail();
            DB::table('company_role_permissions')->updateOrInsert(['company_id' => $c->id, 'role_name' => $roleName], ['permissions_json' => json_encode(array_values($d['permissions'])), 'created_at' => now(), 'updated_at' => now()]);
            RecordAudit::write($r->user(), 'role.permissions_updated', $c, metadata: ['role_name' => $roleName, 'permissions' => $d['permissions']]);

            return response()->json(['data' => ['name' => $roleName, 'permissions' => CompanyPermissions::role($roleName, $c->id), 'is_customized' => true]]);
        }, 3);
    }

    public function reset(Request $r, string $roleName): JsonResponse
    {
        $c = $this->company($r, $roleName);

        return DB::transaction(function () use ($r, $c, $roleName): JsonResponse {
            Company::whereKey($c->id)->lockForUpdate()->firstOrFail();
            DB::table('company_role_permissions')->where('company_id', $c->id)->where('role_name', $roleName)->delete();
            RecordAudit::write($r->user(), 'role.permissions_reset', $c, metadata: ['role_name' => $roleName]);

            return response()->json(['data' => ['name' => $roleName, 'permissions' => CompanyPermissions::role($roleName, $c->id), 'is_customized' => false]]);
        }, 3);
    }
}
