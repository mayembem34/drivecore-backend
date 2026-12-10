<?php

namespace App\Models;

use App\Support\ApprovalRules;
use App\Support\EnterpriseApprovals;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ApprovalRequest extends Model
{
    protected $fillable = ['current_step_order', 'required_role', 'policy_context', 'applied_at', 'company_id', 'branch_id', 'type', 'entity_type', 'entity_id', 'title', 'requester_id', 'approver_id', 'previous_value', 'requested_value', 'approved_value', 'reason', 'decision_notes', 'status', 'decided_at'];

    protected static function booted(): void
    {
        static::created(fn (ApprovalRequest $a) => EnterpriseApprovals::initialize($a));
        static::creating(function (ApprovalRequest $approval): void {
            if ($approval->type === 'discount') {
                $approval->discount_policy = ApprovalRules::discountBand($approval->company_id, $approval->requested_value);
            }
        });
    }

    public function steps(): HasMany
    {
        return $this->hasMany(ApprovalRequestStep::class)->orderBy('step_order');
    }

    protected function casts(): array
    {
        return ['policy_context' => 'array', 'current_step_order' => 'integer', 'discount_policy' => 'array', 'applied_at' => 'immutable_datetime', 'company_id' => 'integer', 'branch_id' => 'integer', 'entity_id' => 'integer', 'requester_id' => 'integer', 'approver_id' => 'integer', 'decided_at' => 'immutable_datetime'];
    }
}
