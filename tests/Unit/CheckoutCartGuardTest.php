<?php

namespace Tests\Unit;

use App\Services\CheckoutCartGuard;
use App\Services\Order\CartService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

/** SQLite verifies business guards, not actual MySQL lock/wait behavior. */
final class CheckoutCartGuardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        Schema::create('modules', function (Blueprint $table): void {
            $table->id(); $table->string('module_type'); $table->string('slug')->nullable();
        });
        Schema::create('translations', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('translationable_id');
            $table->string('translationable_type'); $table->string('locale');
            $table->string('key'); $table->text('value');
        });
        Schema::create('orders', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('user_id')->default(7);
            $table->boolean('is_guest')->default(true); $table->unsignedBigInteger('module_id')->default(1);
            $table->unsignedBigInteger('store_id')->default(10);
        });
        Schema::create('carts', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('user_id')->default(7);
            $table->boolean('is_guest')->default(true); $table->unsignedBigInteger('module_id')->default(1);
            $table->unsignedBigInteger('store_id')->default(10); $table->integer('quantity')->default(1);
            $table->text('add_on_ids')->nullable(); $table->text('add_on_qtys')->nullable();
            $table->text('variation')->nullable(); $table->timestamps();
        });
        foreach (['rental_carts', 'rental_cart_user_data'] as $name) {
            Schema::create($name, function (Blueprint $table): void {
                $table->id(); $table->unsignedBigInteger('user_id'); $table->boolean('is_guest');
                $table->timestamps();
            });
        }
        (require database_path('migrations/2026_12_06_100000_create_checkout_stock_reservations_table.php'))->up();
        DB::table('modules')->insert([['id' => 1, 'module_type' => 'ecommerce'], ['id' => 2, 'module_type' => 'ecommerce']]);
    }

    protected function tearDown(): void
    {
        foreach (['checkout_stock_reservations', 'carts', 'orders', 'translations', 'modules', 'rental_carts', 'rental_cart_user_data'] as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    private function request(array $values = [], int $module = 1): Request
    {
        $request = Request::create('/api/v1/customer/order/place', 'POST', $values + [
            'guest_id' => 7, 'store_id' => 10, 'order_type' => 'delivery', 'payment_method' => 'digital_payment',
        ]);
        $request->headers->set('moduleId', (string) $module);
        $request->headers->set('Idempotency-Key', 'different_key_is_not_a_second_cart');
        return $request;
    }

    private function cart(array $values = []): int
    {
        return DB::table('carts')->insertGetId($values);
    }

    private function reserve(array $ids, array $values = [], array $order = []): int
    {
        $orderId = DB::table('orders')->insertGetId($order);
        DB::table('checkout_stock_reservations')->insert($values + [
            'order_id' => $orderId, 'source' => 'new_order', 'status' => 'reserved',
            'expires_at' => now()->addMinutes(15), 'created_at' => now(), 'updated_at' => now(),
            'cart_snapshot' => json_encode(array_map(fn ($id) => ['id' => $id, 'hash' => 'old-row-hash'], $ids)),
        ]);
        return $orderId;
    }

    private function check(Request $request): mixed
    {
        return DB::transaction(fn () => app(CheckoutCartGuard::class)->lockAndCheck($request), 1);
    }

    public function test_same_retained_cart_is_blocked_even_with_a_different_key_and_changed_quantity(): void
    {
        $id = $this->cart([]);
        $this->reserve([$id]);
        DB::table('carts')->where('id', $id)->update(['quantity' => 9]);
        $response = $this->check($this->request());
        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('checkout_cart_reserved', $response->getData(true)['errors'][0]['code']);
        $this->assertArrayNotHasKey('order_id', $response->getData(true));
        $this->assertSame(9, DB::table('carts')->value('quantity'));
        $this->assertSame(1, DB::table('orders')->count());
    }

    public function test_expired_but_unverified_reservation_still_blocks_a_duplicate(): void
    {
        $id = $this->cart([]);
        $this->reserve([$id], ['status' => 'needs_review', 'expires_at' => now()->subDays(2)]);
        $this->assertSame(409, $this->check($this->request())->getStatusCode());
    }

    public function test_other_stores_modules_owners_and_disjoint_cart_rows_do_not_globally_block_checkout(): void
    {
        $id = $this->cart([]);
        $this->reserve([$id]);
        $this->cart(['store_id' => 11]);
        $this->cart(['module_id' => 2]);
        $this->cart(['user_id' => 8]);
        $this->assertNull($this->check($this->request(['store_id' => 11])));
        $this->assertNull($this->check($this->request([], 2)));
        $this->assertNull($this->check($this->request(['guest_id' => 8])));
        DB::table('carts')->where('id', $id)->delete();
        $this->cart([]);
        $this->assertNull($this->check($this->request()));
    }

    public function test_guest_to_account_reparented_cart_is_detected_by_real_cart_id(): void
    {
        $id = $this->cart([]);
        $this->reserve([$id]);
        app(CartService::class)->claimGuestRows(7, 99);
        $request = $this->request(['user' => (object) ['id' => 99]]);
        $this->assertSame(409, $this->check($request)->getStatusCode());
        $this->assertSame(99, DB::table('carts')->value('user_id'));
        $this->assertSame(7, DB::table('orders')->value('user_id'));
    }

    public function test_inline_buy_now_payload_ids_are_not_treated_as_persisted_cart_ids(): void
    {
        $id = $this->cart([]);
        $this->reserve([$id]);
        $this->assertNull($this->check($this->request(['is_buy_now' => 1, 'cart' => [['id' => $id, 'quantity' => 1]]])));
        $this->assertSame(1, DB::table('carts')->count());
    }

    public function test_paid_and_released_reservations_do_not_block_new_checkout(): void
    {
        $id = $this->cart([]);
        $this->reserve([$id], ['status' => 'released', 'restored_at' => now()]);
        $this->reserve([$id], ['status' => 'paid']);
        $this->assertNull($this->check($this->request()));
    }

    public function test_guard_refuses_to_claim_locks_outside_the_placement_transaction(): void
    {
        $this->expectException(LogicException::class);
        app(CheckoutCartGuard::class)->lockAndCheck($this->request());
    }

    public function test_guest_account_creation_never_reparents_numeric_collision_registered_carts(): void
    {
        $guest = $this->cart([]);
        $registered = $this->cart(['is_guest' => 0]);
        app(CartService::class)->claimGuestRows(7, 99);
        $this->assertSame(99, DB::table('carts')->where('id', $guest)->value('user_id'));
        $this->assertSame(7, DB::table('carts')->where('id', $registered)->value('user_id'));
        $this->assertSame(0, DB::table('carts')->where('id', $registered)->value('is_guest'));
    }

    public function test_login_merge_never_reparents_numeric_collision_registered_carts(): void
    {
        $guest = $this->cart([]);
        $registered = $this->cart(['is_guest' => 0]);
        $oldOwnCart = $this->cart(['user_id' => 99, 'is_guest' => 0]);
        foreach (['rental_carts', 'rental_cart_user_data'] as $name) {
            DB::table($name)->insert(['user_id' => 7, 'is_guest' => 0]);
        }
        app(CartService::class)->mergeGuestCart(99, 7);
        $this->assertSame(99, DB::table('carts')->where('id', $guest)->value('user_id'));
        $this->assertSame(7, DB::table('carts')->where('id', $registered)->value('user_id'));
        $this->assertFalse(DB::table('carts')->where('id', $oldOwnCart)->exists());
        foreach (['rental_carts', 'rental_cart_user_data'] as $name) {
            $this->assertSame(7, DB::table($name)->value('user_id'));
        }
    }

    public function test_checkout_list_remains_owner_store_module_scoped_when_current_locking_read_enabled(): void
    {
        $id = $this->cart([]);
        $this->cart(['is_guest' => 0]);
        $this->cart(['store_id' => 11]);
        $this->cart(['module_id' => 2]);
        $ids = DB::transaction(fn () => app(CartService::class)->getCheckoutList(7, 1, 10, 1, null, true)->pluck('id')->all());
        $this->assertSame([$id], $ids);
    }
}
