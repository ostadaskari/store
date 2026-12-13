<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RefundAttempt extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'safe_response_details' => 'array',
        'requested_at' => 'datetime',
        'completed_at' => 'datetime',
        'last_reconciled_at' => 'datetime',
    ];

    public function refund()
    {
        return $this->belongsTo(Refund::class);
    }
}
