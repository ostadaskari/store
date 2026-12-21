<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CategorySeo extends Model
{
    protected $connection = 'mysql';

    protected $table = 'category_seo';

    protected $fillable = [
        'warehouse_category_id',
        'meta_title',
        'meta_description',
        'seo_description',
    ];
}
