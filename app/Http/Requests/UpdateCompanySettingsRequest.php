<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateCompanySettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('settings.manage') ?? false;
    }

    public function rules(): array
    {
        $targets = config('operational_targets');
        $rules = [
            'currency' => ['sometimes', Rule::in(['GHC', 'USD', 'EUR'])],
            'require_2fa_for_privileged' => ['sometimes', 'boolean'],
            'require_inspection_photos' => ['sometimes', 'boolean'],
            'distance_unit' => ['sometimes', Rule::in(['km', 'mi'])],
            'volume_unit' => ['sometimes', Rule::in(['l', 'gal_us'])],
            'fuel_efficiency_unit' => ['sometimes', Rule::in(['l_per_100km', 'km_per_l', 'mpg_us', 'mpg_uk'])],
            'weight_unit' => ['sometimes', Rule::in(['kg', 'lb'])],
            'vat_rate_pct' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'discount_approval_threshold_pct' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'discount_approval_bands' => ['sometimes', 'array', 'list', 'max:20'],
            'discount_approval_bands.*' => ['required', 'array:up_to_pct,approver_role'],
            'discount_approval_bands.*.up_to_pct' => ['required', 'numeric', 'between:0,100'],
            'discount_approval_bands.*.approver_role' => ['present', 'nullable', Rule::in(['ceo', 'general-manager', 'finance-manager', 'system-administrator', 'commercial-manager', 'legal-compliance', 'coo', 'board-member', 'credit-control-manager', 'operations-manager', 'maintenance-manager'])],
            'operational_targets' => ['sometimes', 'array:'.implode(',', array_keys($targets))],
        ];
        $rules['return_settlement_defaults'] = ['sometimes', 'array:daily_km_limit,daily_hours_limit,excess_km_rate_minor,excess_hours_rate_minor,fuel_shortage_pct_rate_minor,late_return_hourly_minor'];
        foreach (['daily_km_limit', 'excess_km_rate_minor', 'excess_hours_rate_minor', 'fuel_shortage_pct_rate_minor', 'late_return_hourly_minor'] as $field) {
            $rules['return_settlement_defaults.'.$field] = ['sometimes', 'nullable', 'integer', 'between:0,1000000000000'];
        }
        $rules['return_settlement_defaults.daily_hours_limit'] = ['sometimes', 'nullable', 'numeric', 'between:0,999999999.9', 'decimal:0,1'];
        foreach ($targets as $key => $definition) {
            $rules['operational_targets.'.$key] = ['sometimes', 'nullable', ($definition['integer'] ?? false) ? 'integer' : 'numeric', 'min:'.$definition['min'], 'max:'.$definition['max']];
        }

        return $rules;
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty() || ! $this->has('discount_approval_bands')) {
                return;
            }
            $bands = $this->input('discount_approval_bands');
            $previous = -1;
            foreach ($bands as $index => $band) {
                if ((float) $band['up_to_pct'] <= $previous) {
                    $validator->errors()->add("discount_approval_bands.$index.up_to_pct", 'Discount band limits must be strictly increasing.');
                }
                $previous = (float) $band['up_to_pct'];
            }
            if ($bands !== [] && $previous !== 100.0) {
                $validator->errors()->add('discount_approval_bands', 'The final discount band must end at 100 percent.');
            }
        }];
    }
}
