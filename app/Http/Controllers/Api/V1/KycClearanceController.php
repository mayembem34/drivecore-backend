<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\RecordAudit;
use App\Http\Controllers\Controller;
use App\Http\Resources\RecordResource;
use App\Models\Customer;
use App\Support\CompanyAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class KycClearanceController extends Controller
{
    public const CHECKS = ['national_id_verified', 'driver_licence_verified', 'incorporation_cert_verified', 'tin_verified', 'bank_reference_verified', 'credit_registry_checked', 'guarantor_executed'];

    public static function required(string $type): array
    {
        return array_merge($type === 'corporate' ? ['incorporation_cert_verified', 'tin_verified'] : ['national_id_verified', 'driver_licence_verified'], ['bank_reference_verified', 'credit_registry_checked', 'guarantor_executed']);
    }

    public function __invoke(Request $r, int $id): RecordResource
    {
        abort_unless($r->user()->can('credit.manage') || $r->user()->hasRole('legal-compliance'), 403);
        CompanyAccess::record($r->user(), Customer::class, $id);
        $rules = ['kyc_status' => ['required', Rule::in(['pending_kyc', 'under_review', 'cleared', 'rejected'])], 'kyc_checklist' => ['sometimes', 'array:'.implode(',', self::CHECKS)], 'guarantor_name' => ['nullable', 'string', 'max:160'], 'guarantor_phone' => ['nullable', 'string', 'max:50'], 'guarantor_id_number' => ['nullable', 'string', 'max:100'], 'kyc_notes' => ['nullable', 'string', 'max:10000']];
        foreach (self::CHECKS as $check) {
            $rules['kyc_checklist.'.$check] = ['sometimes', 'boolean'];
        }
        $d = $r->validate($rules);

        return DB::transaction(function () use ($r, $id, $d): RecordResource {
            $customer = Customer::lockForUpdate()->findOrFail($id);
            $d['kyc_checklist'] = array_merge($customer->kyc_checklist ?? [], $d['kyc_checklist'] ?? []);
            $customer->forceFill($d);
            if ($customer->kyc_status === 'cleared') {
                foreach (self::required($customer->type) as $check) {
                    if (! in_array($customer->kyc_checklist[$check] ?? false, [true, 1, '1'], true)) {
                        throw ValidationException::withMessages(['kyc_checklist.'.$check => 'This verification is required for clearance.']);
                    }
                }
                if (! trim($customer->guarantor_name ?? '')) {
                    throw ValidationException::withMessages(['guarantor_name' => 'A guarantor is required for clearance.']);
                }
            }
            $customer->forceFill(['kyc_cleared_by' => $customer->kyc_status === 'cleared' ? $r->user()->id : null, 'kyc_cleared_at' => $customer->kyc_status === 'cleared' ? now() : null])->save();
            RecordAudit::write($r->user(), 'customer.kyc_updated', $customer, metadata: ['kyc_status' => $customer->kyc_status]);

            return new RecordResource($customer);
        }, 3);
    }
}
