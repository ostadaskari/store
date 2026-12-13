<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $table->string('idempotency_key', 191)->unique();
            $table->string('gateway', 40)->default('behpardasht');
            $table->string('gateway_order_id', 32)->nullable()->unique();
            $table->string('ref_id', 100)->nullable()->index();
            $table->string('sale_order_id', 32)->nullable()->index();
            $table->string('sale_reference_id', 100)->nullable()->index();
            $table->string('request_state', 32)->default('created');
            $table->string('verification_state', 32)->default('pending');
            $table->string('settlement_state', 32)->default('unknown');
            $table->string('gateway_response_code', 32)->nullable();
            $table->json('safe_response_details')->nullable();
            $table->string('reservation_id', 64)->nullable()->index();
            $table->string('reservation_sync_state', 32)->default('pending');
            $table->string('cart_session_fingerprint', 64)->nullable();
            $table->string('cart_snapshot_fingerprint', 64)->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('redirected_at')->nullable();
            $table->timestamp('callback_received_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->timestamp('last_reconciled_at')->nullable();
            $table->unsignedInteger('reconciliation_retry_count')->default(0);
            $table->timestamp('notification_dispatched_at')->nullable();
            $table->timestamps();

            $table->index(['verification_state', 'last_reconciled_at'], 'payment_attempt_reconcile_idx');
            $table->index(['reservation_sync_state', 'verification_state'], 'payment_attempt_reservation_sync_idx');
        });

        Schema::create('payment_reconciliation_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_attempt_id')->constrained('payment_attempts')->restrictOnDelete();
            $table->string('trigger', 32);
            $table->string('result', 32);
            $table->string('gateway_response_code', 32)->nullable();
            $table->text('error')->nullable();
            $table->json('safe_details')->nullable();
            $table->timestamp('attempted_at');
            $table->timestamps();
            $table->index(['payment_attempt_id', 'attempted_at'], 'payment_recon_attempt_time_idx');
            $table->index(['result', 'attempted_at'], 'payment_recon_result_time_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_reconciliation_logs');
        Schema::dropIfExists('payment_attempts');
    }
};
