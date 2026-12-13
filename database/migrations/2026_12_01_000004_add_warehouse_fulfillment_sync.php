<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('warehouse_fulfillment_state', 32)->nullable()->index();
            $table->timestamp('warehouse_fulfilled_at')->nullable();
        });

        Schema::create('warehouse_fulfillment_sync_logs', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('order_id')->nullable()->index();
            $table->unsignedBigInteger('external_order_id')->index();
            $table->string('result', 40);
            $table->text('error')->nullable();
            $table->timestamp('attempted_at')->useCurrent();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('warehouse_fulfillment_sync_logs');
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['warehouse_fulfillment_state', 'warehouse_fulfilled_at']);
        });
    }
};
