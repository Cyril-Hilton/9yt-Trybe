<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OutreachProspect extends Model
{
    protected $fillable = [
        'organisation', 'email', 'segment', 'source_url', 'status',
        'opted_out_at', 'first_contacted_at', 'last_contacted_at', 'next_follow_up_at',
        'last_error', 'locale', 'language_source',
    ];

    protected $casts = [
        'opted_out_at' => 'datetime',
        'first_contacted_at' => 'datetime',
        'last_contacted_at' => 'datetime',
        'next_follow_up_at' => 'datetime',
    ];
}
