<?php

namespace Tests\Unit;

use App\Http\Controllers\Api\V1\DeliveryMan\Order\OrderController;
use App\Http\Middleware\DmTokenIsValid;
use App\Http\Resources\DeliveryMan\Order\OrderResource;
use App\Jobs\Notification\SendPushNotification;
use App\Models\DeliveryMan;
use App\Models\Order;
use App\Services\Order\OrderDeliveryOtp;
use App\Services\Order\OrderPaymentService;
use App\Services\Order\OrderService;
use App\Services\Payment\SettingService;
use App\Services\System\BusinessSettingService;
use App\Support\Notification\NotificationConfig;
use App\Support\Notification\NotificationGate;
use App\Support\Notification\NotificationMode;
use App\Support\Notification\Sms;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

final class OrderDeliveryOtpTest extends TestCase
{
    private bool $verification = true;
    private Order $order;
    private OrderService $orders;
    private OrderDeliveryOtp $otp;
    private DeliveryMan $courier;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        self::assertSame('sqlite', DB::connection()->getDriverName());
        self::assertSame(':memory:', DB::connection()->getDatabaseName());
        config(['cache.default' => 'array', 'api_cache.store' => 'array', 'get_payment_publish_status' => []]);
        Http::preventStrayRequests();
        Bus::fake();
        NotificationConfig::useMode(NotificationMode::Queue);
        $this->mock(BusinessSettingService::class)->shouldReceive('value')
            ->andReturnUsing(fn ($key) => $key === 'order_delivery_verification' ? (int) $this->verification : null);
        $this->mock(SettingService::class)->shouldReceive('smsGatewayConfigs')->andReturn([
            'ubill_ge' => ['status' => 1, 'brand_id' => 1, 'api_key' => 'fake', 'otp_template' => 'Test #OTP#'],
        ]);

        DB::statement('CREATE TABLE notification_settings (id INTEGER PRIMARY KEY, type TEXT, key TEXT,
            module_type TEXT, mail_status TEXT, sms_status TEXT, push_notification_status TEXT)');
        DB::statement('CREATE TABLE orders (id INTEGER PRIMARY KEY, order_type TEXT, order_status TEXT,
            delivery_man_id INTEGER, user_id INTEGER, is_guest INTEGER, otp TEXT, receiver_details TEXT,
            delivery_address TEXT, picked_up TEXT, delivered TEXT, updated_at TEXT)');
        DB::statement('CREATE TABLE users (id INTEGER PRIMARY KEY, cm_firebase_token TEXT, current_language_key TEXT)');
        DB::statement('CREATE TABLE user_notifications (id INTEGER PRIMARY KEY, user_id INTEGER, data TEXT,
            created_at TEXT, updated_at TEXT)');
        DB::table('orders')->insert([
            'id' => 101, 'order_type' => 'parcel', 'order_status' => 'picked_up', 'delivery_man_id' => 8,
            'user_id' => 17, 'is_guest' => 1, 'otp' => '4729',
            'delivery_address' => json_encode(['contact_person_number' => '500000001']),
            'receiver_details' => json_encode(['contact_person_number' => '+995 500-000-002']),
        ]);
        $this->channels(sms: true, push: true);
        $this->orders = app(OrderService::class);
        $this->otp = app(OrderDeliveryOtp::class);
        $this->courier = (new DeliveryMan)->forceFill(['id' => 8]);
        $this->order = $this->orders->findForOtp(['order_id' => 101, 'delivery_man_id' => 8]);
        $this->order->setRelation('guest', null)->setRelation('store', null)->setRelation('customer', null);
    }

    protected function tearDown(): void
    {
        NotificationGate::flush();
        NotificationConfig::forget();
        (new \ReflectionProperty(Sms::class, 'smsGatewayConfigs'))->setValue(null, null);
        parent::tearDown();
    }

    private function channels(bool $sms, bool $push): void
    {
        DB::table('notification_settings')->delete();
        DB::table('notification_settings')->insert([
            'type' => 'customer', 'key' => 'customer_delivery_verification_otp', 'sms_status' => $sms ? 'active' : 'inactive',
        ]);
        DB::table('notification_settings')->insert([
            'type' => 'customer', 'key' => 'customer_delivery_verification', 'push_notification_status' => $push ? 'active' : 'inactive',
        ]);
        NotificationGate::flush();
    }

    public function test_pickup_sends_the_saved_code_to_the_parcel_recipient_once_and_resend_reuses_it(): void
    {
        Http::fake(['api.ubill.dev/*' => Http::response(['statusID' => 0])]);
        $this->order->order_status = 'handover';
        $this->order->saveQuietly();
        $result = $this->orders->updateStatusForDeliveryMan($this->courier, $this->order, ['status' => 'picked_up']);
        self::assertSame(200, $result['status_code']);
        Http::assertSent(fn (Request $request) => $request['numbers'] === ['995500000002'] && $request['text'] === 'Test 4729');
        self::assertTrue($this->otp->send($this->order));
        Http::assertSentCount(1);
        $this->travel(61)->seconds();
        self::assertTrue($this->otp->send($this->order));
        Http::assertSentCount(2);
        self::assertSame('4729', DB::table('orders')->value('otp'));
        self::assertTrue(OrderDeliveryOtp::matches($this->order, '4729'));
    }

    public function test_registered_parcel_never_texts_the_sender_or_the_account_phone(): void
    {
        Http::fake(['api.ubill.dev/*' => Http::response(['statusID' => 0])]);
        $this->order->is_guest = false;
        $this->order->setRelation('customer', (object) ['phone' => '500000003']);
        $this->order->receiver_details = [];
        self::assertFalse($this->otp->send($this->order));
        Http::assertNothingSent();
        $this->order->receiver_details = ['contact_person_number' => '500000002'];
        self::assertTrue($this->otp->send($this->order));
        Http::assertSent(fn (Request $request) => $request['numbers'] === ['995500000002']);
    }

    public function test_regular_delivery_uses_the_guest_address_or_registered_phone(): void
    {
        Http::fake(['api.ubill.dev/*' => Http::response(['statusID' => 0])]);
        $this->order->order_type = 'delivery';
        self::assertTrue($this->otp->send($this->order));
        Http::assertSent(fn (Request $request) => $request['numbers'] === ['995500000001']);
        $this->order->id = 102;
        $this->order->is_guest = false;
        $this->order->setRelation('customer', (object) ['phone' => '500000003']);
        self::assertTrue($this->otp->send($this->order));
        Http::assertSent(fn (Request $request) => $request['numbers'] === ['995500000003']);
    }

    public function test_sms_rejection_falls_back_to_guest_push_without_writing_to_an_unrelated_customer(): void
    {
        Http::fake(['api.ubill.dev/*' => Http::response(['statusID' => 2])]);
        $this->order->setRelation('guest', (object) ['fcm_token' => 'test-guest-device']);
        self::assertTrue($this->otp->send($this->order, onPickup: true));
        Bus::assertDispatched(SendPushNotification::class, fn ($job) =>
            $job->payload['message']['token'] === 'test-guest-device'
            && str_contains($job->payload['message']['data']['body'], '4729'));
        self::assertSame(0, DB::table('user_notifications')->count());
    }

    public function test_push_only_preserves_customer_language_and_deduplicates_the_notification(): void
    {
        $this->channels(sms: false, push: true);
        DB::table('users')->insert(['id' => 17, 'cm_firebase_token' => 'test-device', 'current_language_key' => 'ka']);
        $this->order->is_guest = false;
        $this->order->setRelation('customer', (object) ['cm_firebase_token' => 'test-device', 'current_language_key' => 'ka']);
        self::assertTrue($this->otp->send($this->order));
        self::assertTrue($this->otp->send($this->order));
        Bus::assertDispatchedTimes(SendPushNotification::class, 1);
        Bus::assertDispatched(SendPushNotification::class, fn ($job) =>
            str_contains($job->payload['message']['data']['body'], '4729')
            && str_contains($job->payload['message']['data']['body'], 'კოდი'));
        self::assertSame(1, DB::table('user_notifications')->where('user_id', 17)->count());
        Http::assertNothingSent();
    }

    public function test_no_false_success_and_no_cooldown_on_failed_sms(): void
    {
        Http::fake(['api.ubill.dev/*' => Http::sequence()->push(['statusID' => 2])->push(['statusID' => 0])]);
        $this->order->setRelation('guest', (object) ['fcm_token' => 'null']);
        self::assertFalse($this->otp->send($this->order));
        self::assertTrue($this->otp->send($this->order));
        Http::assertSentCount(2);
        Bus::assertNotDispatched(SendPushNotification::class);
    }

    public function test_disabled_verification_or_channels_never_dispatch(): void
    {
        $this->verification = false;
        $this->order->setRelation('guest', (object) ['fcm_token' => 'test-device']);
        self::assertFalse($this->otp->send($this->order));
        $this->verification = true;
        $this->channels(sms: false, push: false);
        self::assertFalse($this->otp->send($this->order));
        Http::assertNothingSent();
        Bus::assertNotDispatched(SendPushNotification::class);
    }

    public function test_only_the_assigned_courier_can_request_an_in_transit_code(): void
    {
        self::assertNull($this->orders->findForOtp(['order_id' => 101, 'delivery_man_id' => 9]));
        foreach (['handover', 'canceled', 'delivered', 'returned'] as $status) {
            DB::table('orders')->update(['order_status' => $status]);
            self::assertNull($this->orders->findForOtp(['order_id' => 101, 'delivery_man_id' => 8]));
        }
    }

    public function test_handover_after_pickup_adds_push_without_a_second_sms(): void
    {
        Http::fake(['api.ubill.dev/*' => Http::response(['statusID' => 0])]);
        $this->order->setRelation('guest', (object) ['fcm_token' => 'test-guest']);
        self::assertTrue($this->otp->send($this->order, onPickup: true));
        Bus::assertNotDispatched(SendPushNotification::class);
        self::assertTrue($this->otp->send($this->order));
        self::assertTrue($this->otp->send($this->order));
        Http::assertSentCount(1);
        Bus::assertDispatchedTimes(SendPushNotification::class, 1);
    }

    public function test_an_empty_code_cannot_be_sent_or_used_to_confirm_an_order(): void
    {
        $this->order->otp = null;
        self::assertFalse($this->otp->send($this->order));
        self::assertFalse(OrderDeliveryOtp::matches($this->order, null));
        Http::assertNothingSent();
        Bus::assertNotDispatched(SendPushNotification::class);
    }

    public function test_resend_endpoint_reports_unavailable_channels_and_does_not_return_the_code(): void
    {
        DB::statement('CREATE TABLE delivery_men (id INTEGER PRIMARY KEY, auth_token TEXT)');
        DB::table('delivery_men')->insert([['id' => 8, 'auth_token' => 'assigned'], ['id' => 9, 'auth_token' => 'other']]);
        $path = '/api/testing/send-order-otp';
        Route::put($path, [OrderController::class, 'sendOtp'])->middleware(DmTokenIsValid::class);
        $body = ['_method' => 'put', 'order_id' => 101, 'token' => 'assigned'];
        $this->postJson($path, ['token' => 'other'] + $body)->assertNotFound();
        $this->channels(sms: false, push: false);
        $this->postJson($path, $body)->assertForbidden();
        $this->channels(sms: true, push: false);
        Http::fake(['api.ubill.dev/*' => Http::response(['statusID' => 0])]);
        $this->postJson($path, $body)->assertOk()->assertDontSee('4729');
        Http::assertSentCount(1);
    }

    public function test_courier_order_resource_omits_the_code(): void
    {
        $this->order->setAppends([])->setRelation('details', collect())->setRelation('orderProDiscount', null)
            ->setRelation('weight', null)->setRelation('dimension', null);
        self::assertArrayNotHasKey('otp', (new OrderResource($this->order))->toArray(request()));
        self::assertSame('4729', $this->order->otp);
    }

    public function test_completion_requires_the_exact_code_sent_to_the_recipient(): void
    {
        foreach ([null, true, '0000', '04729', '4729.0'] as $code) {
            $result = $this->orders->updateStatusForDeliveryMan($this->courier, $this->order, ['status' => 'delivered', 'otp' => $code]);
            self::assertSame(406, $result['status_code']);
            self::assertSame('picked_up', $this->order->order_status);
        }

        $this->mock(OrderPaymentService::class)->shouldReceive('findUnpaidForOrder')->once()->andReturn(null);
        $transaction = \Mockery::mock();
        $transaction->shouldReceive('update')->once()->with(['delivery_man_id' => 8]);
        $this->order->setRelation('transaction', $transaction)->setRelation('details', collect())
            ->setRelation('parcel_category', null)->setRelation('delivery_man', null);
        DB::statement('CREATE TABLE delivery_men (id INTEGER PRIMARY KEY, current_orders INTEGER, order_count INTEGER, updated_at TEXT)');
        DB::table('delivery_men')->insert(['id' => 8, 'current_orders' => 1, 'order_count' => 0]);
        $courier = DeliveryMan::withoutGlobalScopes()->findOrFail(8);
        $result = DeliveryMan::withoutEvents(fn () => $this->orders->updateStatusForDeliveryMan(
            $courier, $this->order, ['status' => 'delivered', 'otp' => '4729']
        ));
        self::assertSame(200, $result['status_code']);
        self::assertSame('delivered', DB::table('orders')->value('order_status'));
        self::assertSame(1, DB::table('delivery_men')->value('order_count'));
        foreach (['picked_up', 'delivered'] as $status) {
            $retry = $this->orders->updateStatusForDeliveryMan($courier, $this->order, ['status' => $status, 'otp' => '4729']);
            self::assertSame(403, $retry['status_code']);
        }
    }
}
