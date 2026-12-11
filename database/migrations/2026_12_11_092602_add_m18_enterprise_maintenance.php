<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehicles', function (Blueprint $t): void {
            $t->string('asset_class', 24)->default('vehicle');
            $t->string('primary_meter', 8)->default('km');
            $t->decimal('engine_hours', 10, 1)->default(0);
            $t->string('motor_serial_number', 100)->nullable();
            $t->text('hydraulic_system_spec')->nullable();
            $t->string('electrical_system_voltage', 40)->nullable();
            $t->string('maintenance_responsibility', 24)->default('internal_workshop');
            $t->string('dealer_name', 160)->nullable();
            $t->string('dealer_contact', 255)->nullable();
            $t->date('warranty_starts_at')->nullable();
            $t->date('warranty_ends_at')->nullable();
        });
        Schema::table('maintenance_schedules', function (Blueprint $t): void {
            $t->string('pm_tier', 24)->nullable();
            $t->decimal('interval_hours', 10, 1)->nullable();
            $t->decimal('last_service_hours', 10, 1)->default(0);
            $t->decimal('next_due_hours', 10, 1)->nullable();
            $t->text('checklist_notes')->nullable();
        });
        Schema::table('parts', function (Blueprint $t): void {
            $t->string('oem_part_number', 100)->nullable();
            $t->string('part_condition', 24)->default('brand_new_oem');
        });
        Schema::table('vehicle_incidents', function (Blueprint $t): void {
            $t->timestampTz('occurred_at')->change();
            $t->string('sla_tier', 24)->nullable();
            $t->boolean('loto_required')->default(false);
            foreach (['triaged_at', 'diagnosed_at', 'parts_issued_at', 'repaired_at', 'gm_escalated_at', 'rca_due_at'] as $name) {
                $t->timestampTz($name)->nullable();
            }
            $t->json('rca')->nullable();
            $t->index(['vehicle_id', 'loto_required', 'status'], 'incident_asset_safety_idx');
        });
        Schema::table('work_orders', function (Blueprint $t): void {
            $t->string('maintenance_route', 24)->default('internal_workshop');
            $t->string('dealer_name', 160)->nullable();
            $t->text('warranty_override_reason')->nullable();
            $t->string('warranty_override_by', 255)->nullable();
            $t->foreignId('warranty_override_user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->boolean('requires_ratification')->default(false);
            $t->string('sla_tier', 24)->nullable();
            $t->boolean('loto_verified')->default(false);
            $t->string('loto_tag_number', 100)->nullable();
            $t->string('loto_verified_by', 255)->nullable();
            $t->foreignId('loto_verified_user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestampTz('loto_verified_at')->nullable();
            $t->json('rts_certificate')->nullable();
            $t->foreignId('incident_id')->nullable()->constrained('vehicle_incidents')->nullOnDelete();
            $t->index(['schedule_id', 'status'], 'work_order_schedule_state_idx');
        });
        foreach (['yard_preservations', 'daily_inspections'] as $name) {
            Schema::create($name, function (Blueprint $t) use ($name): void {
                $t->id();
                $t->foreignId('company_id')->constrained()->cascadeOnDelete();
                $t->foreignId('branch_id')->constrained()->cascadeOnDelete();
                $t->foreignId('vehicle_id')->constrained()->cascadeOnDelete();
                $t->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
                $t->decimal('engine_hours', 10, 1)->nullable();
                if ($name === 'yard_preservations') {
                    $t->timestampTz('checked_at');
                    foreach (['rust_proofing_ok', 'shelter_storage_ok', 'engine_turn_ok', 'fluid_sampling_ok'] as $field) {
                        $t->boolean($field);
                    }
                } else {
                    $t->timestampTz('inspected_at');
                    $t->string('shift_type', 16);
                    $t->unsignedBigInteger('odometer')->default(0);
                    foreach (['engine_oil_ok', 'coolant_ok', 'hydraulic_sight_glass_ok', 'hose_leaks_none', 'battery_24v_ok', 'lights_warnings_ok', 'brakes_ok', 'tyres_tracks_ok', 'safety_gear_ok'] as $field) {
                        $t->boolean($field);
                    }
                    $t->boolean('overall_passed');
                    $t->string('supervisor_signed_by', 160);
                    $t->timestampTz('supervisor_signed_at');
                    $t->foreignId('auto_incident_id')->nullable()->constrained('vehicle_incidents')->nullOnDelete();
                }
                $t->text('notes')->nullable();
                $t->timestamps();
                $t->index(['company_id', 'branch_id', 'vehicle_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_inspections');
        Schema::dropIfExists('yard_preservations');
        Schema::table('work_orders', function (Blueprint $t): void {
            $t->dropIndex('work_order_schedule_state_idx');
            $t->dropConstrainedForeignId('incident_id');
            $t->dropConstrainedForeignId('warranty_override_user_id');
            $t->dropConstrainedForeignId('loto_verified_user_id');
            $t->dropColumn(['maintenance_route', 'dealer_name', 'warranty_override_reason', 'warranty_override_by', 'requires_ratification', 'sla_tier', 'loto_verified', 'loto_tag_number', 'loto_verified_by', 'loto_verified_at', 'rts_certificate']);
        });
        Schema::table('vehicle_incidents', function (Blueprint $t): void {
            $t->dropIndex('incident_asset_safety_idx');
            $t->date('occurred_at')->change();
            $t->dropColumn(['sla_tier', 'loto_required', 'triaged_at', 'diagnosed_at', 'parts_issued_at', 'repaired_at', 'gm_escalated_at', 'rca_due_at', 'rca']);
        });
        Schema::table('parts', fn (Blueprint $t) => $t->dropColumn(['oem_part_number', 'part_condition']));
        Schema::table('maintenance_schedules', fn (Blueprint $t) => $t->dropColumn(['pm_tier', 'interval_hours', 'last_service_hours', 'next_due_hours', 'checklist_notes']));
        Schema::table('vehicles', fn (Blueprint $t) => $t->dropColumn(['asset_class', 'primary_meter', 'engine_hours', 'motor_serial_number', 'hydraulic_system_spec', 'electrical_system_voltage', 'maintenance_responsibility', 'dealer_name', 'dealer_contact', 'warranty_starts_at', 'warranty_ends_at']));
    }
};
