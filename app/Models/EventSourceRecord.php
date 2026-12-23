<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EventSourceRecord extends Model
{
    protected $guarded = [];

    protected $casts = [
        'payload' => 'array',
        'last_seen_at' => 'datetime',
        'imported_at' => 'datetime',
    ];

    public function source()
    {
        return $this->belongsTo(EventSource::class, 'event_source_id');
    }

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function occurrences()
    {
        return $this->hasMany(Event::class, 'event_source_record_id');
    }
}
