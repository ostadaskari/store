<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Refund extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'safe_gateway_response' => 'array',
        'requested_at' => 'datetime',
        'completed_at' => 'datetime',
        'last_reconciled_at' => 'datetime',
    ];

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function attempts()
    {
        return $this->hasMany(RefundAttempt::class);
    }
}
