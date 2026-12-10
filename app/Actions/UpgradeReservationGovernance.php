<?php

namespace App\Actions;

use App\Models\Company;
use App\Models\Quotation;
use App\Models\RateCard;
use App\Models\Reservation;
use App\Models\User;
use App\Support\RatePricing;
use Illuminate\Support\Facades\DB;

final class UpgradeReservationGovernance
{
    public function handle(): void
    {
        Reservation::whereIn('status', ['confirmed', 'pending_payment'])->orderBy('id')->eachById(function (Reservation $visible): void {
            DB::transaction(function () use ($visible): void {
                $reservation = Reservation::lockForUpdate()->findOrFail($visible->id);
                if ($reservation->upfrontInvoice()->exists() || $reservation->reservation_value_minor > 0) {
                    return;
                }
                $rental = $reservation->rental;
                $link = DB::table('quotation_vehicles')->where('reservation_id', $reservation->id)->first();
                $quote = $link ? Quotation::findOrFail($link->quotation_id) : null;
                $card = ($rental?->rate_card_id ?? $quote?->rate_card_id) ? RateCard::find($rental?->rate_card_id ?? $quote?->rate_card_id) : null;
                $snapshot = $rental?->rate_card_snapshot ?? $card?->only($card->getFillable());
                $days = max(1, (int) ceil($reservation->starts_at->diffInSeconds($reservation->ends_at) / 86400));
                $subtotal = $link ? (int) $link->line_subtotal_minor : ($snapshot ? RatePricing::total($snapshot, $days) : (int) $reservation->vehicle->daily_rate_minor * $days);
                $discount = $quote?->discount_pct ?? 0;
                $vat = $quote?->vat_rate_pct ?? Company::findOrFail($reservation->company_id)->vat_rate_pct;
                $net = $subtotal - (int) round($subtotal * $discount / 100);
                $value = $net + (int) round($net * $vat / 100);
                $retailDraft = $reservation->customer->payment_terms_days === 0 && (! $rental || $rental->status === 'draft');
                $reservation->update(['rate_card_id' => $card?->id, 'rate_card_snapshot' => $snapshot, 'reservation_value_minor' => $value, 'required_deposit_minor' => (int) ($snapshot['security_deposit_minor'] ?? 0), 'status' => $retailDraft ? 'pending_payment' : $reservation->status]);
                if ($retailDraft) {
                    $actor = User::withTrashed()->findOrFail($reservation->created_by);
                    (new PrepareReservationInvoice)->handle($reservation, $actor, $subtotal, $discount, $vat, auditMetadata: ['source' => 'm17_booking_upgrade']);
                }
            }, 3);
        });
    }
}
