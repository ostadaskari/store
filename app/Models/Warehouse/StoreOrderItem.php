<?php

namespace App\Models\Warehouse;

use Illuminate\Database\Eloquent\Model;

class StoreOrderItem extends Model
{
    protected $connection = 'warehouse';
    protected $table = 'store_order_items';
    protected $guarded = ['id'];
}
