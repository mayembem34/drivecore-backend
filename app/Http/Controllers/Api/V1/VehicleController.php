<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\RecordAudit;
use App\Http\Controllers\Controller;
use App\Http\Requests\SaveVehicleRequest;
use App\Http\Resources\RecordResource;
use App\Models\Reservation;
use App\Models\Vehicle;
use App\Support\CompanyAccess;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class VehicleController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        return (new StatsController)->vehicles($request);
    }

    public function show(Request $request, int $vehicle): RecordResource
    {
        $record = CompanyAccess::record($request->user(), Vehicle::class, $vehicle);
        Gate::authorize('view', $record);

        return new RecordResource($record);
    }

    public function store(SaveVehicleRequest $request): RecordResource
    {
        $data = $request->safe()->except('odometer_unit');
        CompanyAccess::branch($request->user(), $data['company_id'], $data['branch_id']);
        Validator::make($data, ['registration' => [Rule::unique('vehicles')->where('company_id', $data['company_id'])]])->validate();

        return DB::transaction(function () use ($request, $data): RecordResource {
            $record = new Vehicle($data);
            if ($record->warranty_starts_at && $record->warranty_ends_at && $record->warranty_ends_at->lt($record->warranty_starts_at)) {
                throw ValidationException::withMessages(['warranty_ends_at' => 'Warranty end must not precede its start.']);
            }
            $record->save();
            $record->refresh();
            RecordAudit::write($request->user(), 'vehicle.created', $record);

            return new RecordResource($record);
        });
    }

    public function update(SaveVehicleRequest $request, int $vehicle): RecordResource
    {
        return DB::transaction(function () use ($request, $vehicle): RecordResource {
            $record = CompanyAccess::scope(Vehicle::query(), $request->user())->lockForUpdate()->findOrFail($vehicle);
            Gate::authorize('update', $record);
            $data = $request->safe()->except('odometer_unit');
            if ($record->status === 'rented') {
                abort(409, 'A rented vehicle cannot be edited.');
            }
            if (isset($data['odometer']) && $data['odometer'] < $record->odometer) {
                throw ValidationException::withMessages(['odometer' => 'Odometer cannot decrease.']);
            }
            if (isset($data['status']) && $data['status'] !== 'available' && Reservation::where('vehicle_id', $record->id)->whereIn('status', ['confirmed', 'pending_payment'])->where('ends_at', '>', now())->exists()) {
                abort(409, 'Cancel pending reservations before restricting this vehicle.');
            }
            Validator::make($data, ['registration' => [Rule::unique('vehicles')->where('company_id', $record->company_id)->ignore($record->id)]])->validate();
            if (isset($data['engine_hours']) && $data['engine_hours'] < $record->engine_hours) {
                throw ValidationException::withMessages(['engine_hours' => 'Engine hours cannot decrease.']);
            }
            $record->fill($data);
            if ($record->warranty_starts_at && $record->warranty_ends_at && $record->warranty_ends_at->lt($record->warranty_starts_at)) {
                throw ValidationException::withMessages(['warranty_ends_at' => 'Warranty end must not precede its start.']);
            }
            $record->save();
            RecordAudit::write($request->user(), 'vehicle.updated', $record);

            return new RecordResource($record);
        });
    }
}
