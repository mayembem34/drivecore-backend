<?php

namespace Tests\Feature;

use App\Models\ApprovalRequest;
use App\Models\AuditEvent;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Document;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Rental;
use App\Models\RentalSettlement;
use App\Models\Reservation;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleInspection;
use App\Support\LeaseExecution;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MilestoneNineteenTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function member(Company $company, string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);
        $user->companies()->attach($company->id);

        return $user;
    }

    private function workspace(): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11T12:00:00Z'));
        $this->seed(RolePermissionSeeder::class);
        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $actor = $this->member($company, 'system-administrator');
        Sanctum::actingAs($actor);
        $customer = Customer::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $vehicle = Vehicle::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'status' => 'available', 'odometer' => 100, 'engine_hours' => 10]);
        $reservation = Reservation::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'customer_id' => $customer->id, 'vehicle_id' => $vehicle->id, 'created_by' => $actor->id, 'starts_at' => now()->subDay(), 'ends_at' => now()->addDay(), 'status' => 'confirmed']);
        $rental = Rental::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'reservation_id' => $reservation->id, 'vehicle_id' => $vehicle->id, 'status' => 'draft']);

        return [$company, $branch, $actor, $rental, $vehicle];
    }

    private function handover(Rental $rental, array $extra = []): TestResponse
    {
        return $this->postJson('/api/v1/rentals/'.$rental->id.'/handover', $extra + ['odometer' => 100, 'notes' => 'Technical and HSE dispatch', 'engine_hours' => 10, 'inspection' => $this->inspectionEvidence()]);
    }

    private function sign(Rental $rental): void
    {
        $this->postJson('/api/v1/rentals/'.$rental->id.'/sign-contract', $this->contractEvidence())->assertOk()->assertJsonPath('data.contract_signatures.terms_version', 'SOP-360-v2');
    }

    private function returned(Rental $rental, int $deposit = 10000): RentalSettlement
    {
        $this->sign($rental);
        if ($deposit > 0) {
            $this->postJson('/api/v1/rentals/'.$rental->id.'/deposit', ['status' => 'held', 'amount_minor' => $deposit, 'reason' => 'Security deposit received'])->assertOk();
        }
        $this->handover($rental)->assertOk();
        $this->postJson('/api/v1/rentals/'.$rental->id.'/return', ['odometer' => 250, 'engine_hours' => 31.5, 'notes' => 'Return inspected', 'vehicle_status' => 'available', 'inspection' => $this->inspectionEvidence(['fuel_level_pct' => 75])])->assertOk();

        return RentalSettlement::where('rental_id', $rental->id)->firstOrFail();
    }

    private function approve(Company $company, int $approval): void
    {
        foreach (['operations-manager', 'maintenance-manager', 'credit-control-manager', 'general-manager'] as $role) {
            Sanctum::actingAs($this->member($company, $role));
            $this->postJson('/api/v1/approvals/'.$approval.'/approve')->assertOk();
        }
    }

    public function test_dispatch_requires_execution_and_six_passing_safety_checks_and_keeps_failures_atomic(): void
    {
        [$c, $b, $actor, $rental, $vehicle] = $this->workspace();
        $this->handover($rental)->assertUnprocessable()->assertJsonValidationErrors('contract_signatures');
        $this->sign($rental);
        foreach (LeaseExecution::CRITICAL as $check) {
            $this->handover($rental, ['inspection' => $this->inspectionEvidence([$check => false])])->assertUnprocessable()->assertJsonValidationErrors('inspection');
        }
        $this->assertSame('draft', $rental->fresh()->status);
        $this->assertSame('available', $vehicle->fresh()->status);
        $this->assertDatabaseCount('vehicle_inspections', 0);
        $this->handover($rental)->assertOk()->assertJsonPath('data.status', 'active');
        $this->assertDatabaseHas('audit_events', ['action' => 'rental.contract_signed', 'subject_id' => $rental->id]);
        $event = AuditEvent::where('action', 'rental.handover')->firstOrFail();
        $this->assertSame('digital_esignature', $event->metadata['execution_method']);
        $this->assertDatabaseHas('vehicle_inspections', ['rental_id' => $rental->id, 'brakes_ok' => true]);
    }

    public function test_uploaded_signed_contract_is_an_alternative_and_acknowledgement_is_optional(): void
    {
        [$c, $b, $actor, $rental] = $this->workspace();
        Document::create(['company_id' => $c->id, 'branch_id' => $b->id, 'uploaded_by' => $actor->id, 'entity_type' => 'rental', 'entity_id' => $rental->id, 'category' => 'contract', 'name' => 'Signed contract', 'original_name' => 'signed.pdf', 'disk' => 'local', 'path' => 'signed.pdf', 'mime_type' => 'application/pdf', 'size' => 100]);
        $this->handover($rental)->assertOk();
        $event = AuditEvent::where('action', 'rental.handover')->firstOrFail();
        $this->assertSame('uploaded_contract', $event->metadata['execution_method']);
        $this->postJson('/api/v1/rentals/'.$rental->id.'/sign-contract', $this->contractEvidence())->assertConflict();
    }

    public function test_signatures_validate_actual_image_bytes_and_record_server_timestamps(): void
    {
        [$c, $b, $actor, $rental] = $this->workspace();
        $bad = $this->contractEvidence();
        $bad['customer_signature_data_url'] = 'data:image/png;base64,'.base64_encode('<script>bad</script>');
        $this->postJson('/api/v1/rentals/'.$rental->id.'/sign-contract', $bad)->assertUnprocessable()->assertJsonValidationErrors('customer_signature_data_url');
        $this->postJson('/api/v1/rentals/'.$rental->id.'/sign-contract', $this->contractEvidence() + ['customer_signed_at' => '2000-01-01', 'recorded_by' => 999])->assertOk()->assertJsonPath('data.contract_signatures.recorded_by', $actor->id)->assertJsonPath('data.contract_signatures.customer_signed_at', now()->toISOString());
        $this->handover($rental, ['inspection' => $this->inspectionEvidence(['signature_data_url' => $this->signatureImage()])])->assertUnprocessable()->assertJsonValidationErrors('customer_acknowledged_by');
        $this->handover($rental, ['inspection' => $this->inspectionEvidence(['signature_data_url' => $this->signatureImage(), 'customer_acknowledged_by' => 'Customer'])])->assertOk();
    }

    public function test_driver_clearances_are_required_including_today_and_self_drive_expiry(): void
    {
        [$c, $b, $actor, $rental] = $this->workspace();
        $driver = $this->member($c, 'driver');
        $rental->update(['driver_user_id' => $driver->id]);
        $this->sign($rental);
        $this->handover($rental)->assertUnprocessable()->assertJsonValidationErrors('driver_compliance');
        $hse = $this->member($c, 'hse-officer');
        Sanctum::actingAs($hse);
        $credentials = ['driver_licence_class' => 'Class D', 'driver_licence_expires_at' => today()->toDateString(), 'medical_clearance_expires_at' => today()->toDateString(), 'hse_certification_expires_at' => today()->subDay()->toDateString()];
        $this->patchJson('/api/v1/users/'.$driver->id.'?company_id='.$c->id, $credentials)->assertOk()->assertJsonPath('data.driver_licence_class', 'Class D');
        $this->patchJson('/api/v1/users/'.$driver->id.'?company_id='.$c->id, ['is_active' => false])->assertForbidden();
        Sanctum::actingAs($actor);
        $this->handover($rental)->assertUnprocessable()->assertJsonValidationErrors('driver_compliance');
        $driver->update(['hse_certification_expires_at' => today()]);
        $this->handover($rental)->assertOk();
        $this->assertDatabaseHas('audit_events', ['action' => 'user.updated', 'subject_id' => $driver->id]);
    }

    public function test_self_drive_licence_expiry_and_hour_meter_cannot_be_bypassed(): void
    {
        [$c, $b, $actor, $rental, $vehicle] = $this->workspace();
        $this->sign($rental);
        $rental->reservation->customer->update(['driver_licence_expires_at' => today()->subDay()]);
        $this->handover($rental)->assertUnprocessable()->assertJsonValidationErrors('driver_compliance');
        $rental->reservation->customer->update(['driver_licence_expires_at' => today()]);
        $vehicle->update(['primary_meter' => 'hours']);
        $this->handover($rental, ['engine_hours' => null])->assertUnprocessable()->assertJsonValidationErrors('engine_hours');
        $this->handover($rental, ['engine_hours' => 9.9])->assertUnprocessable()->assertJsonValidationErrors('engine_hours');
        $this->handover($rental, ['engine_hours' => 10.1])->assertOk();
        $this->assertSame(10.1, $vehicle->fresh()->engine_hours);
    }

    public function test_photo_gate_requires_six_unique_geotagged_images_and_scoped_documents(): void
    {
        [$c, $b, $actor, $rental, $vehicle] = $this->workspace();
        $this->sign($rental);
        $c->update(['require_inspection_photos' => true]);
        $this->handover($rental)->assertUnprocessable()->assertJsonValidationErrors('photos');
        $photos = array_map(fn ($slot) => ['slot' => $slot, 'file_name' => $slot.'.png', 'mime_type' => 'image/png', 'data_url' => $this->signatureImage(), 'captured_at' => now()->toISOString(), 'latitude' => 5.6037, 'longitude' => -0.187], LeaseExecution::SLOTS);
        $bad = $photos;
        $bad[0]['slot'] = 'rear';
        $this->handover($rental, ['inspection' => $this->inspectionEvidence(['photos' => $bad])])->assertUnprocessable()->assertJsonValidationErrors('photos.0.slot');
        $bad = $photos;
        $bad[0]['latitude'] = null;
        $this->handover($rental, ['inspection' => $this->inspectionEvidence(['photos' => $bad])])->assertUnprocessable()->assertJsonValidationErrors('photos.0.latitude');
        $bad = $photos;
        unset($bad[0]['data_url']);
        $bad[0]['document_id'] = 99999;
        $this->handover($rental, ['inspection' => $this->inspectionEvidence(['photos' => $bad])])->assertUnprocessable()->assertJsonValidationErrors('photos');
        $this->handover($rental, ['inspection' => $this->inspectionEvidence(['photos' => $photos])])->assertOk();
        $this->assertCount(6, VehicleInspection::firstOrFail()->photos);
        $this->postJson('/api/v1/rentals/'.$rental->id.'/return', ['odometer' => 100, 'notes' => 'Back', 'engine_hours' => 10, 'vehicle_status' => 'available', 'inspection' => $this->inspectionEvidence()])->assertUnprocessable()->assertJsonValidationErrors('photos');
        $this->assertDatabaseCount('rental_settlements', 0);
        $this->assertSame('active', $rental->fresh()->status);
    }

    public function test_return_variances_use_agreed_rates_and_authoritative_totals(): void
    {
        [$c, $b, $actor, $rental, $vehicle] = $this->workspace();
        $rental->update(['rate_card_snapshot' => ['daily_km_limit' => 50, 'excess_km_rate_minor' => 10, 'daily_hours_limit' => 8, 'excess_hours_rate_minor' => 100, 'fuel_shortage_pct_rate_minor' => 20, 'late_return_hourly_minor' => 300]]);
        $this->sign($rental);
        $this->postJson('/api/v1/rentals/'.$rental->id.'/deposit', ['status' => 'held', 'amount_minor' => 10000, 'reason' => 'Received'])->assertOk();
        $this->handover($rental)->assertOk();
        $this->travelTo(CarbonImmutable::parse('2026-12-12T13:01:00Z'));
        $this->postJson('/api/v1/rentals/'.$rental->id.'/return', ['odometer' => 250, 'engine_hours' => 31.5, 'notes' => 'Back', 'vehicle_status' => 'damaged', 'inspection' => $this->inspectionEvidence(['fuel_level_pct' => 75, 'exterior_ok' => false]), 'total_deductions_minor' => 1])->assertOk();
        $s = $this->getJson('/api/v1/rentals/'.$rental->id.'/settlement')->assertOk()->assertJsonPath('data.actual_km', 150)->assertJsonPath('data.allowed_km', 100)->assertJsonPath('data.excess_km_fee_minor', 500)->assertJsonPath('data.excess_hours_fee_minor', 550)->assertJsonPath('data.fuel_shortage_fee_minor', 500)->assertJsonPath('data.late_hours', 2)->assertJsonPath('data.late_return_fee_minor', 600)->assertJsonPath('data.total_deductions_minor', 2150)->assertJsonPath('data.net_refund_minor', 7850)->json('data.id');
        $this->assertDatabaseHas('rental_settlements', ['id' => $s, 'status' => 'draft']);
        $this->assertDatabaseCount('invoices', 1);
        $this->postJson('/api/v1/rentals/'.$rental->id.'/return', ['odometer' => 251, 'notes' => 'Again', 'vehicle_status' => 'available'])->assertConflict();
        $this->assertDatabaseCount('rental_settlements', 1);
    }

    public function test_four_independent_stages_gate_refund_finalization_and_duplicate_posting(): void
    {
        [$c, $b, $actor, $rental] = $this->workspace();
        $finance = $this->member($c, 'finance-manager');
        $s = $this->returned($rental);
        $this->postJson('/api/v1/rentals/'.$rental->id.'/settlement/finalize')->assertUnprocessable();
        $a = $this->postJson('/api/v1/rentals/'.$rental->id.'/settlement/submit-approval')->assertOk()->assertJsonPath('data.status', 'pending_approval')->json('data.approval_request_id');
        $this->assertSame(['operations-manager', 'maintenance-manager', 'credit-control-manager', 'general-manager'], ApprovalRequest::findOrFail($a)->steps->pluck('role')->all());
        $this->postJson('/api/v1/approvals/'.$a.'/approve')->assertForbidden();
        $this->postJson('/api/v1/rentals/'.$rental->id.'/settlement/finalize')->assertUnprocessable();
        $this->approve($c, $a);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $finance->id, 'title' => 'Settlement approved for finalization']);
        Sanctum::actingAs($finance);
        $this->postJson('/api/v1/rentals/'.$rental->id.'/settlement/finalize')->assertOk()->assertJsonPath('data.status', 'finalized')->assertJsonPath('data.net_refund_minor', 10000);
        $this->assertSame('refunded', $rental->fresh()->deposit_status);
        $entry = JournalEntry::findOrFail($s->fresh()->gl_journal_entry_id);
        $this->assertSame(10000, (int) $entry->lines->sum('debit_minor'));
        $this->assertSame(10000, (int) $entry->lines->sum('credit_minor'));
        $this->postJson('/api/v1/rentals/'.$rental->id.'/settlement/finalize')->assertUnprocessable();
        $this->postJson('/api/v1/rentals/'.$rental->id.'/deposit', ['status' => 'refunded', 'reason' => 'Duplicate'])->assertConflict();
        $this->assertDatabaseCount('journal_entries', 2);
    }

    public function test_rejected_settlement_can_be_revised_and_excess_creates_one_issued_balance_invoice(): void
    {
        [$c, $b, $actor, $rental] = $this->workspace();
        $s = $this->returned($rental);
        $a = $this->postJson('/api/v1/rentals/'.$rental->id.'/settlement/submit-approval')->assertOk()->json('data.approval_request_id');
        $manager = $this->member($c, 'operations-manager');
        Sanctum::actingAs($manager);
        $this->postJson('/api/v1/approvals/'.$a.'/reject')->assertOk();
        $this->patchJson('/api/v1/rentals/'.$rental->id.'/settlement', ['damage_repair_estimate_minor' => 15000, 'damage_notes' => 'Panel replacement', 'net_refund_minor' => 99999])->assertOk()->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.balance_due_minor', 5000)->assertJsonPath('data.net_refund_minor', 0);
        Sanctum::actingAs($actor);
        $a = $this->postJson('/api/v1/rentals/'.$rental->id.'/settlement/submit-approval')->assertOk()->json('data.approval_request_id');
        Sanctum::actingAs($manager);
        $this->patchJson('/api/v1/rentals/'.$rental->id.'/settlement', ['damage_repair_estimate_minor' => 1])->assertConflict();
        Sanctum::actingAs($actor);
        $this->approve($c, $a);
        Sanctum::actingAs($actor);
        $this->postJson('/api/v1/rentals/'.$rental->id.'/settlement/finalize')->assertOk()->assertJsonPath('data.net_refund_minor', 0)->assertJsonPath('data.balance_due_minor', 5000);
        $invoice = Invoice::findOrFail($s->fresh()->final_invoice_id);
        $this->assertSame('issued', $invoice->status);
        $this->assertSame(5000, $invoice->total_minor);
        $this->assertSame(5000, $invoice->balances()['outstanding_minor']);
        $this->assertSame('retained', $rental->fresh()->deposit_status);
        $entry = JournalEntry::findOrFail($s->fresh()->gl_journal_entry_id);
        $this->assertSame(15000, (int) $entry->lines->sum('debit_minor'));
        $this->assertSame(15000, (int) $entry->lines->sum('credit_minor'));
        $this->postJson('/api/v1/invoices/'.$invoice->id.'/void')->assertConflict();
    }

    public function test_permissions_and_company_branch_isolation_protect_signatures_clearances_and_settlements(): void
    {
        [$c, $b, $actor, $rental] = $this->workspace();
        $s = $this->returned($rental, 0);
        Sanctum::actingAs($this->member($c, 'internal-auditor'));
        $this->postJson('/api/v1/rentals/'.$rental->id.'/sign-contract', $this->contractEvidence())->assertForbidden();
        $this->patchJson('/api/v1/rentals/'.$rental->id.'/settlement', ['damage_repair_estimate_minor' => 1])->assertForbidden();
        $this->postJson('/api/v1/rentals/'.$rental->id.'/settlement/submit-approval')->assertForbidden();
        $this->postJson('/api/v1/rentals/'.$rental->id.'/settlement/finalize')->assertForbidden();
        $this->patchJson('/api/v1/users/'.$actor->id.'?company_id='.$c->id, ['medical_clearance_expires_at' => '2027-01-01'])->assertForbidden();
        $other = Company::factory()->create();
        Sanctum::actingAs($this->member($other, 'system-administrator'));
        $this->getJson('/api/v1/rentals/'.$rental->id.'/settlement')->assertNotFound();
        $this->postJson('/api/v1/rentals/'.$rental->id.'/sign-contract', $this->contractEvidence())->assertNotFound();
        $this->postJson('/api/v1/rentals/'.$rental->id.'/settlement/finalize')->assertNotFound();
        $this->assertSame('draft', $s->fresh()->status);
    }

    public function test_admin_settlement_defaults_are_validated_and_snapshotted_when_a_rental_is_created(): void
    {
        [$c, $b, $actor, $rental] = $this->workspace();
        $defaults = ['daily_km_limit' => 80, 'daily_hours_limit' => 8, 'excess_km_rate_minor' => 10, 'excess_hours_rate_minor' => 100, 'fuel_shortage_pct_rate_minor' => 20, 'late_return_hourly_minor' => 30];
        $this->patchJson('/api/v1/companies/'.$c->id.'/settings', ['return_settlement_defaults' => $defaults])->assertOk()->assertJsonPath('data.return_settlement_defaults.daily_hours_limit', 8);
        $this->patchJson('/api/v1/companies/'.$c->id.'/settings', ['return_settlement_defaults' => ['arbitrary_charge' => 99999]])->assertUnprocessable();
        $reservation = $rental->reservation;
        $rental->delete();
        $id = $this->postJson('/api/v1/rentals', ['reservation_id' => $reservation->id])->assertCreated()->json('data.id');
        $this->assertSame(100, Rental::findOrFail($id)->settlement_rate_snapshot['excess_hours_rate_minor']);
        $this->patchJson('/api/v1/companies/'.$c->id.'/settings', ['return_settlement_defaults' => ['excess_hours_rate_minor' => 900]])->assertOk();
        $this->assertSame(100, Rental::findOrFail($id)->settlement_rate_snapshot['excess_hours_rate_minor']);
        Sanctum::actingAs($this->member($c, 'internal-auditor'));
        $this->patchJson('/api/v1/companies/'.$c->id.'/settings', ['return_settlement_defaults' => $defaults])->assertForbidden();
    }

    public function test_new_endpoints_require_authentication_and_respect_branch_scope(): void
    {
        $this->getJson('/api/v1/rentals/1/settlement')->assertUnauthorized();
        $this->postJson('/api/v1/rentals/1/sign-contract')->assertUnauthorized();
        $this->postJson('/api/v1/rentals/1/settlement/finalize')->assertUnauthorized();
        [$c, $b, $actor, $rental] = $this->workspace();
        $otherBranch = Branch::factory()->create(['company_id' => $c->id]);
        $actor->companies()->updateExistingPivot($c->id, ['branch_id' => $otherBranch->id]);
        $this->getJson('/api/v1/rentals/'.$rental->id.'/settlement')->assertNotFound();
        $this->postJson('/api/v1/rentals/'.$rental->id.'/sign-contract', $this->contractEvidence())->assertNotFound();
        $this->postJson('/api/v1/rentals/'.$rental->id.'/settlement/finalize')->assertNotFound();
    }

    public function test_printed_rental_certificate_includes_inspection_evidence_without_remote_content(): void
    {
        [$c, $b, $actor, $rental] = $this->workspace();
        $this->returned($rental, 0);
        $this->get('/api/v1/rentals/'.$rental->id.'/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $html = view('pdf.record', ['title' => 'Rental <script>', 'data' => [], 'currency' => $c->currency, 'inspections' => VehicleInspection::where('rental_id', $rental->id)->get(), 'settlement' => RentalSettlement::where('rental_id', $rental->id)->first()])->render();
        $this->assertStringContainsString('Phase 5 · Handover', $html);
        $this->assertStringContainsString('Phase 7 · Return', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringNotContainsString('<script>', $html);
    }
}
