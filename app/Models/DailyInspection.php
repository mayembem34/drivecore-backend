<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DailyInspection extends Model
{
    use HasFactory;

    protected $fillable = ['company_id', 'branch_id', 'vehicle_id', 'recorded_by', 'engine_hours', 'notes', 'inspected_at', 'shift_type', 'odometer', 'overall_passed', 'supervisor_signed_by', 'supervisor_signed_at', 'auto_incident_id', 'engine_oil_ok', 'coolant_ok', 'hydraulic_sight_glass_ok', 'hose_leaks_none', 'battery_24v_ok', 'lights_warnings_ok', 'brakes_ok', 'tyres_tracks_ok', 'safety_gear_ok'];

    protected function casts(): array
    {
        return ['company_id' => 'integer', 'branch_id' => 'integer', 'vehicle_id' => 'integer', 'recorded_by' => 'integer', 'engine_hours' => 'float', 'overall_passed' => 'boolean', 'engine_oil_ok' => 'boolean', 'coolant_ok' => 'boolean', 'hydraulic_sight_glass_ok' => 'boolean', 'hose_leaks_none' => 'boolean', 'battery_24v_ok' => 'boolean', 'lights_warnings_ok' => 'boolean', 'brakes_ok' => 'boolean', 'tyres_tracks_ok' => 'boolean', 'safety_gear_ok' => 'boolean', 'inspected_at' => 'immutable_datetime', 'supervisor_signed_at' => 'immutable_datetime'];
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
