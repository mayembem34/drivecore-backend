<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\RecordAudit;
use App\Http\Controllers\Controller;
use App\Http\Resources\RecordResource;
use App\Models\MaintenanceSchedule;
use App\Models\WorkOrder;
use App\Support\CompanyAccess;
use App\Support\EnterpriseMaintenance;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class MaintenanceWorkOrderController extends Controller
{
    public function __invoke(Request $r, int $id): RecordResource
    {
        Gate::authorize('work_orders.change');
        $visible = CompanyAccess::record($r->user(), MaintenanceSchedule::class, $id);
        $d = $r->validate(['maintenance_route' => ['sometimes', Rule::in(EnterpriseMaintenance::ROUTES)], 'dealer_name' => ['nullable', 'string', 'max:160'], 'warranty_override_reason' => ['nullable', 'string', 'min:10', 'max:10000']]);

        return DB::transaction(function () use ($r, $visible, $d): RecordResource {
            $vehicle = EnterpriseMaintenance::assets($r->user(), 'manage')->lockForUpdate()->findOrFail($visible->vehicle_id);
            $schedule = MaintenanceSchedule::lockForUpdate()->findOrFail($visible->id);
            abort_unless($schedule->is_active, 409, 'Inactive maintenance schedules cannot generate work orders.');
            abort_if(WorkOrder::where('schedule_id', $schedule->id)->whereIn('status', ['open', 'in_progress'])->exists(), 409, 'A work order already exists for this service cycle.');
            $data = ['schedule_id' => $schedule->id, 'title' => $schedule->service_name, 'work_order_type' => 'preventive', 'due_at' => now(), 'complaint' => $schedule->checklist_notes] + $d;
            if (! $r->user()->can('work_orders.manage')) {
                $data['assigned_to_user_id'] = $r->user()->id;
            }
            $work = EnterpriseMaintenance::createWork($r->user(), $vehicle, $data);
            RecordAudit::write($r->user(), 'maintenance_schedule.work_order_generated', $work, metadata: ['schedule_id' => $schedule->id]);

            return new RecordResource($work->load(['vehicle', 'movements']));
        }, 3);
    }
}
