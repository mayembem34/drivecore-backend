<?php

namespace App\Actions;

use App\Models\Company;
use App\Models\Invoice;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Support\Str;

final class PrepareReservationInvoice
{
    public function handle(Reservation $reservation, User $user, int $subtotal, float $discount = 0, ?float $vat = null, ?int $allocatedTotal = null, array $auditMetadata = []): Invoice
    {
        $invoice = new Invoice(['reservation_id' => $reservation->id, 'company_id' => $reservation->company_id, 'branch_id' => $reservation->branch_id, 'customer_id' => $reservation->customer_id, 'created_by' => $user->id, 'invoice_number' => 'INV-'.Str::ulid(), 'status' => 'draft', 'due_at' => now()]);
        (new PriceInvoice)->handle($invoice, [['description' => 'Upfront rental charge', 'quantity' => 1, 'unit_price_minor' => $subtotal]], $discount, $vat ?? Company::findOrFail($reservation->company_id)->vat_rate_pct);
        if ($allocatedTotal !== null && $allocatedTotal !== $invoice->total_minor) {
            $invoice->update(['vat_minor' => $invoice->vat_minor + $allocatedTotal - $invoice->total_minor, 'total_minor' => $allocatedTotal]);
        }
        $reservation->update(['reservation_value_minor' => $invoice->total_minor]);
        RecordAudit::write($user, 'invoice.created', $invoice, metadata: $auditMetadata);

        return $invoice;
    }
}
