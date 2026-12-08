<?php

namespace Tests\Feature;

use App\Actions\RecordAudit;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Notifications\AccountInvitation;
use App\Notifications\CompanyPasswordReset;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MilestoneSixteenFiveEightTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function workspace(): array
    {
        $this->freezeTime();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('x', 32))]);
        $this->seed(RolePermissionSeeder::class);
        $company = Company::factory()->create();
        $admin = $this->member($company, 'system-administrator');
        Sanctum::actingAs($admin);

        return [$admin, $company];
    }

    private function member(Company $company, string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);
        $user->companies()->attach($company->id);

        return $user;
    }

    private function deletedMember(Company $company): User
    {
        $user = $this->member($company, 'finance-manager');
        $user->forceFill(['is_active' => false, 'must_change_password' => true, 'two_factor_secret' => 'old-secret', 'two_factor_confirmed_at' => now(), 'two_factor_recovery_codes' => ['old-code']])->save();
        RecordAudit::write($user, 'historical.action', $company);
        $this->deleteJson('/api/v1/users/'.$user->id.'?company_id='.$company->id)->assertOk();
        $this->assertSoftDeleted($user);

        return $user;
    }

    private function invite(Company $company, User $user, ?int $branchId = null): string
    {
        Notification::fake([AccountInvitation::class]);
        $this->postJson('/api/v1/invitations', ['company_id' => $company->id, 'branch_id' => $branchId, 'email' => $user->email, 'role' => 'operations-manager'])->assertCreated();
        Notification::assertSentOnDemand(AccountInvitation::class);

        return Notification::sent(new AnonymousNotifiable, AccountInvitation::class)->sole()->token;
    }

    private function credentials(): array
    {
        return ['name' => 'Restored Member', 'password' => 'NewPassword123', 'password_confirmation' => 'NewPassword123'];
    }

    private function assertRestored(User $user, bool $mustChangePassword): void
    {
        $user = $user->fresh();
        $this->assertNotSoftDeleted($user);
        $this->assertSame('Restored Member', $user->name);
        $this->assertTrue($user->is_active);
        $this->assertSame($mustChangePassword, $user->must_change_password);
        $this->assertTrue(Hash::check('NewPassword123', $user->password));
        $this->assertNull($user->two_factor_secret);
        $this->assertNull($user->two_factor_confirmed_at);
        $this->assertNull($user->two_factor_recovery_codes);
        $this->assertSame(['operations-manager'], $user->getRoleNames()->all());
        $this->assertDatabaseHas('audit_events', ['action' => 'historical.action', 'user_id' => $user->id]);
        $this->assertDatabaseHas('audit_events', ['action' => 'user.restored', 'subject_id' => $user->id]);
    }

    public function test_invitation_and_password_reset_links_use_the_public_frontend(): void
    {
        config(['app.frontend_url' => 'https://drivecore.innovize-tech.com/', 'app.url' => 'https://158.180.34.27']);
        $user = User::factory()->make(['email' => 'invitee@example.com']);

        $invitation = (new AccountInvitation('sample-token', 'Example'))->toMail(new AnonymousNotifiable);
        $reset = (new CompanyPasswordReset('reset-token', null))->toMail($user);

        $this->assertSame('https://drivecore.innovize-tech.com/accept-invitation?token=sample-token', $invitation->actionUrl);
        $this->assertSame('https://drivecore.innovize-tech.com/reset-password?token=reset-token&email=invitee%40example.com', $reset->actionUrl);
    }

    public function test_reinviting_deleted_email_restores_same_user_and_preserves_audit_history(): void
    {
        [, $company] = $this->workspace();
        $user = $this->deletedMember($company);
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $token = $this->invite($company, $user, $branch->id);
        $this->getJson('/api/v1/invitations/preview?token='.$token)->assertOk()->assertJsonPath('data.account_exists', false);

        $this->postJson('/api/v1/invitations/accept', ['token' => $token] + $this->credentials())->assertOk()->assertJsonPath('data.id', $user->id)->assertJsonPath('data.two_factor_enabled', false);

        $this->assertRestored($user, false);
        $this->assertDatabaseHas('company_user', ['company_id' => $company->id, 'user_id' => $user->id, 'branch_id' => $branch->id]);
        $this->assertDatabaseHas('audit_events', ['action' => 'invitation.accepted', 'user_id' => $user->id]);
        $this->postJson('/api/v1/invitations/accept', ['token' => $token] + $this->credentials())->assertGone();
    }

    public function test_restoring_invitation_requires_fresh_name_and_confirmed_strong_password(): void
    {
        [, $company] = $this->workspace();
        $user = $this->deletedMember($company);
        $token = $this->invite($company, $user);

        $this->postJson('/api/v1/invitations/accept', ['token' => $token, 'password' => 'short'])->assertUnprocessable()->assertJsonValidationErrors(['name', 'password']);
        $this->postJson('/api/v1/invitations/accept', ['token' => $token, 'name' => 'Member', 'password' => 'NewPassword123', 'password_confirmation' => 'WrongPassword123'])->assertUnprocessable()->assertJsonValidationErrors('password');

        $this->assertSoftDeleted($user);
        $this->assertDatabaseMissing('audit_events', ['action' => 'user.restored']);
        $this->assertDatabaseHas('invitations', ['email' => $user->email, 'accepted_at' => null]);
    }

    public function test_pending_invitation_and_active_company_member_return_422(): void
    {
        [, $company] = $this->workspace();
        $user = $this->deletedMember($company);
        $this->invite($company, $user);
        $payload = ['company_id' => $company->id, 'email' => $user->email, 'role' => 'operations-manager'];
        $this->postJson('/api/v1/invitations', $payload)->assertUnprocessable()->assertJsonValidationErrors('email');
        $member = $this->member($company, 'operations-manager');
        $this->postJson('/api/v1/invitations', array_replace($payload, ['email' => $member->email]))->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertDatabaseCount('invitations', 1);
    }

    public function test_recreating_deleted_email_restores_same_user_and_active_duplicates_return_422(): void
    {
        [, $company] = $this->workspace();
        $user = $this->deletedMember($company);
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $payload = $this->credentials() + ['company_id' => $company->id, 'branch_id' => $branch->id, 'email' => $user->email, 'role' => 'operations-manager'];

        $this->postJson('/api/v1/users', $payload)->assertCreated()->assertJsonPath('data.id', $user->id)->assertJsonPath('data.must_change_password', true);

        $this->assertRestored($user, true);
        $this->assertDatabaseHas('company_user', ['company_id' => $company->id, 'user_id' => $user->id, 'branch_id' => $branch->id]);
        $this->postJson('/api/v1/users', $payload)->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertSame(1, User::withTrashed()->where('email', $user->email)->count());
    }

    public function test_hr_and_branch_admin_cannot_restore_removed_accounts_or_assign_privileged_roles(): void
    {
        [$admin, $company] = $this->workspace();
        $user = $this->deletedMember($company);
        $hr = $this->member($company, 'hr-admin-manager');
        Sanctum::actingAs($hr);
        $payload = $this->credentials() + ['company_id' => $company->id, 'email' => $user->email, 'role' => 'operations-manager'];
        $this->postJson('/api/v1/invitations', $payload)->assertForbidden();
        $this->postJson('/api/v1/users', $payload)->assertForbidden();
        $this->postJson('/api/v1/invitations', array_replace($payload, ['email' => 'privileged@example.com', 'role' => 'ceo']))->assertForbidden();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $admin->companies()->updateExistingPivot($company->id, ['branch_id' => $branch->id]);
        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/invitations', $payload)->assertForbidden();
        $this->postJson('/api/v1/users', $payload)->assertForbidden();
        $this->assertSoftDeleted($user);
    }

    public function test_active_account_invitation_still_requires_existing_password_and_role(): void
    {
        [, $company] = $this->workspace();
        $user = $this->member(Company::factory()->create(), 'operations-manager');
        $token = $this->invite($company, $user);
        $this->getJson('/api/v1/invitations/preview?token='.$token)->assertOk()->assertJsonPath('data.account_exists', true);
        $this->postJson('/api/v1/invitations/accept', ['token' => $token, 'password' => 'WrongPassword123'])->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->assertDatabaseMissing('company_user', ['company_id' => $company->id, 'user_id' => $user->id]);
        $this->postJson('/api/v1/invitations/accept', ['token' => $token, 'password' => 'password'])->assertOk()->assertJsonPath('data.id', $user->id);
        $this->assertDatabaseMissing('audit_events', ['action' => 'user.restored']);
    }

    public function test_currency_is_available_to_members_and_settings_persist_supported_codes(): void
    {
        [$admin, $company] = $this->workspace();
        $member = $this->member($company, 'operations-manager');
        foreach (['GHC', 'USD', 'EUR'] as $currency) {
            Sanctum::actingAs($admin);
            $this->patchJson('/api/v1/companies/'.$company->id.'/settings', ['currency' => $currency])->assertOk()->assertJsonPath('data.currency', $currency);
            $this->assertDatabaseHas('companies', ['id' => $company->id, 'currency' => $currency]);
            Sanctum::actingAs($member);
            $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.companies.0.currency', $currency);
        }
        Sanctum::actingAs($admin);
        $this->patchJson('/api/v1/companies/'.$company->id.'/settings', ['currency' => 'XYZ'])->assertUnprocessable()->assertJsonValidationErrors('currency');
        $this->assertDatabaseHas('companies', ['id' => $company->id, 'currency' => 'EUR']);
        $this->assertDatabaseHas('audit_events', ['action' => 'company.settings_updated', 'subject_id' => $company->id]);
    }

    public function test_new_companies_default_to_ghc_and_explicit_currency_is_preserved(): void
    {
        [$admin] = $this->workspace();
        $admin->forceFill(['is_platform_admin' => true])->save();

        $id = $this->postJson('/api/v1/companies', ['name' => 'Ghana Company'])->assertCreated()->json('data.id');
        $this->assertDatabaseHas('companies', ['id' => $id, 'currency' => 'GHC']);
        $id = $this->postJson('/api/v1/companies', ['name' => 'Existing Currency Company', 'currency' => 'ZMW'])->assertCreated()->json('data.id');
        $this->assertDatabaseHas('companies', ['id' => $id, 'currency' => 'ZMW']);
    }

    public function test_company_administrator_cannot_restore_a_platform_account(): void
    {
        [, $company] = $this->workspace();
        $user = User::factory()->create(['is_platform_admin' => true]);
        $user->delete();
        $payload = $this->credentials() + ['company_id' => $company->id, 'email' => $user->email, 'role' => 'operations-manager'];

        $this->postJson('/api/v1/invitations', $payload)->assertForbidden();
        $this->postJson('/api/v1/users', $payload)->assertForbidden();

        $this->assertSoftDeleted($user);
        $this->assertDatabaseCount('invitations', 0);
    }

    public function test_cross_company_and_insufficient_permission_requests_cannot_restore_or_change_currency(): void
    {
        [$admin, $company] = $this->workspace();
        $user = $this->deletedMember($company);
        $other = Company::factory()->create();
        $payload = $this->credentials() + ['company_id' => $other->id, 'email' => $user->email, 'role' => 'operations-manager'];
        $this->postJson('/api/v1/invitations', $payload)->assertNotFound();
        $this->postJson('/api/v1/users', $payload)->assertNotFound();
        $this->patchJson('/api/v1/companies/'.$other->id.'/settings', ['currency' => 'USD'])->assertNotFound();
        Sanctum::actingAs($this->member($company, 'viewer'));
        $this->postJson('/api/v1/invitations', array_replace($payload, ['company_id' => $company->id]))->assertForbidden();
        $this->postJson('/api/v1/users', array_replace($payload, ['company_id' => $company->id]))->assertForbidden();
        $this->patchJson('/api/v1/companies/'.$company->id.'/settings', ['currency' => 'USD'])->assertForbidden();
        $this->assertSoftDeleted($user);
        $this->assertDatabaseHas('companies', ['id' => $company->id, 'currency' => 'GHC']);
    }
}
