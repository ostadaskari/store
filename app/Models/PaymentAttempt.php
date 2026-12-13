<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PaymentAttempt extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'safe_response_details' => 'array',
        'requested_at' => 'datetime',
        'redirected_at' => 'datetime',
        'callback_received_at' => 'datetime',
        'verified_at' => 'datetime',
        'settled_at' => 'datetime',
        'last_reconciled_at' => 'datetime',
        'notification_dispatched_at' => 'datetime',
    ];

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function reconciliationLogs()
    {
        return $this->hasMany(PaymentReconciliationLog::class);
    }
}
