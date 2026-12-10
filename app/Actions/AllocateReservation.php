<?php

namespace App\Actions;

use App\Models\Company;
use App\Models\Customer;
use App\Models\Reservation;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\CompanyAccess;
use App\Support\CreditControl;
use App\Support\FleetReadiness;
use App\Support\RatePricing;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AllocateReservation
{
    public function handle(User $user, array $data): Reservation
    {
        $data['starts_at'] = CarbonImmutable::parse($data['starts_at'])->utc();
        $data['ends_at'] = CarbonImmutable::parse($data['ends_at'])->utc();

        return DB::transaction(function () use ($user, $data): Reservation {
            CompanyAccess::branch($user, $data['company_id'], $data['branch_id']);
            $vehicle = CompanyAccess::scope(Vehicle::query(), $user)->where('company_id', $data['company_id'])->where('branch_id', $data['branch_id'])->lockForUpdate()->findOrFail($data['vehicle_id']);
            CompanyAccess::scope(Customer::query(), $user)->where('company_id', $data['company_id'])->where('branch_id', $data['branch_id'])->findOrFail($data['customer_id']);
            FleetReadiness::assertAvailable($vehicle);
            $days = max(1, (int) ceil($data['starts_at']->diffInSeconds($data['ends_at']) / 86400));
            abort_if($days > 3650, 422, 'Reservations cannot exceed 3650 days.');
            $card = isset($data['rate_card_id']) ? RatePricing::card($user, $data['rate_card_id'], $data['company_id'], $data['branch_id'], $data['customer_id']) : null;
            abort_if($card && $card->vehicle_category !== null && $card->vehicle_category !== $vehicle->category, 422, 'The rate card does not apply to this vehicle category.');
            $subtotal = $card ? RatePricing::total($card, $days) : $vehicle->daily_rate_minor * $days;
            $vat = Company::findOrFail($data['company_id'])->vat_rate_pct;
            $value = $subtotal + (int) round($subtotal * $vat / 100);
            $customer = CreditControl::assertCanBook($data['customer_id'], $value);
            $overlap = Reservation::where('vehicle_id', $vehicle->id)->whereIn('status', ['confirmed', 'pending_payment'])->where('starts_at', '<', $data['ends_at'])->where('ends_at', '>', $data['starts_at'])->exists();
            if ($overlap) {
                throw ValidationException::withMessages(['vehicle_id' => 'Vehicle is already reserved for this period.']);
            }
            $reservation = Reservation::create([...$data, 'created_by' => $user->id, 'status' => $customer->payment_terms_days === 0 ? 'pending_payment' : 'confirmed', 'reservation_value_minor' => $value, 'required_deposit_minor' => $card?->security_deposit_minor ?? 0, 'rate_card_snapshot' => $card?->only($card->getFillable())]);
            if ($reservation->status === 'pending_payment') {
                (new PrepareReservationInvoice)->handle($reservation, $user, $subtotal, vat: $vat);
            }
            RecordAudit::write($user, 'reservation.created', $reservation);

            return $reservation;
        }, 3);
    }
}
