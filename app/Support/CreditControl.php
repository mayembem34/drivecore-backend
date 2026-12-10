<?php

namespace App\Support;

use App\Http\Controllers\Api\V1\InvoiceController;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Reservation;

final class CreditControl
{
    public static function outstanding(Customer $customer): int
    {
        return max(0, (int) Invoice::where('customer_id', $customer->id)->selectRaw('COALESCE(SUM('.InvoiceController::OPEN.'),0) AS aggregate')->value('aggregate'));
    }

    public static function assertCanBook(int $customerId, int $value = 0, ?int $reservationId = null): Customer
    {
        $customer = Customer::lockForUpdate()->findOrFail($customerId);
        abort_if($customer->kyc_status !== 'cleared' || $customer->is_on_credit_hold, 409, 'Customer requires KYC clearance and release from credit hold.');
        if ($customer->payment_terms_days > 0) {
            $commitments = Reservation::where('customer_id', $customerId)->whereIn('status', ['confirmed', 'pending_payment']);
            if ($reservationId) {
                $commitments->whereKeyNot($reservationId);
            }
            $commitments->whereDoesntHave('upfrontInvoice', fn ($q) => $q->where('status', 'issued'))->whereDoesntHave('rental.invoice', fn ($q) => $q->where('status', 'issued'));
            $billed = $reservationId && Invoice::where('reservation_id', $reservationId)->where('status', 'issued')->exists();
            abort_if(self::outstanding($customer) + (int) $commitments->sum('reservation_value_minor') + ($billed ? 0 : $value) > (int) $customer->credit_limit_minor, 409, 'Customer exceeds the available credit limit.');
        }

        return $customer;
    }

    public static function assertPaid(Reservation $reservation): void
    {
        $invoice = $reservation->upfrontInvoice()->lockForUpdate()->first();
        $rental = $reservation->rental()->lockForUpdate()->first();
        abort_unless($invoice && $invoice->status === 'issued' && $invoice->total_minor === $reservation->reservation_value_minor && $invoice->balances()['outstanding_minor'] === 0 && $invoice->balances()['net_paid_minor'] >= $invoice->total_minor, 409, 'The issued upfront invoice must be fully paid.');
        abort_if($reservation->required_deposit_minor > 0 && (! $rental || $rental->deposit_status !== 'held' || $rental->security_deposit_minor < $reservation->required_deposit_minor), 409, 'The required security deposit must be held.');
    }
}
