<?php

namespace Tests\Feature;

use App\Actions\UpgradeReservationGovernance;
use App\Models\ApprovalRequest;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Document;
use App\Models\Quotation;
use App\Models\RateCard;
use App\Models\Reservation;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\EnterpriseApprovals;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MilestoneSeventeenTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function workspace(bool $matrix = true): array
    {
        $this->freezeTime();
        $this->seed(RolePermissionSeeder::class);
        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $admin = $this->member($company, 'system-administrator');
        Sanctum::actingAs($admin);
        if ($matrix) {
            EnterpriseApprovals::seed($company->id);
        }

        return [$company, $branch, $admin];
    }

    private function member(Company $company, string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);
        $user->companies()->attach($company->id);

        return $user;
    }

    private function booking(Company $company, Branch $branch, array $customer = [], array $vehicle = []): array
    {
        $customer = Customer::factory()->create($customer + ['company_id' => $company->id, 'branch_id' => $branch->id]);
        $vehicle = Vehicle::factory()->create($vehicle + ['company_id' => $company->id, 'branch_id' => $branch->id, 'daily_rate_minor' => 10000]);

        return [$customer, $vehicle, ['company_id' => $company->id, 'branch_id' => $branch->id, 'customer_id' => $customer->id, 'vehicle_id' => $vehicle->id, 'starts_at' => now()->addHour()->toISOString(), 'ends_at' => now()->addHours(25)->toISOString()]];
    }

    public function test_twenty_assignable_roles_and_auditor_has_no_write_access(): void
    {
        [$company] = $this->workspace();
        $roles = $this->getJson('/api/v1/roles?company_id='.$company->id)->assertOk()->json('data');
        $this->assertCount(20, $roles);
        $this->assertNotContains('company-admin', array_column($roles, 'name'));
        Sanctum::actingAs($this->member($company, 'internal-auditor'));
        $this->getJson('/api/v1/vehicles?company_id='.$company->id)->assertOk();
        $this->postJson('/api/v1/vehicles', [])->assertForbidden();
        $this->postJson('/api/v1/approvals', [])->assertForbidden();
    }

    public function test_new_company_mfa_default_and_enrollment_escape_routes(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $company = Company::create(['name' => 'New enterprise'])->refresh();
        $this->assertTrue($company->require_2fa_for_privileged);
        $user = $this->member($company, 'coo');
        Sanctum::actingAs($user);
        $this->getJson('/api/v1/vehicles?company_id='.$company->id)->assertForbidden();
        $this->getJson('/api/v1/auth/me')->assertOk();
        $this->postJson('/api/v1/auth/two-factor/setup')->assertOk();
        $company->update(['require_2fa_for_privileged' => false]);
        $this->getJson('/api/v1/vehicles?company_id='.$company->id)->assertOk();
    }

    public function test_default_discount_chain_enforces_sequential_independent_approvers_and_final_effect(): void
    {
        [$company, $branch, $admin] = $this->workspace();
        [$customer, $vehicle, $data] = $this->booking($company, $branch);
        $quote = $this->postJson('/api/v1/quotations', collect($data)->except('vehicle_id')->all() + ['vehicle_ids' => [$vehicle->id], 'discount_pct' => 20])->assertCreated()->assertJsonPath('data.status', 'pending_approval')->json('data.id');
        $approval = ApprovalRequest::where('entity_type', 'quotation')->where('entity_id', $quote)->sole();
        $this->assertSame('legal-compliance', $approval->required_role);
        $this->postJson('/api/v1/approvals/'.$approval->id.'/approve')->assertForbidden();
        $gm = $this->member($company, 'general-manager');
        Sanctum::actingAs($gm);
        $this->postJson('/api/v1/approvals/'.$approval->id.'/approve')->assertForbidden();
        $legal = $this->member($company, 'legal-compliance');
        $legal->assignRole('general-manager');
        Sanctum::actingAs($legal);
        $this->postJson('/api/v1/approvals/'.$approval->id.'/approve')->assertOk()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.required_role', 'general-manager');
        $this->assertSame('pending_approval', Quotation::findOrFail($quote)->status);
        $this->postJson('/api/v1/approvals/'.$approval->id.'/approve')->assertForbidden();
        Sanctum::actingAs($gm);
        $this->postJson('/api/v1/approvals/'.$approval->id.'/approve')->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertSame('approved', Quotation::findOrFail($quote)->status);
        $this->postJson('/api/v1/approvals/'.$approval->id.'/approve')->assertConflict();
    }

    public function test_custom_terms_override_zero_discount_and_rejection_skips_remaining_stages(): void
    {
        [$company, $branch] = $this->workspace();
        [$customer, $vehicle, $data] = $this->booking($company, $branch);
        $quote = $this->postJson('/api/v1/quotations', collect($data)->except('vehicle_id')->all() + ['vehicle_ids' => [$vehicle->id], 'has_custom_terms' => true, 'custom_terms_notes' => 'Non-standard payment clause'])->assertCreated()->assertJsonPath('data.status', 'pending_approval')->json('data.id');
        $a = ApprovalRequest::where('entity_id', $quote)->where('entity_type', 'quotation')->sole();
        Sanctum::actingAs($this->member($company, 'legal-compliance'));
        $this->postJson('/api/v1/approvals/'.$a->id.'/reject')->assertOk()->assertJsonPath('data.steps.1.status', 'skipped');
        $this->assertSame('rejected', Quotation::findOrFail($quote)->status);
    }

    public function test_credit_change_escalates_and_applies_only_after_all_three_stages(): void
    {
        [$company, $branch] = $this->workspace();
        [$customer] = $this->booking($company, $branch, ['credit_limit_minor' => 0]);
        $requester = $this->member($company, 'finance-manager');
        Sanctum::actingAs($requester);
        $id = $this->patchJson('/api/v1/customers/'.$customer->id.'/credit', ['credit_limit_minor' => 12000000, 'payment_terms_days' => 60])->assertStatus(202)->json('approval_request.id');
        $this->assertSame(0, $customer->fresh()->credit_limit_minor);
        foreach (['credit-control-manager', 'general-manager', 'ceo'] as $role) {
            Sanctum::actingAs($this->member($company, $role));
            $this->postJson('/api/v1/approvals/'.$id.'/approve')->assertOk();
        }
        $this->assertSame(12000000, $customer->fresh()->credit_limit_minor);
        $this->assertSame(60, $customer->fresh()->payment_terms_days);
    }

    public function test_kyc_clearance_requires_type_specific_checks_and_redacts_guarantor_identity(): void
    {
        [$company, $branch, $admin] = $this->workspace();
        [$customer, $vehicle, $data] = $this->booking($company, $branch, ['kyc_status' => 'pending_kyc']);
        $this->postJson('/api/v1/reservations', $data)->assertConflict();
        $legal = $this->member($company, 'legal-compliance');
        Sanctum::actingAs($legal);
        $url = '/api/v1/customers/'.$customer->id.'/kyc-clearance';
        $this->postJson($url, ['kyc_status' => 'cleared'])->assertUnprocessable();
        $checks = array_fill_keys(['national_id_verified', 'driver_licence_verified', 'bank_reference_verified', 'credit_registry_checked', 'guarantor_executed'], true);
        $this->postJson($url, ['kyc_status' => 'cleared', 'kyc_checklist' => $checks, 'guarantor_name' => 'Guarantor', 'guarantor_id_number' => 'PRIVATE-ID'])->assertOk()->assertJsonPath('data.kyc_status', 'cleared')->assertJsonPath('data.guarantor_id_number', 'PRIVATE-ID');
        $this->assertNotSame('PRIVATE-ID', DB::table('customers')->where('id', $customer->id)->value('guarantor_id_number'));
        Sanctum::actingAs($this->member($company, 'operations-manager'));
        $this->getJson('/api/v1/customers/'.$customer->id)->assertOk()->assertJsonMissingPath('data.guarantor_id_number');
        $this->postJson($url, ['kyc_status' => 'cleared'])->assertForbidden();
        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/reservations', $data)->assertCreated();
    }

    public function test_corporate_credit_includes_the_new_booking_and_other_unbilled_commitments(): void
    {
        [$company, $branch] = $this->workspace();
        [$customer, $vehicle, $data] = $this->booking($company, $branch, ['credit_limit_minor' => 15000]);
        $this->postJson('/api/v1/reservations', $data)->assertCreated();
        $next = Vehicle::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'daily_rate_minor' => 10000]);
        $this->postJson('/api/v1/reservations', array_replace($data, ['vehicle_id' => $next->id]))->assertConflict();
        $customer->update(['is_on_credit_hold' => true]);
        $this->postJson('/api/v1/reservations', array_replace($data, ['vehicle_id' => $next->id]))->assertConflict();
    }

    public function test_retail_payment_gate_uses_actual_invoice_and_held_deposit_and_provisional_overlap(): void
    {
        [$company, $branch] = $this->workspace();
        [$customer, $vehicle, $data] = $this->booking($company, $branch, ['payment_terms_days' => 0]);
        $reservation = $this->postJson('/api/v1/reservations', $data)->assertCreated()->assertJsonPath('data.status', 'pending_payment')->json('data.id');
        $record = Reservation::findOrFail($reservation);
        $this->postJson('/api/v1/reservations', $data)->assertUnprocessable();
        $this->postJson('/api/v1/reservations/'.$reservation.'/confirm-payment', ['paid' => true])->assertConflict();
        $rental = $this->postJson('/api/v1/rentals', ['reservation_id' => $reservation])->assertCreated()->json('data.id');
        $record->update(['required_deposit_minor' => 5000]);
        $invoice = $record->upfrontInvoice;
        $this->postJson('/api/v1/invoices/'.$invoice->id.'/issue')->assertOk();
        $this->postJson('/api/v1/invoices/'.$invoice->id.'/payments', ['amount_minor' => $invoice->total_minor, 'method' => 'cash', 'paid_at' => now()->toISOString(), 'reference' => 'UPFRONT'])->assertCreated();
        $this->postJson('/api/v1/reservations/'.$reservation.'/confirm-payment')->assertConflict();
        $this->postJson('/api/v1/rentals/'.$rental.'/deposit', ['status' => 'held', 'amount_minor' => 5000, 'reason' => 'Security deposit'])->assertOk();
        $this->postJson('/api/v1/reservations/'.$reservation.'/confirm-payment')->assertOk()->assertJsonPath('data.status', 'confirmed');
    }

    public function test_expired_vehicle_cannot_be_allocated_and_fleet_buckets_are_disjoint(): void
    {
        [$company, $branch] = $this->workspace();
        [$customer, $expired, $data] = $this->booking($company, $branch, [], ['insurance_expires_at' => today()->subDay()]);
        $this->postJson('/api/v1/reservations', $data)->assertConflict();
        foreach (['available', 'maintenance', 'rented', 'sold'] as $status) {
            Vehicle::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'status' => $status]);
        }
        $reserved = Vehicle::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        Reservation::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'customer_id' => $customer->id, 'vehicle_id' => $reserved->id, 'created_by' => auth()->id(), 'starts_at' => now()->addHour(), 'ends_at' => now()->addDay(), 'status' => 'pending_payment']);
        $fleet = $this->getJson('/api/v1/dashboard/summary?company_id='.$company->id)->assertOk()->json('data.fleet');
        $this->assertSame(5, $fleet['total']);
        foreach (['available', 'maintenance', 'on_rental', 'expired_compliance', 'reserved'] as $bucket) {
            $this->assertSame(1, $fleet[$bucket]);
        }
        $this->getJson('/api/v1/vehicles/'.$expired->id)->assertOk()->assertJsonPath('data.operational_readiness', 'expired_compliance')->assertJsonPath('data.has_expired_compliance', true);
    }

    public function test_admin_tiers_are_configurable_and_pending_steps_keep_their_snapshot(): void
    {
        [$company, $branch] = $this->workspace();
        $url = '/api/v1/companies/'.$company->id.'/approval-thresholds';
        $tier = ['type' => 'credit_limit', 'tier_order' => 1, 'min_minor' => 0, 'max_minor' => null, 'approver_chain' => ['ceo', 'board-member'], 'label' => 'Admin exposure policy'];
        $this->patchJson($url, ['thresholds' => [$tier]])->assertOk();
        [$customer] = $this->booking($company, $branch, ['credit_limit_minor' => 0]);
        $id = $this->patchJson('/api/v1/customers/'.$customer->id.'/credit', ['credit_limit_minor' => 500])->assertStatus(202)->assertJsonPath('approval_request.required_role', 'ceo')->json('approval_request.id');
        $this->patchJson($url, ['thresholds' => [array_replace($tier, ['approver_chain' => ['finance-manager']])]])->assertOk();
        Sanctum::actingAs($this->member($company, 'finance-manager'));
        $this->postJson('/api/v1/approvals/'.$id.'/approve')->assertForbidden();
        Sanctum::actingAs($this->member($company, 'ceo'));
        $this->postJson('/api/v1/approvals/'.$id.'/approve')->assertOk()->assertJsonPath('data.required_role', 'board-member');
        $this->assertSame(0, $customer->fresh()->credit_limit_minor);
    }

    public function test_type_specific_corporate_kyc_and_cross_company_scope(): void
    {
        [$company, $branch] = $this->workspace();
        [$customer] = $this->booking($company, $branch, ['type' => 'corporate', 'kyc_status' => 'pending_kyc']);
        $checks = array_fill_keys(['national_id_verified', 'driver_licence_verified', 'bank_reference_verified', 'credit_registry_checked', 'guarantor_executed'], true);
        $url = '/api/v1/customers/'.$customer->id.'/kyc-clearance';
        $this->postJson($url, ['kyc_status' => 'cleared', 'kyc_checklist' => $checks, 'guarantor_name' => 'Corporate guarantor'])->assertUnprocessable()->assertJsonValidationErrors('kyc_checklist.incorporation_cert_verified');
        $checks += ['incorporation_cert_verified' => true, 'tin_verified' => true];
        $this->postJson($url, ['kyc_status' => 'cleared', 'kyc_checklist' => $checks, 'guarantor_name' => 'Corporate guarantor'])->assertOk();
        $foreign = Company::factory()->create();
        Sanctum::actingAs($this->member($foreign, 'legal-compliance'));
        $this->postJson($url, ['kyc_status' => 'under_review'])->assertNotFound();
    }

    public function test_acceptance_notifies_credit_control_and_conversion_rechecks_kyc_and_compliance(): void
    {
        [$company, $branch] = $this->workspace();
        $credit = $this->member($company, 'credit-control-manager');
        [$customer, $vehicle, $data] = $this->booking($company, $branch, ['kyc_status' => 'pending_kyc']);
        $quote = $this->postJson('/api/v1/quotations', collect($data)->except('vehicle_id')->all() + ['vehicle_ids' => [$vehicle->id]])->assertCreated()->json('data.id');
        $this->postJson('/api/v1/quotations/'.$quote.'/accept', ['customer_acceptance_ref' => 'Email confirmation'])->assertOk();
        $this->assertDatabaseHas('user_notifications', ['user_id' => $credit->id, 'title' => 'KYC clearance required']);
        $this->postJson('/api/v1/quotations/'.$quote.'/convert')->assertConflict();
        $customer->update(['kyc_status' => 'cleared']);
        $vehicle->update(['roadworthy_expires_at' => today()->subDay()]);
        $this->postJson('/api/v1/quotations/'.$quote.'/convert')->assertConflict();
        $this->assertDatabaseCount('reservations', 0);
        $vehicle->update(['roadworthy_expires_at' => today()]);
        $this->postJson('/api/v1/quotations/'.$quote.'/convert')->assertOk();
    }

    public function test_compliance_day_boundaries_alias_and_expiring_upload_category(): void
    {
        [$company, $branch, $admin] = $this->workspace();
        foreach ([-1, 0, 7, 8, 15, 16, 30, 31] as $days) {
            Document::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'uploaded_by' => $admin->id, 'disk' => 'local', 'path' => 'doc.pdf', 'original_name' => 'doc.pdf', 'mime_type' => 'application/pdf', 'size' => 1, 'expires_at' => today()->addDays($days), 'category' => 'insurance']);
        }
        $this->getJson('/api/v1/compliance/expiries?company_id='.$company->id)->assertOk()->assertJsonPath('data.buckets', ['expired' => 1, 'd7' => 2, 'd15' => 2, 'd30' => 2, 'valid' => 1]);
        $this->getJson('/api/v1/compliance/expiries?company_id='.$company->id.'&bucket=d14')->assertOk()->assertJsonCount(2, 'data.rows')->assertJsonPath('data.rows.0.bucket', 'd15');
        Storage::fake('local');
        $data = ['company_id' => $company->id, 'branch_id' => $branch->id, 'expires_at' => today()->addYear()->toDateString(), 'file' => UploadedFile::fake()->create('policy.pdf', 5, 'application/pdf')];
        $this->postJson('/api/v1/documents', $data)->assertUnprocessable()->assertJsonValidationErrors('category');
        $this->postJson('/api/v1/documents', $data + ['category' => 'insurance'])->assertCreated()->assertJsonPath('data.category', 'insurance');
    }

    public function test_retail_rate_card_deposit_is_derived_and_cannot_be_changed_during_rental_creation(): void
    {
        [$company, $branch] = $this->workspace();
        [$customer, $vehicle, $data] = $this->booking($company, $branch, ['payment_terms_days' => 0]);
        $card = RateCard::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'name' => 'Retail daily', 'daily_rate_minor' => 8000, 'security_deposit_minor' => 5000, 'is_active' => true]);
        $id = $this->postJson('/api/v1/reservations', $data + ['rate_card_id' => $card->id])->assertCreated()->assertJsonPath('data.required_deposit_minor', 5000)->json('data.id');
        $different = $card->replicate();
        $different->name = 'Different card';
        $different->save();
        $this->postJson('/api/v1/rentals', ['reservation_id' => $id, 'rate_card_id' => $different->id])->assertConflict();
        $this->postJson('/api/v1/rentals', ['reservation_id' => $id])->assertCreated()->assertJsonPath('data.rate_card_id', $card->id);
        $this->postJson('/api/v1/reservations/'.$id.'/confirm-payment')->assertConflict();
    }

    public function test_upgrade_prices_existing_commitments_and_makes_legacy_retail_payable_once(): void
    {
        [$company, $branch, $admin] = $this->workspace();
        [$customer, $vehicle] = $this->booking($company, $branch, ['payment_terms_days' => 0]);
        $reservation = Reservation::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'customer_id' => $customer->id, 'vehicle_id' => $vehicle->id, 'created_by' => $admin->id, 'starts_at' => now()->addHour(), 'ends_at' => now()->addHours(25), 'status' => 'confirmed']);
        (new UpgradeReservationGovernance)->handle();
        (new UpgradeReservationGovernance)->handle();
        $this->assertSame('pending_payment', $reservation->fresh()->status);
        $this->assertGreaterThan(0, $reservation->fresh()->reservation_value_minor);
        $this->assertDatabaseCount('invoices', 1);
        $this->assertSame('draft', $reservation->fresh()->upfrontInvoice->status);
    }

    public function test_default_approval_boundaries_select_the_sop_chain(): void
    {
        [$company, $branch] = $this->workspace();
        $cases = [
            ['discount', '5', ['commercial-manager']],
            ['discount', '5.01', ['general-manager']],
            ['discount', '15', ['general-manager']],
            ['discount', '15.01', ['legal-compliance', 'general-manager']],
            ['credit_limit', '10000000', ['credit-control-manager', 'general-manager']],
            ['credit_limit', '10000001', ['credit-control-manager', 'general-manager', 'ceo']],
            ['vehicle_repair', '1000000', ['maintenance-manager']],
            ['vehicle_repair', '1000001', ['maintenance-manager', 'general-manager', 'coo']],
            ['purchase', '500000', ['maintenance-manager', 'finance-manager']],
            ['purchase', '500001', ['finance-manager', 'general-manager']],
            ['refund_writeoff', '100', ['operations-manager', 'maintenance-manager', 'credit-control-manager', 'general-manager']],
            ['vehicle_disposal', '100', ['general-manager', 'coo', 'ceo', 'board-member']],
            ['commission_payout', '100', ['general-manager']],
        ];
        foreach ($cases as [$type, $value, $expected]) {
            $actual = $this->postJson('/api/v1/approvals', ['company_id' => $company->id, 'branch_id' => $branch->id, 'type' => $type, 'title' => 'Boundary request', 'requested_value' => $value, 'reason' => 'Enterprise review'])->assertCreated()->json('data.steps');
            $this->assertSame($expected, array_column($actual, 'role'));
        }
    }

    public function test_international_purchase_and_out_of_budget_repair_use_server_context(): void
    {
        [$company, $branch, $admin] = $this->workspace();
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'OEM supplier']);
        $po = $this->postJson('/api/v1/purchase-orders', ['company_id' => $company->id, 'branch_id' => $branch->id, 'supplier_id' => $supplier->id, 'is_international' => true, 'lines' => [['description' => 'OEM part', 'quantity' => 1, 'unit_cost_minor' => 100]]])->assertCreated()->json('data.id');
        $this->postJson('/api/v1/purchase-orders/'.$po.'/submit')->assertOk();
        $purchase = ApprovalRequest::where('entity_type', 'purchase_order')->where('entity_id', $po)->sole();
        $this->assertSame(['general-manager', 'ceo', 'board-member'], $purchase->steps->pluck('role')->all());
        [$customer, $vehicle] = $this->booking($company, $branch);
        $workOrder = $this->postJson('/api/v1/work-orders', ['company_id' => $company->id, 'branch_id' => $branch->id, 'vehicle_id' => $vehicle->id, 'title' => 'Overhaul', 'due_at' => today()->addDay()->toDateString(), 'estimate_minor' => 100, 'out_of_budget' => true])->assertCreated()->json('data.id');
        $approval = $this->postJson('/api/v1/approvals', ['company_id' => $company->id, 'branch_id' => $branch->id, 'type' => 'vehicle_repair', 'entity_type' => 'work_order', 'entity_id' => $workOrder, 'title' => 'Repair', 'requested_value' => '100', 'reason' => 'Out of budget', 'policy_context' => ['out_of_budget' => false], 'approver_chain' => ['system-administrator']])->assertCreated()->json('data.steps');
        $this->assertSame(['maintenance-manager', 'general-manager', 'coo'], array_column($approval, 'role'));
    }

    public function test_payment_terms_cannot_bypass_approval_and_credit_holds_apply_immediately(): void
    {
        [$company, $branch] = $this->workspace();
        [$customer] = $this->booking($company, $branch, ['credit_limit_minor' => 1000]);
        $url = '/api/v1/customers/'.$customer->id.'/credit';
        $this->patchJson($url, ['payment_terms_days' => 90, 'approval_request_id' => 999999])->assertConflict();
        $this->assertSame(30, $customer->fresh()->payment_terms_days);
        $this->patchJson($url, ['payment_terms_days' => 90, 'is_on_credit_hold' => true, 'credit_hold_reason' => 'Review required'])->assertStatus(202)->assertJsonPath('data.is_on_credit_hold', true);
        $this->assertSame(30, $customer->fresh()->payment_terms_days);
        $this->assertTrue($customer->fresh()->is_on_credit_hold);
    }
}
