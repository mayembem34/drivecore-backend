<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Meeting extends Model
{
    protected $fillable = ['company_id', 'branch_id', 'organizer_user_id', 'title', 'description', 'provider', 'status', 'room_slug', 'join_url', 'starts_at', 'ends_at'];

    protected function casts(): array
    {
        return ['starts_at' => 'immutable_datetime', 'ends_at' => 'immutable_datetime'];
    }

    public function organizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'organizer_user_id')->withTrashed();
    }

    public function invitees(): BelongsToMany
    {
        return $this->belongsToMany(User::class);
    }
}
