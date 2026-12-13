<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PaymentReconciliationLog extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'safe_details' => 'array',
        'attempted_at' => 'datetime',
    ];

    public function paymentAttempt()
    {
        return $this->belongsTo(PaymentAttempt::class);
    }
}
