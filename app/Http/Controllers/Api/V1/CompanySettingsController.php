<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\RecordAudit;
use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateCompanySettingsRequest;
use App\Models\Company;
use App\Support\CompanyAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CompanySettingsController extends Controller
{
    public function show(Request $request, int $company): JsonResponse
    {
        $record = CompanyAccess::company($request->user(), $company);

        return response()->json(['data' => ['company_id' => $record->id, 'currency' => $record->currency, 'require_2fa_for_privileged' => (bool) $record->require_2fa_for_privileged, 'require_inspection_photos' => (bool) $record->require_inspection_photos, 'distance_unit' => $record->distance_unit, 'volume_unit' => $record->volume_unit, 'fuel_efficiency_unit' => $record->fuel_efficiency_unit, 'weight_unit' => $record->weight_unit, 'vat_rate_pct' => $record->vat_rate_pct, 'discount_approval_threshold_pct' => $record->discount_approval_threshold_pct, 'discount_approval_bands' => $record->discount_approval_bands ?? [], 'return_settlement_defaults' => (object) ($record->return_settlement_defaults ?? []), 'operational_targets' => (object) ($record->operational_targets ?? []), 'operational_target_definitions' => config('operational_targets')]]);
    }

    public function update(UpdateCompanySettingsRequest $request, int $company): JsonResponse
    {
        $record = CompanyAccess::company($request->user(), $company);
        abort_if($request->has('require_2fa_for_privileged') && ! $request->user()->is_platform_admin && ! $request->user()->hasRole('system-administrator'), 403);
        abort_unless($request->user()->is_platform_admin || $record->pivot->branch_id === null, 403);
        $data = $request->validated();

        return DB::transaction(function () use ($request, $company, $data): JsonResponse {
            $record = Company::lockForUpdate()->findOrFail($company);
            $before = $record->only(['discount_approval_bands', 'operational_targets', 'return_settlement_defaults']);
            if (array_key_exists('discount_approval_bands', $data)) {
                $data['discount_approval_bands'] = array_map(fn (array $band): array => ['up_to_pct' => (float) $band['up_to_pct'], 'approver_role' => $band['approver_role']], $data['discount_approval_bands']);
            }
            if (array_key_exists('operational_targets', $data)) {
                foreach ($data['operational_targets'] as $key => $value) {
                    if ($value !== null) {
                        $data['operational_targets'][$key] = config('operational_targets.'.$key.'.integer', false) ? (int) $value : (float) $value;
                    }
                }
                $data['operational_targets'] = array_replace($record->operational_targets ?? [], $data['operational_targets']);
            }
            if (array_key_exists('return_settlement_defaults', $data)) {
                $data['return_settlement_defaults'] = array_replace($record->return_settlement_defaults ?? [], $data['return_settlement_defaults']);
            }
            $record->update($data);
            RecordAudit::write($request->user(), 'company.settings_updated', $record, metadata: [
                'previous_policy' => $before,
                'current_policy' => $record->only(['discount_approval_bands', 'operational_targets', 'return_settlement_defaults']),
            ]);

            return $this->show($request, $company);
        }, 3);
    }
}
