<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\CheckoutPaymentIntentController;
use App\Http\Controllers\KeepzPaymentController;
use App\Models\Order;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\CheckoutReservationService;
use App\Services\CheckoutPaymentRecoveryService;
use App\Services\KeepzGatewayLifecycleService;
use App\Support\Payment\KeepzAttemptState;
use App\Services\System\BusinessSettingService;
use App\Support\Payment\WebCheckoutAccess;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Auth\RequestGuard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

final class CheckoutWebIntentTest extends TestCase
{
    private const ATTEMPT = 'aaaaaaaa-aaaa-4aaa-aaaa-aaaaaaaaaaaa';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        config(['app.key' => 'base64:'.base64_encode(str_repeat('w', 32)),
            'checkout_payments.web_origin' => 'https://mili.ge',
            'checkout_payments.keepz_checkout_hosts' => ['app.keepz.me']]);
        $this->app->forgetInstance('encrypter');
        Schema::create('orders', function (Blueprint $t): void {
            $t->string('order_type')->default('delivery'); $t->unsignedBigInteger('store_id')->default(20);
            $t->id(); $t->unsignedBigInteger('user_id')->default(7); $t->boolean('is_guest')->default(true);
            $t->string('payment_status')->default('unpaid'); $t->string('payment_method')->default('digital_payment');
            $t->string('order_status')->default('failed'); $t->decimal('order_amount', 12, 2)->default(100);
            $t->decimal('partially_paid_amount', 12, 2)->default(0); $t->dateTime('canceled')->nullable(); $t->timestamps();
        });
        Schema::create('payment_requests', function (Blueprint $t): void {
            $t->uuid('id')->primary(); $t->string('attribute')->default('order'); $t->unsignedBigInteger('attribute_id')->default(1);
            $t->string('payment_method')->default('keepz'); $t->boolean('is_paid')->default(false);
            $t->decimal('payment_amount', 12, 2)->default(100); $t->string('currency_code')->default('GEL');
            foreach (['success_hook', 'failure_hook', 'payer_id', 'receiver_id', 'payment_platform'] as $field) $t->string($field)->nullable();
            foreach (['additional_data', 'payer_information', 'receiver_information', 'external_redirect_link'] as $field) $t->text($field)->nullable();
            $t->timestamps();
        });
        DB::table('orders')->insert(['id' => 1]);
        $reservations = Mockery::mock(CheckoutReservationService::class);
        $reservations->shouldReceive('allowsPaymentCreation')->zeroOrMoreTimes()->andReturnTrue();
        $reservations->shouldReceive('register')->zeroOrMoreTimes()->andReturnNull();
        $this->app->instance(CheckoutReservationService::class, $reservations);
        $settings = Mockery::mock(BusinessSettingService::class);
        $settings->shouldReceive('value')->with('currency', false, [])->andReturn('GEL');
        $settings->shouldReceive('value')->with('business_name', false, [])->andReturn('MILI fixture');
        $this->app->instance(BusinessSettingService::class, $settings);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('payment_requests'); Schema::dropIfExists('orders');
        parent::tearDown();
    }

    private function request(bool $proof = true, array $input = []): Request
    {
        $request = Request::create('https://mili.ge/api/v1/customer/order-payment/1/intent', 'POST',
            $input + ['guest_id' => 7, 'amount' => 0.01]);
        $request->headers->set('X-Mili-Checkout-Client', 'web');
        if ($proof) {
            $response = WebCheckoutAccess::attach($request, Order::withoutGlobalScopes()->findOrFail(1), response()->json([]));
            $cookie = $response->headers->getCookies()[0];
            $request->cookies->set($cookie->getName(), $cookie->getValue());
        }
        return $request;
    }

    private function provider(?callable $callback = null): void
    {
        $controller = Mockery::mock(KeepzPaymentController::class);
        if ($callback) $controller->shouldReceive('mobileIntentById')->once()->andReturnUsing($callback);
        else $controller->shouldNotReceive('mobileIntentById');
        $this->app->instance(KeepzPaymentController::class, $controller);
    }

    public function test_numeric_guest_id_cannot_start_a_web_intent(): void
    {
        $this->provider();
        $response = app(CheckoutPaymentIntentController::class)->store($this->request(false), 1);
        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(0, DB::table('payment_requests')->count());
    }

    public function test_guest_order_proof_cannot_authorize_saving_a_card(): void
    {
        $this->provider();
        $response = app(CheckoutPaymentIntentController::class)->store($this->request(true, ['save_card' => true]), 1);
        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(0, PaymentRequest::count());
    }

    public function test_saved_card_consent_is_bound_to_the_owned_payment_attempt(): void
    {
        DB::table('orders')->where('id', 1)->update(['is_guest' => false]);
        $user = (new User())->forceFill(['id' => 7]);
        Auth::extend('keepz-fixture', fn () => new RequestGuard(fn () => $user, $this->app['request']));
        config(['auth.guards.api.driver' => 'keepz-fixture']);
        Auth::forgetGuards();
        $request = $this->request(false, ['save_card' => true]);
        $request->headers->set('Authorization', 'Bearer fixture');

        $gateway = Mockery::mock(KeepzPaymentController::class);
        $gateway->shouldReceive('savedCardScope')->andReturn('fixture-scope');
        $gateway->shouldReceive('mobileIntentById')->once()->andReturnUsing(function ($id, $intent, $choice) {
            $metadata = json_decode(PaymentRequest::findOrFail($id)->additional_data, true);
            $this->assertSame(['owner' => 7, 'scope' => 'fixture-scope', 'save' => true, 'id' => null], $choice);
            $this->assertSame($choice, $metadata['keepz_card_choice']);
            $this->assertNotEmpty($metadata['keepz_card_consent_at']);

            return response()->json(['url' => 'https://app.keepz.me/fixture']);
        });
        $this->app->instance(KeepzPaymentController::class, $gateway);
        $response = app(CheckoutPaymentIntentController::class)->store($request, 1);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertArrayNotHasKey('keepz_card_choice', $response->getData(true));

        $paymentId = PaymentRequest::firstOrFail()->id;
        $class = new \ReflectionClass(KeepzPaymentController::class);
        $legacy = $class->newInstanceWithoutConstructor();
        $this->assertSame(403, $legacy->mobileIntentById($paymentId, Request::create('/', 'GET'))->getStatusCode());
        $this->assertSame(403, $legacy->mobileIntentById($paymentId, Request::create('/', 'GET'), [
            'owner' => 7, 'scope' => 'fixture-scope', 'save' => false, 'id' => self::ATTEMPT,
        ])->getStatusCode());
    }

    public function test_missing_default_receiver_is_rejected_locally_and_retry_rechecks_the_store(): void
    {
        Http::preventStrayRequests();
        Schema::create('stores', fn (Blueprint $t) => $t->id());
        Schema::create('translations', function (Blueprint $t): void {
            $t->integer('translationable_id'); $t->string('translationable_type'); $t->string('locale');
        });
        Schema::create((new \App\Models\StoreConfig())->getTable(), fn (Blueprint $t) => $t->integer('store_id'));
        Schema::create('store_subscriptions', function (Blueprint $t): void {
            $t->id(); $t->integer('store_id'); $t->boolean('status');
        });
        Schema::create('disbursement_withdrawal_methods', function (Blueprint $t): void {
            $t->id(); $t->integer('store_id'); $t->boolean('is_default'); $t->text('method_fields');
        });
        DB::table('stores')->insert(['id' => 20]);
        DB::table('disbursement_withdrawal_methods')->insert([
            'store_id' => 20, 'is_default' => 0, 'method_fields' => '{"iban":"fixture"}',
        ]);
        $class = new \ReflectionClass(KeepzPaymentController::class);
        $controller = $class->newInstanceWithoutConstructor();
        $class->getProperty('payment')->setValue($controller, new PaymentRequest());
        $class->getProperty('config_values')->setValue($controller, (object) [
            'identifier' => 'fixture', 'integrator_id' => 'fixture', 'receiver_id' => 'fixture',
            'receiver_type' => 'BUSINESS', 'keepz_public_key' => 'fixture', 'integrator_private_key' => 'fixture',
            'split_status' => '1', 'split_fallback_to_main_receiver' => '0',
        ]);
        $this->app->instance(KeepzPaymentController::class, $controller);
        $intent = app(CheckoutPaymentIntentController::class);
        $request = $this->request();
        $result = $intent->store($request, 1);
        $this->assertSame(422, $result->getStatusCode(), $result->getContent());
        $this->assertSame('not_started', $result->getData(true)['state']);
        $this->assertSame('split_unavailable', $result->getData(true)['reason']);
        $first = PaymentRequest::firstOrFail();
        $this->assertTrue(KeepzAttemptState::rejectedBeforeDispatch($first));
        $this->assertTrue(KeepzAttemptState::closedForReplacement($first));
        $this->assertFalse(KeepzAttemptState::verifiedTerminal($first));
        $gateway = Mockery::mock(KeepzGatewayLifecycleService::class);
        $gateway->shouldNotReceive('inspect', 'cancel');
        $service = new CheckoutPaymentRecoveryService($gateway);
        $this->assertSame('ready', $service->status($request, 1)->getData(true)['state']);
        $mobile = Request::create('/', 'POST', ['guest_id' => 7, 'resume_active' => true, 'keepz_flow' => 'hosted']);
        $this->assertSame('ready', $service->prepareRetry($mobile, 1)->getData(true)['state']);
        $this->assertSame(409, $controller->mobileIntentById($first->id, $mobile)->getStatusCode());
        $this->assertSame(422, $intent->store($request, 1)->getStatusCode());
        $this->assertSame(2, PaymentRequest::count());
        $this->assertSame(0, DB::table('disbursement_withdrawal_methods')->value('is_default'));
        $this->assertSame('unpaid', DB::table('orders')->value('payment_status'));
        Http::assertNothingSent();
    }

    public function test_new_intent_commits_server_amount_before_provider_io_and_rejects_nested_return(): void
    {
        $this->provider(function ($id) {
            $this->assertSame(0, DB::transactionLevel());
            $payment = PaymentRequest::findOrFail($id);
            $this->assertSame(100.0, (float) $payment->payment_amount);
            $this->assertNotEmpty(json_decode($payment->additional_data, true)['keepz_intent_prepared_at']);
            return response()->json(['url' => 'https://app.keepz.me/fixture']);
        });
        $response = app(CheckoutPaymentIntentController::class)->store($this->request(), 1);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(100.0, (float) $response->getData(true)['amount']);
        $this->assertSame(1, DB::table('payment_requests')->count());
        $response = app(CheckoutPaymentIntentController::class)->store($this->request(true,
            ['return_url' => 'https://mili.ge/checkout?keepz_order=1&next=https://evil.test']), 1);
        $this->assertSame(422, $response->getStatusCode());
    }

    public function test_absent_unknown_attempt_is_reused_not_replaced_even_when_failure_marked(): void
    {
        DB::table('payment_requests')->insert(['id' => self::ATTEMPT, 'additional_data' => json_encode([
            'keepz_failure_handled' => 'marker', 'keepz_failure_status' => 'provider_order_absent', 'keepz_creation_unknown' => true])]);
        $this->provider(function ($id) {
            $this->assertSame(self::ATTEMPT, $id);
            return response()->json(['state' => 'unknown'], 409);
        });
        $response = app(CheckoutPaymentIntentController::class)->store($this->request(), 1);
        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame(1, DB::table('payment_requests')->count());
        $this->assertSame(self::ATTEMPT, DB::table('payment_requests')->value('id'));
    }

    public function test_review_receipt_never_looks_paid_or_starts_another_intent(): void
    {
        DB::table('payment_requests')->insert(['id' => self::ATTEMPT, 'is_paid' => true,
            'additional_data' => json_encode(['keepz_settlement_review_required' => 'paid_after_release'])]);
        $this->provider();
        $response = app(CheckoutPaymentIntentController::class)->store($this->request(), 1);
        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('review', $response->getData(true)['state']);
    }
}
