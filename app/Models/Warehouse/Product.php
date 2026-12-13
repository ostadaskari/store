<?php

namespace App\Models\Warehouse;

use App\Models\Information;
use App\Models\ProductSeo;
use App\Models\Review;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
class Product extends Model
{
    protected $connection = 'warehouse';
    protected $table = 'products';
    public $timestamps = false;

    protected $fillable = ['name', 'category_id'];

    protected static function booted(): void
    {
        static::addGlobalScope('store_inventory_totals', function (Builder $builder) {
            $warehouse = DB::connection('warehouse');
            $eligible = $warehouse->table('product_lots')
                ->selectRaw('COALESCE(SUM(qty_available), 0)')
                ->whereColumn('product_lots.product_id', 'products.id')
                ->where('product_lots.lock', 0)
                ->where('product_lots.display_lock', 0);
            $reserved = $warehouse->table('store_reservation_items as sri')
                ->join('store_reservations as sr', 'sr.id', '=', 'sri.reservation_id')
                ->selectRaw('COALESCE(SUM(sri.qty_remaining), 0)')
                ->whereColumn('sri.product_id', 'products.id')
                ->whereIn('sr.state', ['held', 'paid', 'partially_fulfilled', 'cod_held'])
                ->where('sri.state', 'active');

            $builder->addSelect([
                'store_physical_eligible_qty' => clone $eligible,
                'active_reserved_qty' => clone $reserved,
            ]);
            $builder->selectRaw('GREATEST(0, (' . $eligible->toSql() . ') - (' . $reserved->toSql() . ')) AS store_sellable_qty', array_merge($eligible->getBindings(), $reserved->getBindings()));
        });
    }

    static public function getSingle($id)
    {
        return  self::find($id);
    }
    public function category()
    {
        return $this->belongsTo(Category::class, 'category_id');
    }

    public function lots()
    {
        return $this->hasMany(ProductLot::class, 'product_id');
    }

    public function getAvailableQtyAttribute()
    {
        if (array_key_exists('store_physical_eligible_qty', $this->attributes)) {
            return (int) $this->attributes['store_physical_eligible_qty'];
        }

        return (int) $this->lots()->where('lock', 0)->where('display_lock', 0)->sum('qty_available');
    }

    public function getStorePhysicalEligibleQtyAttribute(): int
    {
        return (int) $this->available_qty;
    }

    public function getStoreSellableQtyAttribute(): int
    {
        if (array_key_exists('store_sellable_qty', $this->attributes)) {
            return max(0, (int) $this->attributes['store_sellable_qty']);
        }

        $reserved = DB::connection('warehouse')->table('store_reservation_items as sri')
            ->join('store_reservations as sr', 'sr.id', '=', 'sri.reservation_id')
            ->where('sri.product_id', $this->getKey())
            ->whereIn('sr.state', ['held', 'paid', 'partially_fulfilled', 'cod_held'])
            ->where('sri.state', 'active')
            ->sum('sri.qty_remaining');

        return max(0, (int) $this->available_qty - (int) $reserved);
    }

    public function getWarehouseIssueEligibleQtyAttribute(): int
    {
        return (int) $this->lots()->where('lock', 0)->sum('qty_available');
    }
    public function getAvailableQtyMegaAttribute()
    {
        return $this->lots()->sum('qty_available');
    }

    public function scopeWhereStoreSellable(Builder $query): Builder
    {
        return $query->whereRaw(
            "(SELECT COALESCE(SUM(pl.qty_available), 0) FROM product_lots pl WHERE pl.product_id = products.id AND pl.`lock` = 0 AND pl.display_lock = 0) > (SELECT COALESCE(SUM(sri.qty_remaining), 0) FROM store_reservation_items sri INNER JOIN store_reservations sr ON sr.id = sri.reservation_id WHERE sri.product_id = products.id AND sri.state = 'active' AND sr.state IN ('held', 'paid', 'partially_fulfilled', 'cod_held'))"
        );
    }
    public function images()
    {
        return $this->hasMany(Image::class, 'product_id');
    }

    public function coverImage()
    {
        return $this->hasOne(Image::class, 'product_id')->where('is_cover', 1);
    }

    public function seo()
    {
        return $this->hasOne(ProductSeo::class, 'product_part_number', 'part_number');
    }
    public function information()
    {
        return $this->hasOne(Information::class, 'product_part_number', 'part_number');
    }
    public function price()
    {
        return $this->hasOne(\App\Models\ProductPrice::class, 'product_part_number', 'part_number');
    }
    public function getDisplayPriceTomanAttribute()
    {
        if ($this->price && $this->price->sell_price_toman) {
            return $this->price->sell_price_toman;
        }

        $settings = \App\Models\PriceSetting::first();
        if ($this->price && $settings) {
            $mult = 1 + (($settings->profit_percent + $settings->extra_percent) / 100);
            if ($this->price->usd_price) {
                return $this->price->usd_price * $mult * $settings->dollar_rate;
            }
            if ($this->price->toman_price) {
                return round($this->price->toman_price * $mult, 2);
            }
        }
        return null;
    }


    public function featureValues()
    {
        return $this->hasMany(ProductFeatureValue::class, 'product_id');
    }
    public function features()
    {
        return $this->hasManyThrough(
            \App\Models\Warehouse\Feature::class,
            \App\Models\Warehouse\ProductFeatureValue::class,
            'product_id',   // FK on product_feature_values
            'id',           // PK on features
            'id',           // PK on products
            'feature_id'    // FK on product_feature_values
        );
    }

    public function pdfs()
    {
        return $this->hasMany(Pdf::class, 'product_id');
    }

    public function relatedProducts()
    {
        return $this->hasMany(Product::class, 'category_id', 'category_id')
            ->where('id', '!=', $this->id)
            ->limit(4)
            ->inRandomOrder();
    }


// app/Models/Product.php

    public function wishlistedBy()
    {
        return $this->belongsToMany(
            User::class,
            'wishlists',
            'product_id',
            'user_id'
        )->withTimestamps();
    }

    public function reviews()
    {
        return $this->hasMany(Review::class);
    }

    public function approvedReviews()
    {
        return $this->hasMany(Review::class)->where('status', 'approved');
    }

    // میانگین امتیازهای تایید شده محصول

    public function getRatingAvgAttribute()
    {
        return Review::where('product_id', $this->id)
            ->where('status', 'approved')
            ->avg('rating') ?? 0;
    }

    // تعداد کل نظرات تایید شده محصول
    public function getRatingCountAttribute()
    {
        return Review::where('product_id', $this->id)
            ->where('status', 'approved')
            ->count();
    }

}
