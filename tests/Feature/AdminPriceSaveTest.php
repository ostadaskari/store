<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AdminPriceSaveTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Both pricing models explicitly select the mysql connection.
        config([
            'database.default' => 'mysql',
            'database.connections.mysql' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'session.driver' => 'array',
        ]);
        DB::purge('mysql');

        $this->withSession(['_token' => 'price-save-test'])
            ->withHeader('X-CSRF-TOKEN', 'price-save-test');
    }

    public function test_guest_price_save_returns_json_instead_of_redirecting_to_login(): void
    {
        $this->postJson('/admin/prices/save', ['product_part_number' => 'TEST-1'])
            ->assertUnauthorized()
            ->assertJsonStructure(['message']);
    }

    public function test_expired_json_request_remembers_the_admin_page_as_the_login_destination(): void
    {
        $this->withHeader('Referer', 'http://localhost/admin/prices?search=TEST-1')
            ->postJson('/admin/prices/save', ['product_part_number' => 'TEST-1'])
            ->assertUnauthorized()
            ->assertSessionHas('url.intended', 'http://localhost/admin/prices?search=TEST-1');
    }

    public function test_admin_login_returns_to_the_remembered_prices_page(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('email')->unique();
            $table->string('password');
            $table->boolean('is_admin')->default(false);
            $table->integer('status')->default(0);
            $table->integer('is_delete')->default(0);
            $table->rememberToken();
        });
        DB::table('users')->insert([
            'email' => 'admin@example.test',
            'password' => Hash::make('safe-test-password'),
            'is_admin' => true,
            'status' => 0,
            'is_delete' => 0,
        ]);
        $destination = 'http://localhost/admin/prices?search=TEST-1';

        $this->withSession(['url.intended' => $destination])
            ->post('/admin/login', ['email' => 'admin@example.test', 'password' => 'safe-test-password'])
            ->assertRedirect($destination);
    }

    public function test_customer_cannot_edit_prices(): void
    {
        $this->actingAs((new User)->forceFill(['id' => 80, 'is_admin' => 0]))
            ->postJson('/admin/prices/save', ['product_part_number' => 'TEST-1'])
            ->assertForbidden()
            ->assertJsonStructure(['message']);
    }

    public function test_guest_page_request_still_redirects_to_login(): void
    {
        $this->get('/admin/prices')->assertRedirectToRoute('admin.login');
    }

    public function test_admin_gets_json_validation_errors_for_an_invalid_discount(): void
    {
        $this->actingAs((new User)->forceFill(['id' => 81, 'is_admin' => 1]))
            ->postJson('/admin/prices/save', [
                'product_part_number' => 'TEST-1',
                'usd_price' => '2',
                'discount_percent' => '101',
            ])->assertUnprocessable()->assertJsonValidationErrors('discount_percent');
    }

    public function test_admin_edits_an_existing_price_and_receives_the_recalculated_price(): void
    {
        Schema::create('price_settings', function (Blueprint $table) {
            $table->id();
            $table->decimal('dollar_rate', 12, 2);
            $table->decimal('profit_percent', 5, 2)->default(0);
            $table->decimal('extra_percent', 5, 2)->default(0);
        });
        Schema::create('product_prices', function (Blueprint $table) {
            $table->id();
            $table->string('product_part_number')->unique();
            $table->decimal('usd_price', 12, 2)->nullable();
            $table->decimal('toman_price', 18, 2)->nullable();
            $table->decimal('discount_percent', 5, 2)->default(0);
            $table->decimal('special_profit_percent', 8, 2)->default(0);
            $table->decimal('original_price', 15, 0)->default(0);
            $table->decimal('final_usd', 15, 2)->nullable();
            $table->decimal('sell_price_toman', 18, 2)->nullable();
            $table->timestamps();
        });
        DB::table('price_settings')->insert(['dollar_rate' => 100000]);
        DB::table('product_prices')->insert(['product_part_number' => 'TEST-1', 'usd_price' => 1]);

        $this->actingAs((new User)->forceFill(['id' => 81, 'is_admin' => 1]))
            ->postJson('/admin/prices/save', [
                'product_part_number' => 'TEST-1',
                'usd_price' => '2.50',
                'toman_price' => '',
                'discount_percent' => '10',
                'special_profit_percent' => '0',
            ])->assertOk()->assertJsonPath('status', 'ok')
            ->assertJsonPath('price.sell_price_toman', 225000);

        $this->assertDatabaseCount('product_prices', 1);
        $this->assertDatabaseHas('product_prices', ['product_part_number' => 'TEST-1', 'sell_price_toman' => 225000]);
    }
}
