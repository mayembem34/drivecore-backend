<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class MaintenanceSchedule extends Model
{
    protected $fillable = ['pm_tier', 'interval_hours', 'last_service_hours', 'next_due_hours', 'checklist_notes', 'company_id', 'branch_id', 'vehicle_id', 'service_name', 'interval_km', 'interval_days', 'last_service_odometer', 'last_service_at', 'is_active'];

    protected static function booted(): void
    {
        static::saving(function (MaintenanceSchedule $schedule): void {
            $schedule->next_due_hours = $schedule->interval_hours ? round(($schedule->last_service_hours ?? 0) + $schedule->interval_hours, 1) : null;
            if ($schedule->next_due_hours > 999999999.9) {
                throw ValidationException::withMessages(['interval_hours' => 'The next service hour exceeds the supported meter range.']);
            }
        });
    }

    protected function casts(): array
    {
        return ['interval_hours' => 'float', 'last_service_hours' => 'float', 'next_due_hours' => 'float', 'company_id' => 'integer', 'branch_id' => 'integer', 'vehicle_id' => 'integer', 'interval_km' => 'integer', 'interval_days' => 'integer', 'last_service_odometer' => 'integer', 'last_service_at' => 'immutable_datetime', 'is_active' => 'boolean'];
    }
}
