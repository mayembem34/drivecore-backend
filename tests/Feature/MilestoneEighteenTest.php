<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\MaintenanceSchedule;
use App\Models\Part;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MilestoneEighteenTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function workspace(): array
    {
        $this->freezeTime();
        $this->seed(RolePermissionSeeder::class);
        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $actor = $this->member($company, 'system-administrator');
        Sanctum::actingAs($actor);
        $vehicle = Vehicle::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);

        return [$company, $branch, $actor, $vehicle];
    }

    private function member(Company $company, string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);
        $user->companies()->attach($company->id);

        return $user;
    }

    private function work(Vehicle $vehicle, array $extra = []): int
    {
        return $this->postJson('/api/v1/work-orders', $extra + ['company_id' => $vehicle->company_id, 'branch_id' => $vehicle->branch_id, 'vehicle_id' => $vehicle->id, 'title' => 'Service', 'due_at' => now()->addDay()->toISOString()])->assertCreated()->json('data.id');
    }

    private function loto(): array
    {
        return ['loto_verified' => true, 'loto_tag_number' => 'LOCK-18'];
    }

    private function certificate(): array
    {
        return ['rts_certificate' => ['hydraulic_pressure_test_passed' => true, 'electrical_load_test_passed' => true, 'safety_validation_passed' => true, 'planner_signed_by' => 'Maintenance Planner', 'manager_signed_by' => 'Maintenance Manager']];
    }

    private function daily(Vehicle $vehicle): array
    {
        return array_fill_keys(['engine_oil_ok', 'coolant_ok', 'hydraulic_sight_glass_ok', 'hose_leaks_none', 'battery_24v_ok', 'lights_warnings_ok', 'brakes_ok', 'tyres_tracks_ok', 'safety_gear_ok'], true) + ['company_id' => $vehicle->company_id, 'branch_id' => $vehicle->branch_id, 'vehicle_id' => $vehicle->id, 'shift_type' => 'pre_start', 'inspected_at' => now()->toISOString(), 'odometer' => 100, 'engine_hours' => 10, 'supervisor_signed_by' => 'Site supervisor'];
    }

    public function test_compliance_only_renewal_works_while_rented_without_finance_permissions(): void
    {
        [$company, $branch, $actor, $vehicle] = $this->workspace();
        $vehicle->update(['status' => 'rented', 'insurance_expires_at' => today()->subDay()]);
        $hr = $this->member($company, 'hr-admin-manager');
        Sanctum::actingAs($hr);
        $this->assertFalse($hr->can('invoices.manage'));
        $this->patchJson('/api/v1/vehicles/'.$vehicle->id.'/compliance', ['insurance_expires_at' => today()->addYear()->toDateString(), 'roadworthy_expires_at' => null, 'status' => 'available', 'acquisition_cost_minor' => 1])->assertOk()->assertJsonPath('data.status', 'rented')->assertJsonPath('data.has_expired_compliance', false);
        $this->assertNull($vehicle->fresh()->acquisition_cost_minor);
        $this->assertDatabaseHas('audit_events', ['action' => 'vehicle.compliance_updated', 'subject_id' => $vehicle->id]);
        $vehicle->update(['status' => 'sold']);
        $this->patchJson('/api/v1/vehicles/'.$vehicle->id.'/compliance', ['insurance_expires_at' => null])->assertConflict();
    }

    public function test_compliance_permissions_and_company_scope_are_enforced(): void
    {
        [$company, $branch, $actor, $vehicle] = $this->workspace();
        Sanctum::actingAs($this->member($company, 'internal-auditor'));
        $this->patchJson('/api/v1/vehicles/'.$vehicle->id.'/compliance', ['licence_expires_at' => null])->assertForbidden();
        $other = Company::factory()->create();
        Sanctum::actingAs($this->member($other, 'hr-admin-manager'));
        $this->patchJson('/api/v1/vehicles/'.$vehicle->id.'/compliance', ['licence_expires_at' => null])->assertNotFound();
    }

    public function test_heavy_equipment_fields_filters_and_monotonic_meter(): void
    {
        [$company, $branch] = $this->workspace();
        $input = ['company_id' => $company->id, 'branch_id' => $branch->id, 'registration' => 'HE-18', 'make' => 'Caterpillar', 'model' => '320', 'asset_class' => 'heavy_equipment', 'category' => 'excavator', 'primary_meter' => 'hours', 'engine_hours' => 125.5, 'motor_serial_number' => 'M-1', 'hydraulic_system_spec' => 'High pressure', 'electrical_system_voltage' => '24V', 'maintenance_responsibility' => 'external_dealer', 'dealer_name' => 'OEM', 'warranty_starts_at' => today()->toDateString(), 'warranty_ends_at' => today()->addYear()->toDateString()];
        $id = $this->postJson('/api/v1/vehicles', $input)->assertCreated()->assertJsonPath('data.asset_class', 'heavy_equipment')->json('data.id');
        $this->getJson('/api/v1/vehicles?company_id='.$company->id.'&asset_class=heavy_equipment&maintenance_responsibility=external_dealer')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
        $this->patchJson('/api/v1/vehicles/'.$id, ['engine_hours' => 100])->assertUnprocessable()->assertJsonValidationErrors('engine_hours');
        $this->patchJson('/api/v1/vehicles/'.$id, ['engine_hours' => 130.1])->assertOk();
        $this->patchJson('/api/v1/vehicles/'.$id, ['warranty_ends_at' => today()->subYear()->toDateString()])->assertUnprocessable();
    }

    public function test_warranty_lock_requires_authorized_reason_and_notifies_executives(): void
    {
        [$company, $branch, $actor, $vehicle] = $this->workspace();
        $vehicle->update(['maintenance_responsibility' => 'external_dealer', 'dealer_name' => 'OEM', 'warranty_ends_at' => today()->addYear()]);
        $gm = $this->member($company, 'general-manager');
        $coo = $this->member($company, 'coo');
        $planner = $this->member($company, 'maintenance-planner');
        Sanctum::actingAs($planner);
        $data = ['company_id' => $company->id, 'branch_id' => $branch->id, 'vehicle_id' => $vehicle->id, 'title' => 'Internal repair', 'due_at' => today()->addDay()->toDateString(), 'maintenance_route' => 'internal_workshop', 'warranty_override_reason' => 'Emergency internal maintenance'];
        $this->postJson('/api/v1/work-orders', $data)->assertUnprocessable()->assertJsonValidationErrors('warranty_override_reason');
        $manager = $this->member($company, 'maintenance-manager');
        Sanctum::actingAs($manager);
        $id = $this->postJson('/api/v1/work-orders', $data + ['warranty_override_by' => 'Forged', 'requires_ratification' => false])->assertCreated()->assertJsonPath('data.requires_ratification', true)->assertJsonPath('data.warranty_override_by', $manager->name)->json('data.id');
        $this->assertDatabaseHas('audit_events', ['action' => 'work_order.warranty_overridden', 'subject_id' => $id]);
        foreach ([$gm, $coo] as $user) {
            $this->assertDatabaseHas('user_notifications', ['user_id' => $user->id, 'title' => 'Warranty override requires ratification']);
        }
        Sanctum::actingAs($planner);
        $this->postJson('/api/v1/work-orders/'.$id.'/start', $this->loto())->assertUnprocessable();
        Sanctum::actingAs($manager);
        $this->postJson('/api/v1/work-orders/'.$id.'/start', $this->loto())->assertOk()->assertJsonPath('data.status', 'in_progress');
    }

    public function test_warranty_is_rechecked_if_asset_becomes_protected_before_work_starts(): void
    {
        [$company, $branch, $actor, $vehicle] = $this->workspace();
        $id = $this->work($vehicle);
        $vehicle->update(['maintenance_responsibility' => 'external_dealer', 'warranty_ends_at' => today()]);
        $this->postJson('/api/v1/work-orders/'.$id.'/start', $this->loto())->assertUnprocessable();
        $this->postJson('/api/v1/work-orders/'.$id.'/start', $this->loto() + ['warranty_override_reason' => 'Emergency internal workshop authorization'])->assertOk();
    }

    public function test_loto_and_release_certificate_are_hard_gates_and_actor_fields_cannot_be_forged(): void
    {
        [$company, $branch, $actor, $vehicle] = $this->workspace();
        $id = $this->work($vehicle);
        $url = '/api/v1/work-orders/'.$id;
        $this->postJson($url.'/start')->assertUnprocessable()->assertJsonValidationErrors(['loto_verified', 'loto_tag_number']);
        $this->postJson($url.'/start', ['loto_verified' => false, 'loto_tag_number' => 'LOCK'])->assertUnprocessable();
        $this->postJson($url.'/start', $this->loto() + ['loto_verified_by' => 'Forged'])->assertOk()->assertJsonPath('data.loto_verified_by', $actor->name);
        $this->postJson($url.'/complete')->assertUnprocessable()->assertJsonValidationErrors('rts_certificate');
        $bad = $this->certificate();
        $bad['rts_certificate']['safety_validation_passed'] = false;
        $this->postJson($url.'/complete', $bad)->assertUnprocessable();
        $this->postJson($url.'/complete', $this->certificate())->assertOk()->assertJsonPath('data.status', 'completed');
        $this->assertSame('available', $vehicle->fresh()->status);
    }

    public function test_hours_only_pm_generates_once_and_completion_advances_the_service_meter(): void
    {
        [$company, $branch, $actor, $vehicle] = $this->workspace();
        $vehicle->update(['engine_hours' => 60]);
        $id = $this->postJson('/api/v1/maintenance-schedules', ['company_id' => $company->id, 'branch_id' => $branch->id, 'vehicle_id' => $vehicle->id, 'service_name' => '50h service', 'pm_tier' => 'weekly_50h', 'checklist_notes' => 'Fluid and filter service'])->assertCreated()->assertJsonPath('data.next_due_hours', 50)->json('data.id');
        $this->getJson('/api/v1/maintenance-schedules?company_id='.$company->id)->assertOk()->assertJsonPath('data.0.due_status', 'overdue');
        $work = $this->postJson('/api/v1/maintenance-schedules/'.$id.'/generate-work-order')->assertCreated()->assertJsonPath('data.schedule_id', $id)->json('data.id');
        $this->postJson('/api/v1/maintenance-schedules/'.$id.'/generate-work-order')->assertConflict();
        $this->postJson('/api/v1/work-orders/'.$work.'/start', $this->loto())->assertOk();
        $this->postJson('/api/v1/work-orders/'.$work.'/complete', $this->certificate())->assertOk();
        $this->assertSame(60.0, MaintenanceSchedule::findOrFail($id)->last_service_hours);
        $this->assertSame(110.0, MaintenanceSchedule::findOrFail($id)->next_due_hours);
        $this->postJson('/api/v1/maintenance-schedules/'.$id.'/generate-work-order')->assertCreated();
    }

    public function test_daily_critical_failure_places_a_persistent_safety_hold_and_notifies(): void
    {
        [$company, $branch, $actor, $vehicle] = $this->workspace();
        $manager = $this->member($company, 'maintenance-manager');
        $hse = $this->member($company, 'hse-officer');
        $data = $this->daily($vehicle);
        $data['brakes_ok'] = false;
        $incidentId = $this->postJson('/api/v1/daily-inspections', $data + ['overall_passed' => true, 'recorded_by' => $hse->id])->assertCreated()->assertJsonPath('data.overall_passed', false)->assertJsonPath('data.recorded_by', $actor->id)->json('data.auto_incident_id');
        $this->assertDatabaseHas('vehicle_incidents', ['id' => $incidentId, 'sla_tier' => 'tier_2_major', 'loto_required' => true]);
        $this->assertSame('awaiting_inspection', $vehicle->fresh()->status);
        foreach ([$manager, $hse] as $user) {
            $this->assertDatabaseHas('user_notifications', ['user_id' => $user->id, 'title' => 'Daily safety inspection failed']);
        }
        $this->postJson('/api/v1/daily-inspections', $this->daily($vehicle))->assertCreated();
        $vehicle->update(['status' => 'available']);
        $this->getJson('/api/v1/vehicles/'.$vehicle->id)->assertOk()->assertJsonPath('data.operational_readiness', 'maintenance');
        $customer = Customer::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $this->postJson('/api/v1/reservations', ['company_id' => $company->id, 'branch_id' => $branch->id, 'vehicle_id' => $vehicle->id, 'customer_id' => $customer->id, 'starts_at' => now()->addHour()->toISOString(), 'ends_at' => now()->addDay()->toISOString()])->assertConflict();
    }

    public function test_yard_checks_only_raise_the_meter_and_cannot_be_logged_for_a_rented_asset(): void
    {
        [$company, $branch, $actor, $vehicle] = $this->workspace();
        $data = ['company_id' => $company->id, 'branch_id' => $branch->id, 'vehicle_id' => $vehicle->id, 'checked_at' => now()->toISOString(), 'rust_proofing_ok' => true, 'shelter_storage_ok' => true, 'engine_turn_ok' => true, 'fluid_sampling_ok' => true, 'engine_hours' => 25];
        $this->postJson('/api/v1/yard-preservations', $data)->assertCreated()->assertJsonPath('data.inspector_name', $actor->name);
        $this->postJson('/api/v1/yard-preservations', array_replace($data, ['engine_hours' => 10]))->assertCreated();
        $this->assertSame(25.0, $vehicle->fresh()->engine_hours);
        $vehicle->update(['status' => 'rented']);
        $this->postJson('/api/v1/yard-preservations', $data)->assertConflict();
    }

    public function test_critical_incidents_require_rca_and_use_admin_configured_deadlines(): void
    {
        [$company, $branch, $actor, $vehicle] = $this->workspace();
        $company->update(['operational_targets' => ['root_cause_analysis_hours' => 12, 'tier_1_triage_minutes' => 5]]);
        $gm = $this->member($company, 'general-manager');
        $id = $this->postJson('/api/v1/incidents', ['company_id' => $company->id, 'branch_id' => $branch->id, 'vehicle_id' => $vehicle->id, 'incident_type' => 'breakdown', 'severity' => 'total_loss', 'sla_tier' => 'tier_1_critical', 'occurred_at' => now()->subHour()->toISOString(), 'description' => 'Critical hydraulic failure'])->assertCreated()->assertJsonPath('data.rca_due_at', now()->startOfSecond()->addHours(11)->toISOString())->assertJsonPath('data.sla.breached_stages', ['triage'])->json('data.id');
        $this->assertDatabaseHas('user_notifications', ['user_id' => $gm->id, 'title' => 'Maintenance SLA breached']);
        $this->patchJson('/api/v1/incidents/'.$id, ['status' => 'closed'])->assertUnprocessable()->assertJsonValidationErrors('rca');
        $this->patchJson('/api/v1/incidents/'.$id, ['sla_tier' => 'tier_4_minor'])->assertUnprocessable();
        $this->postJson('/api/v1/incidents/'.$id.'/rca', ['why_1' => 'One'])->assertUnprocessable();
        $rca = array_fill_keys(['why_1', 'why_2', 'why_3', 'why_4', 'why_5', 'corrective_action', 'preventive_action'], 'Verified analysis');
        $this->postJson('/api/v1/incidents/'.$id.'/rca', $rca + ['completed_by' => 'Forged'])->assertOk()->assertJsonPath('data.rca.completed_by', $actor->name);
        $this->patchJson('/api/v1/incidents/'.$id, ['status' => 'closed'])->assertOk();
    }

    public function test_used_parts_are_rejected_on_write_and_legacy_stock_cannot_be_consumed(): void
    {
        [$company, $branch, $actor, $vehicle] = $this->workspace();
        $data = ['company_id' => $company->id, 'branch_id' => $branch->id, 'sku' => 'OEM-18', 'name' => 'Pump', 'oem_part_number' => 'CAT-18', 'part_condition' => 'used'];
        $this->postJson('/api/v1/parts', $data)->assertUnprocessable()->assertJsonValidationErrors('part_condition');
        $part = $this->postJson('/api/v1/parts', array_replace($data, ['part_condition' => 'brand_new_oem']))->assertCreated()->json('data.id');
        $this->patchJson('/api/v1/parts/'.$part, ['part_condition' => 'refurbished'])->assertUnprocessable();
        Part::findOrFail($part)->update(['part_condition' => 'used']);
        $work = $this->work($vehicle);
        $this->postJson('/api/v1/work-orders/'.$work.'/start', $this->loto())->assertOk();
        $this->postJson('/api/v1/work-orders/'.$work.'/consume-parts', ['part_id' => $part, 'quantity' => 1])->assertUnprocessable()->assertJsonValidationErrors('part_id');
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_new_asset_care_routes_enforce_permissions_company_and_assigned_engineer_scope(): void
    {
        [$company, $branch, $actor, $vehicle] = $this->workspace();
        $engineer = $this->member($company, 'external-dealer-engineer');
        Sanctum::actingAs($engineer);
        $this->postJson('/api/v1/yard-preservations', ['company_id' => $company->id, 'branch_id' => $branch->id, 'vehicle_id' => $vehicle->id, 'checked_at' => now()->toISOString(), 'rust_proofing_ok' => true, 'shelter_storage_ok' => true, 'engine_turn_ok' => true, 'fluid_sampling_ok' => true])->assertNotFound();
        $other = Company::factory()->create();
        Sanctum::actingAs($this->member($other, 'maintenance-planner'));
        $this->postJson('/api/v1/daily-inspections', $this->daily($vehicle))->assertNotFound();
        Sanctum::actingAs($this->member($company, 'driver'));
        $this->getJson('/api/v1/yard-preservations?company_id='.$company->id)->assertForbidden();
    }

    public function test_default_48_hour_rca_deadline_and_safe_release_after_repair_and_rca(): void
    {
        [$company, $branch, $actor, $vehicle] = $this->workspace();
        $id = $this->postJson('/api/v1/incidents', ['company_id' => $company->id, 'branch_id' => $branch->id, 'vehicle_id' => $vehicle->id, 'incident_type' => 'breakdown', 'severity' => 'total_loss', 'sla_tier' => 'tier_1_critical', 'occurred_at' => now()->toISOString(), 'description' => 'Critical equipment failure'])->assertCreated()->assertJsonPath('data.rca_due_at', now()->startOfSecond()->addHours(48)->toISOString())->json('data.id');
        $work = $this->postJson('/api/v1/incidents/'.$id.'/create-work-order')->assertCreated()->assertJsonPath('data.incident_id', $id)->json('data.id');
        $this->postJson('/api/v1/work-orders/'.$work.'/start', $this->loto())->assertOk();
        $this->postJson('/api/v1/work-orders/'.$work.'/complete', $this->certificate())->assertOk();
        $this->assertSame('awaiting_inspection', $vehicle->fresh()->status);
        $rca = array_fill_keys(['why_1', 'why_2', 'why_3', 'why_4', 'why_5', 'corrective_action', 'preventive_action'], 'Verified analysis');
        $this->postJson('/api/v1/incidents/'.$id.'/rca', $rca)->assertOk();
        $this->patchJson('/api/v1/incidents/'.$id, ['status' => 'closed'])->assertOk();
        $this->assertSame('available', $vehicle->fresh()->status);
    }

    public function test_noncritical_daily_failure_is_recorded_without_automatic_incident(): void
    {
        [$company, $branch, $actor, $vehicle] = $this->workspace();
        $this->postJson('/api/v1/daily-inspections', array_replace($this->daily($vehicle), ['engine_oil_ok' => false]))->assertCreated()->assertJsonPath('data.overall_passed', false)->assertJsonPath('data.auto_incident_id', null);
        $this->assertSame('available', $vehicle->fresh()->status);
        $this->assertDatabaseCount('vehicle_incidents', 0);
    }

    public function test_auditors_and_viewers_can_read_but_cannot_write_daily_checks(): void
    {
        [$company, $branch, $actor, $vehicle] = $this->workspace();
        foreach (['internal-auditor', 'viewer'] as $role) {
            Sanctum::actingAs($this->member($company, $role));
            $this->getJson('/api/v1/daily-inspections?company_id='.$company->id)->assertOk();
            $this->postJson('/api/v1/daily-inspections', $this->daily($vehicle))->assertForbidden();
        }
        Sanctum::actingAs($this->member($company, 'hse-officer'));
        $this->postJson('/api/v1/daily-inspections', $this->daily($vehicle))->assertCreated();
    }

    public function test_full_length_user_names_are_preserved_in_server_attestations(): void
    {
        [$company, $branch, $actor, $vehicle] = $this->workspace();
        $actor->update(['name' => str_repeat('A', 255)]);
        $vehicle->update(['maintenance_responsibility' => 'external_dealer', 'warranty_ends_at' => today()->addYear(), 'dealer_name' => 'OEM']);
        $work = $this->work($vehicle, ['maintenance_route' => 'internal_workshop', 'warranty_override_reason' => 'Authorized emergency warranty repair']);
        $this->postJson('/api/v1/work-orders/'.$work.'/start', $this->loto())->assertOk()->assertJsonPath('data.warranty_override_by', $actor->name)->assertJsonPath('data.loto_verified_by', $actor->name);
    }
}
