<?php

namespace App\Models\Warehouse;

use Illuminate\Database\Eloquent\Model;

class StoreReservation extends Model
{
    protected $connection = 'warehouse';
    protected $table = 'store_reservations';
    protected $guarded = ['id'];
    protected $casts = ['payment_deadline_at' => 'datetime', 'paid_at' => 'datetime', 'last_reconciled_at' => 'datetime', 'released_at' => 'datetime', 'fulfilled_at' => 'datetime'];

    public function items() { return $this->hasMany(StoreReservationItem::class, 'reservation_id'); }
    public function storeOrder() { return $this->belongsTo(StoreOrder::class, 'store_order_id'); }
}
