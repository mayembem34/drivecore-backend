<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

class RentalSettlement extends Model
{
    use HasFactory;

    protected $fillable = ['company_id', 'branch_id', 'rental_id', 'status', 'handover_odometer', 'return_odometer', 'actual_km', 'allowed_km', 'excess_km', 'handover_engine_hours', 'return_engine_hours', 'actual_hours', 'allowed_hours', 'excess_hours', 'handover_fuel_pct', 'return_fuel_pct', 'fuel_shortage_pct', 'excess_km_rate_minor', 'excess_km_fee_minor', 'excess_hours_rate_minor', 'excess_hours_fee_minor', 'fuel_shortage_pct_rate_minor', 'fuel_shortage_fee_minor', 'late_hours', 'late_return_hourly_minor', 'late_return_fee_minor', 'damage_repair_estimate_minor', 'total_deductions_minor', 'security_deposit_minor', 'net_refund_minor', 'balance_due_minor', 'damage_notes', 'work_order_id', 'approval_request_id', 'gl_journal_entry_id', 'final_invoice_id', 'finalized_by', 'finalized_at'];

    protected function casts(): array
    {
        return ['company_id' => 'integer', 'branch_id' => 'integer', 'rental_id' => 'integer', 'handover_odometer' => 'integer', 'return_odometer' => 'integer', 'actual_km' => 'integer', 'allowed_km' => 'integer', 'excess_km' => 'integer', 'handover_engine_hours' => 'decimal:1', 'return_engine_hours' => 'decimal:1', 'actual_hours' => 'decimal:1', 'allowed_hours' => 'decimal:1', 'excess_hours' => 'decimal:1', 'handover_fuel_pct' => 'integer', 'return_fuel_pct' => 'integer', 'fuel_shortage_pct' => 'integer', 'excess_km_rate_minor' => 'integer', 'excess_km_fee_minor' => 'integer', 'excess_hours_rate_minor' => 'integer', 'excess_hours_fee_minor' => 'integer', 'fuel_shortage_pct_rate_minor' => 'integer', 'fuel_shortage_fee_minor' => 'integer', 'late_hours' => 'integer', 'late_return_hourly_minor' => 'integer', 'late_return_fee_minor' => 'integer', 'damage_repair_estimate_minor' => 'integer', 'total_deductions_minor' => 'integer', 'security_deposit_minor' => 'integer', 'net_refund_minor' => 'integer', 'balance_due_minor' => 'integer', 'work_order_id' => 'integer', 'approval_request_id' => 'integer', 'gl_journal_entry_id' => 'integer', 'final_invoice_id' => 'integer', 'finalized_by' => 'integer', 'finalized_at' => 'immutable_datetime'];
    }

    public function approvalRequest(): BelongsTo
    {
        return $this->belongsTo(ApprovalRequest::class);
    }

    public function finalizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'finalized_by')->withTrashed();
    }

    public function recompute(): void
    {
        $total = $this->excess_km_fee_minor + $this->excess_hours_fee_minor + $this->fuel_shortage_fee_minor + $this->late_return_fee_minor + $this->damage_repair_estimate_minor;
        if (! is_int($total) || $total > 100000000000000) {
            throw ValidationException::withMessages(['settlement' => 'Settlement amount exceeds the supported limit.']);
        }
        $this->forceFill(['total_deductions_minor' => $total, 'net_refund_minor' => max(0, $this->security_deposit_minor - $total), 'balance_due_minor' => max(0, $total - $this->security_deposit_minor)])->save();
    }
}
