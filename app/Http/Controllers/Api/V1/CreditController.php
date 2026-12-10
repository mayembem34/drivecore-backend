<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\RecordAudit;
use App\Http\Controllers\Controller;
use App\Http\Resources\RecordResource;
use App\Models\ApprovalRequest;
use App\Models\ApprovalThreshold;
use App\Models\CollectionNote;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Refund;
use App\Support\ApprovalRules;
use App\Support\CompanyAccess;
use App\Support\DirectoryQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CreditController extends Controller
{
    public function update(Request $r, int $id): RecordResource|JsonResponse
    {
        abort_if($r->hasAny(['credit_limit_minor', 'payment_terms_days']) && ! $r->user()->can('invoices.manage') && ! ApprovalThreshold::where('company_id', CompanyAccess::record($r->user(), Customer::class, $id)->company_id)->where('type', 'credit_limit')->where('is_active', true)->exists(), 403, 'Credit terms require a configured approval policy.');
        $d = $r->validate(['approval_request_id' => ['nullable', 'integer', 'min:1'], 'credit_limit_minor' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000000000000'], 'payment_terms_days' => ['sometimes', 'integer', 'between:0,3650'], 'is_on_credit_hold' => ['sometimes', 'boolean'], 'credit_hold_reason' => ['nullable', 'required_if:is_on_credit_hold,true', 'string', 'max:255']]);
        CompanyAccess::record($r->user(), Customer::class, $id);

        return DB::transaction(function () use ($r, $id, $d): RecordResource|JsonResponse {
            $c = Customer::lockForUpdate()->findOrFail($id);
            $value = array_key_exists('credit_limit_minor', $d) ? (int) $d['credit_limit_minor'] : (int) $c->credit_limit_minor;
            $hasChange = (array_key_exists('credit_limit_minor', $d) && $d['credit_limit_minor'] !== $c->credit_limit_minor) || (isset($d['payment_terms_days']) && $d['payment_terms_days'] !== $c->payment_terms_days);
            if ($hasChange && ! isset($d['approval_request_id']) && ApprovalRules::needed($c->company_id, 'credit_limit', $value)) {
                abort_if(ApprovalRequest::where('company_id', $c->company_id)->where('entity_type', 'customer')->where('entity_id', $id)->where('type', 'credit_limit')->where('status', 'pending')->exists(), 409, 'A credit change is already awaiting approval.');
                $holds = collect($d)->only(['is_on_credit_hold', 'credit_hold_reason'])->all();
                if ($holds !== []) {
                    $c->update($holds);
                    RecordAudit::write($r->user(), 'customer.credit_updated', $c);
                }
                $change = collect($d)->only(['credit_limit_minor', 'payment_terms_days'])->all();
                $approval = new ApprovalRequest(['company_id' => $c->company_id, 'branch_id' => $c->branch_id, 'type' => 'credit_limit', 'entity_type' => 'customer', 'entity_id' => $id, 'title' => 'Customer credit terms', 'requester_id' => $r->user()->id, 'previous_value' => (string) $c->credit_limit_minor, 'requested_value' => (string) $value, 'reason' => 'Credit terms approval']);
                $approval->policy_context = ['credit_change' => $change];
                $approval->save();
                RecordAudit::write($r->user(), 'approval.requested', $approval);

                return response()->json(['data' => (new RecordResource($c))->resolve($r), 'approval_request' => (new RecordResource($approval))->resolve($r)], 202);
            }
            if (isset($d['payment_terms_days']) && $d['payment_terms_days'] !== $c->payment_terms_days && isset($d['approval_request_id']) && ApprovalRules::needed($c->company_id, 'credit_limit', $value)) {
                $captured = ApprovalRequest::find($d['approval_request_id'])?->policy_context;
                abort_unless(($captured['credit_change']['payment_terms_days'] ?? null) === $d['payment_terms_days'], 409, 'Payment terms must match the captured credit proposal.');
            }
            if (isset($d['credit_limit_minor']) || ($hasChange && isset($d['payment_terms_days']))) {
                ApprovalRules::check($r->user(), $c, 'credit_limit', 'customer', $value, $d['approval_request_id'] ?? null);
            }
            $c->update(collect($d)->except('approval_request_id')->all());
            RecordAudit::write($r->user(), 'customer.credit_updated', $c);

            return new RecordResource($c);
        }, 3);
    }

    public function notes(Request $r): AnonymousResourceCollection
    {
        return RecordResource::collection(DirectoryQuery::apply($r, CompanyAccess::scope(CollectionNote::query(), $r->user()), ['notes'], ['note_type' => ['reminder', 'promise_to_pay', 'dispute', 'escalation', 'general'], 'status' => ['open', 'kept', 'broken', 'resolved']], integerFilters: ['customer_id'])->orderByDesc('id')->paginate(25)->withQueryString());
    }

    public function saveNote(Request $r, ?int $id = null): RecordResource
    {
        $d = $r->validate(['customer_id' => [$id ? 'sometimes' : 'required', 'integer', 'min:1'], 'note_type' => [$id ? 'sometimes' : 'required', Rule::in(['reminder', 'promise_to_pay', 'dispute', 'escalation', 'general'])], 'promised_amount_minor' => ['nullable', 'required_if:note_type,promise_to_pay', 'integer', 'min:1'], 'promised_date' => ['nullable', 'required_if:note_type,promise_to_pay', 'date'], 'status' => ['sometimes', Rule::in(['open', 'kept', 'broken', 'resolved'])], 'notes' => [$id ? 'sometimes' : 'required', 'string', 'max:10000']]);
        $note = $id ? CompanyAccess::record($r->user(), CollectionNote::class, $id) : null;
        $c = CompanyAccess::record($r->user(), Customer::class, $note?->customer_id ?? $d['customer_id']);
        $record = $note ?? new CollectionNote(['company_id' => $c->company_id, 'branch_id' => $c->branch_id, 'created_by' => $r->user()->id]);
        $record->fill($d)->save();
        RecordAudit::write($r->user(), 'collection_note.saved', $record);

        return new RecordResource($record->refresh());
    }

    public function statement(Request $r, int $id): JsonResponse
    {
        $c = CompanyAccess::record($r->user(), Customer::class, $id);
        $invoices = CompanyAccess::scope(Invoice::query(), $r->user())->where('customer_id', $id)->where('status', 'issued')->get();
        $ids = $invoices->pluck('id');
        $rows = [];
        foreach ($invoices as $i) {
            $rows[] = ['type' => 'invoice', 'id' => $i->id, 'date' => $i->issued_at ?? $i->created_at, 'reference' => $i->invoice_number, 'amount_minor' => $i->total_minor, 'debit_minor' => $i->total_minor, 'credit_minor' => 0];
        }
        foreach (Payment::whereIn('invoice_id', $ids)->get() as $v) {
            $rows[] = ['type' => 'payment', 'id' => $v->id, 'date' => $v->paid_at, 'reference' => $v->reference, 'amount_minor' => $v->amount_minor, 'debit_minor' => 0, 'credit_minor' => $v->amount_minor];
        }
        foreach (Refund::whereIn('invoice_id', $ids)->get() as $v) {
            $rows[] = ['type' => 'refund', 'id' => $v->id, 'date' => $v->refunded_at, 'reference' => $v->reason, 'amount_minor' => $v->amount_minor, 'debit_minor' => 0, 'credit_minor' => 0];
        }
        if (class_exists(CreditNote::class)) {
            foreach (CreditNote::whereIn('invoice_id', $ids)->where('status', 'posted')->get() as $v) {
                $rows[] = ['type' => 'credit_note', 'id' => $v->id, 'date' => $v->posted_at, 'reference' => $v->credit_note_number, 'amount_minor' => $v->total_minor, 'debit_minor' => 0, 'credit_minor' => $v->total_minor];
            }
        }
        $balance = 0;
        $rows = collect($rows)->sortBy([['date', 'asc'], ['type', 'asc'], ['id', 'asc']])->values()->map(function (array $row) use (&$balance): array {
            $balance += $row['debit_minor'] - $row['credit_minor'];

            return $row + ['balance_minor' => $balance];
        })->all();

        return response()->json(['data' => ['customer_id' => $id, 'customer_name' => $c->name, 'rows' => $rows, 'closing_balance_minor' => $balance, 'outstanding_minor' => max(0, $balance)]]);
    }
}
