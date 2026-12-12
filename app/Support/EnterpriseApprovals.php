<?php

namespace App\Support;

use App\Models\ApprovalRequest;
use App\Models\ApprovalThreshold;
use App\Models\PurchaseOrder;
use App\Models\Quotation;
use App\Models\WorkOrder;
use Illuminate\Support\Facades\DB;

final class EnterpriseApprovals
{
    public static function seed(int $company): void
    {
        $matrix = [
            'discount' => [
                ['Standard', ['commercial-manager'], ['min_pct' => 0, 'max_pct' => 5]],
                ['Executive', ['general-manager'], ['min_pct' => 5, 'max_pct' => 15]],
                ['High / Custom Terms', ['legal-compliance', 'general-manager'], ['min_pct' => 15, 'requires_custom_terms' => true]],
            ],
            'credit_limit' => [
                ['Corporate', ['credit-control-manager', 'general-manager'], ['min_minor' => 0, 'max_minor' => 10000000]],
                ['High Exposure', ['credit-control-manager', 'general-manager', 'ceo'], ['min_minor' => 10000000]],
            ],
            'vehicle_repair' => [
                ['Standard', ['maintenance-manager'], ['max_minor' => 1000000]],
                ['Major / Out of Budget', ['maintenance-manager', 'general-manager', 'coo'], ['min_minor' => 1000000, 'out_of_budget' => true]],
            ],
            'purchase' => [
                ['Standard', ['maintenance-manager', 'finance-manager'], ['max_minor' => 500000]],
                ['High Value', ['finance-manager', 'general-manager'], ['min_minor' => 500000]],
                ['International OEM', ['general-manager', 'ceo', 'board-member'], ['is_international' => true]],
            ],
            'refund_writeoff' => [['Deposit Settlement', ['operations-manager', 'maintenance-manager', 'credit-control-manager', 'general-manager'], []]],
            'vehicle_disposal' => [['Asset Disposal', ['general-manager', 'coo', 'ceo', 'board-member'], []]],
            'commission_payout' => [['Sales Commission Run', ['general-manager'], []]],
        ];
        foreach ($matrix as $type => $tiers) {
            if (DB::table('approval_thresholds')->where('company_id', $company)->where('type', $type)->exists()) {
                continue;
            }
            foreach ($tiers as $index => [$label, $chain, $limits]) {
                DB::table('approval_thresholds')->insert($limits + ['company_id' => $company, 'type' => $type, 'tier_order' => $index + 1, 'label' => $label, 'approver_chain' => json_encode($chain), 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    /** @return array<string, mixed> */
    public static function context(ApprovalRequest $approval): array
    {
        if ($approval->entity_type === 'quotation' && $approval->entity_id) {
            return ['has_custom_terms' => (bool) Quotation::whereKey($approval->entity_id)->where('company_id', $approval->company_id)->value('has_custom_terms')];
        }

        if ($approval->entity_type === 'purchase_order' && $approval->entity_id) {
            return ['is_international' => (bool) PurchaseOrder::whereKey($approval->entity_id)->where('company_id', $approval->company_id)->value('is_international')];
        }
        if ($approval->entity_type === 'work_order' && $approval->entity_id) {
            return ['out_of_budget' => (bool) WorkOrder::whereKey($approval->entity_id)->where('company_id', $approval->company_id)->value('out_of_budget')];
        }

        return [];
    }

    /** @return list<?string> */
    public static function chain(int $company, string $type, int|float|string $value, array $context = []): array
    {
        $tiers = ApprovalThreshold::where('company_id', $company)->where('type', $type)->where('is_active', true)->orderBy('tier_order')->get();
        $special = $tiers->first(fn ($t) => (($context['has_custom_terms'] ?? false) && $t->requires_custom_terms) || (($context['is_international'] ?? false) && $t->is_international) || (($context['out_of_budget'] ?? false) && $t->out_of_budget));
        if ($special) {
            return $special->approver_chain ?? [$special->approver_role];
        }
        if ($type === 'discount' && ($context['has_custom_terms'] ?? false)) {
            return ['legal-compliance', 'general-manager'];
        }
        if ($type === 'discount' && ($band = ApprovalRules::discountBand($company, $value)) !== null) {
            return $band['approver_role'] ? [$band['approver_role']] : [];
        }
        foreach ($tiers as $tier) {
            if ($tier->tier_order === 0) {
                $limit = $type === 'discount' ? $tier->threshold_pct : $tier->threshold_minor;

                return $limit === null || ! is_numeric($value) || (float) $value > $limit ? ($tier->approver_chain ?? [$tier->approver_role]) : [];
            }
            if ($tier->is_international) {
                continue;
            }
            [$min, $max] = $type === 'discount' ? [$tier->min_pct, $tier->max_pct] : [$tier->min_minor, $tier->max_minor];
            if (($min === null || (float) $value > $min) && ($max === null || (float) $value <= $max)) {
                return $tier->approver_chain ?? [$tier->approver_role];
            }
        }

        return [];
    }

    public static function initialize(ApprovalRequest $approval): void
    {
        $context = array_merge(self::context($approval), $approval->policy_context ?? []);
        $chain = $approval->entity_type === 'rental_settlement' && $approval->type === 'refund_writeoff'
            ? ['operations-manager', 'maintenance-manager', 'credit-control-manager', 'general-manager']
            : self::chain($approval->company_id, $approval->type, $approval->requested_value, $context);
        // Legacy unconfigured requests retain their independent single-decision workflow.
        foreach ($chain ?: [null] as $index => $role) {
            DB::table('approval_request_steps')->insert(['approval_request_id' => $approval->id, 'step_order' => $index + 1, 'role' => $role, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        }
        $approval->forceFill(['current_step_order' => 1, 'required_role' => $chain[0] ?? null, 'policy_context' => $context])->saveQuietly();
    }
}
