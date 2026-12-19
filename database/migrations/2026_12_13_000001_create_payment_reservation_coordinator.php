<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedInteger('payment_decision_version')->default(0);
            $table->string('payment_decision_state', 32)->default('undecided')->index();
            $table->unsignedBigInteger('payment_decision_attempt_id')->nullable()->index();
        });

        Schema::create('payment_attempt_observations', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('payment_attempt_id')->constrained('payment_attempts')->restrictOnDelete();
            $table->char('event_key', 64)->unique();
            $table->string('observation_type', 40);
            $table->string('response_code', 32)->nullable();
            $table->json('identifiers')->nullable();
            $table->json('details')->nullable();
            $table->timestamp('observed_at');
            $table->timestamps();
            $table->index(['payment_attempt_id', 'observed_at'], 'pay_attempt_obs_time_idx');
        });

        Schema::create('payment_reservation_outbox', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $table->foreignId('payment_attempt_id')->constrained('payment_attempts')->restrictOnDelete();
            $table->unsignedInteger('decision_version');
            $table->string('decision', 32);
            $table->string('idempotency_key', 191)->unique();
            $table->json('payload');
            $table->string('state', 24)->default('pending');
            $table->unsignedInteger('attempt_count')->default(0);
            $table->timestamp('available_at')->nullable()->index();
            $table->timestamp('applied_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
            $table->unique(['order_id', 'decision_version'], 'payment_outbox_order_version_uq');
            $table->index(['state', 'available_at', 'id'], 'payment_outbox_retry_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_reservation_outbox');
        Schema::dropIfExists('payment_attempt_observations');
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['payment_decision_state']);
            $table->dropIndex(['payment_decision_attempt_id']);
            $table->dropColumn(['payment_decision_version', 'payment_decision_state', 'payment_decision_attempt_id']);
        });
    }
};
