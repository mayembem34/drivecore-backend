<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VehicleIncident extends Model
{
    protected $fillable = ['sla_tier', 'loto_required', 'triaged_at', 'diagnosed_at', 'parts_issued_at', 'repaired_at', 'gm_escalated_at', 'rca_due_at', 'rca', 'company_id', 'branch_id', 'vehicle_id', 'rental_id', 'incident_type', 'severity', 'occurred_at', 'location', 'driver_name', 'insurance_claim_number', 'estimated_cost_minor', 'description', 'status', 'work_order_id'];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    protected function casts(): array
    {
        return ['loto_required' => 'boolean', 'rca' => 'array', 'triaged_at' => 'immutable_datetime', 'diagnosed_at' => 'immutable_datetime', 'parts_issued_at' => 'immutable_datetime', 'repaired_at' => 'immutable_datetime', 'gm_escalated_at' => 'immutable_datetime', 'rca_due_at' => 'immutable_datetime', 'company_id' => 'integer', 'branch_id' => 'integer', 'vehicle_id' => 'integer', 'rental_id' => 'integer', 'occurred_at' => 'immutable_datetime', 'estimated_cost_minor' => 'integer', 'work_order_id' => 'integer'];
    }
}
