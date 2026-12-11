<?php

namespace Database\Factories;

use App\Models\Vehicle;
use Illuminate\Database\Eloquent\Factories\Factory;

class YardPreservationFactory extends Factory
{
    public function definition(): array
    {
        return ['vehicle_id' => Vehicle::factory(), 'company_id' => fn (array $a) => Vehicle::findOrFail($a['vehicle_id'])->company_id, 'branch_id' => fn (array $a) => Vehicle::findOrFail($a['vehicle_id'])->branch_id, 'rust_proofing_ok' => true, 'shelter_storage_ok' => true, 'engine_turn_ok' => true, 'fluid_sampling_ok' => true, 'checked_at' => now()];
    }
}
