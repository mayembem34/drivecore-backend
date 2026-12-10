<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\RecordAudit;
use App\Http\Controllers\Controller;
use App\Models\ApprovalThreshold;
use App\Models\Company;
use App\Support\CompanyAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ApprovalThresholdController extends Controller
{
    public function show(Request $r, int $id): JsonResponse
    {
        CompanyAccess::company($r->user(), $id);

        return response()->json(['data' => ApprovalThreshold::where('company_id', $id)->orderBy('type')->orderBy('tier_order')->get()]);
    }

    public function update(Request $r, int $id): JsonResponse
    {
        $c = CompanyAccess::company($r->user(), $id);
        abort_unless($r->user()->is_platform_admin || $c->pivot->branch_id === null, 403);
        $d = $r->validate([
            'thresholds' => ['required', 'array', 'min:1', 'max:64'],
            'thresholds.*.type' => ['required', Rule::in(ApprovalController::TYPES)],
            'thresholds.*.tier_order' => ['sometimes', 'integer', 'between:0,100'],
            'thresholds.*.label' => ['nullable', 'string', 'max:160'],
            'thresholds.*.threshold_minor' => ['nullable', 'integer', 'between:0,1000000000000'],
            'thresholds.*.threshold_pct' => ['nullable', 'numeric', 'between:0,100'],
            'thresholds.*.min_minor' => ['nullable', 'integer', 'between:0,1000000000000'],
            'thresholds.*.max_minor' => ['nullable', 'integer', 'between:0,1000000000000'],
            'thresholds.*.min_pct' => ['nullable', 'numeric', 'between:0,100'],
            'thresholds.*.max_pct' => ['nullable', 'numeric', 'between:0,100'],
            'thresholds.*.requires_custom_terms' => ['sometimes', 'boolean'],
            'thresholds.*.is_international' => ['sometimes', 'boolean'],
            'thresholds.*.out_of_budget' => ['sometimes', 'boolean'],
            'thresholds.*.approver_role' => ['nullable', Rule::in(['ceo', 'general-manager', 'finance-manager', 'system-administrator', 'commercial-manager', 'legal-compliance', 'coo', 'board-member', 'credit-control-manager', 'operations-manager', 'maintenance-manager'])],
            'thresholds.*.approver_chain' => ['sometimes', 'array', 'min:1', 'max:8'],
            'thresholds.*.approver_chain.*' => ['required', Rule::in(['ceo', 'general-manager', 'finance-manager', 'system-administrator', 'commercial-manager', 'legal-compliance', 'coo', 'board-member', 'credit-control-manager', 'operations-manager', 'maintenance-manager'])],
            'thresholds.*.is_active' => ['sometimes', 'boolean'],
        ]);
        $seen = [];
        foreach ($d['thresholds'] as $row) {
            $key = $row['type'].':'.($row['tier_order'] ?? 0);
            abort_if(isset($seen[$key]) || (! empty($row['tier_order']) && isset($seen[$row['type'].':0'])), 422, 'Use distinct tiers, without mixing legacy thresholds.');
            abort_unless(! empty($row['approver_chain']) || ! empty($row['approver_role']), 422, 'Provide an approver role or chain.');
            foreach (['minor', 'pct'] as $unit) {
                abort_if(isset($row['min_'.$unit], $row['max_'.$unit]) && $row['min_'.$unit] >= $row['max_'.$unit], 422, 'Tier maximum must exceed its minimum.');
            }
            $seen[$key] = true;
        }

        foreach (collect($d['thresholds'])->groupBy('type') as $rows) {
            abort_if($rows->count() > 1 && $rows->contains(fn ($row) => ($row['tier_order'] ?? 0) === 0), 422, 'Do not mix legacy thresholds and tiers for one type.');
        }

        return DB::transaction(function () use ($r, $id, $c, $d): JsonResponse {
            Company::whereKey($id)->lockForUpdate()->firstOrFail();
            ApprovalThreshold::where('company_id', $id)->whereIn('type', array_column($d['thresholds'], 'type'))->delete();
            foreach ($d['thresholds'] as $row) {
                ApprovalThreshold::create($row + ['company_id' => $id, 'tier_order' => 0]);
            } RecordAudit::write($r->user(), 'company.approval_thresholds_updated', $c);

            return $this->show($r, $id);
        }, 3);
    }
}
