<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckoutOrderLifecycleMiddleware;
use App\Support\Payment\WebCheckoutAccess;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class CheckoutIdempotencyWebTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'app.key' => 'base64:'.base64_encode(str_repeat('b', 32))]);
        DB::purge('sqlite');
        $this->app->forgetInstance('encrypter');
        Schema::create('checkout_idempotencies', function (Blueprint $table): void {
            $table->id(); $table->string('idempotency_key')->unique(); $table->string('user_id');
            $table->boolean('is_guest'); $table->unsignedBigInteger('module_id')->nullable();
            $table->string('request_fingerprint'); $table->string('status');
            $table->unsignedBigInteger('order_id')->nullable(); $table->timestamp('expires_at'); $table->timestamps();
        });
        Schema::create('orders', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('user_id'); $table->boolean('is_guest')->default(true);
            $table->decimal('order_amount')->default(20); $table->decimal('partially_paid_amount')->default(0);
            $table->string('order_status')->default('failed'); $table->string('payment_status')->default('unpaid');
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        DB::disconnect('sqlite');
        parent::tearDown();
    }

    private function request(): Request
    {
        $request = Request::create('https://mili.ge/api/v1/customer/order/place', 'POST',
            ['guest_id' => 7, 'payment_method' => 'digital_payment']);
        $request->headers->set('Idempotency-Key', 'fixture_checkout_key_000000000001');
        $request->headers->set('X-Mili-Checkout-Client', 'web');
        return $request;
    }

    public function test_created_envelope_links_key_atomically_and_replay_does_not_place_again(): void
    {
        $calls = 0;
        $place = function () use (&$calls) {
            $calls++;
            DB::table('orders')->insert(['id' => 1001, 'user_id' => 7, 'is_guest' => 1,
                'created_at' => now(), 'updated_at' => now()]);
            return response()->json(['identical_code' => 'default_store_201', 'message' => 'Created',
                'content' => ['order_id' => 1001], 'errors' => []], 201);
        };
        $middleware = new CheckoutOrderLifecycleMiddleware();
        $response = $middleware->handle($this->request(), $place);
        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(1001, DB::table('checkout_idempotencies')->value('order_id'));
        $this->assertSame('completed', DB::table('checkout_idempotencies')->value('status'));
        $this->assertSame(WebCheckoutAccess::cookieName(1001), $response->headers->getCookies()[0]->getName());
        $replayed = $middleware->handle($this->request(), $place);
        $this->assertSame(1, $calls);
        $this->assertSame(1, DB::table('orders')->count());
        $this->assertTrue(json_decode($replayed->getContent(), true)['idempotent_replay']);
        $this->assertNotEmpty($replayed->headers->getCookies());
    }

    public function test_exception_cannot_commit_an_order_without_its_request_key(): void
    {
        $middleware = new CheckoutOrderLifecycleMiddleware();
        try {
            $middleware->handle($this->request(), function () {
                DB::table('orders')->insert(['id' => 1001, 'user_id' => 7]);
                throw new \RuntimeException('Fixture failure after insert');
            });
            $this->fail('The fixture exception must propagate.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Fixture failure after insert', $exception->getMessage());
        }
        $this->assertSame(0, DB::table('orders')->count());
        $this->assertNull(DB::table('checkout_idempotencies')->value('order_id'));
        $called = false;
        $retry = $middleware->handle($this->request(), function () use (&$called) { $called = true; });
        $this->assertSame(409, $retry->getStatusCode());
        $this->assertFalse($called);
    }

    public function test_stale_snapshot_cannot_clear_a_concurrently_completed_order_association(): void
    {
        DB::table('orders')->insert(['id' => 1001, 'user_id' => 7, 'is_guest' => 1]);
        $id = DB::table('checkout_idempotencies')->insertGetId([
            'idempotency_key' => 'fixture_checkout_key_000000000001', 'user_id' => '7', 'is_guest' => 1,
            'request_fingerprint' => 'fixture-fingerprint', 'status' => 'pending', 'order_id' => null,
            'updated_at' => now()->subMinutes(5), 'created_at' => now()->subMinutes(5), 'expires_at' => now()->addDay(),
        ]);
        $stale = DB::table('checkout_idempotencies')->find($id);
        DB::table('checkout_idempotencies')->where('id', $id)->update(['order_id' => 1001, 'status' => 'completed', 'updated_at' => now()]);
        $method = new \ReflectionMethod(CheckoutOrderLifecycleMiddleware::class, 'handleExistingReservation');
        $response = $method->invoke(new CheckoutOrderLifecycleMiddleware(), $stale, $stale->idempotency_key, '7', 1, 'fixture-fingerprint');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue(json_decode($response->getContent(), true)['idempotent_replay']);
        $this->assertSame(1001, DB::table('checkout_idempotencies')->value('order_id'));
        $this->assertSame('completed', DB::table('checkout_idempotencies')->value('status'));
    }

    public function test_missing_completed_order_is_not_permission_to_create_a_duplicate(): void
    {
        $id = DB::table('checkout_idempotencies')->insertGetId([
            'idempotency_key' => 'fixture_checkout_key_000000000001', 'user_id' => '7', 'is_guest' => 1,
            'request_fingerprint' => 'fixture-fingerprint', 'status' => 'completed', 'order_id' => 1001,
            'updated_at' => now()->subMinutes(5), 'created_at' => now()->subMinutes(5), 'expires_at' => now()->addDay(),
        ]);
        $row = DB::table('checkout_idempotencies')->find($id);
        $method = new \ReflectionMethod(CheckoutOrderLifecycleMiddleware::class, 'handleExistingReservation');
        $response = $method->invoke(new CheckoutOrderLifecycleMiddleware(), $row, $row->idempotency_key, '7', 1, 'fixture-fingerprint');
        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame(1001, DB::table('checkout_idempotencies')->value('order_id'));
    }

    public function test_concurrency_abort_returns_safe_conflict_without_replaying_placement(): void
    {
        $calls = 0;
        $response = (new CheckoutOrderLifecycleMiddleware())->handle($this->request(), function () use (&$calls) {
            $calls++;
            $cause = new \PDOException('Synthetic deadlock; must not reach the client');
            $cause->errorInfo = ['40001', 1213, 'Synthetic deadlock'];
            throw new \Illuminate\Database\QueryException('sqlite', 'fixture SQL must remain private', [], $cause);
        });
        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame(1, $calls);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame(0, DB::table('orders')->count());
        $this->assertStringNotContainsString('SQL', $response->getContent());
        $this->assertStringNotContainsString('deadlock', $response->getContent());
    }
}
