<?php

namespace Database\Factories;

use App\Models\Rental;
use Illuminate\Database\Eloquent\Factories\Factory;

class RentalSettlementFactory extends Factory
{
    public function definition(): array
    {
        return ['rental_id' => null, 'status' => 'draft'];
    }

    public function forRental(Rental $rental): static
    {
        return $this->state(fn () => ['company_id' => $rental->company_id, 'branch_id' => $rental->branch_id, 'rental_id' => $rental->id]);
    }
}
