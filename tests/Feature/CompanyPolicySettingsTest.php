<?php

namespace Tests\Feature;

use App\Models\ApprovalRequest;
use App\Models\ApprovalThreshold;
use App\Models\AuditEvent;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Quotation;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CompanyPolicySettingsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function workspace(): array
    {
        $this->freezeTime();
        $this->seed(RolePermissionSeeder::class);
        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $admin = $this->member($company, 'company-admin');
        Sanctum::actingAs($admin);

        return [$admin, $company, $branch];
    }

    private function member(Company $company, string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);
        $user->companies()->attach($company->id);

        return $user;
    }

    private function bands(): array
    {
        return [['up_to_pct' => 5, 'approver_role' => null], ['up_to_pct' => 15, 'approver_role' => 'general-manager'], ['up_to_pct' => 100, 'approver_role' => 'ceo']];
    }

    private function quotePayload(Company $company, Branch $branch): array
    {
        $customer = Customer::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $vehicle = Vehicle::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'status' => 'available', 'daily_rate_minor' => 10000]);

        return ['company_id' => $company->id, 'branch_id' => $branch->id, 'customer_id' => $customer->id, 'vehicle_ids' => [$vehicle->id], 'starts_at' => '2027-01-01T09:00:00Z', 'ends_at' => '2027-01-02T09:00:00Z'];
    }

    public function test_admin_can_save_read_and_partially_update_targets_with_an_audit_trail(): void
    {
        [, $company] = $this->workspace();
        $url = '/api/v1/companies/'.$company->id.'/settings';
        $this->getJson($url)->assertOk()->assertJsonPath('data.discount_approval_bands', [])->assertJsonPath('data.operational_target_definitions.mtbf_hours.unit', 'hours');
        $this->patchJson($url, ['discount_approval_bands' => $this->bands(), 'operational_targets' => ['fleet_availability_pct' => '90', 'mttr_hours' => 3.5, 'tier_1_triage_minutes' => 25]])->assertOk()->assertJsonPath('data.operational_targets.fleet_availability_pct', 90)->assertJsonPath('data.discount_approval_bands.1.up_to_pct', 15);
        $this->patchJson($url, ['operational_targets' => ['mttr_hours' => 2, 'tier_1_triage_minutes' => null]])->assertOk()->assertJsonPath('data.operational_targets.fleet_availability_pct', 90)->assertJsonPath('data.operational_targets.mttr_hours', 2)->assertJsonPath('data.operational_targets.tier_1_triage_minutes', null);
        $this->assertSame(2, $company->fresh()->operational_targets['mttr_hours']);
        $event = AuditEvent::where('action', 'company.settings_updated')->latest('id')->firstOrFail();
        $this->assertSame(3.5, $event->metadata['previous_policy']['operational_targets']['mttr_hours']);
        $this->assertSame(2, $event->metadata['current_policy']['operational_targets']['mttr_hours']);
        $this->assertSame($company->id, $event->company_id);
    }

    public static function invalidSettings(): array
    {
        return [
            'unordered bands' => [['discount_approval_bands' => [['up_to_pct' => 15, 'approver_role' => null], ['up_to_pct' => 5, 'approver_role' => 'ceo'], ['up_to_pct' => 100, 'approver_role' => 'ceo']]], 'discount_approval_bands.1.up_to_pct'],
            'duplicate limits' => [['discount_approval_bands' => [['up_to_pct' => 100, 'approver_role' => null], ['up_to_pct' => 100, 'approver_role' => 'ceo']]], 'discount_approval_bands.1.up_to_pct'],
            'incomplete coverage' => [['discount_approval_bands' => [['up_to_pct' => 95, 'approver_role' => 'ceo']]], 'discount_approval_bands'],
            'unknown role' => [['discount_approval_bands' => [['up_to_pct' => 100, 'approver_role' => 'driver']]], 'discount_approval_bands.0.approver_role'],
            'unknown nested property' => [['discount_approval_bands' => [['up_to_pct' => 100, 'approver_role' => null, 'bypass' => true]]], 'discount_approval_bands.0'],
            'percentage above 100' => [['operational_targets' => ['fleet_availability_pct' => 101]], 'operational_targets.fleet_availability_pct'],
            'negative duration' => [['operational_targets' => ['mttr_hours' => -1]], 'operational_targets.mttr_hours'],
            'fractional minute' => [['operational_targets' => ['tier_1_triage_minutes' => 0.5]], 'operational_targets.tier_1_triage_minutes'],
            'unknown target' => [['operational_targets' => ['arbitrary_setting' => 123]], 'operational_targets'],
        ];
    }

    #[DataProvider('invalidSettings')]
    public function test_invalid_settings_return_422_without_changing_policy(array $payload, string $error): void
    {
        [, $company] = $this->workspace();
        $this->patchJson('/api/v1/companies/'.$company->id.'/settings', $payload)->assertUnprocessable()->assertJsonValidationErrors($error);
        $this->assertNull($company->fresh()->discount_approval_bands);
        $this->assertNull($company->fresh()->operational_targets);
        $this->assertDatabaseMissing('audit_events', ['action' => 'company.settings_updated']);
    }

    public function test_fractional_discount_values_have_no_gaps_and_use_the_configured_role(): void
    {
        [, $company, $branch] = $this->workspace();
        $this->patchJson('/api/v1/companies/'.$company->id.'/settings', ['discount_approval_bands' => $this->bands()])->assertOk();
        $requester = $this->member($company, 'operations');
        Sanctum::actingAs($requester);
        $payload = $this->quotePayload($company, $branch);
        foreach ([[0, 'approved', null], [5, 'approved', null], [5.5, 'pending_approval', 'general-manager'], [15, 'pending_approval', 'general-manager'], [15.01, 'pending_approval', 'ceo'], [100, 'pending_approval', 'ceo']] as [$pct, $status, $role]) {
            $id = $this->postJson('/api/v1/quotations', $payload + ['discount_pct' => $pct])->assertCreated()->assertJsonPath('data.status', $status)->json('data.id');
            if ($role !== null) {
                $this->assertSame($role, ApprovalRequest::where('entity_type', 'quotation')->where('entity_id', $id)->firstOrFail()->discount_policy['approver_role']);
            } else {
                $this->assertDatabaseMissing('approval_requests', ['entity_type' => 'quotation', 'entity_id' => $id]);
            }
        }
    }

    public function test_pending_approvals_keep_their_role_and_prices_after_admin_changes_bands(): void
    {
        [$admin, $company, $branch] = $this->workspace();
        $url = '/api/v1/companies/'.$company->id.'/settings';
        $this->patchJson($url, ['discount_approval_bands' => $this->bands()])->assertOk();
        $requester = $this->member($company, 'operations');
        Sanctum::actingAs($requester);
        $payload = $this->quotePayload($company, $branch) + ['discount_pct' => 7];
        $id = $this->postJson('/api/v1/quotations', $payload)->assertCreated()->json('data.id');
        $total = Quotation::findOrFail($id)->total_minor;
        $this->postJson('/api/v1/quotations/'.$id.'/approve-discount')->assertForbidden();
        Sanctum::actingAs($this->member($company, 'finance-manager'));
        $this->postJson('/api/v1/quotations/'.$id.'/approve-discount')->assertForbidden();
        Sanctum::actingAs($admin);
        $this->patchJson($url, ['discount_approval_bands' => [['up_to_pct' => 100, 'approver_role' => 'ceo']]])->assertOk();
        Sanctum::actingAs($this->member($company, 'general-manager'));
        $this->postJson('/api/v1/quotations/'.$id.'/approve-discount')->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.total_minor', $total);
        Sanctum::actingAs($requester);
        $new = $this->postJson('/api/v1/quotations', $payload)->assertCreated()->json('data.id');
        Sanctum::actingAs($this->member($company, 'general-manager'));
        $this->postJson('/api/v1/quotations/'.$new.'/approve-discount')->assertForbidden();
        Sanctum::actingAs($this->member($company, 'ceo'));
        $this->postJson('/api/v1/quotations/'.$new.'/approve-discount')->assertOk();
    }

    public function test_empty_bands_restore_existing_company_and_threshold_policies(): void
    {
        [, $company, $branch] = $this->workspace();
        $url = '/api/v1/companies/'.$company->id.'/settings';
        $payload = $this->quotePayload($company, $branch) + ['discount_pct' => 7];
        $this->patchJson($url, ['discount_approval_threshold_pct' => 10])->assertOk();
        $this->postJson('/api/v1/quotations', $payload)->assertCreated()->assertJsonPath('data.status', 'approved');
        ApprovalThreshold::create(['company_id' => $company->id, 'type' => 'discount', 'threshold_pct' => 5, 'approver_role' => 'ceo', 'is_active' => true]);
        $this->postJson('/api/v1/quotations', $payload)->assertCreated()->assertJsonPath('data.status', 'pending_approval');
        $this->patchJson($url, ['discount_approval_bands' => [['up_to_pct' => 100, 'approver_role' => null]]])->assertOk();
        $this->postJson('/api/v1/quotations', $payload)->assertCreated()->assertJsonPath('data.status', 'approved');
        $this->patchJson($url, ['discount_approval_bands' => []])->assertOk();
        $this->postJson('/api/v1/quotations', $payload)->assertCreated()->assertJsonPath('data.status', 'pending_approval');
    }

    public function test_settings_are_isolated_to_the_company_and_whole_company_administrators(): void
    {
        [$admin, $company, $branch] = $this->workspace();
        $payload = ['operational_targets' => ['mttr_hours' => 4]];
        $other = Company::factory()->create();
        $this->patchJson('/api/v1/companies/'.$other->id.'/settings', $payload)->assertNotFound();
        $this->getJson('/api/v1/companies/'.$other->id.'/settings')->assertNotFound();
        $admin->companies()->updateExistingPivot($company->id, ['branch_id' => $branch->id]);
        $this->patchJson('/api/v1/companies/'.$company->id.'/settings', $payload)->assertForbidden();
        Sanctum::actingAs($this->member($company, 'viewer'));
        $this->patchJson('/api/v1/companies/'.$company->id.'/settings', $payload)->assertForbidden();
        $this->assertNull($company->fresh()->operational_targets);
        $this->assertNull($other->fresh()->operational_targets);
    }

    public function test_settings_require_authentication(): void
    {
        $this->patchJson('/api/v1/companies/1/settings', ['operational_targets' => ['mttr_hours' => 4]])->assertUnauthorized();
    }

    public function test_generic_discount_approval_cannot_raise_the_value_past_its_authorized_band(): void
    {
        [, $company] = $this->workspace();
        $this->patchJson('/api/v1/companies/'.$company->id.'/settings', ['discount_approval_bands' => $this->bands()])->assertOk();
        $this->postJson('/api/v1/approvals', ['company_id' => $company->id, 'type' => 'discount', 'title' => 'Invalid discount', 'requested_value' => '101', 'reason' => 'Commercial request'])->assertUnprocessable()->assertJsonValidationErrors('requested_value');
        $id = $this->postJson('/api/v1/approvals', ['company_id' => $company->id, 'type' => 'discount', 'title' => 'Discount approval', 'requested_value' => '7', 'reason' => 'Commercial request', 'discount_policy' => ['approver_role' => null]])->assertCreated()->assertJsonPath('data.discount_policy.approver_role', 'general-manager')->json('data.id');
        $this->assertSame('general-manager', ApprovalRequest::findOrFail($id)->discount_policy['approver_role']);
        Sanctum::actingAs($this->member($company, 'general-manager'));
        $this->postJson('/api/v1/approvals/'.$id.'/approve', ['approved_value' => '20'])->assertUnprocessable()->assertJsonValidationErrors('approved_value');
        $this->assertDatabaseHas('approval_requests', ['id' => $id, 'status' => 'pending']);
        $this->postJson('/api/v1/approvals/'.$id.'/approve', ['approved_value' => '7'])->assertOk()->assertJsonPath('data.status', 'approved');
    }
}
