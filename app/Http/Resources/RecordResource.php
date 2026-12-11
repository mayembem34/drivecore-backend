<?php

namespace App\Http\Resources;

use App\Actions\RecordInspection;
use App\Http\Controllers\Api\V1\KycClearanceController;
use App\Models\ApprovalRequest;
use App\Models\Customer;
use App\Models\DailyInspection;
use App\Models\FixedAsset;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\MaintenanceSchedule;
use App\Models\Part;
use App\Models\PurchaseOrder;
use App\Models\Quotation;
use App\Models\Rental;
use App\Models\RentalSettlement;
use App\Models\Reservation;
use App\Models\StockMovement;
use App\Models\Vehicle;
use App\Models\VehicleComponent;
use App\Models\VehicleIncident;
use App\Models\WorkOrder;
use App\Models\YardPreservation;
use App\Support\EnterpriseMaintenance;
use App\Support\FleetReadiness;
use App\Support\RollupQuery;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RecordResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $data = $this->resource->only(array_diff(array_merge(['id', 'created_at', 'updated_at'], $this->resource->getFillable()), ['disk', 'path']));
        if ($this->resource instanceof ApprovalRequest) {
            $data['discount_policy'] = $this->resource->discount_policy;
            $data['steps'] = $this->resource->steps->toArray();
            unset($data['policy_context']);
        }
        if ($this->resource instanceof Customer && array_key_exists('rental_count', $this->resource->getAttributes()) && ($request->boolean('include_stats') || $request->is('api/v1/stats/*'))) {
            $data['stats'] = RollupQuery::customerStats($this->resource, $request->user()->can('invoices.view'));
        }
        if ($this->resource instanceof Vehicle && array_key_exists('rental_count', $this->resource->getAttributes()) && ($request->boolean('include_stats') || $request->is('api/v1/stats/*'))) {
            $data['stats'] = RollupQuery::vehicleStats($this->resource, $request->user()->can('invoices.view'));
        }
        if ($this->resource instanceof Customer) {
            $data['required_kyc_checks'] = KycClearanceController::required($this->type);
            if ($request->user()->can('credit.manage') || $request->user()->hasRole('legal-compliance')) {
                $data['guarantor_id_number'] = $this->resource->guarantor_id_number;
            }
        }
        if ($this->resource instanceof Reservation) {
            $data['upfront_invoice_id'] = $this->resource->upfrontInvoice?->id;
        }
        if ($this->resource instanceof Vehicle) {
            $data += FleetReadiness::fields($this->resource);
            $data['odometer_unit'] = 'km';
            if (! $request->user()->can('invoices.view')) {
                foreach (Vehicle::FINANCIAL_FIELDS as $field) {
                    unset($data[$field]);
                }
            } else {
                $asset = $this->resource->fixedAsset;
                if ($asset) {
                    $data['current_book_value_minor'] = $asset->netBookValue();
                }
            }
        }

        if ($this->resource instanceof Reservation && $this->resource->relationLoaded('customer')) {
            $data += ['customer_name' => $this->customer?->name, 'vehicle_registration' => $this->vehicle?->registration, 'vehicle_label' => trim(($this->vehicle?->make ?? '').' '.($this->vehicle?->model ?? '')), 'has_rental' => $this->rental !== null, 'rental_id' => $this->rental?->id];
        }
        if ($this->resource instanceof YardPreservation || $this->resource instanceof DailyInspection) {
            $data['vehicle_registration'] = $this->vehicle?->registration;
            $data[$this->resource instanceof DailyInspection ? 'recorded_by_name' : 'inspector_name'] = $this->recorder?->name;
        }
        if ($this->resource instanceof VehicleIncident) {
            $data['sla'] = EnterpriseMaintenance::sla($this->resource);
        }
        if ($this->resource instanceof VehicleComponent) {
            $data['vehicle_registration'] = $this->resource->vehicle?->registration;
        }
        if ($this->resource instanceof MaintenanceSchedule) {
            $data['due_status'] = $this->resource->getAttribute('due_status');
        }
        if ($this->resource instanceof RentalSettlement) {
            $data['approval_status'] = $this->resource->approvalRequest?->status;
            $data['approval_steps'] = $this->resource->approvalRequest?->steps->toArray() ?? [];
            $data['finalized_by_name'] = $this->resource->finalizer?->name;
            $data['approval_request'] = $this->resource->approvalRequest ? (new self($this->resource->approvalRequest))->toArray($request) : null;
        }
        if ($this->resource instanceof Rental) {
            $data['inspection_diff'] = RecordInspection::difference($this->resource);
        }
        if ($this->resource instanceof Rental && $this->resource->relationLoaded('reservation')) {
            $data += ['odometer_unit' => 'km', 'customer_id' => $this->reservation?->customer_id, 'customer_name' => $this->reservation?->customer?->name, 'vehicle_registration' => $this->vehicle?->registration, 'vehicle_label' => trim(($this->vehicle?->make ?? '').' '.($this->vehicle?->model ?? '')), 'invoice_id' => $this->whenLoaded('invoice', fn () => $this->invoice?->id), 'driver_name' => $this->driver?->name, 'starts_at' => $this->reservation?->starts_at?->toISOString(), 'ends_at' => $this->reservation?->ends_at?->toISOString()];
        }

        if ($this->resource instanceof Quotation) {
            $data += ['customer_name' => $this->customer?->name, 'discount_decided_by_name' => $this->decider?->name, 'vehicles' => $this->vehicles->map(fn ($v) => ['vehicle_id' => $v->id, 'registration' => $v->registration, 'make' => $v->make, 'model' => $v->model, 'daily_rate_minor' => (int) $v->pivot->daily_rate_minor, 'line_subtotal_minor' => (int) $v->pivot->line_subtotal_minor, 'reservation_id' => $v->pivot->reservation_id === null ? null : (int) $v->pivot->reservation_id])->all(), 'reservation_ids' => $this->vehicles->pluck('pivot.reservation_id')->filter()->map(fn ($id) => (int) $id)->values()->all()];
        }

        if ($this->resource instanceof FixedAsset) {
            $data['net_book_value_minor'] = $this->resource->netBookValue();
        }
        if ($this->resource instanceof Invoice) {
            $data += $this->resource->balances() + ['customer_name' => $this->customer?->name ?? $this->custom_customer_name, 'lines' => $this->lines->toArray(), 'payments' => $this->payments->toArray(), 'refunds' => $this->refunds->toArray()];
        }
        if ($this->resource instanceof JournalEntry) {
            $data['lines'] = $this->lines->map(fn ($line) => ['account_code' => $line->account->code, 'account_name' => $line->account->name, 'debit_minor' => $line->debit_minor, 'credit_minor' => $line->credit_minor])->all();
        }

        if ($this->resource instanceof Part) {
            $onHand = $this->resource->onHand();
            $data += ['on_hand' => $onHand, 'is_low_stock' => $onHand <= $this->min_stock];
        }
        if ($this->resource instanceof WorkOrder) {
            $data += ['vehicle_registration' => $this->vehicle?->registration, 'vehicle_label' => trim(($this->vehicle?->make ?? '').' '.($this->vehicle?->model ?? '')), 'total_cost_minor' => $this->labour_cost_minor + $this->parts_cost_minor, 'movements' => $this->movements->toArray()];
        }
        if ($this->resource instanceof PurchaseOrder) {
            $data += ['supplier_name' => $this->supplier?->name, 'lines' => $this->lines->toArray()];
        }
        if ($this->resource instanceof StockMovement && $this->resource->relationLoaded('part')) {
            $data['part_name'] = $this->part?->name;
        }

        if ($this->resource instanceof WorkOrder && $request->user()->hasRole('mechanic-technician') && ! $request->user()->can('invoices.view')) {
            foreach (['labour_cost_minor', 'parts_cost_minor', 'total_cost_minor', 'estimate_minor'] as $field) {
                unset($data[$field]);
            } $data['movements'] = collect($data['movements'] ?? [])->map(fn (array $row) => collect($row)->except(['unit_cost_minor'])->all())->all();
        }

        return $data;
    }
}
