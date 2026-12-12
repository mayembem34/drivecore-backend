<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', fn (Blueprint $t) => $t->json('return_settlement_defaults')->nullable());
        Schema::table('rentals', function (Blueprint $table): void {
            $table->json('contract_signatures')->nullable();
            $table->json('settlement_rate_snapshot')->nullable();
            $table->decimal('handover_engine_hours', 10, 1)->nullable();
            $table->decimal('return_engine_hours', 10, 1)->nullable();
        });
        Schema::table('users', function (Blueprint $table): void {
            $table->string('driver_licence_class', 32)->nullable();
            $table->date('driver_licence_expires_at')->nullable();
            $table->date('medical_clearance_expires_at')->nullable();
            $table->date('hse_certification_expires_at')->nullable();
        });
        Schema::table('vehicle_inspections', function (Blueprint $table): void {
            $table->decimal('engine_hours', 10, 1)->nullable();
            foreach (['engine_oil_coolant_ok', 'hydraulics_hoses_ok', 'electrical_24v_ok', 'brakes_ok', 'tyres_tracks_ok', 'safety_gear_ok', 'gps_telemetry_ok', 'tools_spare_ok'] as $check) {
                $table->boolean($check)->nullable();
            }
            $table->json('photos')->nullable();
        });
        Schema::table('rate_cards', function (Blueprint $table): void {
            $table->decimal('daily_hours_limit', 10, 1)->nullable();
            $table->unsignedBigInteger('excess_hours_rate_minor')->default(0);
            $table->unsignedBigInteger('fuel_shortage_pct_rate_minor')->default(0);
        });
        Schema::create('rental_settlements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('rental_id')->unique()->constrained()->restrictOnDelete();
            $table->string('status', 32)->default('draft');
            foreach (['handover_odometer', 'return_odometer', 'actual_km', 'allowed_km', 'excess_km'] as $field) {
                $table->unsignedInteger($field)->default(0);
            }
            foreach (['handover_engine_hours', 'return_engine_hours', 'actual_hours', 'allowed_hours', 'excess_hours'] as $field) {
                $table->decimal($field, 10, 1)->default(0);
            }
            foreach (['handover_fuel_pct', 'return_fuel_pct', 'fuel_shortage_pct'] as $field) {
                $table->unsignedTinyInteger($field)->default(0);
            }
            foreach (['excess_km_rate_minor', 'excess_km_fee_minor', 'excess_hours_rate_minor', 'excess_hours_fee_minor', 'fuel_shortage_pct_rate_minor', 'fuel_shortage_fee_minor', 'late_hours', 'late_return_hourly_minor', 'late_return_fee_minor', 'damage_repair_estimate_minor', 'total_deductions_minor', 'security_deposit_minor', 'net_refund_minor', 'balance_due_minor'] as $field) {
                $table->unsignedBigInteger($field)->default(0);
            }
            $table->text('damage_notes')->nullable();
            $table->foreignId('work_order_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('approval_request_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('gl_journal_entry_id')->nullable()->unique()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('final_invoice_id')->nullable()->unique()->constrained('invoices')->restrictOnDelete();
            $table->foreignId('finalized_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('finalized_at')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'branch_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_settlements');
        Schema::table('rate_cards', fn (Blueprint $t) => $t->dropColumn(['daily_hours_limit', 'excess_hours_rate_minor', 'fuel_shortage_pct_rate_minor']));
        Schema::table('vehicle_inspections', fn (Blueprint $t) => $t->dropColumn(['engine_hours', 'photos', 'engine_oil_coolant_ok', 'hydraulics_hoses_ok', 'electrical_24v_ok', 'brakes_ok', 'tyres_tracks_ok', 'safety_gear_ok', 'gps_telemetry_ok', 'tools_spare_ok']));
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['driver_licence_class', 'driver_licence_expires_at', 'medical_clearance_expires_at', 'hse_certification_expires_at']));
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn('return_settlement_defaults'));
        Schema::table('rentals', fn (Blueprint $t) => $t->dropColumn(['contract_signatures', 'settlement_rate_snapshot', 'handover_engine_hours', 'return_engine_hours']));
    }
};
