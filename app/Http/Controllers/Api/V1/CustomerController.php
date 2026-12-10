<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\RecordAudit;
use App\Http\Controllers\Controller;
use App\Http\Requests\SaveCustomerRequest;
use App\Http\Resources\RecordResource;
use App\Models\Customer;
use App\Support\ApprovalRules;
use App\Support\CompanyAccess;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class CustomerController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        return (new StatsController)->customers($request);
    }

    public function show(Request $request, int $customer): RecordResource
    {
        $record = CompanyAccess::record($request->user(), Customer::class, $customer);
        Gate::authorize('view', $record);

        return new RecordResource($record);
    }

    public function store(SaveCustomerRequest $request): RecordResource
    {
        $data = $request->validated();
        CompanyAccess::branch($request->user(), $data['company_id'], $data['branch_id']);

        return DB::transaction(function () use ($request, $data): RecordResource {
            abort_if(isset($data['credit_limit_minor']) && ApprovalRules::needed($data['company_id'], 'credit_limit', $data['credit_limit_minor']), 409, 'Create the customer first, then request credit approval through the credit endpoint.');
            $record = Customer::create($data);
            RecordAudit::write($request->user(), 'customer.created', $record);

            return new RecordResource($record);
        });
    }

    public function update(SaveCustomerRequest $request, int $customer): RecordResource
    {
        return DB::transaction(function () use ($request, $customer): RecordResource {
            $record = CompanyAccess::scope(Customer::query(), $request->user())->lockForUpdate()->findOrFail($customer);
            Gate::authorize('update', $record);
            $data = $request->validated();
            abort_if((array_key_exists('credit_limit_minor', $data) || array_key_exists('payment_terms_days', $data)) && ApprovalRules::needed($record->company_id, 'credit_limit', (int) ($data['credit_limit_minor'] ?? $record->credit_limit_minor)), 409, 'Use the customer credit endpoint for approval of credit terms.');
            $record->fill($data);
            if ($record->isDirty(['type', 'id_number', 'driver_licence_number', 'company_registration', 'tin'])) {
                $record->forceFill(['kyc_status' => 'pending_kyc', 'kyc_checklist' => null, 'kyc_cleared_by' => null, 'kyc_cleared_at' => null]);
            }
            $record->save();
            RecordAudit::write($request->user(), 'customer.updated', $record);

            return new RecordResource($record);
        });
    }
}
