<?php

namespace Tests\Feature;

use App\Http\Controllers\KeepzPaymentController;
use App\Jobs\ImportKeepzSavedCard;
use App\Models\Order;
use App\Models\PaymentRequest;
use App\Services\CheckoutReservationService;
use App\Services\KeepzGatewayLifecycleService;
use App\Support\Payment\KeepzOrderSettlement;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Mockery;
use ReflectionClass;
use Tests\TestCase;

final class KeepzOrderSettlementTest extends TestCase
{
    private const PAYMENT_ID = 'aaaaaaaa-aaaa-4aaa-aaaa-aaaaaaaaaaaa';

    private CheckoutReservationService $reservations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        config(['app.key' => 'base64:'.base64_encode(str_repeat('t', 32))]);
        $this->app->forgetInstance('encrypter');
        Schema::create('orders', function (Blueprint $t): void {
            $t->id();
            $t->string('order_status')->default('failed');
            $t->string('payment_status')->default('unpaid');
            $t->string('payment_method')->default('digital_payment');
            $t->decimal('order_amount', 12, 2)->default(100);
            $t->decimal('partially_paid_amount', 12, 2)->default(0);
            $t->dateTime('canceled')->nullable();
            $t->timestamps();
        });
        Schema::create('payment_requests', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->string('attribute')->default('order');
            $t->string('attribute_id');
            $t->string('payment_method')->default('keepz');
            $t->boolean('is_paid')->default(false);
            $t->decimal('payment_amount', 12, 2)->default(100);
            $t->string('currency_code')->default('GEL');
            $t->string('transaction_id')->nullable();
            $t->text('additional_data')->nullable();
            $t->timestamps();
        });
        Schema::create('carts', function (Blueprint $t): void {
            $t->id();
            $t->integer('quantity')->default(1);
            $t->timestamps();
        });
        (require database_path('migrations/2026_12_06_100000_create_checkout_stock_reservations_table.php'))->up();
        DB::table('orders')->insert(['id' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('payment_requests')->insert(['id' => self::PAYMENT_ID, 'attribute_id' => '1',
            'created_at' => now(), 'updated_at' => now()]);
        $this->reservations = Mockery::mock(CheckoutReservationService::class)->makePartial();
        $this->app->instance(CheckoutReservationService::class, $this->reservations);
    }

    protected function tearDown(): void
    {
        foreach (['checkout_stock_reservations', 'carts', 'payment_requests', 'orders'] as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    private function payment(): PaymentRequest
    {
        return PaymentRequest::findOrFail(self::PAYMENT_ID);
    }

    private function payload(array $values = []): array
    {
        return $values + ['status' => 'SUCCESS', 'integratorOrderId' => self::PAYMENT_ID,
            'amount' => 100, 'currency' => 'GEL', 'transactionId' => 'test-receipt'];
    }

    private function fulfill(): \Closure
    {
        return static fn () => DB::table('orders')->where('id', 1)->update(['payment_status' => 'paid', 'order_status' => 'confirmed']);
    }

    private function create(callable $work)
    {
        $reflection = new ReflectionClass(KeepzPaymentController::class);

        return $reflection->getMethod('withCreationLock')->invoke($reflection->newInstanceWithoutConstructor(), self::PAYMENT_ID, $work);
    }

    public function test_duplicate_verified_receipt_fulfills_and_clears_cart_once(): void
    {
        $this->reservations->shouldReceive('markPaid')->once()->andReturnTrue();
        $this->reservations->shouldReceive('clearPaidCart')->once();
        $settlement = new KeepzOrderSettlement($this->reservations);
        $calls = 0;
        $fulfill = function () use (&$calls): void {
            $calls++;
            ($this->fulfill())();
        };
        $stale = $this->payment();
        $settlement->settle($stale, $this->payload(), $fulfill);
        $settlement->settle($stale, $this->payload(), $fulfill);
        $this->assertSame(1, $calls);
        $this->assertTrue((bool) $this->payment()->is_paid);
        $this->assertSame('test-receipt', $this->payment()->transaction_id);
    }

    public function test_explicit_save_import_is_queued_only_after_verified_settlement(): void
    {
        Queue::fake();
        $this->reservations->shouldReceive('markPaid')->once()->andReturnTrue();
        $this->reservations->shouldReceive('clearPaidCart')->once();
        $payment = $this->payment();
        $payment->additional_data = json_encode(['keepz_card_choice' => ['save' => true]]);
        $payment->saveOrFail();
        $settlement = new KeepzOrderSettlement($this->reservations);
        $settlement->settle($payment, $this->payload(['status' => 'FAILED']), $this->fulfill());
        Queue::assertNothingPushed();

        $settlement->settle($payment, $this->payload(), $this->fulfill());
        $settlement->settle($payment, $this->payload(), $this->fulfill());
        Queue::assertPushed(ImportKeepzSavedCard::class, 1);
        Queue::assertPushed(ImportKeepzSavedCard::class,
            static fn (ImportKeepzSavedCard $job) => $job->paymentId === self::PAYMENT_ID);
    }

    public function test_another_successful_attempt_preserves_receipt_without_second_fulfillment(): void
    {
        DB::table('orders')->where('id', 1)->update(['payment_status' => 'paid', 'order_status' => 'confirmed']);
        $this->reservations->shouldNotReceive('markPaid');
        $this->reservations->shouldNotReceive('clearPaidCart');
        (new KeepzOrderSettlement($this->reservations))->settle($this->payment(), $this->payload(), fn () => $this->fail('Double fulfillment'));
        $this->assertTrue((bool) $this->payment()->is_paid);
        $this->assertSame('another_attempt_already_settled', json_decode($this->payment()->additional_data, true)['keepz_settlement_review_required']);
    }

    public function test_late_paid_canceled_order_keeps_receipt_but_never_resurrects_stock_order(): void
    {
        DB::table('orders')->where('id', 1)->update(['order_status' => 'canceled', 'canceled' => now()]);
        $this->reservations->shouldReceive('markPaid')->once()->andReturnFalse();
        $this->reservations->shouldNotReceive('clearPaidCart');
        (new KeepzOrderSettlement($this->reservations))->settle($this->payment(), $this->payload(), fn () => $this->fail('Canceled order revived'));
        $this->assertTrue((bool) $this->payment()->is_paid);
        $this->assertSame('canceled', DB::table('orders')->value('order_status'));
        $this->assertSame('reservation_already_released', json_decode($this->payment()->additional_data, true)['keepz_settlement_review_required']);
    }

    public function test_wrong_identity_amount_currency_or_non_success_never_settles(): void
    {
        $this->reservations->shouldNotReceive('markPaid');
        $settlement = new KeepzOrderSettlement($this->reservations);
        foreach ([['integratorOrderId' => 'another-order'], ['amount' => 100.5], ['currency' => 'USD'], ['status' => 'PROCESSING']] as $values) {
            $settlement->settle($this->payment(), $this->payload($values), fn () => $this->fail('Unverified receipt fulfilled'));
            $this->assertFalse((bool) $this->payment()->is_paid);
        }
    }

    public function test_fulfillment_exception_rolls_back_receipt_and_order_and_can_retry(): void
    {
        $this->reservations->shouldReceive('markPaid')->twice()->andReturnTrue();
        $this->reservations->shouldReceive('clearPaidCart')->once();
        $settlement = new KeepzOrderSettlement($this->reservations);
        try {
            $settlement->settle($this->payment(), $this->payload(), function (): void {
                ($this->fulfill())();
                throw new \RuntimeException('synthetic fulfillment failure');
            });
            $this->fail('Expected failure');
        } catch (\RuntimeException $exception) {
            $this->assertSame('synthetic fulfillment failure', $exception->getMessage());
        }
        $this->assertFalse((bool) $this->payment()->is_paid);
        $this->assertSame('unpaid', DB::table('orders')->value('payment_status'));
        $settlement->settle($this->payment(), $this->payload(), $this->fulfill());
        $this->assertTrue((bool) $this->payment()->is_paid);
    }

    public function test_settlement_clears_only_matching_paid_cart_rows_once(): void
    {
        DB::table('carts')->insert(['id' => 1, 'quantity' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $values = (array) DB::table('carts')->first();
        ksort($values);
        $hash = hash('sha256', json_encode($values, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        DB::table('checkout_stock_reservations')->insert(['order_id' => 1, 'status' => 'paid', 'expires_at' => now()->addMinutes(15),
            'cart_snapshot' => json_encode([['id' => 1, 'hash' => $hash]]), 'created_at' => now(), 'updated_at' => now()]);
        $this->reservations->shouldReceive('markPaid')->once()->andReturnTrue();
        $settlement = new KeepzOrderSettlement($this->reservations);
        $settlement->settle($this->payment(), $this->payload(), $this->fulfill());
        $settlement->settle($this->payment(), $this->payload(), $this->fulfill());
        $this->assertSame(0, DB::table('carts')->count());
        $this->assertNull(DB::table('checkout_stock_reservations')->value('cart_snapshot'));
    }

    public function test_creation_lease_commits_before_provider_work_and_concurrent_call_is_blocked(): void
    {
        $this->reservations->shouldReceive('allowsPaymentCreation')->andReturnTrue();
        $calls = 0;
        $response = $this->create(function () use (&$calls) {
            $calls++;
            $this->assertSame(0, DB::transactionLevel());
            $metadata = json_decode($this->payment()->additional_data, true);
            $this->assertTrue($metadata['keepz_creation_inflight']);
            $again = $this->create(fn () => $this->fail('Concurrent create was called'));
            $this->assertSame(409, $again->getStatusCode());
            $metadata['keepz_order_url_received'] = true;
            DB::table('payment_requests')->where('id', self::PAYMENT_ID)->update(['additional_data' => json_encode($metadata)]);

            return response()->json(['test' => 'created']);
        });
        $this->assertSame(1, $calls);
        $this->assertSame(200, $response->getStatusCode());
        $metadata = json_decode($this->payment()->additional_data, true);
        $this->assertFalse($metadata['keepz_creation_inflight']);
        $this->assertFalse($metadata['keepz_creation_unknown']);
    }

    public function test_creation_transport_exception_is_unknown_and_never_automatically_replayed(): void
    {
        $this->reservations->shouldReceive('allowsPaymentCreation')->andReturnTrue();
        $response = $this->create(fn () => throw new \RuntimeException('synthetic timeout'));
        $this->assertSame(503, $response->getStatusCode());
        $metadata = json_decode($this->payment()->additional_data, true);
        $this->assertFalse($metadata['keepz_creation_inflight']);
        $this->assertTrue($metadata['keepz_creation_unknown']);
        $again = $this->create(fn () => $this->fail('Unknown create replayed'));
        $this->assertSame(409, $again->getStatusCode());
    }

    public function test_cancellation_during_creation_never_returns_the_late_checkout_url(): void
    {
        $this->reservations->shouldReceive('allowsPaymentCreation')->andReturnUsing(fn (Order $order) => $order->order_status !== 'canceled');
        $response = $this->create(function () {
            DB::table('orders')->where('id', 1)->update(['order_status' => 'canceled', 'canceled' => now()]);
            $metadata = json_decode($this->payment()->additional_data, true);
            $metadata['keepz_order_url_received'] = true;
            $metadata['keepz_checkout_url_encrypted'] = Crypt::encryptString('https://app.keepz.me/test-only');
            DB::table('payment_requests')->where('id', self::PAYMENT_ID)->update(['additional_data' => json_encode($metadata)]);

            return response()->json(['checkout_url' => 'https://app.keepz.me/test-only']);
        });
        $this->assertSame(409, $response->getStatusCode());
        $this->assertStringNotContainsString('checkout_url', $response->getContent());
        $this->assertSame('blocked', $response->getData(true)['state']);
    }

    public function test_one_cent_provider_difference_never_settles_despite_binary_float_rounding(): void
    {
        DB::table('orders')->where('id', 1)->update(['order_amount' => 10]);
        DB::table('payment_requests')->where('id', self::PAYMENT_ID)->update(['payment_amount' => 10]);
        $this->reservations->shouldNotReceive('markPaid');
        foreach ([10.01, 9.99] as $amount) {
            (new KeepzOrderSettlement($this->reservations))->settle($this->payment(), $this->payload(['amount' => $amount]),
                fn () => $this->fail('One-cent mismatch fulfilled'));
            $this->assertFalse((bool) $this->payment()->is_paid);
        }
    }

    public function test_fulfillment_failure_rolls_back_real_reservation_transition_too(): void
    {
        DB::table('checkout_stock_reservations')->insert(['order_id' => 1, 'status' => 'reserved',
            'expires_at' => now()->addMinutes(15), 'created_at' => now(), 'updated_at' => now()]);
        $realReservations = new CheckoutReservationService(Mockery::mock(KeepzGatewayLifecycleService::class));
        try {
            (new KeepzOrderSettlement($realReservations))->settle($this->payment(), $this->payload(), function (): void {
                ($this->fulfill())();
                throw new \RuntimeException('synthetic rollback');
            });
            $this->fail('Expected rollback');
        } catch (\RuntimeException $exception) {
            $this->assertSame('synthetic rollback', $exception->getMessage());
        }
        $this->assertSame('reserved', DB::table('checkout_stock_reservations')->value('status'));
        $this->assertFalse((bool) $this->payment()->is_paid);
        $this->assertSame('unpaid', DB::table('orders')->value('payment_status'));
    }
}
