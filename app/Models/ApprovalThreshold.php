<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApprovalThreshold extends Model
{
    protected $fillable = ['tier_order', 'label', 'min_minor', 'max_minor', 'min_pct', 'max_pct', 'requires_custom_terms', 'is_international', 'out_of_budget', 'approver_chain', 'company_id', 'type', 'threshold_minor', 'threshold_pct', 'approver_role', 'is_active'];

    protected function casts(): array
    {
        return ['tier_order' => 'integer', 'approver_chain' => 'array', 'min_minor' => 'integer', 'max_minor' => 'integer', 'min_pct' => 'float', 'max_pct' => 'float', 'requires_custom_terms' => 'boolean', 'is_international' => 'boolean', 'out_of_budget' => 'boolean', 'company_id' => 'integer', 'threshold_minor' => 'integer', 'threshold_pct' => 'float', 'is_active' => 'boolean'];
    }
}
