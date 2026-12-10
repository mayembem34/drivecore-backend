<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Reservation extends Model
{
    protected $fillable = ['rate_card_id', 'rate_card_snapshot', 'reservation_value_minor', 'required_deposit_minor', 'company_id', 'branch_id', 'customer_id', 'vehicle_id', 'created_by', 'starts_at', 'ends_at', 'status'];

    public function upfrontInvoice(): HasOne
    {
        return $this->hasOne(Invoice::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function rental(): HasOne
    {
        return $this->hasOne(Rental::class);
    }

    protected function casts(): array
    {
        return ['rate_card_snapshot' => 'array', 'reservation_value_minor' => 'integer', 'required_deposit_minor' => 'integer', 'starts_at' => 'immutable_datetime', 'ends_at' => 'immutable_datetime'];
    }
}
