<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $table->unsignedBigInteger('amount');
            $table->string('reason', 500);
            $table->string('status', 32)->default('requested');
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('gateway_reference', 100)->nullable()->index();
            $table->json('safe_gateway_response')->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('last_reconciled_at')->nullable();
            $table->unsignedInteger('retry_count')->default(0);
            $table->timestamps();
            $table->index(['order_id', 'status'], 'refund_order_status_idx');
        });

        Schema::create('refund_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('refund_id')->constrained('refunds')->restrictOnDelete();
            $table->string('idempotency_key', 191)->unique();
            $table->string('state', 32)->default('pending');
            $table->string('gateway_reference', 100)->nullable()->index();
            $table->string('gateway_response_code', 32)->nullable();
            $table->json('safe_response_details')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('last_reconciled_at')->nullable();
            $table->unsignedInteger('retry_count')->default(0);
            $table->timestamps();
            $table->index(['refund_id', 'state'], 'refund_attempt_state_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refund_attempts');
        Schema::dropIfExists('refunds');
    }
};
