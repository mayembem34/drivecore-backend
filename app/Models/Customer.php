<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Customer extends Model
{
    use HasFactory;

    protected $attributes = ['kyc_status' => 'pending_kyc'];

    protected function casts(): array
    {
        return ['kyc_checklist' => 'array', 'kyc_cleared_at' => 'immutable_datetime', 'guarantor_id_number' => 'encrypted', 'credit_limit_minor' => 'integer', 'payment_terms_days' => 'integer', 'is_on_credit_hold' => 'boolean'];
    }

    protected $fillable = ['kyc_status', 'kyc_checklist', 'guarantor_name', 'guarantor_phone', 'kyc_cleared_by', 'kyc_cleared_at', 'kyc_notes', 'driver_licence_expires_at', 'contact_person_name', 'contact_person_phone', 'billing_address', 'id_number', 'driver_licence_number', 'company_registration', 'tin', 'credit_limit_minor', 'payment_terms_days', 'is_on_credit_hold', 'credit_hold_reason', 'company_id', 'branch_id', 'name', 'type', 'email', 'phone'];
}
