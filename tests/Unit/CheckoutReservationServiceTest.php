<?php

namespace Tests\Unit;

use App\Models\CheckoutStockReservation;
use App\Models\Item;
use App\Models\Order;
use App\Models\PaymentRequest;
use App\Services\CheckoutReservationService;
use App\Services\KeepzGatewayLifecycleService;
use App\Services\Marketing\FlashSaleItemService;
use App\Services\Order\OrderService;
use App\Services\System\BusinessSettingService;
use App\Traits\Item\ItemStockTrait;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\TestCase;

final class CheckoutReservationServiceTest extends TestCase
{
    private KeepzGatewayLifecycleService $gateway;

    private CheckoutReservationService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        Bus::fake();
        config(['checkout_reservations.enabled' => true, 'checkout_reservations.minutes' => 15]);
        Schema::create('modules', fn (Blueprint $t) => [$t->id(), $t->string('module_type')]);
        Schema::create('translations', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('translationable_id');
            $t->string('translationable_type');
            $t->string('locale');
            $t->string('key');
            $t->text('value');
        });
        Schema::create('orders', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('module_id');
            $t->unsignedBigInteger('store_id')->nullable();
            $t->string('order_type')->default('delivery');
            $t->string('order_status')->default('failed');
            $t->string('payment_method')->default('digital_payment');
            $t->string('payment_status')->default('unpaid');
            $t->decimal('order_amount', 12, 2)->default(100);
            $t->decimal('partially_paid_amount', 12, 2)->default(0);
            $t->boolean('is_guest')->default(true);
            $t->boolean('is_pos')->default(false);
            $t->unsignedBigInteger('user_id')->nullable();
            foreach (['canceled', 'confirmed', 'accepted', 'processing', 'delivered'] as $column) {
                $t->dateTime($column)->nullable();
            }
            $t->string('cancellation_reason')->nullable();
            $t->string('cancellation_note')->nullable();
            $t->string('canceled_by')->nullable();
            $t->decimal('flash_admin_discount_amount')->default(0);
            $t->decimal('flash_store_discount_amount')->default(0);
            $t->timestamps();
        });
        Schema::create('items', function (Blueprint $t): void {
            $t->id();
            $t->integer('stock')->default(0);
            $t->text('variations')->default('[]');
            $t->unsignedBigInteger('store_category_id')->nullable();
            $t->timestamps();
            $t->unsignedBigInteger('top_category_id')->nullable();
            $t->unsignedBigInteger('zone_id')->nullable();
        });
        Schema::create('store_categories', fn (Blueprint $t) => [$t->id(), $t->string('name')->nullable()]);
        Schema::create('order_details', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('order_id');
            $t->unsignedBigInteger('item_id')->nullable();
            $t->unsignedBigInteger('item_campaign_id')->nullable();
            $t->integer('quantity');
            $t->text('variation')->default('[]');
        });
        Schema::create('payment_requests', function (Blueprint $t): void {
            $t->string('id')->primary();
            $t->string('attribute')->default('order');
            $t->string('attribute_id');
            $t->string('payment_method')->default('keepz');
            $t->boolean('is_paid')->default(false);
            $t->text('additional_data')->nullable();
            $t->timestamps();
        });
        Schema::create('carts', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('user_id')->default(10);
            $t->integer('quantity')->default(1);
            $t->timestamps();
        });
        (require database_path('migrations/2026_12_06_100000_create_checkout_stock_reservations_table.php'))->up();
        DB::table('modules')->insert(['id' => 1, 'module_type' => 'ecommerce']);
        $flash = Mockery::mock(FlashSaleItemService::class);
        $flash->shouldReceive('findActiveRunningForItem')->andReturnNull();
        $this->app->instance(FlashSaleItemService::class, $flash);
        $this->gateway = Mockery::mock(KeepzGatewayLifecycleService::class);
        $this->service = new CheckoutReservationService($this->gateway);
        $this->app->instance(CheckoutReservationService::class, $this->service);
    }

    protected function tearDown(): void
    {
        foreach (['wallet_transactions', 'admin_wallets', 'admins', 'admin_roles', 'users', 'data_settings', 'checkout_stock_reservations', 'carts', 'payment_requests', 'order_details', 'store_categories', 'items', 'orders', 'translations', 'modules', 'addon_settings'] as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    private function order(array $values = []): Order
    {
        $id = DB::table('orders')->insertGetId($values + ['module_id' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return Order::withoutGlobalScopes()->findOrFail($id);
    }

    private function payment(Order $order, string $id = 'attempt-1', array $values = []): PaymentRequest
    {
        DB::table('payment_requests')->insert($values + ['id' => $id, 'attribute_id' => (string) $order->id,
            'additional_data' => json_encode(['keepz_order_url_received' => true]), 'created_at' => now(), 'updated_at' => now()]);

        return PaymentRequest::findOrFail($id);
    }

    private function item(int $stock = 0, array $variants = []): Item
    {
        $id = DB::table('items')->insertGetId(['stock' => $stock, 'variations' => json_encode($variants), 'created_at' => now(), 'updated_at' => now()]);

        return Item::withoutGlobalScopes()->without('storeCategory')->findOrFail($id);
    }

    private function stockOrder(): array
    {
        $order = $this->order();
        $item = $this->item();
        DB::table('order_details')->insert(['order_id' => $order->id, 'item_id' => $item->id, 'quantity' => 1]);
        $this->service->register($order, true);

        return [$order, $item];
    }

    private function stockAdjust(array $lines, bool $restore = false): void
    {
        (new class
        {
            use ItemStockTrait;
        })::reserveItemStockAtomically($lines, $restore);
    }

    private function partialWalletOrder(bool $walletEnabled = true, bool $refundEnabled = true): array
    {
        Schema::create('admins', function (Blueprint $t): void {
            $t->id();
            $t->integer('role_id')->default(1);
        });
        Schema::create('admin_roles', function (Blueprint $t): void {
            $t->id();
        });
        Schema::create('admin_wallets', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('admin_id')->unique();
            $t->decimal('digital_received', 12, 2);
            $t->timestamps();
        });
        Schema::create('users', function (Blueprint $t): void {
            $t->id();
            $t->decimal('wallet_balance', 12, 2);
            $t->integer('tenant_id')->default(0);
            $t->integer('sub_tenant_id')->default(0);
            $t->string('image')->nullable();
            $t->timestamps();
        });
        Schema::create('data_settings', function (Blueprint $t): void {
            $t->id();
            $t->string('key');
            $t->string('type');
            $t->string('value')->nullable();
        });
        Schema::create('wallet_transactions', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('transaction_id')->nullable();
            $t->string('reference');
            $t->string('transaction_type');
            $t->decimal('credit', 12, 2)->default(0);
            $t->decimal('debit', 12, 2)->default(0);
            $t->decimal('balance', 12, 2)->default(0);
            $t->decimal('admin_bonus', 12, 2)->default(0);
            $t->timestamps();
        });
        DB::table('admins')->insert(['id' => 1, 'role_id' => 1]);
        DB::table('admin_wallets')->insert(['admin_id' => 1, 'digital_received' => 100, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('users')->insert(['id' => 10, 'wallet_balance' => 10, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('data_settings')->insert(['key' => 'subscription_expiry_last_run_at', 'type' => 'notification_settings', 'value' => now()->toDateTimeString()]);
        config(['builder.wallet_features_enabled' => true]);
        $settings = Mockery::mock(BusinessSettingService::class);
        $settings->shouldReceive('value')->andReturnUsing(fn ($key) => match ($key) {
            'wallet_status' => $walletEnabled ? 1 : 0,
            'wallet_add_refund' => $refundEnabled ? 1 : 0,
            default => null,
        });
        $this->app->instance(BusinessSettingService::class, $settings);
        $order = $this->order(['payment_method' => 'partial_payment', 'payment_status' => 'partially_paid',
            'partially_paid_amount' => 20, 'is_guest' => false, 'user_id' => 10]);
        $item = $this->item();
        DB::table('order_details')->insert(['order_id' => $order->id, 'item_id' => $item->id, 'quantity' => 1]);

        return [$order, $item];
    }

    public function test_registration_is_additive_and_retries_never_extend_deadline(): void
    {
        $order = $this->order(['created_at' => now()->subDays(5)]);
        $first = $this->service->register($order);
        $this->assertSame('owner_intent', $first->source);
        $this->assertTrue($first->expires_at->between(now()->addMinutes(14), now()->addMinutes(16)));
        $first->forceFill(['expires_at' => now()->addMinute()])->save();
        $again = $this->service->register($order);
        $this->assertEquals($first->expires_at, $again->expires_at);
        $this->assertSame(1, CheckoutStockReservation::count());
    }

    public function test_partial_cod_wallet_offline_parcel_and_progressed_orders_are_not_adopted(): void
    {
        foreach ([['payment_method' => 'partial_payment', 'payment_status' => 'partially_paid'],
            ['payment_method' => 'cash_on_delivery'], ['payment_method' => 'wallet'], ['payment_method' => 'offline_payment'],
            ['order_type' => 'parcel'], ['confirmed' => now()], ['order_status' => 'processing']] as $values) {
            $this->assertNull($this->service->register($this->order($values), true));
        }
    }

    public function test_existing_partial_payment_can_continue_without_auto_tracking(): void
    {
        $order = $this->order(['payment_method' => 'partial_payment', 'payment_status' => 'partially_paid', 'partially_paid_amount' => 20]);
        $this->assertTrue($this->service->allowsPaymentCreation($order));
        $this->assertNull($this->service->register($order, true));
    }

    public function test_expired_reconciling_and_needs_review_orders_cannot_create_payments(): void
    {
        $order = $this->order();
        $reservation = $this->service->register($order, true);
        $this->assertTrue($this->service->allowsPaymentCreation($order));
        foreach (['reconciling', 'needs_review', 'released', 'paid'] as $state) {
            $reservation->forceFill(['status' => $state])->save();
            $this->assertFalse($this->service->allowsPaymentCreation($order));
        }
        $reservation->forceFill(['status' => 'reserved', 'expires_at' => now()->subSecond()])->save();
        $this->assertFalse($this->service->allowsPaymentCreation($order));
        config(['checkout_reservations.enabled' => false]);
        $this->assertFalse($this->service->allowsPaymentCreation($order), 'Disabling new enrollment must not bypass existing guards.');
    }

    public function test_all_attempts_are_checked_and_paid_older_attempt_wins(): void
    {
        [$order, $item] = $this->stockOrder();
        $this->payment($order, 'old', ['is_paid' => 1]);
        $this->payment($order, 'new');
        $this->gateway->shouldNotReceive('inspect');
        $this->assertSame('review', $this->service->cancel($order)['state']);
        $this->assertSame(0, $item->fresh()->stock);
    }

    public function test_confirmed_unsent_split_can_be_canceled_without_contacting_a_gateway(): void
    {
        [$order, $item] = $this->stockOrder();
        $this->payment($order, 'unsent', ['additional_data' => json_encode([
            'keepz_creation_rejected' => 'split_unavailable', 'keepz_creation_inflight' => false,
            'keepz_creation_unknown' => false, 'keepz_creation_nonce' => 'first',
            'keepz_creation_started_at' => 'time', 'keepz_intent_prepared_at' => 'time',
        ])]);
        $this->gateway->shouldNotReceive('inspect', 'cancel');
        $this->assertSame('canceled', $this->service->cancel($order)['state']);
        $this->assertSame('canceled', $this->service->cancel($order)['state']);
        $this->assertSame(1, $item->fresh()->stock);
    }

    public function test_terminal_failure_restores_stock_and_repeated_stale_cancel_is_noop(): void
    {
        [$order, $item] = $this->stockOrder();
        $this->payment($order);
        $this->gateway->shouldReceive('inspect')->once()->andReturnUsing(function () {
            $this->assertSame(0, DB::transactionLevel(), 'No SQL lock may span provider I/O.');

            return ['state' => 'terminal', 'provider_status' => 'failed'];
        });
        $this->assertSame('canceled', $this->service->cancel($order)['state']);
        $this->assertSame(1, $item->fresh()->stock);
        $this->assertSame('canceled', $this->service->cancel($order)['state']);
        $this->assertFalse(app(OrderService::class)->cancel($order));
        $this->assertSame(1, $item->fresh()->stock);
        $this->assertNotNull(CheckoutStockReservation::first()->restored_at);
    }

    public function test_active_attempt_is_canceled_and_verified_before_stock_release(): void
    {
        [$order, $item] = $this->stockOrder();
        $this->payment($order);
        $this->gateway->shouldReceive('inspect')->once()->ordered()->andReturn(['state' => 'active', 'provider_status' => 'processing']);
        $this->gateway->shouldReceive('cancel')->once()->ordered()->andReturnUsing(function () {
            $this->assertSame(0, DB::transactionLevel());

            return ['state' => 'terminal', 'provider_status' => 'canceled'];
        });
        $this->gateway->shouldReceive('inspect')->once()->ordered()->andReturn(['state' => 'terminal', 'provider_status' => 'canceled']);
        $this->assertSame('canceled', $this->service->cancel($order)['state']);
        $this->assertSame(1, $item->fresh()->stock);
    }

    public function test_unknown_foreign_refund_and_notfound_evidence_never_release_stock(): void
    {
        foreach ([['state' => 'unknown'], ['state' => 'absent', 'provider_status' => 'not_found'],
            ['state' => 'terminal', 'provider_status' => 'refunded_by_integrator']] as $index => $result) {
            [$order, $item] = $this->stockOrder();
            $this->payment($order, 'unknown-'.$index);
            $this->gateway->shouldReceive('inspect')->once()->andReturn($result);
            $this->assertSame('unknown', $this->service->cancel($order)['state']);
            $this->assertSame(0, $item->fresh()->stock);
        }
        [$order, $item] = $this->stockOrder();
        $this->payment($order, 'foreign', ['payment_method' => 'other_gateway']);
        $this->assertSame('foreign_gateway_attempt', $this->service->cancel($order)['reason']);
        $this->assertSame(0, $item->fresh()->stock);
    }

    public function test_verified_keepz_cancel_releases_stock_when_followup_status_is_not_found(): void
    {
        [$order, $item] = $this->stockOrder();
        $payment = $this->payment($order);
        $gateway = $this->gatewayWithMockedTransport();
        $gateway->shouldReceive('sendEncryptedRequest')->with('GET', '/api/integrator/order/status', Mockery::any())
            ->once()->ordered()->andReturn(['status' => 'INITIAL', 'integratorOrderId' => $payment->id]);
        $gateway->shouldReceive('sendEncryptedRequest')->with('DELETE', '/api/integrator/order/cancel', Mockery::any())
            ->once()->ordered()->andReturn(['status' => 'CANCELLED', 'integratorOrderId' => $payment->id]);
        $gateway->shouldReceive('sendEncryptedRequest')->with('GET', '/api/integrator/order/status', Mockery::any())
            ->times(3)->ordered()->andReturn(['statusCode' => 6005]);
        $service = new CheckoutReservationService($gateway);

        $this->assertSame('canceled', $service->cancel($order)['state']);
        $this->assertSame('canceled', $order->fresh()->order_status);
        $this->assertSame(1, $item->fresh()->stock);

        $this->assertSame('already_canceled', $service->cancel($order)['reason']);
        $this->assertSame(1, $item->fresh()->stock);
    }

    public function test_owner_cancel_of_issued_missing_session_requires_exact_keepz_receipt(): void
    {
        $gateway = $this->gatewayWithMockedTransport();
        $service = new CheckoutReservationService($gateway);
        foreach ([true, false] as $hasReceipt) {
            [$order, $item] = $this->stockOrder();
            $payment = $this->payment($order, $hasReceipt ? 'matching' : 'missing', [
                'additional_data' => json_encode(['keepz_order_url_received' => true]),
            ]);
            $gateway->shouldReceive('sendEncryptedRequest')->with('GET', '/api/integrator/order/status', Mockery::any())
                ->times(3)->ordered()->andReturn(['statusCode' => 6005]);
            $gateway->shouldReceive('sendEncryptedRequest')->with('DELETE', '/api/integrator/order/cancel', Mockery::any())
                ->once()->ordered()->andReturn($hasReceipt
                    ? ['status' => 'CANCELLED', 'integratorOrderId' => $payment->id]
                    : ['statusCode' => 6006]);
            $gateway->shouldReceive('sendEncryptedRequest')->with('GET', '/api/integrator/order/status', Mockery::any())
                ->times(3)->ordered()->andReturn(['statusCode' => 6005]);

            $this->assertSame($hasReceipt ? 'canceled' : 'unknown', $service->cancel($order)['state']);
            $this->assertSame($hasReceipt ? 1 : 0, $item->fresh()->stock);
        }
    }

    public function test_active_keepz_status_allows_an_issued_session_to_recover_after_not_found(): void
    {
        [$order] = $this->stockOrder();
        $payment = $this->payment($order, 'temporary-absence', [
            'additional_data' => json_encode(['keepz_order_url_received' => true]),
        ]);
        $gateway = $this->gatewayWithMockedTransport();
        $gateway->shouldReceive('sendEncryptedRequest')->with('GET', '/api/integrator/order/status', Mockery::any())
            ->times(3)->ordered()->andReturn(['statusCode' => 6005]);
        $gateway->shouldReceive('sendEncryptedRequest')->with('GET', '/api/integrator/order/status', Mockery::any())
            ->once()->ordered()->andReturn(['status' => 'INITIAL', 'integratorOrderId' => $payment->id]);

        $this->assertSame('absent', $gateway->inspect($payment)['state']);
        $this->assertSame('active', $gateway->inspect($payment->fresh())['state']);
        $this->assertArrayNotHasKey('keepz_failure_handled', json_decode($payment->fresh()->additional_data, true));
    }

    public function test_keepz_not_found_requires_a_stored_cancellation_receipt_for_the_same_attempt(): void
    {
        $gateway = $this->gatewayWithMockedTransport();
        $gateway->shouldReceive('sendEncryptedRequest')->with('GET', '/api/integrator/order/status', Mockery::any())
            ->times(9)->andReturn(['statusCode' => 6005]);
        $service = new CheckoutReservationService($gateway);

        foreach ([
            ['attempt-1', null, 'unknown', 0],
            ['attempt-2', 'other-attempt', 'unknown', 0],
            ['attempt-3', 'attempt-3', 'canceled', 1],
        ] as [$attemptId, $receiptId, $state, $stock]) {
            [$order, $item] = $this->stockOrder();
            $metadata = ['keepz_failure_status' => 'provider_order_absent'];
            if ($receiptId !== null) {
                $metadata += [
                    'keepz_recovery_terminal_at' => now()->toIso8601String(),
                    'keepz_recovery_terminal_status' => 'canceled',
                    'keepz_recovery_terminal_payload' => ['status' => 'CANCELLED', 'integratorOrderId' => $receiptId],
                ];
            }
            $this->payment($order, $attemptId, ['additional_data' => json_encode($metadata)]);

            $this->assertSame($state, $service->cancel($order)['state']);
            $this->assertSame($stock, $item->fresh()->stock);
        }
    }

    private function gatewayWithMockedTransport(): KeepzGatewayLifecycleService
    {
        Schema::create('addon_settings', function (Blueprint $table): void {
            $table->string('key_name');
            $table->string('settings_type');
            $table->string('mode');
            $table->text('test_values');
        });
        DB::table('addon_settings')->insert([
            'key_name' => 'keepz',
            'settings_type' => 'payment_config',
            'mode' => 'test',
            'test_values' => json_encode([
                'identifier' => 'test',
                'integrator_id' => 'test',
                'keepz_public_key' => 'test',
                'integrator_private_key' => 'test',
            ]),
        ]);

        return Mockery::mock(KeepzGatewayLifecycleService::class, [])->makePartial()->shouldAllowMockingProtectedMethods();
    }

    public function test_channel_cancellation_uses_keepz_verification_and_restores_only_once(): void
    {
        $orderService = app(OrderService::class);
        foreach (['admin', 'store', 'deliveryman', 'customer'] as $actor) {
            [$order, $item] = $this->stockOrder();
            $attempt = $this->payment($order, 'cancel-'.$actor);
            $this->gateway->shouldReceive('inspect')
                ->withArgs(fn (PaymentRequest $payment) => $payment->id === $attempt->id)
                ->twice()->andReturn(
                    ['state' => 'unknown'],
                    ['state' => 'terminal', 'provider_status' => 'failed']
                );
            $this->gateway->shouldNotReceive('cancel');
            $this->assertFalse($orderService->cancel($order), 'Legacy direct cancellation must not bypass verification');
            $this->assertSame(409, $orderService->cancelFromChannel($order, ['reason' => 'test'], $actor)['status_code']);
            $this->assertSame(0, (int) $item->fresh()->stock);
            $this->assertSame(200, $orderService->cancelFromChannel($order, ['reason' => 'test'], $actor)['status_code']);
            $this->assertSame($actor, $order->fresh()->canceled_by);
            $this->assertSame(1, (int) $item->fresh()->stock);
            $this->assertSame(200, $orderService->cancelFromChannel($order->fresh(), [], $actor)['status_code']);
            $this->assertSame(1, (int) $item->fresh()->stock);
        }
    }

    public function test_automatic_expiry_never_cancels_a_processing_payment(): void
    {
        [$order, $item] = $this->stockOrder();
        $this->payment($order);
        $this->gateway->shouldNotReceive('cancel');
        $this->gateway->shouldReceive('inspect')->twice()->andReturn(
            ['state' => 'active', 'provider_status' => 'processing'],
            ['state' => 'terminal', 'provider_status' => 'expired']
        );

        $this->travel(16)->minutes();
        try {
            $this->assertSame('payment_processing', $this->service->cancel($order, [], true)['reason']);
            $reservation = CheckoutStockReservation::where('order_id', $order->id)->firstOrFail();
            $this->assertSame('reserved', $reservation->status);
            $this->assertTrue($reservation->next_check_at->isFuture());
            $this->assertSame('failed', $order->fresh()->order_status);
            $this->assertSame(0, (int) $item->fresh()->stock);
            $this->assertFalse($this->service->allowsPaymentCreation($order->fresh()));
            $this->travel(2)->minutes();
            $this->assertSame('canceled', $this->service->cancel($order, [], true)['state']);
            $this->assertSame(1, (int) $item->fresh()->stock);
        } finally {
            $this->travelBack();
        }
    }

    public function test_automatic_expiry_can_cancel_initial_and_waits_for_confirmed_release(): void
    {
        [$order, $item] = $this->stockOrder();
        $this->payment($order);
        $this->gateway->shouldReceive('inspect')->once()->ordered()
            ->andReturn(['state' => 'active', 'provider_status' => 'initial']);
        $this->gateway->shouldReceive('cancel')->once()->ordered()
            ->andReturn(['state' => 'terminal', 'provider_status' => 'canceled']);
        $this->gateway->shouldReceive('inspect')->once()->ordered()
            ->andReturn(['state' => 'terminal', 'provider_status' => 'canceled']);

        $this->travel(16)->minutes();
        try {
            $this->assertSame('canceled', $this->service->cancel($order, [], true)['state']);
            $this->assertSame(1, (int) $item->fresh()->stock);
        } finally {
            $this->travelBack();
        }
    }

    public function test_native_checkout_reservation_without_an_attempt_expires_and_releases_once(): void
    {
        [$order, $item] = $this->stockOrder();
        $service = $this->service;
        $this->gateway->shouldNotReceive('inspect', 'cancel');
        $this->assertSame('not_due', $service->cancel($order, [], true)['reason']);
        $this->travel(16)->minutes();
        try {
            $this->assertContains($order->id, $service->dueOrderIds());
            $this->assertSame('canceled', $service->cancel($order, [], true)['state']);
            $this->assertSame(1, (int) $item->fresh()->stock);
            $this->assertSame('already_canceled', $service->cancel($order, [], true)['reason']);
            $this->assertSame(1, (int) $item->fresh()->stock);
        } finally {
            $this->travelBack();
        }
    }

    public function test_provider_creation_inflight_blocks_cancel_without_provider_calls(): void
    {
        [$order, $item] = $this->stockOrder();
        $this->payment($order, 'inflight', ['additional_data' => json_encode(['keepz_creation_inflight' => true])]);
        $this->gateway->shouldNotReceive('inspect');
        $this->gateway->shouldNotReceive('cancel');
        $this->assertSame('provider_creation_inflight', $this->service->cancel($order)['reason']);
        $this->assertSame(0, $item->fresh()->stock);
    }

    public function test_expired_creation_only_releases_stock_after_provider_verifies_terminal(): void
    {
        foreach ([
            ['state' => 'absent', 'provider_status' => 'not_found'],
            ['state' => 'terminal', 'provider_status' => 'expired'],
        ] as $index => $inspection) {
            [$order, $item] = $this->stockOrder();
            $payment = $this->payment($order, 'expired-creation-'.$index, ['additional_data' => json_encode([
                'keepz_creation_inflight' => true,
                'keepz_creation_started_at' => now()->subMinutes(4)->toIso8601String(),
            ])]);
            $this->gateway->shouldReceive('inspect')->once()
                ->withArgs(fn (PaymentRequest $attempt) => $attempt->id === $payment->id)
                ->andReturn($inspection);
            $this->gateway->shouldNotReceive('cancel');
            $this->assertSame($index ? 'canceled' : 'unknown', $this->service->cancel($order)['state']);
            $this->assertSame($index, (int) $item->fresh()->stock);
            $this->assertTrue(json_decode($payment->fresh()->additional_data, true)['keepz_creation_unknown']);
        }
    }

    public function test_new_unstarted_durable_attempt_and_empty_new_order_can_be_revoked(): void
    {
        foreach ([false, true] as $prepared) {
            [$order, $item] = $this->stockOrder();
            if ($prepared) {
                $this->payment($order, 'prepared', ['additional_data' => json_encode(['keepz_intent_prepared_at' => now()->toIso8601String()])]);
            }
            $this->assertSame('canceled', $this->service->cancel($order)['state']);
            $this->assertSame(1, $item->fresh()->stock);
        }
    }

    public function test_legacy_missing_creation_evidence_requires_manual_review(): void
    {
        $order = $this->order();
        $this->service->register($order);
        $this->assertSame('legacy_creation_evidence_missing', $this->service->cancel($order)['reason']);
        $this->assertSame('failed', $order->fresh()->order_status);
    }

    public function test_paid_callback_racing_final_verification_prevents_restore(): void
    {
        [$order, $item] = $this->stockOrder();
        $payment = $this->payment($order);
        $this->gateway->shouldReceive('inspect')->once()->andReturnUsing(function () use ($payment) {
            DB::table('payment_requests')->where('id', $payment->id)->update(['is_paid' => true]);

            return ['state' => 'terminal', 'provider_status' => 'failed'];
        });
        $this->assertSame('review', $this->service->cancel($order)['state']);
        $this->assertSame(0, $item->fresh()->stock);
    }

    public function test_changed_lease_or_new_attempt_blocks_stale_cancellation_result(): void
    {
        [$order, $item] = $this->stockOrder();
        $this->payment($order);
        $this->gateway->shouldReceive('inspect')->once()->andReturnUsing(function () use ($order) {
            CheckoutStockReservation::where('order_id', $order->id)->update(['lease_token' => 'different-worker']);

            return ['state' => 'terminal', 'provider_status' => 'failed'];
        });
        $this->assertSame('lease_changed', $this->service->cancel($order)['reason']);
        $this->assertSame(0, $item->fresh()->stock);
    }

    public function test_late_paid_receipt_after_release_does_not_resurrect_order(): void
    {
        [$order, $item] = $this->stockOrder();
        $this->service->cancel($order);
        $this->assertFalse($this->service->markPaid($order));
        $this->assertSame('canceled', $order->fresh()->order_status);
        $this->assertSame(1, $item->fresh()->stock);
        $this->assertSame('needs_review', CheckoutStockReservation::first()->status);
    }

    public function test_atomic_reservation_uses_fresh_stock_and_aggregates_all_variants(): void
    {
        $item = $this->item(2, [['type' => 'black', 'stock' => 1], ['type' => 'white', 'stock' => 1]]);
        $stale = clone $item;
        DB::transaction(fn () => $this->stockAdjust([
            ['item' => $item, 'quantity' => 1, 'variant' => 'black'],
            ['item' => $stale, 'quantity' => 1, 'variant' => 'white'],
        ]));
        $this->assertSame(0, $item->fresh()->stock);
        $this->assertSame([0, 0], array_column(json_decode($item->fresh()->variations, true), 'stock'));
        try {
            DB::transaction(fn () => $this->stockAdjust([['item' => $stale, 'quantity' => 1]]));
            $this->fail('A stale last-unit snapshot must not oversell.');
        } catch (ValidationException) {
            $this->assertSame(0, $item->fresh()->stock);
        }
    }

    public function test_atomic_multi_item_failure_rolls_back_prior_decrements(): void
    {
        $one = $this->item(1);
        $empty = $this->item();
        try {
            DB::transaction(fn () => $this->stockAdjust([
                ['item' => $one, 'quantity' => 1], ['item' => $empty, 'quantity' => 1],
            ]));
            $this->fail('Expected stock rejection.');
        } catch (ValidationException) {
            $this->assertSame(1, $one->fresh()->stock);
            $this->assertSame(0, $empty->fresh()->stock);
        }
    }

    public function test_same_variant_combined_quantity_cannot_exceed_variant_stock(): void
    {
        $item = $this->item(4, [['type' => 'black', 'stock' => 1]]);
        $this->expectException(ValidationException::class);
        DB::transaction(fn () => $this->stockAdjust([
            ['item' => $item, 'quantity' => 1, 'variant' => 'black'],
            ['item' => clone $item, 'quantity' => 1, 'variant' => 'black'],
        ]));
    }

    public function test_pending_web_cart_is_preserved_and_only_unchanged_paid_rows_are_deleted(): void
    {
        $order = $this->order();
        foreach ([1, 2] as $id) {
            DB::table('carts')->insert(['id' => $id, 'quantity' => 1, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->service->register($order, true, [1, 2]);
        $this->assertSame(2, DB::table('carts')->count());
        DB::table('carts')->where('id', 2)->update(['quantity' => 3]);
        DB::table('carts')->insert(['id' => 3, 'quantity' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertTrue($this->service->markPaid($order));
        $this->service->clearPaidCart($order);
        $this->assertSame([2, 3], DB::table('carts')->orderBy('id')->pluck('id')->all());
        $this->service->clearPaidCart($order);
        $this->assertSame(2, DB::table('carts')->count());
    }

    public function test_web_food_cart_can_be_tracked_but_plain_native_food_is_not_adopted(): void
    {
        DB::table('modules')->insert(['id' => 2, 'module_type' => 'food']);
        $order = $this->order(['module_id' => 2]);
        $this->assertNull($this->service->register($order, true));
        DB::table('carts')->insert(['id' => 1, 'quantity' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNotNull($this->service->register($order, true, [1]));
        $this->assertSame('canceled', $this->service->cancel($order)['state']);
        $this->assertSame(1, DB::table('carts')->count(), 'Cancellation never deletes the saved cart.');
    }

    public function test_sweep_is_due_bounded_and_never_adopts_old_orders(): void
    {
        $old = $this->order(['created_at' => now()->subDays(10)]);
        [$order] = $this->stockOrder();
        $reservation = CheckoutStockReservation::where('order_id', $order->id)->first();
        $this->assertSame([], $this->service->dueOrderIds());
        $reservation->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->assertSame([$order->id], $this->service->dueOrderIds(1));
        $this->assertFalse(CheckoutStockReservation::where('order_id', $old->id)->exists());
        $this->assertSame('canceled', $this->service->cancel($order, [], true)['state']);
        $this->assertSame([], $this->service->dueOrderIds());
    }

    public function test_explicit_native_food_cancellation_can_reconcile_without_stock_writes(): void
    {
        DB::table('modules')->insert(['id' => 2, 'module_type' => 'food']);
        $order = $this->order(['module_id' => 2]);
        $this->payment($order);
        $this->gateway->shouldReceive('inspect')->once()->andReturn(['state' => 'terminal', 'provider_status' => 'canceled']);
        $this->assertSame('canceled', $this->service->cancel($order)['state']);
        $this->assertSame('owner_intent_nonstock', CheckoutStockReservation::first()->source);
        $this->assertSame(0, DB::table('items')->count());
    }

    public function test_catalog_variant_edit_during_payment_retains_stock_and_returns_safe_review(): void
    {
        [$order, $item] = $this->stockOrder();
        DB::table('order_details')->where('order_id', $order->id)->update(['variation' => '[{"type":"removed"}]']);
        $this->assertSame('stock_restore_requires_review', $this->service->cancel($order)['reason']);
        $this->assertSame(0, $item->fresh()->stock);
        $this->assertSame('failed', $order->fresh()->order_status);
        $this->assertSame('needs_review', CheckoutStockReservation::first()->status);
    }

    public function test_requested_cancel_is_retried_after_backoff_before_original_deadline(): void
    {
        [$order] = $this->stockOrder();
        $this->payment($order);
        $this->gateway->shouldReceive('inspect')->once()->andReturn(['state' => 'unknown']);
        $this->service->cancel($order);
        $this->assertSame([], $this->service->dueOrderIds());
        $this->travel(2)->minutes();
        try {
            $this->assertSame([$order->id], $this->service->dueOrderIds());
            $this->assertTrue(CheckoutStockReservation::first()->expires_at->isFuture());
        } finally {
            $this->travelBack();
        }
    }

    public function test_new_attempt_appearing_during_inspection_prevents_restore(): void
    {
        [$order, $item] = $this->stockOrder();
        $this->payment($order);
        $this->gateway->shouldReceive('inspect')->once()->andReturnUsing(function () use ($order) {
            $this->payment($order, 'unexpected-new-attempt');

            return ['state' => 'terminal', 'provider_status' => 'failed'];
        });
        $this->assertSame('payment_attempts_changed', $this->service->cancel($order)['reason']);
        $this->assertSame(0, $item->fresh()->stock);
    }

    public function test_explicit_partial_cancel_runs_real_wallet_refund_and_restore_only_once(): void
    {
        [$order, $item] = $this->partialWalletOrder();
        DB::beginTransaction();
        try {
            $this->assertTrue(app(OrderService::class)->cancel($order));
            $this->assertSame(1, DB::table('wallet_transactions')->count());
        } finally {
            DB::rollBack();
            $order->refresh();
        }
        $this->assertSame(0, DB::table('wallet_transactions')->count());
        $this->assertNull($this->service->register($order, true));
        $this->assertSame([], $this->service->dueOrderIds());
        $this->payment($order);
        $this->gateway->shouldReceive('inspect')->once()->andReturn(['state' => 'terminal', 'provider_status' => 'canceled']);
        $this->assertSame('canceled', $this->service->cancel($order)['state']);
        $this->assertSame('owner_partial_cancel', CheckoutStockReservation::first()->source);
        $this->assertSame(30.0, (float) DB::table('users')->value('wallet_balance'));
        $this->assertSame(80.0, (float) DB::table('admin_wallets')->value('digital_received'));
        $this->assertSame(1, DB::table('wallet_transactions')->count());
        $this->assertSame(20.0, (float) DB::table('wallet_transactions')->value('credit'));
        $this->assertSame(1, $item->fresh()->stock);
        $this->assertSame('canceled', $this->service->cancel($order)['state']);
        $this->assertSame(1, DB::table('wallet_transactions')->count());
        $this->assertSame(30.0, (float) DB::table('users')->value('wallet_balance'));
        $this->assertSame(1, $item->fresh()->stock);
    }

    public function test_unknown_partial_payment_never_refunds_wallet_or_releases_stock(): void
    {
        [$order, $item] = $this->partialWalletOrder();
        $this->payment($order);
        $this->gateway->shouldReceive('inspect')->once()->andReturn(['state' => 'unknown']);
        $this->assertSame('unknown', $this->service->cancel($order)['state']);
        $this->assertSame(10.0, (float) DB::table('users')->value('wallet_balance'));
        $this->assertSame(100.0, (float) DB::table('admin_wallets')->value('digital_received'));
        $this->assertSame(0, DB::table('wallet_transactions')->count());
        $this->assertSame(0, $item->fresh()->stock);
        $this->assertFalse($this->service->allowsPaymentCreation($order));
    }

    public function test_failed_real_partial_wallet_credit_rolls_back_order_stock_and_admin_balance(): void
    {
        [$order, $item] = $this->partialWalletOrder(false);
        $this->payment($order);
        $this->gateway->shouldReceive('inspect')->once()->andReturn(['state' => 'terminal', 'provider_status' => 'canceled']);
        $this->assertSame('unknown', $this->service->cancel($order)['state']);
        $this->assertSame(0, $item->fresh()->stock);
        $this->assertSame('failed', $order->fresh()->order_status);
        $this->assertSame(100.0, (float) DB::table('admin_wallets')->value('digital_received'));
        $this->assertSame(10.0, (float) DB::table('users')->value('wallet_balance'));
        $this->assertSame(0, DB::table('wallet_transactions')->count());
        $this->assertSame('needs_review', CheckoutStockReservation::first()->status);
    }

    public function test_disabled_partial_refund_policy_cannot_silently_commit_without_credit(): void
    {
        [$order, $item] = $this->partialWalletOrder(true, false);
        $this->payment($order);
        $this->gateway->shouldReceive('inspect')->once()->andReturn(['state' => 'terminal', 'provider_status' => 'canceled']);
        $this->assertSame('unknown', $this->service->cancel($order)['state']);
        $this->assertSame(0, $item->fresh()->stock);
        $this->assertSame('failed', $order->fresh()->order_status);
        $this->assertSame(100.0, (float) DB::table('admin_wallets')->value('digital_received'));
        $this->assertSame(0, DB::table('wallet_transactions')->count());
    }

    public function test_final_attempt_metadata_drift_requires_review_before_restoration(): void
    {
        [$order, $item] = $this->stockOrder();
        $payment = $this->payment($order);
        $this->gateway->shouldReceive('inspect')->once()->andReturnUsing(function () use ($payment) {
            DB::table('payment_requests')->where('id', $payment->id)->update(['additional_data' => json_encode(['keepz_creation_inflight' => true])]);

            return ['state' => 'terminal', 'provider_status' => 'failed'];
        });
        $this->assertSame('payment_evidence_changed', $this->service->cancel($order)['reason']);
        $this->assertSame(0, $item->fresh()->stock);
    }

    public function test_receipt_under_review_never_reports_paid_or_releases_inventory_on_cancel(): void
    {
        [$order, $item] = $this->stockOrder();
        $this->payment($order, 'review', ['is_paid' => 1, 'additional_data' => json_encode([
            'keepz_settlement_review_required' => 'order_amount_changed',
        ])]);
        $this->gateway->shouldNotReceive('inspect');
        $this->assertSame('review', $this->service->cancel($order)['state']);
        $this->assertSame('review', $this->service->cancel($order)['state']);
        $this->assertSame('unpaid', $order->fresh()->payment_status);
        $this->assertSame(0, $item->fresh()->stock);
        $this->assertSame('needs_review', CheckoutStockReservation::first()->status);
        $this->assertNull(CheckoutStockReservation::first()->restored_at);
    }

    public function test_unmarked_legacy_prepared_row_is_not_safe_absence_evidence(): void
    {
        [$order, $item] = $this->stockOrder();
        $this->payment($order, 'legacy', ['additional_data' => '{}']);
        $this->gateway->shouldReceive('inspect')->once()->andReturn(['state' => 'absent']);
        $this->assertSame('unknown', $this->service->cancel($order)['state']);
        $this->assertSame(0, $item->fresh()->stock);
    }

    public function test_verified_full_partial_completion_wins_without_wallet_refund(): void
    {
        [$order, $item] = $this->partialWalletOrder();
        $payment = $this->payment($order);
        $this->gateway->shouldReceive('inspect')->once()->andReturnUsing(function () use ($order, $payment) {
            DB::table('payment_requests')->where('id', $payment->id)->update(['is_paid' => true]);
            DB::table('orders')->where('id', $order->id)->update(['payment_status' => 'paid', 'order_status' => 'confirmed']);

            return ['state' => 'paid'];
        });
        $this->assertSame('paid', $this->service->cancel($order)['state']);
        $this->assertSame(0, DB::table('wallet_transactions')->count());
        $this->assertSame(10.0, (float) DB::table('users')->value('wallet_balance'));
        $this->assertSame(0, $item->fresh()->stock);
        $this->assertSame('paid', $order->fresh()->payment_status);
    }

    public function test_marked_never_started_partial_attempt_can_be_revoked_and_refunded(): void
    {
        [$order, $item] = $this->partialWalletOrder();
        $this->payment($order, 'prepared-partial', ['additional_data' => json_encode(['keepz_intent_prepared_at' => now()->toIso8601String()])]);
        $this->gateway->shouldNotReceive('inspect');
        $this->gateway->shouldNotReceive('cancel');
        $this->assertSame('canceled', $this->service->cancel($order)['state']);
        $this->assertSame(30.0, (float) DB::table('users')->value('wallet_balance'));
        $this->assertSame(1, $item->fresh()->stock);
    }
}
