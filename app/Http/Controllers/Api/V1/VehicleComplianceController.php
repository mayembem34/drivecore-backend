<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\RecordAudit;
use App\Http\Controllers\Controller;
use App\Http\Resources\RecordResource;
use App\Models\Vehicle;
use App\Support\CompanyAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class VehicleComplianceController extends Controller
{
    public function __invoke(Request $r, int $id): RecordResource
    {
        abort_unless($r->user()->can('vehicles.manage') || $r->user()->can('documents.manage'), 403);
        CompanyAccess::record($r->user(), Vehicle::class, $id);
        $d = $r->validate(['insurance_policy_number' => ['sometimes', 'nullable', 'string', 'max:64'], 'insurance_provider' => ['sometimes', 'nullable', 'string', 'max:120'], 'insurance_expires_at' => ['sometimes', 'nullable', 'date'], 'roadworthy_expires_at' => ['sometimes', 'nullable', 'date'], 'licence_expires_at' => ['sometimes', 'nullable', 'date']]);

        return DB::transaction(function () use ($r, $id, $d): RecordResource {
            $vehicle = Vehicle::lockForUpdate()->findOrFail($id);
            abort_if(in_array($vehicle->status, ['sold', 'decommissioned'], true), 409, 'Retired asset compliance cannot be changed.');
            $vehicle->update($d);
            RecordAudit::write($r->user(), 'vehicle.compliance_updated', $vehicle);

            return new RecordResource($vehicle);
        }, 3);
    }
}
