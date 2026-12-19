<?php

namespace Tests\Feature;

use App\Services\StoreOrderCoordinator;
use App\Services\BehpardashtGateway;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\FakeBehpardashtGateway;
use Tests\TestCase;

class StoreOrderCoordinatorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $sqlite = [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => false,
        ];
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite' => $sqlite,
            'database.connections.warehouse' => $sqlite,
        ]);
        DB::purge('sqlite');
        DB::purge('warehouse');
        $this->createSchemas();
    }

    public function test_paid_decision_and_replay_are_idempotent(): void
    {
        $this->seedOrder();
        $result1 = app(StoreOrderCoordinator::class)->decide(41, 71, 'paid', '0', 'verified', 'gateway');
        $result2 = app(StoreOrderCoordinator::class)->decide(41, 71, 'paid', '0', 'verified', 'gateway');

        $this->assertTrue($result1['applied']);
        $this->assertTrue($result2['applied']);
        $this->assertSame('paid', DB::connection('warehouse')->table('store_reservations')->where('id', 91)->value('state'));
        $this->assertSame(1, DB::connection('warehouse')->table('store_order_command_events')->count());
        $this->assertSame('paid', DB::connection('warehouse')->table('store_orders')->where('id', 51)->value('payment_state'));
        $this->assertSame(1, DB::table('payment_reservation_outbox')->count());
        $outbox = DB::table('payment_reservation_outbox')->first();
        $this->assertSame(1, (int) $outbox->decision_version);
        $this->assertSame('paid', $outbox->decision);
        $this->assertSame('payment-decision:41:v1:attempt:71:paid', $outbox->idempotency_key);
        $this->assertSame('applied', $outbox->state);

        // Simulate a redelivery after the warehouse transition committed but
        // before the local outbox row was marked applied.
        DB::table('payment_reservation_outbox')->where('id', $outbox->id)->update(['state' => 'pending']);
        $this->assertSame(1, app(StoreOrderCoordinator::class)->retryPendingOutbox());
        $this->assertSame('applied', DB::table('payment_reservation_outbox')->where('id', $outbox->id)->value('state'));
        $this->assertSame(1, DB::connection('warehouse')->table('store_order_command_events')->count());
        $this->assertSame(1, DB::connection('warehouse')->table('store_reservation_events')->count());
    }

    public function test_definitive_failure_releases_remaining_quantity_once(): void
    {
        $this->seedOrder();
        $coordinator = app(StoreOrderCoordinator::class);
        $coordinator->decide(41, 71, 'failed', '21', 'definitive failure', 'gateway');
        $coordinator->decide(41, 71, 'failed', '21', 'definitive failure', 'gateway');

        $item = DB::connection('warehouse')->table('store_reservation_items')->where('id', 101)->first();
        $this->assertSame(0, (int) $item->qty_remaining);
        $this->assertSame(3, (int) $item->qty_released);
        $this->assertSame(1, DB::connection('warehouse')->table('store_reservation_events')->where('event_type', 'quantity_released')->count());
    }

    public function test_late_success_after_release_enters_conflict_without_resurrection(): void
    {
        $this->seedOrder();
        $coordinator = app(StoreOrderCoordinator::class);
        $coordinator->decide(41, 71, 'failed', '21', 'definitive failure', 'gateway');
        $result = $coordinator->decide(41, 71, 'paid', '0', 'late success', 'gateway');

        $this->assertTrue($result['conflict']);
        $this->assertSame('released', DB::connection('warehouse')->table('store_reservations')->where('id', 91)->value('state'));
        $this->assertSame('conflict', DB::connection('warehouse')->table('store_orders')->where('id', 51)->value('payment_state'));
    }

    public function test_pending_outbox_retry_applies_the_committed_decision_once(): void
    {
        $this->seedOrder();
        DB::table('orders')->where('id', 41)->update(['payment_decision_version' => 1, 'payment_decision_state' => 'failed', 'payment_decision_attempt_id' => 71]);
        DB::table('payment_attempts')->where('id', 71)->update(['verification_state' => 'failed', 'request_state' => 'failed', 'gateway_response_code' => '21']);
        DB::table('payment_reservation_outbox')->insert([
            'order_id' => 41, 'payment_attempt_id' => 71, 'decision_version' => 1, 'decision' => 'failed',
            'idempotency_key' => 'payment-decision:41:v1:attempt:71:failed',
            'payload' => json_encode(['external_order_id' => 41, 'payment_attempt_id' => 71, 'reservation_id' => 91,
                'decision_version' => 1, 'decision' => 'failed', 'reason' => 'queued failure', 'actor_type' => 'gateway']),
            'state' => 'pending', 'available_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertSame(1, app(StoreOrderCoordinator::class)->retryPendingOutbox());
        $this->assertSame('released', DB::connection('warehouse')->table('store_reservations')->where('id', 91)->value('state'));
        $this->assertSame('applied', DB::table('payment_reservation_outbox')->value('state'));
    }

    public function test_retry_selects_due_commands_and_leaves_future_commands_pending(): void
    {
        $this->seedOrder();
        DB::table('orders')->where('id', 41)->update([
            'payment_decision_version' => 1, 'payment_decision_state' => 'failed', 'payment_decision_attempt_id' => 71,
        ]);
        DB::table('payment_attempts')->where('id', 71)->update(['verification_state' => 'failed', 'request_state' => 'failed']);
        $dueId = $this->insertOutboxCommand(1, 'failed', 'due', now());
        $futureId = $this->insertOutboxCommand(2, 'failed', 'future', now()->addMinutes(10));

        $this->assertSame(1, app(StoreOrderCoordinator::class)->retryPendingOutbox());
        $this->assertSame('applied', DB::table('payment_reservation_outbox')->where('id', $dueId)->value('state'));
        $this->assertSame('pending', DB::table('payment_reservation_outbox')->where('id', $futureId)->value('state'));
        $this->assertSame(0, (int) DB::table('payment_reservation_outbox')->where('id', $futureId)->value('attempt_count'));
    }

    public function test_unavailable_warehouse_gate_keeps_outbox_for_retry_with_error(): void
    {
        $this->seedOrder();
        DB::table('orders')->where('id', 41)->update([
            'payment_decision_version' => 1, 'payment_decision_state' => 'failed', 'payment_decision_attempt_id' => 71,
        ]);
        DB::table('payment_attempts')->where('id', 71)->update(['verification_state' => 'failed', 'request_state' => 'failed']);
        DB::connection('warehouse')->table('store_orders')->where('id', 51)->delete();
        $id = $this->insertOutboxCommand(1, 'failed', 'unavailable-warehouse', now());

        $this->assertSame(0, app(StoreOrderCoordinator::class)->retryPendingOutbox());
        $outbox = DB::table('payment_reservation_outbox')->where('id', $id)->first();
        $this->assertSame('retry', $outbox->state);
        $this->assertSame(1, (int) $outbox->attempt_count);
        $this->assertNotEmpty($outbox->last_error);
        $this->assertNotNull($outbox->available_at);
        $this->assertSame('held', DB::connection('warehouse')->table('store_reservations')->where('id', 91)->value('state'));
    }

    public function test_outbox_insert_failure_rolls_back_local_payment_decision(): void
    {
        $this->seedOrder();
        // Force the coordinator's insert to violate the unique idempotency key
        // after it has tentatively saved the order and attempt in its transaction.
        DB::table('payment_reservation_outbox')->insert([
            'order_id' => 999, 'payment_attempt_id' => 999, 'decision_version' => 9, 'decision' => 'paid',
            'idempotency_key' => 'payment-decision:41:v1:attempt:71:paid', 'payload' => '{}',
            'state' => 'pending', 'available_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        try {
            app(StoreOrderCoordinator::class)->decide(41, 71, 'paid', '0', 'verified', 'gateway');
            $this->fail('Expected the duplicate idempotency key to abort the local transaction.');
        } catch (\Illuminate\Database\QueryException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        $order = DB::table('orders')->where('id', 41)->first();
        $attempt = DB::table('payment_attempts')->where('id', 71)->first();
        $this->assertSame(0, (int) $order->payment_decision_version);
        $this->assertSame('undecided', $order->payment_decision_state);
        $this->assertFalse((bool) $order->is_payment);
        $this->assertSame('pending', $attempt->verification_state);
        $this->assertSame(1, DB::table('payment_reservation_outbox')->count());
        $this->assertSame('held', DB::connection('warehouse')->table('store_reservations')->where('id', 91)->value('state'));
    }

    public function test_paid_conflict_can_only_be_recovered_with_an_active_replacement_and_audit(): void
    {
        $this->seedOrder();
        DB::table('orders')->where('id', 41)->update([
            'is_payment' => true, 'status' => 'payment_conflict', 'payment_decision_version' => 2,
            'payment_decision_state' => 'conflict', 'payment_decision_attempt_id' => 71,
        ]);
        DB::table('payment_attempts')->where('id', 71)->update(['verification_state' => 'succeeded', 'reservation_id' => '91', 'gateway_response_code' => '0']);
        $warehouse = DB::connection('warehouse');
        $warehouse->table('store_orders')->where('id', 51)->update(['payment_state' => 'conflict', 'order_state' => 'payment_conflict', 'payment_decision_version' => 2, 'payment_decision_state' => 'conflict']);
        $warehouse->table('store_reservations')->where('id', 91)->update(['state' => 'released']);
        $warehouse->table('store_reservations')->insert(['id' => 92, 'store_order_id' => 51, 'external_order_id' => 41, 'generation' => 2, 'state' => 'held', 'created_at' => now(), 'updated_at' => now()]);
        $warehouse->table('store_reservation_items')->insert(['id' => 102, 'reservation_id' => 92, 'qty_reserved' => 3, 'qty_remaining' => 3, 'qty_released' => 0, 'state' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        $result = app(StoreOrderCoordinator::class)->resolvePaidConflictWithReservation(41, 71, 92, 8, 'Test Operator', 'Gateway evidence reviewed and replacement stock reserved.');

        $this->assertTrue($result['applied']);
        $this->assertSame('released', $warehouse->table('store_reservations')->where('id', 91)->value('state'));
        $this->assertSame('paid', $warehouse->table('store_reservations')->where('id', 92)->value('state'));
        $this->assertSame(1, $warehouse->table('store_operational_audits')->where('event_type', 'paid_conflict_resolved')->count());
    }

    public function test_operator_override_is_audited_and_late_payment_stays_blocked(): void
    {
        $this->seedOrder();
        $coordinator = app(StoreOrderCoordinator::class);
        $coordinator->decide(41, 71, 'manual_release', null, 'Operator verified uncertainty and authorized override.', 'manual_override', 8, 'manual:41:91');
        $result = $coordinator->decide(41, 71, 'paid', '0', 'late success', 'gateway');

        $this->assertSame(1, DB::connection('warehouse')->table('store_operational_audits')->where('event_type', 'manual_reservation_release')->count());
        $this->assertTrue($result['conflict']);
        $this->assertSame('released', DB::connection('warehouse')->table('store_reservations')->where('id', 91)->value('state'));
        $this->assertSame('conflict', DB::connection('warehouse')->table('store_orders')->where('id', 51)->value('payment_state'));
    }

    public function test_fake_gateway_supplies_responses_without_network_access(): void
    {
        $fake = new FakeBehpardashtGateway();
        $fake->payResponses = ['0,TEST-REF'];
        $fake->verifyResponses = ['unknown-code'];

        $this->assertSame('0,TEST-REF', $fake->payRequest([]));
        $this->assertSame('unknown-code', $fake->verifySettle([]));
    }

    public function test_uncertain_gateway_observation_does_not_release_the_hold(): void
    {
        $this->seedOrder();
        $fake = new FakeBehpardashtGateway(); $fake->verifyResponses = ['unclassified'];
        $this->app->instance(BehpardashtGateway::class, $fake);
        $code = app(BehpardashtGateway::class)->verifySettle([]);
        app(StoreOrderCoordinator::class)->recordObservation(41, 71, 'verify', $code, ['reason' => 'unclassified result']);

        $this->assertSame('held', DB::connection('warehouse')->table('store_reservations')->where('id', 91)->value('state'));
        $this->assertSame(1, DB::table('payment_attempt_observations')->where('observation_type', 'verify')->count());
    }

    public function test_mismatched_callback_identifiers_are_persisted_without_overwriting_attempt_ids(): void
    {
        $this->seedOrder();
        DB::table('payment_attempts')->where('id', 71)->update(['sale_order_id' => '123']);
        try {
            app(StoreOrderCoordinator::class)->recordObservation(41, 71, 'callback', '0', [], ['sale_order_id' => '999', 'sale_reference_id' => '555']);
            $this->fail('Expected callback identifier mismatch to be rejected.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('identifiers conflict', $e->getMessage());
        }

        $attempt = DB::table('payment_attempts')->where('id', 71)->first();
        $this->assertSame('123', $attempt->sale_order_id);
        $this->assertNull($attempt->sale_reference_id);
        $this->assertSame(1, DB::table('payment_attempt_observations')->where('observation_type', 'identifier_conflict')->count());
        $this->assertSame('held', DB::connection('warehouse')->table('store_reservations')->where('id', 91)->value('state'));
    }

    private function createSchemas(): void
    {
        Schema::connection('sqlite')->create('orders', function ($t) {
            $t->integer('id')->primary(); $t->boolean('is_payment')->default(false); $t->string('status')->nullable();
            $t->unsignedInteger('payment_decision_version')->default(0); $t->string('payment_decision_state')->default('undecided');
            $t->unsignedBigInteger('payment_decision_attempt_id')->nullable(); $t->text('transaction_id')->nullable();
            $t->text('payment_data')->nullable(); $t->timestamps();
        });
        Schema::connection('sqlite')->create('payment_attempts', function ($t) {
            $t->integer('id')->primary(); $t->integer('order_id'); $t->string('reservation_id')->nullable();
            $t->string('gateway_response_code')->nullable(); $t->string('verification_state')->default('pending');
            $t->string('request_state')->default('created'); $t->string('reservation_sync_state')->default('pending');
            $t->string('sale_reference_id')->nullable(); $t->string('sale_order_id')->nullable(); $t->string('gateway_order_id')->nullable();
            $t->string('settlement_state')->default('unknown'); $t->timestamp('verified_at')->nullable();
            $t->timestamp('notification_dispatched_at')->nullable(); $t->timestamp('last_reconciled_at')->nullable();
            $t->timestamp('callback_received_at')->nullable();
            $t->json('safe_response_details')->nullable(); $t->timestamps();
        });
        Schema::connection('sqlite')->create('payment_attempt_observations', function ($t) {
            $t->id(); $t->integer('payment_attempt_id'); $t->string('event_key')->unique(); $t->string('observation_type');
            $t->string('response_code')->nullable(); $t->text('identifiers')->nullable(); $t->text('details')->nullable(); $t->timestamp('observed_at'); $t->timestamps();
        });
        Schema::connection('sqlite')->create('payment_reservation_outbox', function ($t) {
            $t->id(); $t->integer('order_id'); $t->integer('payment_attempt_id'); $t->integer('decision_version'); $t->string('decision');
            $t->string('idempotency_key')->unique(); $t->text('payload'); $t->string('state')->default('pending'); $t->unsignedInteger('attempt_count')->default(0);
            $t->timestamp('available_at')->nullable(); $t->timestamp('applied_at')->nullable(); $t->text('last_error')->nullable(); $t->timestamps();
            $t->unique(['order_id', 'decision_version']);
        });
        Schema::connection('warehouse')->create('store_orders', function ($t) {
            $t->id(); $t->integer('external_order_id')->unique(); $t->string('payment_state'); $t->string('order_state');
            $t->integer('payment_decision_version')->default(0); $t->string('payment_decision_state')->default('undecided');
            $t->integer('payment_attempt_id')->nullable(); $t->timestamp('last_payment_check_at')->nullable(); $t->string('last_payment_error')->nullable(); $t->string('payment_attempt_state')->nullable();
            $t->string('laravel_sync_state')->nullable(); $t->string('last_sync_error')->nullable(); $t->timestamp('last_synced_at')->nullable(); $t->timestamps();
        });
        Schema::connection('warehouse')->create('store_reservations', function ($t) {
            $t->id(); $t->integer('store_order_id'); $t->integer('external_order_id'); $t->integer('generation')->default(1);
            $t->string('state'); $t->timestamp('paid_at')->nullable(); $t->timestamp('released_at')->nullable(); $t->timestamp('last_reconciled_at')->nullable(); $t->string('release_reason')->nullable(); $t->timestamps();
        });
        Schema::connection('warehouse')->create('store_reservation_items', function ($t) {
            $t->id(); $t->integer('reservation_id'); $t->integer('qty_reserved'); $t->integer('qty_remaining'); $t->integer('qty_released')->default(0);
            $t->string('state'); $t->timestamps();
        });
        Schema::connection('warehouse')->create('store_reservation_events', function ($t) {
            $t->id(); $t->integer('reservation_id'); $t->integer('reservation_item_id')->nullable(); $t->string('event_key')->unique();
            $t->string('event_type'); $t->integer('qty_delta')->default(0); $t->string('from_state')->nullable(); $t->string('to_state')->nullable();
            $t->string('reason')->nullable(); $t->string('actor_type'); $t->integer('actor_id')->nullable(); $t->string('external_reference')->nullable(); $t->timestamp('created_at');
        });
        Schema::connection('warehouse')->create('store_order_command_events', function ($t) {
            $t->id(); $t->string('event_key')->unique(); $t->integer('store_order_id'); $t->integer('payment_attempt_id'); $t->integer('decision_version'); $t->string('decision'); $t->string('result'); $t->timestamp('created_at');
            $t->unique(['store_order_id', 'decision_version']);
        });
        Schema::connection('warehouse')->create('store_operational_audits', function ($t) {
            $t->id(); $t->string('event_key')->unique(); $t->integer('actor_id')->nullable(); $t->string('event_type'); $t->string('entity_type');
            $t->integer('entity_id'); $t->text('reason')->nullable(); $t->text('details')->nullable(); $t->timestamp('created_at');
        });
    }

    private function seedOrder(): void
    {
        DB::table('orders')->insert(['id' => 41, 'is_payment' => false, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('payment_attempts')->insert(['id' => 71, 'order_id' => 41, 'reservation_id' => '91', 'verification_state' => 'pending', 'request_state' => 'redirected', 'created_at' => now(), 'updated_at' => now()]);
        DB::connection('warehouse')->table('store_orders')->insert(['id' => 51, 'external_order_id' => 41, 'payment_state' => 'pending', 'order_state' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        DB::connection('warehouse')->table('store_reservations')->insert(['id' => 91, 'store_order_id' => 51, 'external_order_id' => 41, 'generation' => 1, 'state' => 'held', 'created_at' => now(), 'updated_at' => now()]);
        DB::connection('warehouse')->table('store_reservation_items')->insert(['id' => 101, 'reservation_id' => 91, 'qty_reserved' => 3, 'qty_remaining' => 3, 'qty_released' => 0, 'state' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function insertOutboxCommand(int $version, string $decision, string $keySuffix, $availableAt): int
    {
        return (int) DB::table('payment_reservation_outbox')->insertGetId([
            'order_id' => 41, 'payment_attempt_id' => 71, 'decision_version' => $version, 'decision' => $decision,
            'idempotency_key' => "test:41:v{$version}:{$keySuffix}",
            'payload' => json_encode(['external_order_id' => 41, 'payment_attempt_id' => 71, 'reservation_id' => 91,
                'decision_version' => $version, 'decision' => $decision, 'reason' => 'isolated test', 'actor_type' => 'test']),
            'state' => 'pending', 'available_at' => $availableAt, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
