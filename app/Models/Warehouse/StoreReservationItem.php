<?php

namespace App\Models\Warehouse;

use Illuminate\Database\Eloquent\Model;

class StoreReservationItem extends Model
{
    protected $connection = 'warehouse';
    protected $table = 'store_reservation_items';
    protected $guarded = ['id'];
}
