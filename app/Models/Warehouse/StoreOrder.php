<?php

namespace App\Models\Warehouse;

use Illuminate\Database\Eloquent\Model;

class StoreOrder extends Model
{
    protected $connection = 'warehouse';
    protected $table = 'store_orders';
    protected $guarded = ['id'];
    public function items() { return $this->hasMany(StoreOrderItem::class, 'store_order_id'); }
    public function reservations() { return $this->hasMany(StoreReservation::class, 'store_order_id')->orderByDesc('generation'); }
}
