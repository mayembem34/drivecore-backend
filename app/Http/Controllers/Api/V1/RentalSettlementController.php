<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\PostJournal;
use App\Actions\PriceInvoice;
use App\Actions\RecordAudit;
use App\Http\Controllers\Controller;
use App\Http\Resources\RecordResource;
use App\Models\ApprovalRequest;
use App\Models\Invoice;
use App\Models\Rental;
use App\Models\RentalSettlement;
use App\Models\WorkOrder;
use App\Support\CompanyAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RentalSettlementController extends Controller
{
    public function show(Request $r, int $rental): RecordResource
    {
        $record = CompanyAccess::record($r->user(), Rental::class, $rental);
        abort_unless($r->user()->can('rentals.view') || $r->user()->can('invoices.view') || $r->user()->hasAnyRole(['maintenance-manager', 'operations-manager', 'credit-control-manager', 'general-manager']), 403);

        return new RecordResource(RentalSettlement::where('rental_id', $record->id)->with('approvalRequest.steps')->firstOrFail());
    }

    public function update(Request $r, int $rental): RecordResource
    {
        abort_unless($r->user()->is_platform_admin || $r->user()->hasAnyRole(['maintenance-manager', 'operations-manager']), 403);
        CompanyAccess::record($r->user(), Rental::class, $rental);
        $d = $r->validate(['damage_repair_estimate_minor' => ['sometimes', 'integer', 'between:0,100000000000000'], 'damage_notes' => ['sometimes', 'nullable', 'string', 'max:10000'], 'work_order_id' => ['sometimes', 'nullable', 'integer', 'min:1']]);

        return DB::transaction(function () use ($r, $rental, $d): RecordResource {
            $record = Rental::lockForUpdate()->findOrFail($rental);
            $s = RentalSettlement::where('rental_id', $rental)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($s->status, ['draft', 'rejected'], true), 409, 'Only draft or rejected settlements can change.');
            if (isset($d['work_order_id'])) {
                WorkOrder::where('company_id', $record->company_id)->where('branch_id', $record->branch_id)->where('vehicle_id', $record->vehicle_id)->findOrFail($d['work_order_id']);
            }
            $s->fill($d)->recompute();
            RecordAudit::write($r->user(), 'settlement.updated', $s);

            return new RecordResource($s);
        }, 3);
    }

    public function submit(Request $r, int $rental): RecordResource
    {
        abort_unless($r->user()->can('rentals.manage') || $r->user()->hasAnyRole(['maintenance-manager', 'operations-manager']), 403);
        CompanyAccess::record($r->user(), Rental::class, $rental);

        return DB::transaction(function () use ($r, $rental): RecordResource {
            $record = Rental::lockForUpdate()->findOrFail($rental);
            $s = RentalSettlement::where('rental_id', $rental)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($s->status, ['draft', 'rejected'], true), 409);
            $a = ApprovalRequest::create(['company_id' => $s->company_id, 'branch_id' => $s->branch_id, 'type' => 'refund_writeoff', 'entity_type' => 'rental_settlement', 'entity_id' => $s->id, 'title' => 'Rental #'.$rental.' return settlement', 'requested_value' => (string) $s->total_deductions_minor, 'requester_id' => $r->user()->id, 'reason' => 'Four-department return and deposit reconciliation']);
            $s->update(['status' => 'pending_approval', 'approval_request_id' => $a->id]);
            RecordAudit::write($r->user(), 'settlement.submitted_for_approval', $s);

            return new RecordResource($s->load('approvalRequest.steps'));
        }, 3);
    }

    public function finalize(Request $r, int $rental, PostJournal $journal): RecordResource
    {
        abort_unless($r->user()->can('invoices.manage') || $r->user()->hasRole('finance-manager'), 403);
        CompanyAccess::record($r->user(), Rental::class, $rental);

        return DB::transaction(function () use ($r, $rental, $journal): RecordResource {
            $record = Rental::lockForUpdate()->findOrFail($rental);
            $s = RentalSettlement::where('rental_id', $rental)->lockForUpdate()->firstOrFail();
            abort_unless($s->status === 'approved', 422, 'The complete settlement approval chain must be approved first.');
            $a = ApprovalRequest::findOrFail($s->approval_request_id);
            abort_unless($a->status === 'approved' && $a->entity_type === 'rental_settlement' && $a->entity_id === $s->id && (int) $a->approved_value === $s->total_deductions_minor && ! $a->steps()->where('status', '!=', 'approved')->exists(), 422, 'Settlement approval is invalid.');
            abort_unless($record->status === 'returned' && ($s->security_deposit_minor === 0 || ($record->deposit_status === 'held' && $record->security_deposit_minor === $s->security_deposit_minor)), 409, 'The deposit or rental state changed.');
            $lines = [['2200', $s->security_deposit_minor, 0], ['1100', $s->balance_due_minor, 0], ['4000', 0, $s->total_deductions_minor], ['1000', 0, $s->net_refund_minor]];
            $entry = $journal->handle($r->user(), $s->company_id, $s->branch_id, 'rental_settlement', $s->id, $lines, 'SETTLEMENT-'.$s->id, 'Approved rental return variance and deposit reconciliation');
            $invoice = null;
            if ($s->balance_due_minor > 0) {
                $invoice = new Invoice(['company_id' => $s->company_id, 'branch_id' => $s->branch_id, 'customer_id' => $record->reservation->customer_id, 'created_by' => $r->user()->id, 'invoice_number' => 'SET-'.Str::ulid(), 'status' => 'issued', 'issued_at' => now(), 'due_at' => now()->addDays(14), 'notes' => 'Final settlement #'.$s->id.' for rental #'.$rental.'; revenue posted by settlement journal #'.$entry->id]);
                (new PriceInvoice)->handle($invoice, [['description' => 'Final settlement balance for rental #'.$rental, 'quantity' => 1, 'unit_price_minor' => $s->balance_due_minor]], 0, 0);
            }
            $record->update(['deposit_status' => $s->net_refund_minor > 0 ? 'refunded' : ($s->security_deposit_minor > 0 ? 'retained' : $record->deposit_status)]);
            $s->update(['status' => 'finalized', 'gl_journal_entry_id' => $entry->id, 'final_invoice_id' => $invoice?->id, 'finalized_by' => $r->user()->id, 'finalized_at' => now()]);
            $a->update(['applied_at' => now()]);
            RecordAudit::write($r->user(), 'settlement.finalized', $s);

            return new RecordResource($s);
        }, 3);
    }
}
