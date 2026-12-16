<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\Customer\Wallet\PaymentStatusController;
use App\Http\Controllers\KeepzPaymentController;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\Payment\WalletPaymentStatusService;
use App\Services\Payment\WalletTransactionService;
use App\Services\Customer\UserService;
use App\Services\System\BusinessSettingService;
use App\Services\Payment\WalletBonusService;
use App\Support\Payment\KeepzWalletSettlement;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Mockery;
use ReflectionClass;
use RuntimeException;
use Tests\TestCase;

final class CustomerWalletPaymentStatusTest extends TestCase
{
    private const PAYMENT_ID = 'aaaaaaaa-aaaa-4aaa-aaaa-aaaaaaaaaaaa';
    private const OTHER_PAYMENT_ID = 'bbbbbbbb-bbbb-4bbb-bbbb-bbbbbbbbbbbb';

    protected function setUp(): void
    {
        parent::setUp();
        // Never run these financial regression fixtures against configured data.
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Http::preventStrayRequests();
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->default(0);
            $table->unsignedBigInteger('sub_tenant_id')->default(0);
            $table->decimal('wallet_balance', 24, 8)->default(100);
            $table->timestamps();
        });
        Schema::create('payment_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->boolean('is_paid')->default(false);
            $table->string('payment_method')->default('keepz');
            $table->string('payment_platform')->nullable();
            $table->text('external_redirect_link')->nullable();
            $table->string('payer_id')->default('1');
            $table->string('attribute_id')->default('1');
            $table->string('attribute')->default('wallet_payments');
            $table->string('success_hook')->default('wallet_success');
            $table->string('failure_hook')->default('wallet_failed');
            $table->decimal('payment_amount', 24, 8)->default(10);
            $table->string('currency_code')->default('GEL');
            $table->string('transaction_id')->nullable();
            $table->text('additional_data')->nullable();
            $table->timestamps();
        });
        Schema::create('wallet_payments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->default(1);
            $table->decimal('amount', 24, 8)->default(10);
            $table->string('payment_status')->default('pending');
            $table->string('payment_method')->default('keepz');
            $table->timestamps();
        });
        Schema::create('wallet_transactions', function (Blueprint $table): void {
            $table->id();
            $table->string('transaction_id');
            $table->unsignedBigInteger('user_id');
            $table->decimal('credit', 24, 8);
            $table->decimal('debit', 24, 8)->default(0);
            $table->decimal('admin_bonus', 24, 8)->default(0);
            $table->decimal('balance', 24, 8)->default(0);
            $table->string('transaction_type')->default('add_fund');
            $table->string('reference');
            $table->timestamps();
        });
        DB::table('users')->insert([['id' => 1], ['id' => 2]]);
        DB::table('wallet_payments')->insert(['id' => 1]);
        Route::get('/api/testing/wallet/payment/{paymentId}/status', [PaymentStatusController::class, 'show']);
    }

    protected function tearDown(): void
    {
        DB::disconnect('sqlite');
        parent::tearDown();
    }

    private function payment(array $overrides = []): PaymentRequest
    {
        DB::table('payment_requests')->insert(['id' => self::PAYMENT_ID] + $overrides);
        return PaymentRequest::findOrFail(self::PAYMENT_ID);
    }

    public function test_native_wallet_browser_return_does_not_expose_payment_reference(): void
    {
        $payment = $this->payment([
            'is_paid' => true,
            'payment_platform' => 'app',
            'external_redirect_link' => 'mili-customer://payment-return/wallet',
            'transaction_id' => 'private-reference',
        ]);
        $response = app(KeepzPaymentController::class)->payment_response($payment, 'success');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('mili-customer://payment-return/wallet', $response->getContent());
        $this->assertStringNotContainsString('private-reference', $response->getContent());
        $this->assertStringNotContainsString('token=', $response->getContent());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_native_order_return_does_not_disclose_result_or_reference(): void
    {
        $payment = $this->payment([
            'attribute' => 'order',
            'payment_platform' => 'app',
            'external_redirect_link' => 'mili-customer://payment-return/checkout-order',
            'transaction_id' => 'private-order-reference',
        ]);
        foreach (['success', 'fail'] as $hint) {
            $response = app(KeepzPaymentController::class)->payment_response($payment, $hint);
            $this->assertSame(200, $response->getStatusCode());
            $this->assertStringContainsString('mili-customer://payment-return/checkout-order', $response->getContent());
            $this->assertStringNotContainsString('private-order-reference', $response->getContent());
            $this->assertStringNotContainsString('flag=', $response->getContent());
        }
    }

    private function ledger(array $overrides = []): void
    {
        DB::table('wallet_transactions')->insert($overrides + [
            'transaction_id' => 'ledger-1', 'user_id' => 1, 'credit' => 10,
            'reference' => 'keepz:'.self::PAYMENT_ID,
        ]);
    }

    private function recorder(string $mode = 'success', int $calls = 1): void
    {
        $mock = Mockery::mock(WalletTransactionService::class);
        $mock->shouldReceive('recordWalletTransaction')->times($calls)->andReturnUsing(
            function ($userId, $amount, $type, $reference) use ($mode): bool {
                $this->assertSame('add_fund', $type);
                $this->assertStringStartsWith('keepz:', $reference);
                if ($mode === 'false') {
                    return false;
                }
                DB::table('users')->where('id', $userId)->increment('wallet_balance', $amount + 2);
                if ($mode !== 'incomplete') {
                    $this->ledger([
                        'user_id' => $userId, 'credit' => $amount, 'reference' => $reference,
                        'admin_bonus' => 2, 'transaction_id' => 'ledger-'.$reference,
                    ]);
                }
                return true;
            }
        );
        $this->app->instance(WalletTransactionService::class, $mock);
    }

    private function actualRecorder(): WalletTransactionService
    {
        config(['builder.wallet_features_enabled' => true]);
        $settings = Mockery::mock(BusinessSettingService::class);
        $settings->shouldReceive('value')->with('wallet_status', false)->andReturn(1);
        $this->app->instance(BusinessSettingService::class, $settings);
        $bonuses = Mockery::mock(WalletBonusService::class);
        $bonuses->shouldReceive('findBestForAmount')->andReturn(null);
        $this->app->instance(WalletBonusService::class, $bonuses);
        $users = Mockery::mock(UserService::class);
        $users->shouldReceive('find')->andReturnUsing(function ($id): ?User {
            $this->assertGreaterThan(0, DB::transactionLevel(), 'Balance must only be read after entering its locked transaction.');
            return User::query()->find($id);
        });
        $this->app->instance(UserService::class, $users);
        return new WalletTransactionService();
    }

    public function test_shared_recorder_reads_credit_and_debit_balances_inside_transaction(): void
    {
        $service = $this->actualRecorder();
        User::withoutEvents(function () use ($service): void {
            $this->assertTrue($service->recordWalletTransaction(1, 12, 'add_fund', 'test-credit'));
            $this->assertInstanceOf(\App\Models\WalletTransaction::class, $service->recordWalletTransaction(1, 30, 'order_place', 'test-debit'));
        });
        $this->assertEquals(82, DB::table('users')->where('id', 1)->value('wallet_balance'));
        $this->assertSame(2, DB::table('wallet_transactions')->count());
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_shared_recorder_rechecks_insufficient_balance_and_rolls_back_failed_ledger(): void
    {
        $service = $this->actualRecorder();
        User::withoutEvents(function () use ($service): void {
            $this->assertNotFalse($service->recordWalletTransaction(1, 80, 'order_place', 'first-spend'));
            $this->assertFalse($service->recordWalletTransaction(1, 80, 'order_place', 'second-spend'));
        });
        $this->assertEquals(20, DB::table('users')->where('id', 1)->value('wallet_balance'));
        $this->assertSame(1, DB::table('wallet_transactions')->count());
        DB::unprepared("CREATE TRIGGER reject_wallet_ledger BEFORE INSERT ON wallet_transactions BEGIN SELECT RAISE(ABORT, 'test-only ledger failure'); END");
        User::withoutEvents(function () use ($service): void {
            $this->assertFalse($service->recordWalletTransaction(1, 12, 'add_fund', 'failed-credit'));
        });
        $this->assertEquals(20, DB::table('users')->where('id', 1)->value('wallet_balance'));
        $this->assertSame(1, DB::table('wallet_transactions')->count());
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_wallet_spend_uses_locked_balance_even_when_outer_transaction_supplies_stale_user(): void
    {
        $service = $this->actualRecorder();
        $stale = User::withoutEvents(fn () => User::query()->findOrFail(1));
        DB::table('users')->where('id', 1)->increment('wallet_balance', 20);
        $users = Mockery::mock(UserService::class);
        $users->shouldReceive('find')->with(1)->andReturn($stale);
        $this->app->instance(UserService::class, $users);
        User::withoutEvents(function () use ($service): void {
            $this->assertNotFalse($service->recordWalletTransaction(1, 20, 'order_place', 'stale-snapshot-spend'));
        });
        $this->assertEquals(100, DB::table('users')->where('id', 1)->value('wallet_balance'));
        $this->assertEquals(100, DB::table('wallet_transactions')->value('balance'));
    }

    private function verifiedSuccess(PaymentRequest $payment): void
    {
        // Public entry points already authenticate provider identity. Exercise
        // their real finalizer, without constructing keys or making requests.
        $reflection = new ReflectionClass(KeepzPaymentController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('payment')->setValue($controller, new PaymentRequest());
        $reflection->getMethod('processKeepzStatus')->invoke($controller, $payment, [
            'integratorOrderId' => (string) $payment->id,
            'status' => 'SUCCESS', 'transactionId' => 'provider-receipt-test',
            'amount' => 10, 'currency' => 'GEL',
        ]);
    }

    public function test_actual_route_is_customer_authenticated(): void
    {
        $route = Route::getRoutes()->getByName('customer_wallet_payment_status');
        $this->assertNotNull($route);
        $this->assertContains('auth:api', $route->gatherMiddleware());
        $this->assertContains('GET', $route->methods());
    }

    public function test_status_controller_requires_customer_and_is_not_cached(): void
    {
        $this->payment();
        $path = '/api/testing/wallet/payment/'.self::PAYMENT_ID.'/status';
        $this->getJson($path)->assertUnauthorized();
        $owner = new User();
        $owner->id = 1;
        $this->actingAs($owner)->getJson($path)->assertOk()
            ->assertJsonPath('content.state', 'active')
            ->assertHeader('Cache-Control', 'no-store, private');
        $other = new User();
        $other->id = 2;
        $this->actingAs($other)->getJson($path)->assertNotFound();
        $this->assertSame(0, DB::table('wallet_transactions')->count());
        Http::assertNothingSent();
    }

    public function test_status_is_read_only_and_does_not_trust_success_flags_or_paid_alone(): void
    {
        $this->payment(['is_paid' => true]);
        $status = app(WalletPaymentStatusService::class)->status(1, self::PAYMENT_ID);
        $this->assertSame('settlement_pending', $status['state']);
        $this->assertFalse($status['wallet_credit_confirmed']);
        $this->assertSame(0, DB::table('wallet_transactions')->count());
        $this->assertEquals(100, DB::table('users')->where('id', 1)->value('wallet_balance'));
        Http::assertNothingSent();
    }

    public function test_invalid_owner_identity_hook_amount_or_gateway_is_hidden(): void
    {
        foreach ([
            ['payer_id' => 2], ['attribute' => 'order'], ['attribute_id' => 999],
            ['success_hook' => 'order_place'], ['failure_hook' => 'order_failed'],
            ['payment_method' => 'stripe'], ['payment_amount' => 9],
        ] as $invalid) {
            DB::table('payment_requests')->delete();
            $this->payment($invalid);
            $this->assertNull(app(WalletPaymentStatusService::class)->status(1, self::PAYMENT_ID));
        }
        $this->assertNull(app(WalletPaymentStatusService::class)->status(1, 'not-a-uuid'));
        $this->assertNull(app(WalletPaymentStatusService::class)->status(null, self::PAYMENT_ID));
    }

    public function test_new_credit_bonus_and_wallet_success_are_atomic_and_idempotent(): void
    {
        $payment = $this->payment(['is_paid' => true]);
        $this->recorder();
        $settler = app(KeepzWalletSettlement::class);
        $this->assertNotNull($settler->settle($payment));
        $this->assertNull($settler->settle($payment));
        $this->assertEquals(112, DB::table('users')->where('id', 1)->value('wallet_balance'));
        $this->assertSame(1, DB::table('wallet_transactions')->count());
        $this->assertSame('success', DB::table('wallet_payments')->value('payment_status'));
        $this->assertSame('paid', app(WalletPaymentStatusService::class)->status(1, self::PAYMENT_ID)['state']);
    }

    public function test_two_distinct_topups_retain_their_own_exact_credit_and_balance(): void
    {
        $one = $this->payment(['is_paid' => true]);
        DB::table('wallet_payments')->insert(['id' => 2]);
        DB::table('payment_requests')->insert(['id' => self::OTHER_PAYMENT_ID, 'attribute_id' => 2, 'is_paid' => true]);
        $two = PaymentRequest::findOrFail(self::OTHER_PAYMENT_ID);
        $this->recorder(calls: 2);
        $settler = app(KeepzWalletSettlement::class);
        $settler->settle($one);
        $settler->settle($two);
        $this->assertEquals(124, DB::table('users')->where('id', 1)->value('wallet_balance'));
        $this->assertSame(2, DB::table('wallet_transactions')->count());
    }

    public function test_real_callback_credit_failure_rolls_back_paid_then_retry_credits_once(): void
    {
        $payment = $this->payment();
        $notifications = 0;
        $userService = Mockery::mock(UserService::class);
        $userService->shouldReceive('notifyFundAdded')->once()->with('1')->andReturnUsing(function () use (&$notifications): bool {
            $this->assertSame(0, DB::transactionLevel(), 'Push must be sent only after the outer callback commits.');
            $notifications++;
            return true;
        });
        $this->app->instance(UserService::class, $userService);
        $this->recorder('false');
        try {
            $this->verifiedSuccess($payment);
            $this->fail('A failed ledger credit must fail the provider finalizer transaction.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Keepz wallet credit was not confirmed.', $exception->getMessage());
        }
        $this->assertEquals(0, DB::table('payment_requests')->value('is_paid'));
        $this->assertSame('pending', DB::table('wallet_payments')->value('payment_status'));
        $this->assertEquals(100, DB::table('users')->where('id', 1)->value('wallet_balance'));
        $this->assertSame(0, DB::table('wallet_transactions')->count());
        $this->assertSame(0, $notifications);

        $this->recorder();
        $this->verifiedSuccess($payment->fresh());
        $this->verifiedSuccess($payment->fresh());
        $this->assertEquals(1, DB::table('payment_requests')->value('is_paid'));
        $this->assertSame('paid', app(WalletPaymentStatusService::class)->status(1, self::PAYMENT_ID)['state']);
        $this->assertEquals(112, DB::table('users')->where('id', 1)->value('wallet_balance'));
        $this->assertSame(1, DB::table('wallet_transactions')->count());
        $this->assertSame(1, $notifications);
    }

    public function test_credit_failure_or_incomplete_ledger_rolls_back_every_mutation(): void
    {
        $payment = $this->payment(['is_paid' => true]);
        foreach (['false', 'incomplete'] as $mode) {
            $this->recorder($mode);
            try {
                app(KeepzWalletSettlement::class)->settle($payment);
                $this->fail('An unproven credit must not mark wallet payment successful.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Keepz wallet credit was not confirmed.', $exception->getMessage());
            }
            $this->assertEquals(100, DB::table('users')->where('id', 1)->value('wallet_balance'));
            $this->assertSame('pending', DB::table('wallet_payments')->value('payment_status'));
            $this->assertSame(0, DB::table('wallet_transactions')->count());
        }
    }

    public function test_legacy_success_without_exact_proof_is_never_credited_again(): void
    {
        $payment = $this->payment(['is_paid' => true]);
        DB::table('wallet_payments')->update(['payment_status' => 'success']);
        $this->recorder(calls: 0);
        $this->assertNull(app(KeepzWalletSettlement::class)->settle($payment));
        $this->assertSame('settlement_pending', app(WalletPaymentStatusService::class)->status(1, self::PAYMENT_ID)['state']);
        $this->assertSame(0, DB::table('wallet_transactions')->count());
    }

    public function test_wrong_or_duplicate_exact_reference_is_not_payment_proof(): void
    {
        $payment = $this->payment(['is_paid' => true]);
        DB::table('wallet_payments')->update(['payment_status' => 'success']);
        foreach ([['user_id' => 2], ['credit' => 9], ['debit' => 1], ['transaction_type' => 'order_place']] as $wrong) {
            DB::table('wallet_transactions')->delete();
            $this->ledger($wrong);
            $this->assertFalse(app(WalletPaymentStatusService::class)->status(1, self::PAYMENT_ID)['wallet_credit_confirmed']);
        }
        DB::table('wallet_transactions')->delete();
        $this->ledger();
        $this->ledger(['transaction_id' => 'duplicate']);
        $this->assertFalse(app(WalletPaymentStatusService::class)->status(1, self::PAYMENT_ID)['wallet_credit_confirmed']);
    }

    public function test_failure_hook_exists_and_cannot_downgrade_paid_wallet(): void
    {
        $this->assertTrue(function_exists('wallet_failed'));
        $payment = $this->payment(['is_paid' => true]);
        DB::table('wallet_payments')->update(['payment_status' => 'success']);
        wallet_failed($payment);
        $this->assertSame('success', DB::table('wallet_payments')->value('payment_status'));
    }

    public function test_verified_failure_is_terminal_but_cannot_credit_wallet(): void
    {
        $payment = $this->payment(['additional_data' => json_encode(['keepz_failure_handled' => 'verified'])]);
        wallet_failed($payment);
        $this->assertSame('failed', DB::table('wallet_payments')->value('payment_status'));
        $this->assertSame('terminal', app(WalletPaymentStatusService::class)->status(1, self::PAYMENT_ID)['state']);
        $this->assertNull(app(KeepzWalletSettlement::class)->settle($payment));
        $this->assertSame(0, DB::table('wallet_transactions')->count());
    }
}
