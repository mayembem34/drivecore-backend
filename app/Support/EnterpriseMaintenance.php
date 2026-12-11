<?php

namespace App\Support;

use App\Actions\RecordAudit;
use App\Models\Company;
use App\Models\MaintenanceSchedule;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\Vehicle;
use App\Models\VehicleIncident;
use App\Models\WorkOrder;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

final class EnterpriseMaintenance
{
    public const TIERS = ['tier_1_critical', 'tier_2_major', 'tier_3_moderate', 'tier_4_minor'];

    public const PM_TIERS = ['daily', 'weekly_50h', 'monthly_250h', 'quarterly_1000h'];

    public const ROUTES = ['internal_workshop', 'external_dealer'];

    public const CHECKS = ['engine_oil_ok', 'coolant_ok', 'hydraulic_sight_glass_ok', 'hose_leaks_none', 'battery_24v_ok', 'lights_warnings_ok', 'brakes_ok', 'tyres_tracks_ok', 'safety_gear_ok'];

    public const CRITICAL = ['brakes_ok', 'hose_leaks_none', 'battery_24v_ok', 'tyres_tracks_ok', 'safety_gear_ok'];

    public static function assets(User $user, string $action = 'view', bool $daily = false): Builder
    {
        $query = CompanyAccess::scope(Vehicle::query(), $user);
        if ($user->is_platform_admin || $user->can('work_orders.'.$action) || ($daily && ($user->can('rentals.view') || $user->can('rentals.manage') || $user->can('inspections.manage')))) {
            return $query;
        }
        if ($daily && $user->hasRole('driver')) {
            return $query->whereIn('id', OperationalAccess::rentals($user)->where('driver_user_id', $user->id)->whereIn('status', ['draft', 'active'])->select('vehicle_id'));
        }

        return $query->whereIn('id', WorkshopAccess::query($user, $action)->select('vehicle_id'));
    }

    public static function notify(User $actor, Vehicle $vehicle, array $roles, string $title, string $body): void
    {
        $users = User::role($roles)->where('is_active', true)->whereHas('companies', fn ($q) => $q->where('companies.id', $vehicle->company_id)->where(fn ($scope) => $scope->whereNull('company_user.branch_id')->orWhere('company_user.branch_id', $vehicle->branch_id)))->get();
        foreach ($users as $user) {
            UserNotification::create(['company_id' => $vehicle->company_id, 'branch_id' => $vehicle->branch_id, 'user_id' => $user->id, 'severity' => 'warning', 'title' => $title, 'body' => $body, 'href' => '/vehicles/'.$vehicle->id]);
        }
    }

    public static function warranty(User $actor, Vehicle $vehicle, WorkOrder $work, ?string $reason = null): bool
    {
        if ($vehicle->maintenance_responsibility !== 'external_dealer' || ! $vehicle->warranty_ends_at || $vehicle->warranty_ends_at->lt(today()) || $work->maintenance_route !== 'internal_workshop') {
            return false;
        }
        $reason = trim($reason ?? $work->warranty_override_reason ?? '');
        if (! ($actor->is_platform_admin || $actor->hasAnyRole(['maintenance-manager', 'system-administrator'])) || mb_strlen($reason) < 10) {
            throw ValidationException::withMessages(['warranty_override_reason' => 'An authorized maintenance manager or system administrator must supply a warranty override reason of at least 10 characters.']);
        }
        $changed = $work->warranty_override_user_id !== $actor->id || $work->warranty_override_reason !== $reason;
        $work->forceFill(['warranty_override_reason' => $reason, 'warranty_override_by' => $actor->name, 'warranty_override_user_id' => $actor->id, 'requires_ratification' => true]);

        return $changed;
    }

    public static function recordOverride(User $actor, Vehicle $vehicle, WorkOrder $work): void
    {
        RecordAudit::write($actor, 'work_order.warranty_overridden', $work, metadata: ['reason' => $work->warranty_override_reason]);
        self::notify($actor, $vehicle, ['general-manager', 'coo'], 'Warranty override requires ratification', 'Internal workshop override for '.$vehicle->registration.' (work order #'.$work->id.').');
    }

    public static function createWork(User $actor, Vehicle $vehicle, array $data): WorkOrder
    {
        abort_if(in_array($vehicle->status, ['sold', 'decommissioned'], true), 409, 'Retired assets cannot enter maintenance.');
        if (isset($data['schedule_id'])) {
            MaintenanceSchedule::where('company_id', $vehicle->company_id)->where('vehicle_id', $vehicle->id)->lockForUpdate()->findOrFail($data['schedule_id']);
            abort_if(WorkOrder::where('schedule_id', $data['schedule_id'])->whereIn('status', ['open', 'in_progress'])->exists(), 409, 'A work order already exists for this service cycle.');
        }
        if (isset($data['incident_id'])) {
            $incident = VehicleIncident::where('company_id', $vehicle->company_id)->where('vehicle_id', $vehicle->id)->lockForUpdate()->findOrFail($data['incident_id']);
            abort_if($incident->work_order_id !== null || $incident->status === 'closed', 409, 'The incident is already assigned or closed.');
        }
        $work = new WorkOrder(['company_id' => $vehicle->company_id, 'branch_id' => $vehicle->branch_id, 'vehicle_id' => $vehicle->id, 'created_by' => $actor->id, 'status' => 'open'] + $data);
        $work->maintenance_route ??= $vehicle->maintenance_responsibility;
        $work->dealer_name ??= $vehicle->dealer_name;
        if ($work->maintenance_route === 'external_dealer' && ! trim($work->dealer_name ?? '')) {
            throw ValidationException::withMessages(['dealer_name' => 'Provide the external dealer name.']);
        }
        $override = self::warranty($actor, $vehicle, $work);
        $work->save();
        if (isset($incident)) {
            $incident->update(['work_order_id' => $work->id, 'status' => 'repairing', 'triaged_at' => $incident->triaged_at ?? now()]);
        }
        if ($override) {
            self::recordOverride($actor, $vehicle, $work);
        }

        return $work;
    }

    public static function initializeIncident(VehicleIncident $incident): void
    {
        $incident->sla_tier ??= match ($incident->severity) {
            'total_loss' => 'tier_1_critical', 'major' => 'tier_2_major', 'moderate' => 'tier_3_moderate', default => 'tier_4_minor',
        };
        if ($incident->sla_tier === 'tier_1_critical') {
            $hours = Company::findOrFail($incident->company_id)->operational_targets['root_cause_analysis_hours'] ?? 48;
            if (! $incident->rca_due_at || $incident->isDirty(['occurred_at', 'sla_tier'])) {
                $incident->rca_due_at = CarbonImmutable::parse($incident->occurred_at)->addSeconds((int) round($hours * 3600));
            }
            $incident->loto_required = true;
        } else {
            $incident->rca_due_at = null;
        }
    }

    public static function rcaComplete(VehicleIncident $incident): bool
    {
        foreach (['why_1', 'why_2', 'why_3', 'why_4', 'why_5', 'root_cause_summary', 'corrective_action', 'preventive_action', 'completed_by', 'completed_at'] as $field) {
            if (! trim((string) ($incident->rca[$field] ?? ''))) {
                return false;
            }
        }

        return true;
    }

    public static function sla(VehicleIncident $incident): array
    {
        $targets = $incident->company->operational_targets ?? [];
        $tier = array_search($incident->sla_tier, self::TIERS, true);
        $result = ['breached_stages' => []];
        $base = CarbonImmutable::parse($incident->occurred_at);
        foreach (['triage' => 'triaged_at', 'diagnostic' => 'diagnosed_at', 'parts' => 'parts_issued_at', 'repair' => 'repaired_at'] as $stage => $field) {
            $minutes = $tier === false ? null : ($targets['tier_'.($tier + 1).'_'.$stage.'_minutes'] ?? null);
            $due = $minutes !== null ? $base->addMinutes($minutes) : null;
            $result[$stage.'_due_at'] = $due?->toISOString();
            if ($due && ($incident->$field ?? now())->gt($due)) {
                $result['breached_stages'][] = $stage;
            }
        }
        $result['rca_overdue'] = $incident->sla_tier === 'tier_1_critical' && $incident->rca_due_at?->isPast() && ! self::rcaComplete($incident);

        return $result;
    }
}
