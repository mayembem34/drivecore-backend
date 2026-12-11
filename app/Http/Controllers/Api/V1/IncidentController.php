<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\RecordAudit;
use App\Http\Controllers\Controller;
use App\Http\Resources\RecordResource;
use App\Models\Rental;
use App\Models\Vehicle;
use App\Models\VehicleIncident;
use App\Models\WorkOrder;
use App\Support\CompanyAccess;
use App\Support\DirectoryQuery;
use App\Support\EnterpriseMaintenance;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class IncidentController extends Controller
{
    public function index(Request $r): AnonymousResourceCollection
    {
        abort_unless($r->user()->can('vehicles.view') || $r->user()->can('work_orders.access'), 403);

        return RecordResource::collection(DirectoryQuery::apply($r, $this->scope($r), ['description', 'location'], ['sla_tier' => EnterpriseMaintenance::TIERS, 'incident_type' => ['accident', 'breakdown', 'damage', 'theft_vandalism'], 'severity' => ['minor', 'moderate', 'major', 'total_loss'], 'status' => ['reported', 'assessing', 'repairing', 'closed']], integerFilters: ['vehicle_id'])->with('company')->orderByDesc('id')->paginate(25)->withQueryString());
    }

    public function save(Request $r, ?int $id = null): RecordResource
    {
        abort_unless($r->user()->can('vehicles.manage') || $r->user()->can('work_orders.change'), 403);
        $required = $id ? 'sometimes' : 'required';
        $d = $r->validate(['sla_tier' => ['sometimes', Rule::in(EnterpriseMaintenance::TIERS)], 'loto_required' => ['sometimes', 'boolean'], 'triaged_at' => ['sometimes', 'nullable', 'date', 'before_or_equal:now'], 'diagnosed_at' => ['sometimes', 'nullable', 'date', 'before_or_equal:now'], 'parts_issued_at' => ['sometimes', 'nullable', 'date', 'before_or_equal:now'], 'repaired_at' => ['sometimes', 'nullable', 'date', 'before_or_equal:now'], 'mark_vehicle_unsafe' => ['sometimes', 'boolean'], 'company_id' => [$id ? 'prohibited' : 'required', 'integer', 'min:1'], 'branch_id' => [$id ? 'prohibited' : 'required', 'integer', 'min:1'], 'vehicle_id' => [$id ? 'prohibited' : 'required', 'integer', 'min:1'], 'rental_id' => ['nullable', 'integer', 'min:1'], 'incident_type' => [$required, Rule::in(['accident', 'breakdown', 'damage', 'theft_vandalism'])], 'severity' => [$required, Rule::in(['minor', 'moderate', 'major', 'total_loss'])], 'occurred_at' => [$required, 'date', 'before_or_equal:now'], 'location' => ['nullable', 'string', 'max:160'], 'driver_name' => ['nullable', 'string', 'max:120'], 'insurance_claim_number' => ['nullable', 'string', 'max:64'], 'estimated_cost_minor' => ['nullable', 'integer', 'min:0', 'max:1000000000000'], 'description' => [$required, 'string', 'max:10000'], 'status' => ['sometimes', Rule::in(['reported', 'assessing', 'repairing', 'closed'])], 'mark_unavailable' => ['sometimes', 'boolean']]);
        $visible = $id ? $this->scope($r, 'manage')->findOrFail($id) : null;
        $company = $visible?->company_id ?? $d['company_id'];
        $branch = $visible?->branch_id ?? $d['branch_id'];
        CompanyAccess::branch($r->user(), $company, $branch);

        return DB::transaction(function () use ($r, $id, $d, $visible, $company, $branch): RecordResource {
            $v = ($r->user()->can('vehicles.manage') ? CompanyAccess::scope(Vehicle::query(), $r->user()) : EnterpriseMaintenance::assets($r->user(), 'manage'))->where('company_id', $company)->where('branch_id', $branch)->lockForUpdate()->findOrFail($visible?->vehicle_id ?? $d['vehicle_id']);
            if (isset($d['rental_id'])) {
                Rental::where('company_id', $company)->where('branch_id', $branch)->where('vehicle_id', $v->id)->findOrFail($d['rental_id']);
            } $record = $id ? VehicleIncident::lockForUpdate()->findOrFail($id) : new VehicleIncident;
            $wasCritical = $record->sla_tier === 'tier_1_critical';
            $record->fill(collect($d)->except(['mark_unavailable', 'mark_vehicle_unsafe'])->all());
            if ($wasCritical && $record->sla_tier !== 'tier_1_critical' && ! EnterpriseMaintenance::rcaComplete($record)) {
                throw ValidationException::withMessages(['sla_tier' => 'Complete the critical incident RCA before downgrading its tier.']);
            }
            EnterpriseMaintenance::initializeIncident($record);
            if ($record->status === 'closed' && $record->sla_tier === 'tier_1_critical' && ! EnterpriseMaintenance::rcaComplete($record)) {
                throw ValidationException::withMessages(['rca' => 'Complete the five-why RCA before closing a critical incident.']);
            }
            $previous = $record->occurred_at;
            foreach (['triaged_at', 'diagnosed_at', 'parts_issued_at', 'repaired_at'] as $field) {
                if ($record->$field) {
                    if ($record->$field->lt($previous)) {
                        throw ValidationException::withMessages([$field => 'Incident milestones must follow the occurrence and earlier recorded stages.']);
                    }
                    $previous = $record->$field;
                }
            }
            $sla = EnterpriseMaintenance::sla($record);
            if ($record->status !== 'closed' && ! $record->gm_escalated_at && ($sla['breached_stages'] !== [] || $sla['rca_overdue'])) {
                $record->gm_escalated_at = now();
                EnterpriseMaintenance::notify($r->user(), $v, ['general-manager'], 'Maintenance SLA breached', 'Incident on '.$v->registration.' requires executive review.');
            }
            $record->save();
            if ($record->status === 'closed' && $record->work_order_id && WorkOrder::whereKey($record->work_order_id)->where('status', 'completed')->whereNotNull('rts_certificate')->exists() && ! $v->incidents()->where('loto_required', true)->where('status', '!=', 'closed')->exists() && ! $v->rentals()->where('status', 'active')->exists() && in_array($v->status, ['maintenance', 'awaiting_inspection', 'awaiting_repair'], true)) {
                $v->update(['status' => 'available']);
            }
            if ($record->status !== 'closed' && ($d['mark_vehicle_unsafe'] ?? $d['mark_unavailable'] ?? ! $id) && ! in_array($v->status, ['sold', 'decommissioned'], true)) {
                $v->update(['status' => $record->incident_type === 'accident' ? 'accident' : 'awaiting_repair']);
            } RecordAudit::write($r->user(), 'incident.saved', $record);

            return new RecordResource($record->refresh());
        }, 3);
    }

    public function createWorkOrder(Request $r, int $id): RecordResource
    {
        $visible = $this->scope($r, 'manage')->findOrFail($id);

        return DB::transaction(function () use ($r, $visible): RecordResource {
            Vehicle::whereKey($visible->vehicle_id)->lockForUpdate()->firstOrFail();
            $incident = VehicleIncident::lockForUpdate()->findOrFail($visible->id);
            abort_if($incident->work_order_id !== null || $incident->status === 'closed', 409);
            $work = EnterpriseMaintenance::createWork($r->user(), Vehicle::findOrFail($visible->vehicle_id), ['company_id' => $incident->company_id, 'branch_id' => $incident->branch_id, 'vehicle_id' => $incident->vehicle_id, 'created_by' => $r->user()->id, 'title' => 'Incident #'.$incident->id.' '.$incident->incident_type, 'status' => 'open', 'due_at' => now(), 'complaint' => $incident->description, 'estimate_minor' => $incident->estimated_cost_minor, 'incident_id' => $incident->id, 'sla_tier' => $incident->sla_tier]);
            $incident->update(['work_order_id' => $work->id, 'status' => 'repairing']);
            RecordAudit::write($r->user(), 'incident.work_order_created', $incident);

            return new RecordResource($work->refresh()->load(['vehicle', 'movements']));
        }, 3);
    }

    private function scope(Request $r, string $action = 'view'): Builder
    {
        $q = CompanyAccess::scope(VehicleIncident::query(), $r->user());
        if (! $r->user()->can('vehicles.'.$action)) {
            $q->whereIn('vehicle_id', EnterpriseMaintenance::assets($r->user(), $action)->select('id'));
        }

        return $q;
    }

    public function rca(Request $r, int $id): RecordResource
    {
        Gate::authorize('work_orders.change');
        $visible = $this->scope($r, 'manage')->findOrFail($id);
        $rules = [];
        foreach (['why_1', 'why_2', 'why_3', 'why_4', 'why_5', 'corrective_action', 'preventive_action'] as $field) {
            $rules[$field] = ['required', 'string', 'max:10000'];
        }
        $rules['root_cause_summary'] = ['nullable', 'string', 'max:10000'];
        $d = $r->validate($rules);

        return DB::transaction(function () use ($r, $visible, $d): RecordResource {
            Vehicle::whereKey($visible->vehicle_id)->lockForUpdate()->firstOrFail();
            $incident = VehicleIncident::lockForUpdate()->findOrFail($visible->id);
            abort_if($incident->status === 'closed', 409, 'A closed incident cannot be rewritten.');
            $incident->rca = array_merge($d, ['root_cause_summary' => $d['root_cause_summary'] ?? $d['why_5'], 'completed_by' => $r->user()->name, 'completed_by_user_id' => $r->user()->id, 'completed_at' => now()->toISOString()]);
            $incident->save();
            RecordAudit::write($r->user(), 'incident.rca_completed', $incident);

            return new RecordResource($incident);
        }, 3);
    }
}
