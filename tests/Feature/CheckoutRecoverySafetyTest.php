<?php

namespace Tests\Feature;

use App\CentralLogics\Helpers;
use App\Models\Order;
use App\Models\PaymentRequest;
use App\Services\CheckoutPaymentRecoveryService;
use App\Services\KeepzGatewayLifecycleService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Mockery;
use ReflectionClass;
use Tests\TestCase;

/** Only isolated SQLite fixtures and simulated provider responses; no live payment I/O. */
final class CheckoutRecoverySafetyTest extends TestCase
{
    private const PAYMENT = 'aaaaaaaa-aaaa-4aaa-aaaa-aaaaaaaaaaaa';
    private const SECOND = 'bbbbbbbb-bbbb-4bbb-bbbb-bbbbbbbbbbbb';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        Http::preventStrayRequests();
        Schema::create('orders', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('user_id')->default(11); $t->boolean('is_guest')->default(true);
            $t->string('payment_status')->default('unpaid'); $t->string('payment_method')->default('digital_payment');
            $t->string('order_status')->default('failed'); $t->decimal('order_amount')->default(100);
            foreach (['canceled', 'confirmed', 'accepted', 'processing', 'delivered', 'failed', 'pending'] as $field) $t->dateTime($field)->nullable();
            $t->timestamps();
        });
        Schema::create('payment_requests', function (Blueprint $t): void {
            $t->uuid('id')->primary(); $t->string('attribute')->default('order');
            $t->unsignedBigInteger('attribute_id')->default(1); $t->string('payment_method')->default('keepz');
            $t->boolean('is_paid')->default(false); $t->text('additional_data')->nullable(); $t->timestamps();
        });
        Schema::create('order_payments', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('order_id')->default(1); $t->string('payment_status')->default('unpaid');
            $t->string('payment_method')->default('keepz'); $t->timestamps();
        });
        (require database_path('migrations/2026_12_06_100000_create_checkout_stock_reservations_table.php'))->up();
        DB::table('orders')->insert(['id' => 1]);
        DB::table('payment_requests')->insert(['id' => self::PAYMENT, 'additional_data' => json_encode($this->closedMetadata())]);
        DB::table('checkout_stock_reservations')->insert(['order_id' => 1, 'status' => 'reserved',
            'expires_at' => now()->addMinutes(15), 'created_at' => now(), 'updated_at' => now()]);
        $helpers = Mockery::mock(Helpers::class);
        $helpers->shouldReceive('send_order_notification')->zeroOrMoreTimes()->andReturnNull();
        $this->app->instance(Helpers::class, $helpers);
    }

    protected function tearDown(): void
    {
        foreach (['checkout_stock_reservations', 'order_payments', 'payment_requests', 'orders'] as $table) Schema::dropIfExists($table);
        parent::tearDown();
    }

    private function closedMetadata(): array
    {
        return ['keepz_failure_handled' => now()->toIso8601String(), 'keepz_failure_status' => 'canceled',
            'keepz_recovery_terminal_status' => 'canceled', 'keepz_recovery_terminal_at' => now()->toIso8601String(),
            'keepz_recovery_terminal_payload' => ['integratorOrderId' => self::PAYMENT, 'status' => 'CANCELED']];
    }

    private function request(): Request
    {
        return Request::create('/api/v1/customer/order-payment/1/status', 'POST', ['guest_id' => 11]);
    }

    private function service(?callable $afterVerification = null, array $inspection = []): CheckoutPaymentRecoveryService
    {
        $gateway = Mockery::mock(KeepzGatewayLifecycleService::class);
        $gateway->shouldReceive('inspect')->once()->andReturnUsing(function () use ($afterVerification, $inspection) {
            $afterVerification?->__invoke();
            return $inspection + ['state' => 'terminal', 'provider_status' => 'canceled'];
        });
        $gateway->shouldNotReceive('cancel');
        return new CheckoutPaymentRecoveryService($gateway);
    }

    public function test_verified_closed_attempt_can_convert_to_cod_without_releasing_inventory(): void
    {
        $response = $this->service()->switchToCod($this->request(), 1);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('cash_on_delivery', DB::table('orders')->value('payment_method'));
        $this->assertSame('pending', DB::table('orders')->value('order_status'));
        $this->assertNull(DB::table('checkout_stock_reservations')->value('restored_at'));
        Http::assertNothingSent();
    }

    public function test_payment_under_reconciliation_is_not_offered_or_sent_back_to_keepz(): void
    {
        DB::table('checkout_stock_reservations')->update([
            'status' => 'needs_review',
            'cancel_requested_at' => now(),
        ]);
        $gateway = Mockery::mock(KeepzGatewayLifecycleService::class);
        $gateway->shouldNotReceive('inspect', 'cancel');
        $service = new CheckoutPaymentRecoveryService($gateway);

        $this->assertFalse(Order::withoutGlobalScopes()->whereKey(1)->withoutClosedCheckoutReservation()->exists());
        $this->assertFalse($service->recoverable($this->request())->getData(true)['recoverable']);
        $this->assertSame(409, $service->prepareRetry($this->request(), 1)->getStatusCode());
        $response = $service->switchToCod($this->request(), 1);
        $this->assertSame('payment_status_unavailable', $response->getData(true)['errors'][0]['code']);
        $this->assertSame($response->getData(true)['errors'][0]['message'], $response->getData(true)['message']);
        $this->assertSame('digital_payment', DB::table('orders')->value('payment_method'));
        $this->assertNull(DB::table('checkout_stock_reservations')->value('restored_at'));
    }

    public function test_mobile_hosted_retry_reuses_active_attempt_and_allows_closed_attempt_to_restart(): void
    {
        $request = $this->request();
        $request->merge(['resume_active' => true]);
        $active = $this->service(null, ['state' => 'active', 'provider_status' => 'initial']);
        $this->assertSame('active', $active->prepareRetry($request, 1)->getData(true)['state']);
        $this->assertSame(1, DB::table('payment_requests')->count());

        $closed = $this->service();
        $this->assertSame('ready', $closed->prepareRetry($request, 1)->getData(true)['state']);
    }

    public function test_cancellation_winning_during_verification_cannot_be_resurrected_as_cod(): void
    {
        $response = $this->service(function (): void {
            DB::table('orders')->where('id', 1)->update(['order_status' => 'canceled', 'canceled' => now()]);
            DB::table('checkout_stock_reservations')->update(['status' => 'released', 'restored_at' => now()]);
        })->switchToCod($this->request(), 1);
        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('canceled', DB::table('orders')->value('order_status'));
        $this->assertSame('digital_payment', DB::table('orders')->value('payment_method'));
        $this->assertNotNull(DB::table('checkout_stock_reservations')->value('restored_at'));
    }

    public function test_reservation_expiry_cancel_request_and_progressed_order_each_block_cod(): void
    {
        foreach (['expired', 'cancel_requested', 'reconciling', 'restored', 'progressed'] as $change) {
            DB::table('orders')->update(['order_status' => 'failed', 'confirmed' => null]);
            DB::table('checkout_stock_reservations')->update(['status' => 'reserved', 'expires_at' => now()->addMinutes(15),
                'cancel_requested_at' => null, 'restored_at' => null]);
            $response = $this->service(function () use ($change): void {
                if ($change === 'expired') DB::table('checkout_stock_reservations')->update(['expires_at' => now()->subSecond()]);
                if ($change === 'cancel_requested') DB::table('checkout_stock_reservations')->update(['cancel_requested_at' => now()]);
                if ($change === 'reconciling') DB::table('checkout_stock_reservations')->update(['status' => 'reconciling']);
                if ($change === 'restored') DB::table('checkout_stock_reservations')->update(['restored_at' => now()]);
                if ($change === 'progressed') DB::table('orders')->update(['confirmed' => now()]);
            })->switchToCod($this->request(), 1);
            $this->assertSame(409, $response->getStatusCode(), $change);
            $this->assertSame('digital_payment', DB::table('orders')->value('payment_method'), $change);
        }
    }

    public function test_new_attempt_appearing_during_verification_blocks_cod_even_if_it_is_closed(): void
    {
        $response = $this->service(function (): void {
            DB::table('payment_requests')->insert(['id' => self::SECOND, 'additional_data' => json_encode($this->closedMetadata())]);
        })->switchToCod($this->request(), 1);
        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('digital_payment', DB::table('orders')->value('payment_method'));
    }

    public function test_paid_unknown_and_absent_marked_attempts_cannot_convert_to_cod(): void
    {
        foreach ([['is_paid' => true], ['additional_data' => json_encode(['keepz_creation_unknown' => true])],
            ['additional_data' => json_encode(['keepz_failure_handled' => 'marker', 'keepz_failure_status' => 'provider_order_absent'])]] as $change) {
            DB::table('payment_requests')->update(['is_paid' => false, 'additional_data' => json_encode($this->closedMetadata())]);
            $response = $this->service(fn () => DB::table('payment_requests')->update($change))->switchToCod($this->request(), 1);
            $this->assertSame(409, $response->getStatusCode());
            $this->assertSame('digital_payment', DB::table('orders')->value('payment_method'));
        }
    }

    public function test_refunded_provider_states_are_review_not_ready_or_cod(): void
    {
        foreach (['refund_requested', 'partially_refunded', 'refunded_by_integrator', 'refunded_failed'] as $state) {
            $response = $this->service(null, ['state' => 'terminal', 'provider_status' => $state])->status($this->request(), 1);
            $this->assertSame(409, $response->getStatusCode());
            $this->assertSame('review', $response->getData(true)['state']);
        }
    }

    public function test_review_receipt_never_returns_paid_for_an_unfulfilled_order(): void
    {
        DB::table('payment_requests')->update(['is_paid' => true, 'additional_data' => json_encode([
            'keepz_settlement_review_required' => 'order_amount_changed'])]);
        $gateway = (new ReflectionClass(KeepzGatewayLifecycleService::class))->newInstanceWithoutConstructor();
        $this->assertSame('review', $gateway->inspect(PaymentRequest::findOrFail(self::PAYMENT))['state']);
        $mock = Mockery::mock(KeepzGatewayLifecycleService::class);
        $mock->shouldNotReceive('inspect');
        $response = (new CheckoutPaymentRecoveryService($mock))->status($this->request(), 1);
        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('review', $response->getData(true)['state']);
        $this->assertSame('unpaid', $response->getData(true)['payment_status']);
    }

    public function test_paid_receipt_without_a_fulfilled_order_requires_review_even_without_marker(): void
    {
        DB::table('payment_requests')->update(['is_paid' => true]);
        $gateway = (new ReflectionClass(KeepzGatewayLifecycleService::class))->newInstanceWithoutConstructor();
        $this->assertSame('review', $gateway->inspect(PaymentRequest::findOrFail(self::PAYMENT))['state']);
        DB::table('orders')->update(['payment_status' => 'paid', 'order_status' => 'confirmed']);
        $this->assertSame('paid', $gateway->inspect(PaymentRequest::findOrFail(self::PAYMENT))['state']);
    }

    public function test_post_settlement_review_is_preserved_in_status_response(): void
    {
        $response = $this->service(function (): void {
            DB::table('payment_requests')->update(['is_paid' => true, 'additional_data' => json_encode([
                'keepz_settlement_review_required' => 'order_amount_changed'])]);
        }, ['state' => 'review', 'provider_status' => 'success'])->status($this->request(), 1);
        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('review', $response->getData(true)['state']);
        $this->assertSame('unpaid', $response->getData(true)['payment_status']);
    }
}
