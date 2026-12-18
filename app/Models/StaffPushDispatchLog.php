<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StaffPushDispatchLog extends Model
{
    public $timestamps = false;

    protected $table = 'staff_push_dispatch_logs';

    protected $fillable = [
        'dispatch_key',
        'event_type',
        'sent_count',
        'failed_count',
        'meta',
        'dispatched_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sent_count' => 'integer',
            'failed_count' => 'integer',
            'meta' => 'array',
            'dispatched_at' => 'datetime',
        ];
    }
}
