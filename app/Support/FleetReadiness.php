<?php

namespace App\Support;

use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

final class FleetReadiness
{
    public static function expired(Vehicle $vehicle): bool
    {
        foreach (['insurance_expires_at', 'roadworthy_expires_at', 'licence_expires_at'] as $field) {
            if ($vehicle->$field && CarbonImmutable::parse($vehicle->$field)->startOfDay()->lt(today())) {
                return true;
            }
        }

        return false;
    }

    public static function assertAvailable(Vehicle $vehicle): void
    {
        abort_unless($vehicle->status === 'available' && ! self::expired($vehicle) && ! $vehicle->incidents()->where('loto_required', true)->where('status', '!=', 'closed')->exists(), 409, 'Vehicle is physically unavailable or has expired compliance.');
    }

    public static function query(Builder $query): Builder
    {
        return $query->withExists(['incidents as has_safety_hold' => fn ($q) => $q->where('loto_required', true)->where('status', '!=', 'closed'), 'rentals as has_active_rental' => fn ($q) => $q->where('status', 'active')])->withMin(['reservations as next_reservation_starts_at' => fn ($q) => $q->whereIn('status', ['confirmed', 'pending_payment'])->where('ends_at', '>', now())], 'starts_at');
    }

    public static function fields(Vehicle $vehicle): array
    {
        if (! array_key_exists('has_active_rental', $vehicle->getAttributes()) || ! array_key_exists('has_safety_hold', $vehicle->getAttributes())) {
            $vehicle->loadExists(['incidents as has_safety_hold' => fn ($q) => $q->where('loto_required', true)->where('status', '!=', 'closed'), 'rentals as has_active_rental' => fn ($q) => $q->where('status', 'active')]);
            $vehicle->loadMin(['reservations as next_reservation_starts_at' => fn ($q) => $q->whereIn('status', ['confirmed', 'pending_payment'])->where('ends_at', '>', now())], 'starts_at');
        }
        $expired = self::expired($vehicle);
        $next = $vehicle->next_reservation_starts_at ? CarbonImmutable::parse($vehicle->next_reservation_starts_at) : null;
        $readiness = match (true) {
            in_array($vehicle->status, ['sold', 'decommissioned'], true) => 'retired',
            $vehicle->has_safety_hold || in_array($vehicle->status, ['maintenance', 'damaged', 'accident', 'awaiting_inspection', 'awaiting_repair'], true) => 'maintenance',
            $vehicle->status === 'rented' || $vehicle->has_active_rental => 'on_rental',
            $expired => 'expired_compliance',
            $vehicle->status === 'reserved' || ($next && $next->lte(now()->addDay())) => 'reserved',
            default => 'available',
        };

        return ['operational_readiness' => $readiness, 'has_expired_compliance' => $expired, 'next_reservation_starts_at' => $next?->toISOString()];
    }
}
