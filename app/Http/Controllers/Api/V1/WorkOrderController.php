<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\MoveStock;
use App\Actions\PostJournal;
use App\Actions\RecordAudit;
use App\Http\Controllers\Controller;
use App\Http\Resources\RecordResource;
use App\Models\Expense;
use App\Models\MaintenanceSchedule;
use App\Models\Part;
use App\Models\Reservation;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleIncident;
use App\Models\WorkOrder;
use App\Support\ApprovalRules;
use App\Support\CompanyAccess;
use App\Support\DirectoryQuery;
use App\Support\EnterpriseMaintenance;
use App\Support\WorkshopAccess;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WorkOrderController extends Controller
{
    private function resource(WorkOrder $record): RecordResource
    {
        return new RecordResource($record->refresh()->load(['vehicle', 'movements']));
    }

    public function index(Request $request): AnonymousResourceCollection
    {
        $query = WorkshopAccess::query($request->user())->select('work_orders.*')->selectRaw('labour_cost_minor + parts_cost_minor AS total_cost_minor');

        return RecordResource::collection(DirectoryQuery::apply($request, $query, ['title', 'vehicle:registration'], ['status' => ['open', 'in_progress', 'completed', 'cancelled']], integerFilters: ['vehicle_id'], sortColumns: ['id' => 'id', 'title' => 'title', 'due_at' => 'due_at', 'total_cost_minor' => 'total_cost_minor', 'status' => 'status', 'vehicle_registration' => Vehicle::select('registration')->whereColumn('vehicles.id', 'work_orders.vehicle_id')->limit(1)])->with(['vehicle', 'movements'])->orderByDesc('id')->paginate(25)->withQueryString());
    }

    public function show(Request $request, int $work_order): RecordResource
    {
        $record = WorkshopAccess::query($request->user())->findOrFail($work_order);
        Gate::authorize('view', $record);

        return $this->resource($record);
    }

    public function store(Request $request): RecordResource
    {
        Gate::authorize('work_orders.manage');
        $data = $request->validate(['maintenance_route' => ['sometimes', Rule::in(EnterpriseMaintenance::ROUTES)], 'dealer_name' => ['nullable', 'string', 'max:160'], 'warranty_override_reason' => ['nullable', 'string', 'min:10', 'max:10000'], 'sla_tier' => ['nullable', Rule::in(EnterpriseMaintenance::TIERS)], 'incident_id' => ['nullable', 'integer', 'min:1'], 'out_of_budget' => ['sometimes', 'boolean'], 'company_id' => ['required', 'integer', 'min:1'], 'branch_id' => ['required', 'integer', 'min:1'], 'vehicle_id' => ['required', 'integer', 'min:1'], 'work_order_type' => ['sometimes', 'string', 'max:32'], 'complaint' => ['nullable', 'string', 'max:10000'], 'diagnosis' => ['nullable', 'string', 'max:10000'], 'technician_name' => ['nullable', 'string', 'max:120'], 'estimate_minor' => ['nullable', 'integer', 'between:0,1000000000000'], 'schedule_id' => ['nullable', 'integer', 'min:1'], 'title' => ['required', 'string', 'max:255'], 'due_at' => ['required', 'date'], 'labour_cost_minor' => ['sometimes', 'integer', 'min:0', 'max:1000000000000'], 'notes' => ['sometimes', 'nullable', 'string', 'max:10000']]);
        CompanyAccess::branch($request->user(), $data['company_id'], $data['branch_id']);

        return DB::transaction(function () use ($request, $data): RecordResource {
            $vehicle = CompanyAccess::scope(Vehicle::query(), $request->user())->where('company_id', $data['company_id'])->where('branch_id', $data['branch_id'])->lockForUpdate()->findOrFail($data['vehicle_id']);
            $record = EnterpriseMaintenance::createWork($request->user(), $vehicle, $data);
            RecordAudit::write($request->user(), 'work_order.created', $record);

            return $this->resource($record);
        }, 3);
    }

    public function update(Request $request, int $work_order): RecordResource
    {
        $visible = WorkshopAccess::query($request->user(), 'manage')->findOrFail($work_order);
        $rules = ['complaint' => ['sometimes', 'nullable', 'string', 'max:10000'], 'diagnosis' => ['sometimes', 'nullable', 'string', 'max:10000'], 'technician_name' => ['sometimes', 'nullable', 'string', 'max:120'], 'notes' => ['sometimes', 'nullable', 'string', 'max:10000']];
        if ($request->user()->can('work_orders.manage')) {
            $rules += ['maintenance_route' => ['sometimes', Rule::in(EnterpriseMaintenance::ROUTES)], 'dealer_name' => ['sometimes', 'nullable', 'string', 'max:160'], 'warranty_override_reason' => ['sometimes', 'nullable', 'string', 'min:10', 'max:10000'], 'sla_tier' => ['sometimes', 'nullable', Rule::in(EnterpriseMaintenance::TIERS)], 'out_of_budget' => ['sometimes', 'boolean'], 'assigned_to_user_id' => ['sometimes', 'nullable', 'integer', 'min:1'], 'estimate_minor' => ['sometimes', 'nullable', 'integer', 'between:0,1000000000000']];
        } else {
            $request->validate(['assigned_to_user_id' => ['prohibited'], 'estimate_minor' => ['prohibited']]);
        }
        $data = $request->validate($rules);

        return DB::transaction(function () use ($request, $visible, $data): RecordResource {
            $vehicle = Vehicle::whereKey($visible->vehicle_id)->lockForUpdate()->firstOrFail();
            $record = WorkOrder::lockForUpdate()->findOrFail($visible->id);
            abort_unless(in_array($record->status, ['open', 'in_progress'], true), 409);
            if (isset($data['assigned_to_user_id'])) {
                User::where('is_active', true)->whereHas('companies', fn ($q) => $q->where('companies.id', $record->company_id)->where(fn ($q) => $q->whereNull('company_user.branch_id')->orWhere('company_user.branch_id', $record->branch_id)))->findOrFail($data['assigned_to_user_id']);
            }
            abort_if($record->status !== 'open' && array_intersect(array_keys($data), ['maintenance_route', 'dealer_name', 'warranty_override_reason', 'sla_tier']), 409, 'Maintenance routing can change only before work starts.');
            $record->fill($data);
            $override = $record->isDirty(['maintenance_route', 'dealer_name', 'warranty_override_reason']) ? EnterpriseMaintenance::warranty($request->user(), $vehicle, $record) : false;
            if ($record->maintenance_route === 'external_dealer' && ! trim($record->dealer_name ?? '')) {
                throw ValidationException::withMessages(['dealer_name' => 'Provide the external dealer name.']);
            }
            $record->save();
            if ($record->incident_id && $record->wasChanged('diagnosis') && trim($record->diagnosis ?? '')) {
                VehicleIncident::whereKey($record->incident_id)->whereNull('diagnosed_at')->update(['diagnosed_at' => now()]);
            }
            if ($override) {
                EnterpriseMaintenance::recordOverride($request->user(), $vehicle, $record);
            }
            RecordAudit::write($request->user(), 'work_order.updated', $record);

            return $this->resource($record);
        }, 3);
    }

    public function transition(Request $request, int $work_order, string $action, MoveStock $move, PostJournal $journal): RecordResource
    {
        $data = match ($action) {
            'start' => $request->validate(['loto_verified' => ['required', 'accepted'], 'loto_tag_number' => ['required', 'string', 'max:100'], 'warranty_override_reason' => ['nullable', 'string', 'min:10', 'max:10000'], 'approval_request_id' => ['nullable', 'integer', 'min:1']]), 'consume-parts' => $request->validate(['part_id' => ['required', 'integer', 'min:1'], 'quantity' => ['required', 'integer', 'min:1', 'max:1000000']]),'complete' => $request->validate(['rts_certificate' => ['required', 'array:hydraulic_pressure_test_passed,electrical_load_test_passed,safety_validation_passed,planner_signed_by,manager_signed_by,notes'], 'rts_certificate.hydraulic_pressure_test_passed' => ['required', 'accepted'], 'rts_certificate.electrical_load_test_passed' => ['required', 'accepted'], 'rts_certificate.safety_validation_passed' => ['required', 'accepted'], 'rts_certificate.planner_signed_by' => ['required', 'string', 'max:160'], 'rts_certificate.manager_signed_by' => ['required', 'string', 'max:160'], 'rts_certificate.notes' => ['nullable', 'string', 'max:10000'], 'release_passed' => ['sometimes', 'boolean'], 'release_notes' => ['nullable', 'string', 'max:10000'], 'labour_cost_minor' => ['sometimes', 'integer', 'min:0', 'max:1000000000000'], 'completion_notes' => ['sometimes', 'nullable', 'string', 'max:10000']]),default => []
        };
        if (! $request->user()->can('work_orders.manage')) {
            abort_unless(in_array($action, ['consume-parts', 'complete'], true), 403);
            abort_if($request->has('labour_cost_minor'), 403);
        }
        $visible = WorkshopAccess::query($request->user(), 'manage')->findOrFail($work_order);

        return DB::transaction(function () use ($request, $work_order, $visible, $action, $data, $move, $journal): RecordResource {
            $vehicle = Vehicle::whereKey($visible->vehicle_id)->lockForUpdate()->firstOrFail();
            $record = WorkOrder::lockForUpdate()->findOrFail($work_order);
            Gate::authorize('update', $record);
            abort_if($action !== 'cancel' && in_array($vehicle->status, ['sold', 'decommissioned'], true), 409, 'Retired assets cannot enter maintenance.');
            if ($action === 'start') {
                abort_unless($record->status === 'open', 409);
                abort_if($vehicle->status === 'rented' || Reservation::where('vehicle_id', $vehicle->id)->whereIn('status', ['confirmed', 'pending_payment'])->where('ends_at', '>', now())->exists() || WorkOrder::where('vehicle_id', $vehicle->id)->where('status', 'in_progress')->whereKeyNot($record->id)->exists(), 409, 'Vehicle is rented, reserved, or already in maintenance.');
                $override = EnterpriseMaintenance::warranty($request->user(), $vehicle, $record, $data['warranty_override_reason'] ?? null);
                $record->forceFill(['loto_verified' => true, 'loto_tag_number' => $data['loto_tag_number'], 'loto_verified_by' => $request->user()->name, 'loto_verified_user_id' => $request->user()->id, 'loto_verified_at' => now()]);
                if ($override) {
                    EnterpriseMaintenance::recordOverride($request->user(), $vehicle, $record);
                }
                ApprovalRules::check($request->user(), $record, 'vehicle_repair', 'work_order', (int) ($record->estimate_minor ?? 0), $data['approval_request_id'] ?? null);
                $record->update(['status' => 'in_progress', 'started_at' => now()]);
                $vehicle->update(['status' => 'maintenance']);
                if ($record->incident_id) {
                    VehicleIncident::whereKey($record->incident_id)->whereNull('triaged_at')->update(['triaged_at' => now()]);
                }
            } elseif ($action === 'consume-parts') {
                abort_unless($record->status === 'in_progress', 409);
                $part = CompanyAccess::scope(Part::query(), $request->user())->where('company_id', $record->company_id)->where('branch_id', $record->branch_id)->lockForUpdate()->find($data['part_id']);
                if (! $part) {
                    throw ValidationException::withMessages(['part_id' => 'Select a part in this work order branch.']);
                }
                if (! in_array($part->part_condition, ['brand_new_oem', 'approved_equivalent'], true)) {
                    throw ValidationException::withMessages(['part_id' => 'Used or refurbished parts cannot be consumed.']);
                }
                $movement = $move->handle($request->user(), $part, -(int) $data['quantity'], $part->unit_cost_minor, 'Maintenance consumption', $record->id);
                $cost = $data['quantity'] * $part->unit_cost_minor;
                $record->increment('parts_cost_minor', $cost);
                if ($record->incident_id) {
                    VehicleIncident::whereKey($record->incident_id)->whereNull('parts_issued_at')->update(['parts_issued_at' => now()]);
                }
                $journal->handle($request->user(), $record->company_id, $record->branch_id, 'work_order', $record->id, [['1250', $cost, 0], ['1200', 0, $cost]], 'WO-'.$record->id, 'Parts consumed');
            } elseif ($action === 'complete') {
                abort_unless($record->status === 'in_progress', 409);
                abort_if($vehicle->rentals()->where('status', 'active')->exists(), 409, 'An active rental cannot be released by a work order.');
                $data['rts_certificate'] = array_merge($data['rts_certificate'], ['hydraulic_pressure_test_passed' => true, 'electrical_load_test_passed' => true, 'safety_validation_passed' => true, 'signed_at' => now()->toISOString(), 'recorded_by_user_id' => $request->user()->id]);
                $record->fill($data + ['release_passed' => true]);
                if (! $record->release_passed) {
                    $record->save();
                    RecordAudit::write($request->user(), 'work_order.release_failed', $record);

                    return $this->resource($record);
                }
                $total = $record->labour_cost_minor + $record->parts_cost_minor;
                if ($total > 0) {
                    $expense = Expense::create(['company_id' => $record->company_id, 'branch_id' => $record->branch_id, 'vehicle_id' => $vehicle->id, 'recorded_by' => $request->user()->id, 'category' => 'maintenance', 'description' => $record->title, 'amount_minor' => $total, 'incurred_at' => now()]);
                    $record->expense_id = $expense->id;
                    $journal->handle($request->user(), $record->company_id, $record->branch_id, 'work_order', $record->id, [['5000', $total, 0], ['1250', 0, $record->parts_cost_minor], ['1000', 0, $record->labour_cost_minor]], 'WO-'.$record->id, 'Maintenance completed');
                }$record->fill(['status' => 'completed', 'completed_at' => now()])->save();
                if ($record->incident_id) {
                    $incident = VehicleIncident::lockForUpdate()->findOrFail($record->incident_id);
                    $incident->repaired_at = now();
                    if ($incident->sla_tier !== 'tier_1_critical' || EnterpriseMaintenance::rcaComplete($incident)) {
                        $incident->status = 'closed';
                    }
                    $incident->save();
                }
                $held = $vehicle->incidents()->where('loto_required', true)->where('status', '!=', 'closed')->exists();
                $vehicle->update(['status' => $held ? 'awaiting_inspection' : 'available']);
                if ($record->schedule_id) {
                    $schedule = MaintenanceSchedule::lockForUpdate()->findOrFail($record->schedule_id);
                    $schedule->update(['last_service_odometer' => $vehicle->odometer, 'last_service_at' => now()->toDateString(), 'last_service_hours' => $vehicle->engine_hours]);
                }
            } else {
                abort_unless($record->status === 'open', 409);
                $record->update(['status' => 'cancelled']);
            }
            RecordAudit::write($request->user(), 'work_order.'.str_replace('-', '_', $action), $record);

            return $this->resource($record);
        }, 3);
    }
}
