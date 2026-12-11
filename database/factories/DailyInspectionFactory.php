<?php

namespace Database\Factories;

use App\Models\Vehicle;
use Illuminate\Database\Eloquent\Factories\Factory;

class DailyInspectionFactory extends Factory
{
    public function definition(): array
    {
        return ['vehicle_id' => Vehicle::factory(), 'company_id' => fn (array $a) => Vehicle::findOrFail($a['vehicle_id'])->company_id, 'branch_id' => fn (array $a) => Vehicle::findOrFail($a['vehicle_id'])->branch_id, 'overall_passed' => true, 'engine_oil_ok' => true, 'coolant_ok' => true, 'hydraulic_sight_glass_ok' => true, 'hose_leaks_none' => true, 'battery_24v_ok' => true, 'lights_warnings_ok' => true, 'brakes_ok' => true, 'tyres_tracks_ok' => true, 'safety_gear_ok' => true, 'inspected_at' => now(), 'shift_type' => 'pre_start', 'supervisor_signed_by' => 'Site supervisor', 'supervisor_signed_at' => now()];
    }
}
