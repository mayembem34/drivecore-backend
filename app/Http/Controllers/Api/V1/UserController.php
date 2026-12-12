<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\RecordAudit;
use App\Http\Controllers\Controller;
use App\Http\Resources\ManagedUserResource;
use App\Http\Resources\UserResource;
use App\Models\Company;
use App\Models\User;
use App\Support\AccountSessions;
use App\Support\CompanyAccess;
use App\Support\CompanyPermissions;
use App\Support\DirectoryQuery;
use App\Support\LeaseExecution;
use App\Support\RoleCatalog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

class UserController extends Controller
{
    private function workspace(Request $request): Company
    {
        $request->validate(['company_id' => ['required', 'integer', 'min:1']]);
        $company = CompanyAccess::company($request->user(), $request->integer('company_id'));
        abort_unless($request->user()->is_platform_admin || $company->pivot->branch_id === null, 403);

        return $company;
    }

    public function index(Request $request): AnonymousResourceCollection
    {
        $company = $this->workspace($request);
        $data = $request->validate(['branch_id' => ['sometimes', 'integer', 'min:1'], 'role' => ['sometimes', Rule::in(RoleCatalog::all())], 'is_active' => ['sometimes', 'boolean'], 'q' => ['sometimes', 'nullable', 'string', 'max:100'], 'page' => ['sometimes', 'integer', 'min:1', 'max:1000000']]);
        if (isset($data['branch_id'])) {
            CompanyAccess::branch($request->user(), $company->id, $data['branch_id']);
        }
        $query = User::query()->whereHas('companies', function (Builder $query) use ($company, $data): void {
            $query->where('companies.id', $company->id);
            if (isset($data['branch_id'])) {
                $query->where('company_user.branch_id', $data['branch_id']);
            }
        });
        if (! $request->user()->is_platform_admin) {
            $query->where('is_platform_admin', false);
        }
        if (isset($data['role'])) {
            $query->role($data['role']);
        }
        if (array_key_exists('is_active', $data)) {
            $query->where('is_active', $data['is_active']);
        }
        if (isset($data['q']) && trim($data['q']) !== '') {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($data['q'])).'%';
            $query->where(fn (Builder $part) => $part->whereRaw("LOWER(name) LIKE LOWER(?) ESCAPE '!'", [$pattern])->orWhereRaw("LOWER(email) LIKE LOWER(?) ESCAPE '!'", [$pattern]));
        }

        $query = DirectoryQuery::sort($request, $query, ['name' => 'name', 'email' => 'email', 'is_active' => 'is_active', 'role' => Role::selectRaw('MIN(roles.name)')->join('model_has_roles', 'model_has_roles.role_id', '=', 'roles.id')->whereColumn('model_has_roles.model_id', 'users.id')->where('model_has_roles.model_type', (new User)->getMorphClass())->where('roles.guard_name', 'web')]);

        return ManagedUserResource::collection($query->with(['roles', 'companies' => fn ($query) => $query->where('companies.id', $company->id)])->orderBy('id')->paginate(25)->withQueryString());
    }

    public function roles(Request $request): JsonResponse
    {
        $company = $this->workspace($request);

        return response()->json(['data' => Role::where('guard_name', 'web')->whereIn('name', RoleCatalog::assignable())->with('permissions')->orderBy('name')->get()->map(fn (Role $role) => ['name' => $role->name, 'permissions' => CompanyPermissions::role($role->name, $company->id), 'is_customized' => DB::table('company_role_permissions')->where('company_id', $company->id)->where('role_name', $role->name)->exists()])]);
    }

    public function update(Request $request, int $user): ManagedUserResource
    {
        $company = $this->workspace($request);
        $canAdminister = $request->user()->can('users.administer');
        abort_unless($canAdminister || $request->user()->hasAnyRole(['hr-admin-manager', 'hse-officer', 'system-administrator']), 403);
        abort_if(! $canAdminister && $request->hasAny(['branch_id', 'role', 'is_active']), 403);
        $rules = ['branch_id' => ['sometimes', 'nullable', 'integer', 'min:1'], 'role' => ['sometimes', Rule::in(RoleCatalog::all())], 'is_active' => ['sometimes', 'boolean'], 'driver_licence_class' => ['sometimes', 'nullable', 'string', 'max:32']];
        foreach (array_slice(LeaseExecution::DRIVER_FIELDS, 1) as $field) {
            $rules[$field] = ['sometimes', 'nullable', 'date_format:Y-m-d'];
        }
        $data = $request->validate($rules);
        if (isset($data['branch_id'])) {
            CompanyAccess::branch($request->user(), $company->id, $data['branch_id']);
        }

        return DB::transaction(function () use ($request, $user, $company, $data): ManagedUserResource {
            $record = User::whereHas('companies', fn (Builder $query) => $query->where('companies.id', $company->id))->lockForUpdate()->findOrFail($user);
            abort_if(! $request->user()->is_platform_admin && $record->is_platform_admin, 404);
            if (array_intersect(array_keys($data), ['role', 'branch_id', 'is_active'])) {
                RoleCatalog::canAssign($request, $data['role'] ?? null, $record);
            }
            abort_if($record->id === $request->user()->id && array_intersect(array_keys($data), ['role', 'branch_id', 'is_active']) !== [], 409, 'Use another administrator to change your own access.');
            abort_if(! $request->user()->is_platform_admin && (isset($data['role']) || array_key_exists('is_active', $data)) && $record->companies()->count() !== 1, 409, 'A platform administrator must change global access for a multi-company user.');
            if (isset($data['role'])) {
                $record->syncRoles($data['role']);
            }
            if (array_key_exists('is_active', $data)) {
                $record->is_active = $data['is_active'];
                $record->save();
                if (! $record->is_active) {
                    $record->tokens()->delete();
                }
            }
            if (array_key_exists('branch_id', $data)) {
                $record->companies()->updateExistingPivot($company->id, ['branch_id' => $data['branch_id']]);
            }
            $clearance = array_intersect_key($data, array_flip(LeaseExecution::DRIVER_FIELDS));
            abort_if($clearance !== [] && ! $request->user()->is_platform_admin && $record->companies()->count() !== 1, 409, 'A platform administrator must change shared driver credentials.');
            $record->fill($clearance)->save();
            RecordAudit::write($request->user(), 'user.updated', $record, $company->id);

            return new ManagedUserResource($record->load(['roles', 'companies' => fn ($query) => $query->where('companies.id', $company->id)]));
        });
    }

    public function destroy(Request $request, int $user): JsonResponse
    {
        $company = $this->workspace($request);
        abort_unless($request->user()->is_platform_admin || $request->user()->can('users.manage') || $request->user()->hasRole('hr-admin-manager'), 403);

        return DB::transaction(function () use ($request, $user, $company): JsonResponse {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $record = User::whereHas('companies', fn (Builder $q) => $q->where('companies.id', $company->id))->lockForUpdate()->findOrFail($user);
            abort_if(! $request->user()->is_platform_admin && $record->is_platform_admin, 404);
            abort_if($record->id === $request->user()->id, 409, 'You cannot delete your own account.');
            $hrOnly = $request->user()->hasRole('hr-admin-manager') && ! $request->user()->is_platform_admin && ! $request->user()->hasAnyRole(['system-administrator', 'company-admin']);
            abort_if($hrOnly && RoleCatalog::privileged($record), 403);
            $adminRoles = ['system-administrator', 'company-admin'];
            if ($record->is_active && $record->hasAnyRole($adminRoles)) {
                $anotherAdmin = $company->users()->where('users.id', '!=', $record->id)->where('is_active', true)->wherePivotNull('branch_id')->role($adminRoles)->exists();
                abort_unless($anotherAdmin, 409, 'Cannot delete the last active administrator for this company.');
            }
            RecordAudit::write($request->user(), 'user.deleted', $record, $company->id, ['entity_type' => 'user', 'entity_id' => $record->id, 'name' => $record->name]);
            $record->companies()->detach($company->id);
            AccountSessions::revoke($record);
            DB::table('sessions')->where('user_id', $record->id)->delete();
            DB::table('meeting_peers')->where('user_id', $record->id)->delete();
            if (! $record->companies()->exists()) {
                $record->delete();
            }

            return response()->json(['data' => ['deleted' => true, 'id' => $record->id]]);
        }, 3);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['company_id' => ['required', 'integer'], 'branch_id' => ['nullable', 'integer'], 'name' => ['required', 'string', 'max:255'], 'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->withoutTrashed(), 'lowercase'], 'password' => ['required', 'confirmed', Password::min(10)->letters()->numbers()], 'role' => ['required', Rule::in(RoleCatalog::all())]]);
        RoleCatalog::canAssign($request, $data['role']);
        $company = CompanyAccess::company($request->user(), $data['company_id']);
        abort_unless($request->user()->is_platform_admin || $company->pivot->branch_id === null, 403);
        if (isset($data['branch_id'])) {
            CompanyAccess::branch($request->user(), $company->id, $data['branch_id']);
        }

        return DB::transaction(function () use ($request, $data, $company): JsonResponse {
            $user = User::withTrashed()->where('email', $data['email'])->lockForUpdate()->first();
            if ($user && ! $user->trashed()) {
                throw ValidationException::withMessages(['email' => 'The email has already been taken.']);
            }
            if ($user) {
                abort_unless($request->user()->is_platform_admin || $request->user()->can('users.manage'), 403);
                abort_if($user->is_platform_admin && ! $request->user()->is_platform_admin, 403);
                $user->restore();
                $user->fill(collect($data)->only(['name', 'password'])->all())->forceFill(['is_active' => true, 'two_factor_secret' => null, 'two_factor_confirmed_at' => null, 'two_factor_recovery_codes' => null])->save();
                AccountSessions::revoke($user);
                RecordAudit::write($request->user(), 'user.restored', $user, $company->id);
            } else {
                $user = User::create(collect($data)->only(['name', 'email', 'password'])->all());
            }
            $user->forceFill(['must_change_password' => true])->save();
            $user->companies()->syncWithoutDetaching([$company->id => ['branch_id' => $data['branch_id'] ?? null]]);
            $user->syncRoles($data['role']);
            RecordAudit::write($request->user(), 'user.created', $company);

            return (new UserResource($user))->response()->setStatusCode(201);
        });
    }
}
