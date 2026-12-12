<?php

namespace App\Actions;

use App\Models\Company;
use App\Models\Rental;
use App\Models\RentalSettlement;
use App\Models\User;
use App\Models\VehicleInspection;
use App\Support\EnterpriseMaintenance;
use App\Support\LeaseExecution;
use Illuminate\Validation\ValidationException;

final class CreateRentalSettlement
{
    public function handle(User $actor, Rental $rental): RentalSettlement
    {
        $out = VehicleInspection::where('rental_id', $rental->id)->where('type', 'handover')->first();
        $back = VehicleInspection::where('rental_id', $rental->id)->where('type', 'return')->firstOrFail();
        $card = $rental->settlement_rate_snapshot ?? array_replace(Company::findOrFail($rental->company_id)->return_settlement_defaults ?? [], $rental->rate_card_snapshot ?? []);
        $days = max(1, (int) ceil($rental->reservation->starts_at->diffInSeconds($rental->reservation->ends_at) / 86400));
        $km = max(0, $rental->return_odometer - $rental->handover_odometer);
        $hours = max(0, (float) $rental->return_engine_hours - (float) $rental->handover_engine_hours);
        $allowedKm = isset($card['daily_km_limit']) ? $days * $card['daily_km_limit'] : $km;
        $allowedHours = isset($card['daily_hours_limit']) ? $days * $card['daily_hours_limit'] : $hours;
        $excessKm = max(0, $km - $allowedKm);
        $excessHours = round(max(0, $hours - $allowedHours), 1);
        $fuel = ($card['fuel_policy'] ?? 'same_to_same') === 'prepaid' ? 0 : max(0, ($out?->fuel_level_pct ?? $back->fuel_level_pct) - $back->fuel_level_pct);
        $late = max(0, (int) ceil($rental->reservation->ends_at->diffInSeconds($rental->returned_at, false) / 3600));
        $s = new RentalSettlement(['company_id' => $rental->company_id, 'branch_id' => $rental->branch_id, 'rental_id' => $rental->id, 'status' => 'draft', 'handover_odometer' => $rental->handover_odometer ?? 0, 'return_odometer' => $rental->return_odometer, 'actual_km' => $km, 'allowed_km' => min(4294967295, $allowedKm), 'excess_km' => $excessKm, 'handover_engine_hours' => $rental->handover_engine_hours ?? 0, 'return_engine_hours' => $rental->return_engine_hours ?? 0, 'actual_hours' => $hours, 'allowed_hours' => min(999999999.9, $allowedHours), 'excess_hours' => $excessHours, 'handover_fuel_pct' => $out?->fuel_level_pct ?? $back->fuel_level_pct, 'return_fuel_pct' => $back->fuel_level_pct, 'fuel_shortage_pct' => $fuel, 'excess_km_rate_minor' => $card['excess_km_rate_minor'] ?? 0, 'excess_hours_rate_minor' => $card['excess_hours_rate_minor'] ?? 0, 'fuel_shortage_pct_rate_minor' => $card['fuel_shortage_pct_rate_minor'] ?? 0, 'late_hours' => $late, 'late_return_hourly_minor' => $card['late_return_hourly_minor'] ?? 0, 'damage_repair_estimate_minor' => 0, 'security_deposit_minor' => $rental->deposit_status === 'held' ? $rental->security_deposit_minor : 0]);
        $s->excess_km_fee_minor = $this->fee($excessKm, $s->excess_km_rate_minor);
        $s->excess_hours_fee_minor = $this->fee($excessHours, $s->excess_hours_rate_minor);
        $s->fuel_shortage_fee_minor = $this->fee($fuel, $s->fuel_shortage_pct_rate_minor);
        $s->late_return_fee_minor = $this->fee($late, $s->late_return_hourly_minor);
        $s->recompute();
        if ($rental->vehicle->status !== 'available' || collect(LeaseExecution::CHECKS)->contains(fn ($check) => $back->$check === false)) {
            EnterpriseMaintenance::notify($actor, $rental->vehicle, ['maintenance-manager'], 'Return damage assessment required', 'Assess damage and repair estimate for rental #'.$rental->id.'.');
        }
        RecordAudit::write($actor, 'settlement.created', $s);

        return $s;
    }

    private function fee(int|float $quantity, int $rate): int
    {
        $fee = round($quantity * $rate);
        if ($fee > 100000000000000) {
            throw ValidationException::withMessages(['settlement' => 'Settlement amount exceeds the supported limit.']);
        }

        return (int) $fee;
    }
}
