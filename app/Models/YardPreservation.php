<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class YardPreservation extends Model
{
    use HasFactory;

    protected $fillable = ['company_id', 'branch_id', 'vehicle_id', 'recorded_by', 'engine_hours', 'notes', 'checked_at', 'rust_proofing_ok', 'shelter_storage_ok', 'engine_turn_ok', 'fluid_sampling_ok'];

    protected function casts(): array
    {
        return ['company_id' => 'integer', 'branch_id' => 'integer', 'vehicle_id' => 'integer', 'recorded_by' => 'integer', 'engine_hours' => 'float', 'rust_proofing_ok' => 'boolean', 'shelter_storage_ok' => 'boolean', 'engine_turn_ok' => 'boolean', 'fluid_sampling_ok' => 'boolean', 'checked_at' => 'immutable_datetime'];
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by')->withTrashed();
    }
}
