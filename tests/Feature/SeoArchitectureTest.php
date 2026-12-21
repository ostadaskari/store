<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SeoArchitectureTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'mysql',
            'database.connections.mysql' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true],
            'database.connections.warehouse' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true],
            'session.driver' => 'array',
            'cache.default' => 'array',
        ]);
        DB::purge('mysql');
        DB::purge('warehouse');
        DB::connection('warehouse')->getPdo()->sqliteCreateFunction(
            'GREATEST',
            fn (...$values) => max($values),
            -1
        );

        Schema::connection('mysql')->create('category_seo', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('warehouse_category_id')->unique();
            $table->string('meta_title')->nullable();
            $table->text('meta_description')->nullable();
            $table->text('seo_description')->nullable();
            $table->timestamps();
        });
        Schema::connection('mysql')->create('banners', function (Blueprint $table) {
            $table->id();
            $table->string('image_path')->nullable();
            $table->string('link')->nullable();
            $table->string('alt_text')->nullable();
            $table->integer('sort_order')->default(0);
        });
        Schema::connection('mysql')->create('product_prices', function (Blueprint $table) {
            $table->id();
            $table->string('product_part_number')->nullable();
            $table->decimal('usd_price', 12, 2)->nullable();
            $table->decimal('toman_price', 12, 2)->nullable();
            $table->decimal('sell_price_toman', 12, 2)->nullable();
            $table->decimal('discount_percent', 8, 2)->default(0);
        });
        Schema::connection('mysql')->create('order_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('product_id');
            $table->integer('quantity')->default(0);
        });
        Schema::connection('mysql')->create('product_seo', function (Blueprint $table) {
            $table->id();
            $table->string('product_part_number')->unique();
            $table->string('meta_title')->nullable();
            $table->text('meta_description')->nullable();
            $table->text('meta_keywords')->nullable();
            $table->timestamps();
        });
        Schema::connection('mysql')->create('information', function (Blueprint $table) {
            $table->id();
            $table->string('product_part_number');
            $table->string('title')->nullable();
            $table->text('description')->nullable();
        });
        Schema::connection('mysql')->create('price_settings', function (Blueprint $table) {
            $table->id();
            $table->decimal('dollar_rate', 12, 2)->default(0);
            $table->decimal('profit_percent', 8, 2)->default(0);
            $table->decimal('extra_percent', 8, 2)->default(0);
        });
        Schema::connection('mysql')->create('reviews', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('product_id');
            $table->unsignedInteger('user_id')->nullable();
            $table->string('status');
            $table->text('comment')->nullable();
            $table->integer('rating')->nullable();
            $table->dateTime('created_at')->nullable();
        });

        Schema::connection('warehouse')->create('categories', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
            $table->unsignedInteger('parent_id')->nullable();
            $table->string('slug')->nullable();
            $table->dateTime('created_at')->nullable();
        });
        Schema::connection('warehouse')->create('products', function (Blueprint $table) {
            $table->increments('id');
            $table->string('part_number', 80);
            $table->string('slug')->nullable();
            $table->string('mfg')->nullable();
            $table->unsignedInteger('qty')->nullable();
            $table->unsignedInteger('used_qty')->nullable();
            $table->text('company_cmt')->nullable();
            $table->string('location')->nullable();
            $table->string('status')->nullable();
            $table->unsignedInteger('user_id')->nullable();
            $table->unsignedInteger('category_id')->nullable();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();
        });
        Schema::connection('warehouse')->create('product_lots', function (Blueprint $table) {
            $table->unsignedInteger('product_id');
            $table->integer('qty_available')->default(0);
            $table->boolean('lock')->default(false);
            $table->boolean('display_lock')->default(false);
        });
        Schema::connection('warehouse')->create('store_reservations', function (Blueprint $table) {
            $table->id();
            $table->string('state');
        });
        Schema::connection('warehouse')->create('store_reservation_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('reservation_id');
            $table->unsignedInteger('product_id');
            $table->integer('qty_remaining')->default(0);
            $table->string('state');
        });
        Schema::connection('warehouse')->create('images', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('product_id');
            $table->string('file_path')->nullable();
            $table->boolean('is_cover')->default(false);
        });
        Schema::connection('warehouse')->create('product_feature_values', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('product_id');
            $table->unsignedInteger('feature_id');
            $table->text('value')->nullable();
        });
        Schema::connection('warehouse')->create('features', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name')->nullable();
        });
        Schema::connection('warehouse')->create('pdfs', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('product_id');
            $table->string('file_path')->nullable();
            $table->string('file_name')->nullable();
        });
    }

    public function test_about_and_contact_render_unique_indexable_metadata_and_one_h1(): void
    {
        $about = $this->get('/about')->assertOk();
        $about->assertSee('<title>درباره شیرازچیپ | قطعات الکترونیک و اتوماسیون</title>', false)
            ->assertSee('<meta name="description"', false)
            ->assertSee('rel="canonical" href="https://shirazchip.ir/about"', false)
            ->assertSee('name="robots" content="index,follow"', false)
            ->assertSee('property="og:title"', false)
            ->assertSee('name="twitter:card"', false)
            ->assertSee('"@type":"AboutPage"', false);
        $this->assertSame(1, substr_count($about->getContent(), '<title>'));
        $this->assertSame(1, substr_count($about->getContent(), 'name="description"'));
        $this->assertSame(1, substr_count($about->getContent(), 'rel="canonical"'));
        $this->assertSame(1, substr_count($about->getContent(), '<h1'));

        $contact = $this->get('/contact')->assertOk();
        $contact->assertSee('<title>تماس با شیرازچیپ | آدرس، تلفن و ایمیل</title>', false)
            ->assertSee('rel="canonical" href="https://shirazchip.ir/contact"', false)
            ->assertSee('"@type":"ContactPage"', false);
        $this->assertSame(1, substr_count($contact->getContent(), '<h1'));
    }

    public function test_homepage_renders_primary_h1_and_shared_organization_metadata(): void
    {
        $home = $this->get('/')->assertOk();
        $home->assertSee('<title>خرید قطعات الکترونیک در شیراز | شیرازچیپ</title>', false)
            ->assertSee('<h1 id="homepage-title">خرید قطعات الکترونیکی در شیراز</h1>', false)
            ->assertSee('rel="canonical" href="https://shirazchip.ir/"', false)
            ->assertSee('"@type":"Organization"', false)
            ->assertSee('"@type":"WebSite"', false);
        $this->assertSame(1, substr_count($home->getContent(), '<h1'));
    }

    public function test_category_seo_is_saved_and_rendered_without_cross_database_writes(): void
    {
        DB::connection('warehouse')->table('categories')->insert([
            'id' => 14,
            'name' => 'مقاومت',
            'slug' => 'resistors',
            'parent_id' => null,
        ]);

        $admin = (new User())->forceFill(['id' => 50, 'is_admin' => 1]);
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class)
            ->actingAs($admin)
            ->withSession(['_token' => 'seo-test-token'])
            ->withHeader('X-CSRF-TOKEN', 'seo-test-token')
            ->post(route('category_seo.save'), [
            'warehouse_category_id' => 14,
            'meta_title' => 'خرید مقاومت | شیرازچیپ',
            'meta_description' => 'مشاهده مقاومت‌های موجود در فروشگاه شیرازچیپ.',
            'seo_description' => 'دسته محصولات مقاومت.',
        ])->assertRedirect();

        $this->assertDatabaseHas('category_seo', [
            'warehouse_category_id' => 14,
            'meta_title' => 'خرید مقاومت | شیرازچیپ',
        ], 'mysql');
        $this->assertDatabaseHas('categories', ['id' => 14, 'name' => 'مقاومت'], 'warehouse');

        $this->get('/category/resistors')->assertOk()
            ->assertSee('<title>خرید مقاومت | شیرازچیپ</title>', false)
            ->assertSee('rel="canonical" href="https://shirazchip.ir/category/resistors"', false)
            ->assertSee('<h1 class="h4 mb-3 px-2">مقاومت</h1>', false)
            ->assertSee('"@type":"CollectionPage"', false)
            ->assertSee('"@type":"BreadcrumbList"', false);
    }

    public function test_category_stock_filter_is_noindex_and_canonical_is_clean(): void
    {
        DB::connection('warehouse')->table('categories')->insert([
            'id' => 15,
            'name' => 'خازن',
            'slug' => 'capacitors',
            'parent_id' => null,
        ]);

        $this->get('/category/capacitors?in_stock=0')->assertOk()
            ->assertSee('name="robots" content="noindex,follow"', false)
            ->assertSee('rel="canonical" href="https://shirazchip.ir/category/capacitors"', false);
    }

    public function test_product_custom_metadata_and_fallback_are_rendered_from_real_store_fields(): void
    {
        DB::connection('warehouse')->table('categories')->insert([
            'id' => 21, 'name' => 'آی‌سی', 'slug' => 'ics', 'parent_id' => null,
        ]);
        DB::connection('warehouse')->table('products')->insert([
            ['id' => 31, 'part_number' => 'TEST-IC-31', 'slug' => 'test-ic-31', 'mfg' => 'Acme', 'category_id' => 21],
            ['id' => 32, 'part_number' => 'TEST-IC-32', 'slug' => 'test-ic-32', 'mfg' => null, 'category_id' => 21],
        ]);
        DB::connection('mysql')->table('information')->insert([
            ['product_part_number' => 'TEST-IC-31', 'title' => 'آی‌سی نمونهٔ اول', 'description' => 'توضیح ثبت‌شدهٔ محصول اول.'],
            ['product_part_number' => 'TEST-IC-32', 'title' => 'آی‌سی نمونهٔ دوم', 'description' => 'توضیح ثبت‌شدهٔ محصول دوم.'],
        ]);
        DB::connection('mysql')->table('product_seo')->insert([
            'product_part_number' => 'TEST-IC-31',
            'meta_title' => 'عنوان دستی محصول اول',
            'meta_description' => 'توضیح دستی محصول اول.',
        ]);

        $custom = $this->get('/product/ics/test-ic-31')->assertOk();
        $custom->assertSee('<title>عنوان دستی محصول اول</title>', false)
            ->assertSee('<h1 class="h1-product-single m-0">آی‌سی نمونهٔ اول</h1>', false)
            ->assertSee('property="og:type" content="product"', false)
            ->assertSee('"@type":"Product"', false)
            ->assertSee('"brand":{"@type":"Brand","name":"Acme"}', false)
            ->assertDontSee('"offers"', false);
        $this->assertSame(1, substr_count($custom->getContent(), '<h1'));

        $fallback = $this->get('/product/ics/test-ic-32')->assertOk();
        $fallback->assertSee('<title>آی‌سی نمونهٔ دوم (TEST-IC-32) | شیرازچیپ</title>', false)
            ->assertSee('<h1 class="h1-product-single m-0">آی‌سی نمونهٔ دوم</h1>', false)
            ->assertSee('rel="canonical" href="https://shirazchip.ir/product/ics/test-ic-32"', false)
            ->assertDontSee('"mpn"', false)
            ->assertDontSee('"sku"', false);
    }

    public function test_product_seo_admin_renders_products_without_seo_records(): void
    {
        DB::connection('warehouse')->table('categories')->insert([
            'id' => 41, 'name' => 'دیود', 'slug' => 'diodes', 'parent_id' => null,
        ]);
        DB::connection('warehouse')->table('products')->insert([
            'id' => 51, 'part_number' => 'TEST-DIODE-51', 'slug' => 'test-diode-51', 'mfg' => 'Acme', 'category_id' => 41,
        ]);

        $response = $this->actingAs((new User())->forceFill(['id' => 60, 'is_admin' => 1]))
            ->get('/admin/product-seo')
            ->assertOk()
            ->assertSee('TEST-DIODE-51')
            ->assertSee('TEST-DIODE-51 | شیرازچیپ');

        $this->assertSame(1, substr_count($response->getContent(), 'data-part="TEST-DIODE-51"'));
    }
}
