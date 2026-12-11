<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\RecordAudit;
use App\Http\Controllers\Controller;
use App\Http\Resources\RecordResource;
use App\Models\DailyInspection;
use App\Models\VehicleIncident;
use App\Models\YardPreservation;
use App\Support\CompanyAccess;
use App\Support\DirectoryQuery;
use App\Support\EnterpriseMaintenance;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class AssetCareController extends Controller
{
    public function index(Request $r, string $domain): AnonymousResourceCollection
    {
        $daily = $domain === 'daily-inspections';
        abort_unless($r->user()->can('work_orders.access') || ($daily && ($r->user()->can('rentals.view') || $r->user()->hasRole('driver'))), 403);
        $model = $daily ? DailyInspection::class : YardPreservation::class;
        $q = CompanyAccess::scope($model::query(), $r->user())->whereIn('vehicle_id', EnterpriseMaintenance::assets($r->user(), daily: $daily)->select('id'));

        return RecordResource::collection(DirectoryQuery::apply($r, $q, ['notes'], $daily ? ['shift_type' => ['pre_start', 'post_shift']] : [], integerFilters: ['vehicle_id'])->with(['vehicle', 'recorder'])->orderByDesc('id')->paginate(25)->withQueryString());
    }

    public function store(Request $r, string $domain): RecordResource
    {
        $daily = $domain === 'daily-inspections';
        if ($daily) {
            abort_unless($r->user()->can('work_orders.change') || $r->user()->can('inspections.manage') || $r->user()->can('rentals.manage') || $r->user()->hasRole('driver'), 403);
        } else {
            Gate::authorize('work_orders.change');
        }
        $timeField = $daily ? 'inspected_at' : 'checked_at';
        $rules = ['company_id' => ['required', 'integer', 'min:1'], 'branch_id' => ['required', 'integer', 'min:1'], 'vehicle_id' => ['required', 'integer', 'min:1'], $timeField => ['required', 'date', 'before_or_equal:now'], 'engine_hours' => ['nullable', 'numeric', 'between:0,999999999.9', 'decimal:0,1'], 'notes' => ['nullable', 'string', 'max:10000']];
        foreach ($daily ? EnterpriseMaintenance::CHECKS : ['rust_proofing_ok', 'shelter_storage_ok', 'engine_turn_ok', 'fluid_sampling_ok'] as $check) {
            $rules[$check] = ['required', 'boolean'];
        }
        if ($daily) {
            $rules += ['shift_type' => ['required', Rule::in(['pre_start', 'post_shift'])], 'odometer' => ['required', 'integer', 'between:0,9007199254740991'], 'supervisor_signed_by' => ['required', 'string', 'max:160']];
        }
        $d = $r->validate($rules);
        CompanyAccess::branch($r->user(), $d['company_id'], $d['branch_id']);

        return DB::transaction(function () use ($r, $daily, $timeField, $d): RecordResource {
            $vehicle = EnterpriseMaintenance::assets($r->user(), $r->user()->can('work_orders.change') ? 'manage' : 'view', $daily)->where('company_id', $d['company_id'])->where('branch_id', $d['branch_id'])->lockForUpdate()->findOrFail($d['vehicle_id']);
            abort_if(in_array($vehicle->status, ['sold', 'decommissioned'], true), 409, 'Retired assets cannot be inspected.');
            if (! $daily) {
                abort_if($vehicle->status === 'rented' || $vehicle->rentals()->where('status', 'active')->exists(), 409, 'Yard preservation applies to idle assets.');
            }
            $class = $daily ? DailyInspection::class : YardPreservation::class;
            $record = new $class($d + ['recorded_by' => $r->user()->id]);
            if ($daily) {
                $record->forceFill(['overall_passed' => ! collect(EnterpriseMaintenance::CHECKS)->contains(fn ($key) => ! $d[$key]), 'supervisor_signed_at' => now()]);
                $failures = array_values(array_filter(EnterpriseMaintenance::CRITICAL, fn ($key) => ! $d[$key]));
                if ($failures !== []) {
                    $incident = new VehicleIncident(['company_id' => $vehicle->company_id, 'branch_id' => $vehicle->branch_id, 'vehicle_id' => $vehicle->id, 'incident_type' => 'breakdown', 'severity' => 'major', 'sla_tier' => 'tier_2_major', 'loto_required' => true, 'occurred_at' => $d[$timeField], 'description' => 'Daily safety check failed: '.implode(', ', $failures), 'status' => 'reported']);
                    EnterpriseMaintenance::initializeIncident($incident);
                    $incident->save();
                    $record->auto_incident_id = $incident->id;
                    $vehicle->status = 'awaiting_inspection';
                    EnterpriseMaintenance::notify($r->user(), $vehicle, ['maintenance-manager', 'maintenance-planner', 'hse-officer'], 'Daily safety inspection failed', $incident->description.' ('.$vehicle->registration.').');
                    RecordAudit::write($r->user(), 'incident.auto_created', $incident);
                }
                $vehicle->odometer = max($vehicle->odometer, $d['odometer']);
            }
            if (isset($d['engine_hours'])) {
                $vehicle->engine_hours = max($vehicle->engine_hours, $d['engine_hours']);
            }
            $vehicle->save();
            $record->save();
            RecordAudit::write($r->user(), $daily ? 'daily_inspection.logged' : 'yard_preservation.logged', $record);

            return new RecordResource($record->load(['vehicle', 'recorder']));
        }, 3);
    }
}
