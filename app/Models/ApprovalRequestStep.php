<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApprovalRequestStep extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['step_order' => 'integer', 'approver_id' => 'integer', 'decided_at' => 'immutable_datetime'];
    }
}
