<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Vehicle extends Model
{
    use HasFactory;

    protected $fillable = ['asset_class', 'primary_meter', 'engine_hours', 'motor_serial_number', 'hydraulic_system_spec', 'electrical_system_voltage', 'maintenance_responsibility', 'dealer_name', 'dealer_contact', 'warranty_starts_at', 'warranty_ends_at', 'vin', 'category', 'fuel_type', 'transmission', 'current_location', 'acquisition_date', 'acquisition_cost_minor', 'financing_type', 'financing_provider', 'financing_monthly_minor', 'financing_end_date', 'current_book_value_minor', 'residual_value_minor', 'insurance_policy_number', 'insurance_provider', 'insurance_expires_at', 'roadworthy_expires_at', 'licence_expires_at', 'company_id', 'branch_id', 'registration', 'make', 'model', 'year', 'status', 'odometer', 'daily_rate_minor', 'functions'];

    public const FINANCIAL_FIELDS = ['acquisition_date', 'acquisition_cost_minor', 'financing_type', 'financing_provider', 'financing_monthly_minor', 'financing_end_date', 'current_book_value_minor', 'residual_value_minor'];

    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class);
    }

    public function rentals(): HasMany
    {
        return $this->hasMany(Rental::class);
    }

    public function incidents(): HasMany
    {
        return $this->hasMany(VehicleIncident::class);
    }

    public function fixedAsset(): HasOne
    {
        return $this->hasOne(FixedAsset::class);
    }

    protected function casts(): array
    {
        return ['engine_hours' => 'float', 'warranty_starts_at' => 'immutable_date:Y-m-d', 'warranty_ends_at' => 'immutable_date:Y-m-d', 'year' => 'integer', 'odometer' => 'integer', 'daily_rate_minor' => 'integer', 'functions' => 'array'];
    }
}
