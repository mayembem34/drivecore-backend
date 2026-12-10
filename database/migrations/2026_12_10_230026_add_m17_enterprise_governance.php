<?php

use App\Actions\UpgradeReservationGovernance;
use App\Support\EnterpriseApprovals;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $t): void {
            $t->boolean('require_2fa_for_privileged')->default(true)->change();
        });
        Schema::table('approval_thresholds', function (Blueprint $t): void {
            $t->dropUnique(['company_id', 'type']);
            $t->string('approver_role', 40)->nullable()->change();
            $t->unsignedSmallInteger('tier_order')->default(0);
            $t->string('label', 160)->nullable();
            $t->unsignedBigInteger('min_minor')->nullable();
            $t->unsignedBigInteger('max_minor')->nullable();
            $t->decimal('min_pct', 5, 2)->nullable();
            $t->decimal('max_pct', 5, 2)->nullable();
            $t->boolean('requires_custom_terms')->default(false);
            $t->boolean('is_international')->default(false);
            $t->boolean('out_of_budget')->default(false);
            $t->json('approver_chain')->nullable();
            $t->unique(['company_id', 'type', 'tier_order']);
        });
        Schema::table('approval_requests', function (Blueprint $t): void {
            $t->unsignedSmallInteger('current_step_order')->nullable();
            $t->string('required_role')->nullable();
            $t->json('policy_context')->nullable();
        });
        Schema::create('approval_request_steps', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('approval_request_id')->constrained()->cascadeOnDelete();
            $t->unsignedSmallInteger('step_order');
            $t->string('role')->nullable();
            $t->string('status', 16)->default('pending');
            $t->foreignId('approver_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestampTz('decided_at')->nullable();
            $t->text('notes')->nullable();
            $t->timestamps();
            $t->unique(['approval_request_id', 'step_order']);
        });
        $this->backfillSteps();
        Schema::table('purchase_orders', fn (Blueprint $t) => $t->boolean('is_international')->default(false));
        Schema::table('work_orders', fn (Blueprint $t) => $t->boolean('out_of_budget')->default(false));
        Schema::table('quotations', function (Blueprint $t): void {
            $t->boolean('has_custom_terms')->default(false);
            $t->text('custom_terms_notes')->nullable();
        });
        Schema::table('customers', function (Blueprint $t): void {
            $t->string('kyc_status', 24)->default('pending_kyc');
            $t->json('kyc_checklist')->nullable();
            $t->string('guarantor_name', 160)->nullable();
            $t->string('guarantor_phone', 50)->nullable();
            $t->text('guarantor_id_number')->nullable();
            $t->foreignId('kyc_cleared_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestampTz('kyc_cleared_at')->nullable();
            $t->text('kyc_notes')->nullable();
        });
        Schema::table('reservations', function (Blueprint $t): void {
            $t->foreignId('rate_card_id')->nullable()->constrained()->nullOnDelete();
            $t->json('rate_card_snapshot')->nullable();
            $t->unsignedBigInteger('reservation_value_minor')->default(0);
            $t->unsignedBigInteger('required_deposit_minor')->default(0);
        });
        Schema::table('invoices', function (Blueprint $t): void {
            $t->foreignId('reservation_id')->nullable()->unique()->constrained()->nullOnDelete();
        });
        (new UpgradeReservationGovernance)->handle();
        foreach (DB::table('companies')->pluck('id') as $id) {
            EnterpriseApprovals::seed($id);
        }
    }

    public function backfillSteps(): void
    {
        DB::table('approval_requests')->where('status', 'pending')->whereNotExists(fn ($q) => $q->selectRaw('1')->from('approval_request_steps')->whereColumn('approval_request_steps.approval_request_id', 'approval_requests.id'))->orderBy('id')->eachById(function (object $a): void {
            $band = json_decode($a->discount_policy ?? 'null', true);
            $role = $band !== null ? $band['approver_role'] : DB::table('approval_thresholds')->where('company_id', $a->company_id)->where('type', $a->type)->where('is_active', true)->value('approver_role');
            DB::table('approval_request_steps')->insert(['approval_request_id' => $a->id, 'step_order' => 1, 'role' => $role, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('approval_requests')->where('id', $a->id)->update(['current_step_order' => 1, 'required_role' => $role]);
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $t): void {
            $t->dropUnique(['reservation_id']);
            $t->dropConstrainedForeignId('reservation_id');
        });
        Schema::table('reservations', function (Blueprint $t): void {
            $t->dropConstrainedForeignId('rate_card_id');
            $t->dropColumn(['rate_card_snapshot', 'reservation_value_minor', 'required_deposit_minor']);
        });
        Schema::table('customers', function (Blueprint $t): void {
            $t->dropConstrainedForeignId('kyc_cleared_by');
            $t->dropColumn(['kyc_status', 'kyc_checklist', 'guarantor_name', 'guarantor_phone', 'guarantor_id_number', 'kyc_cleared_at', 'kyc_notes']);
        });
        Schema::table('purchase_orders', fn (Blueprint $t) => $t->dropColumn('is_international'));
        Schema::table('work_orders', fn (Blueprint $t) => $t->dropColumn('out_of_budget'));
        Schema::table('quotations', fn (Blueprint $t) => $t->dropColumn(['has_custom_terms', 'custom_terms_notes']));
        Schema::dropIfExists('approval_request_steps');
        Schema::table('approval_requests', fn (Blueprint $t) => $t->dropColumn(['current_step_order', 'required_role', 'policy_context']));
        DB::table('approval_thresholds')->where('tier_order', '>', 0)->delete();
        Schema::table('approval_thresholds', function (Blueprint $t): void {
            $t->dropUnique(['company_id', 'type', 'tier_order']);
            $t->dropColumn(['tier_order', 'label', 'min_minor', 'max_minor', 'min_pct', 'max_pct', 'requires_custom_terms', 'is_international', 'out_of_budget', 'approver_chain']);
            $t->unique(['company_id', 'type']);
        });
        Schema::table('companies', fn (Blueprint $t) => $t->boolean('require_2fa_for_privileged')->default(false)->change());
    }
};
