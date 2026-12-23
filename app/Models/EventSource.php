<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EventSource extends Model
{
    protected $guarded = [];

    protected $casts = [
        'enabled' => 'boolean',
        'is_official' => 'boolean',
        'auto_publish' => 'boolean',
        'verified_at' => 'datetime',
        'last_fetched_at' => 'datetime',
        'last_succeeded_at' => 'datetime',
    ];

    public function records()
    {
        return $this->hasMany(EventSourceRecord::class);
    }

    public function canAutoPublish(): bool
    {
        return $this->enabled && $this->is_official && $this->auto_publish
            && $this->verified_at !== null && $this->verified_at->lte(now());
    }
}
