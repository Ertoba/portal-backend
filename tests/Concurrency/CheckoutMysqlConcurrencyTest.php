<?php

namespace Tests\Concurrency;

use App\Http\Middleware\CheckoutOrderLifecycleMiddleware;
use App\Models\Item;
use App\Services\CheckoutCartGuard;
use App\Traits\Item\ItemStockTrait;
use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;
use Throwable;

/**
 * Opt-in, destructive fixture tests for the disposable GitHub MySQL 8 service.
 * No provider calls or production credentials. Not part of the default suites.
 *
 * Child actors use distinct PDO connections. A parent observer must see the
 * contender's live InnoDB RECORD lock wait, with the first actor as blocker,
 * before it permits that first actor to commit;
 * merely starting two processes or waiting a fixed delay cannot pass this gate.
 */
final class CheckoutMysqlConcurrencyTest extends TestCase
{
    /** @var array<int, array{pid: int, socket: resource}> */
    private array $actors = [];

    private bool $fixturesReady = false;

    protected function setUp(): void
    {
        // Refuse unsafe targets BEFORE Laravel boots or obtains any connection.
        $required = getenv('MILI_MYSQL_CONCURRENCY_REQUIRED') === '1';
        if (getenv('MILI_MYSQL_CONCURRENCY') !== '1') {
            if ($required) {
                $this->fail('MySQL concurrency is required but its explicit opt-in is absent.');
            }
            $this->markTestSkipped('Requires the isolated MySQL 8 GitHub service; SQLite cannot certify concurrency.');
        }
        $this->assertSame('true', getenv('GITHUB_ACTIONS'), 'This destructive fixture harness is CI-only.');
        $this->assertSame('testing', getenv('APP_ENV'));
        $this->assertSame('mysql', getenv('DB_CONNECTION'));
        $this->assertSame('127.0.0.1', getenv('DB_HOST'));
        $this->assertSame('mili_checkout_test', getenv('DB_DATABASE'));
        $this->assertContains(getenv('DATABASE_URL'), [false, ''], 'Database URLs are forbidden.');
        $this->assertContains(getenv('DB_URL'), [false, ''], 'Database URL overrides are forbidden.');
        $this->assertContains(getenv('DB_SOCKET'), [false, ''], 'Socket target overrides are forbidden.');
        $this->assertContains(getenv('APP_CONFIG_CACHE'), [false, ''], 'App config cache overrides are forbidden.');
        $this->assertFileDoesNotExist(__DIR__.'/../../bootstrap/cache/config.php', 'A cached app config could override the CI target.');
        foreach (['pcntl_fork', 'pcntl_waitpid', 'posix_kill', 'stream_socket_pair'] as $function) {
            $this->assertTrue(function_exists($function), 'Required process-control capability is missing: '.$function);
        }
        parent::setUp();
        $this->assertSame('mysql', config('database.default'));
        $this->assertSame('127.0.0.1', config('database.connections.mysql.host'));
        $this->assertSame('mili_checkout_test', config('database.connections.mysql.database'));
        $this->assertEmpty(config('database.connections.mysql.url'));
        config(['database.connections.mysql.engine' => 'InnoDB']);
        DB::purge('mysql');
        $identity = DB::selectOne('SELECT DATABASE() AS db, VERSION() AS version');
        $this->assertSame('mili_checkout_test', $identity->db);
        $this->assertMatchesRegularExpression('/^8\.0\./', $identity->version, 'This acceptance job requires actual MySQL 8.0, not SQLite/MariaDB.');
        $this->dropFixtures();
        $this->createFixtures();
        $this->fixturesReady = true;
    }

    protected function tearDown(): void
    {
        $this->stopActors();
        if ($this->fixturesReady) {
            DB::purge('mysql');
            $this->dropFixtures();
            DB::disconnect('mysql');
        }
        parent::tearDown();
    }

    private function createFixtures(): void
    {
        Schema::create('modules', function (Blueprint $t): void {
            $t->id(); $t->string('module_type'); $t->string('slug')->nullable();
        });
        Schema::create('translations', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('translationable_id'); $t->string('translationable_type');
            $t->string('locale'); $t->string('key'); $t->text('value');
        });
        Schema::create('orders', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('user_id')->default(7); $t->boolean('is_guest')->default(true);
            $t->unsignedBigInteger('module_id')->default(1); $t->unsignedBigInteger('store_id')->default(10);
            $t->decimal('order_amount', 12, 2)->default(20); $t->string('order_status')->default('failed');
            $t->string('payment_status')->default('unpaid'); $t->timestamps();
        });
        Schema::create('carts', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('user_id')->default(7); $t->boolean('is_guest')->default(true);
            $t->unsignedBigInteger('module_id')->default(1); $t->unsignedBigInteger('store_id')->default(10);
            $t->integer('quantity')->default(1); $t->timestamps();
            $t->index(['user_id', 'is_guest', 'module_id', 'store_id']);
        });
        Schema::create('checkout_idempotencies', function (Blueprint $t): void {
            $t->id(); $t->string('idempotency_key')->unique(); $t->string('user_id'); $t->boolean('is_guest');
            $t->unsignedBigInteger('module_id')->nullable(); $t->unsignedBigInteger('order_id')->nullable();
            $t->string('request_fingerprint'); $t->string('status'); $t->dateTime('expires_at'); $t->timestamps();
        });
        Schema::create('items', function (Blueprint $t): void {
            $t->id(); $t->integer('stock'); $t->text('variations'); $t->timestamps();
        });
        (require database_path('migrations/2026_12_06_100000_create_checkout_stock_reservations_table.php'))->up();
        DB::table('modules')->insert(['id' => 1, 'module_type' => 'ecommerce', 'slug' => 'technology']);
    }

    private function dropFixtures(): void
    {
        // Exact fixture tables only, on the prevalidated disposable CI database.
        foreach (['checkout_stock_reservations', 'checkout_idempotencies', 'carts', 'orders', 'items', 'translations', 'modules'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    public function test_retained_cart_contender_waits_then_sees_committed_reservation_despite_older_snapshot(): void
    {
        DB::table('carts')->insert(['id' => 1]);
        $first = $this->actor(function ($socket): array {
            DB::beginTransaction();
            $refused = app(CheckoutCartGuard::class)->lockAndCheck($this->checkoutRequest('first_cart_key_00000001'));
            if ($refused !== null) throw new RuntimeException('First checkout unexpectedly refused.');
            DB::table('orders')->insert(['id' => 1001]);
            DB::table('checkout_stock_reservations')->insert([
                'order_id' => 1001, 'source' => 'new_order', 'status' => 'reserved',
                'expires_at' => now()->addMinutes(15), 'cart_snapshot' => json_encode([['id' => 1, 'hash' => 'fixture']]),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->send($socket, ['event' => 'locked']);
            $this->receive($socket, 'commit');
            DB::commit();
            return ['order_id' => 1001];
        });
        $firstReady = $this->start($first);
        $this->receive($first['socket'], 'locked');

        $second = $this->actor(function ($socket): array {
            DB::beginTransaction();
            // Force an RR snapshot while the first actor's reservation is still
            // uncommitted. A plain repeatable-read SELECT after waiting is wrong.
            $before = DB::table('checkout_stock_reservations')->count();
            $this->send($socket, ['event' => 'entering', 'snapshot_count' => $before,
                'connection_id' => (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id]);
            $response = app(CheckoutCartGuard::class)->lockAndCheck($this->checkoutRequest('different_cart_key_0002'));
            if ($response === null) DB::table('orders')->insert(['id' => 1002]);
            DB::commit();
            return ['status' => $response?->getStatusCode(), 'placed' => $response === null,
                'code' => $response?->getData(true)['errors'][0]['code'] ?? null];
        });
        $ready = $this->start($second);
        $this->assertNotSame($firstReady['connection_id'], $ready['connection_id']);
        $entering = $this->receive($second['socket'], 'entering');
        $this->assertSame($ready['connection_id'], $entering['connection_id']);
        $this->assertSame(0, $entering['snapshot_count']);
        $this->assertActualLockWait($ready['connection_id'], $second, $firstReady['connection_id'], 'carts');
        $this->send($first['socket'], ['event' => 'commit']);
        $this->receive($first['socket'], 'result');
        $result = $this->receive($second['socket'], 'result')['data'];
        $this->assertSame(409, $result['status']);
        $this->assertFalse($result['placed']);
        $this->assertSame('checkout_cart_reserved', $result['code']);
        $this->assertSame(1, DB::table('orders')->count());
        $this->assertSame(1, DB::table('carts')->count());
        $this->assertActorsExitedCleanly();
    }

    public function test_stale_idempotency_contender_waits_and_cannot_erase_completed_association(): void
    {
        DB::table('checkout_idempotencies')->insert([
            'id' => 1, 'idempotency_key' => 'same_checkout_key_00000001', 'user_id' => '7', 'is_guest' => 1,
            'request_fingerprint' => 'same-fingerprint', 'status' => 'pending', 'order_id' => null,
            'created_at' => now()->subMinutes(5), 'updated_at' => now()->subMinutes(5), 'expires_at' => now()->addDay(),
        ]);
        $first = $this->actor(function ($socket): array {
            DB::beginTransaction();
            DB::table('checkout_idempotencies')->where('id', 1)->lockForUpdate()->first();
            DB::table('orders')->insert(['id' => 1001]);
            DB::table('checkout_idempotencies')->where('id', 1)->update([
                'order_id' => 1001, 'status' => 'completed', 'updated_at' => now(),
            ]);
            $this->send($socket, ['event' => 'locked']);
            $this->receive($socket, 'commit');
            DB::commit();
            return ['order_id' => 1001];
        });
        $firstReady = $this->start($first);
        $this->receive($first['socket'], 'locked');
        $second = $this->actor(function ($socket): array {
            $stale = DB::table('checkout_idempotencies')->where('id', 1)->first();
            $this->send($socket, ['event' => 'entering', 'stale_order_id' => $stale->order_id,
                'connection_id' => (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id]);
            $method = new ReflectionMethod(CheckoutOrderLifecycleMiddleware::class, 'handleExistingReservation');
            $response = $method->invoke(new CheckoutOrderLifecycleMiddleware(), $stale,
                $stale->idempotency_key, '7', 1, 'same-fingerprint');
            return ['status' => $response->getStatusCode(), 'payload' => json_decode($response->getContent(), true)];
        });
        $ready = $this->start($second);
        $this->assertNotSame($firstReady['connection_id'], $ready['connection_id']);
        $entering = $this->receive($second['socket'], 'entering');
        $this->assertSame($ready['connection_id'], $entering['connection_id']);
        $this->assertNull($entering['stale_order_id']);
        $this->assertActualLockWait($ready['connection_id'], $second, $firstReady['connection_id'], 'checkout_idempotencies');
        $this->send($first['socket'], ['event' => 'commit']);
        $this->receive($first['socket'], 'result');
        $result = $this->receive($second['socket'], 'result')['data'];
        $this->assertSame(200, $result['status']);
        $this->assertTrue($result['payload']['idempotent_replay']);
        $this->assertSame(1001, $result['payload']['order_id']);
        $this->assertSame(1001, (int) DB::table('checkout_idempotencies')->value('order_id'));
        $this->assertSame('completed', DB::table('checkout_idempotencies')->value('status'));
        $this->assertSame(1, DB::table('orders')->count());
        $this->assertActorsExitedCleanly();
    }

    public function test_two_real_stock_trait_actors_cannot_reserve_the_same_last_unit(): void
    {
        DB::table('items')->insert(['id' => 1, 'stock' => 1, 'variations' => '[]']);
        $first = $this->actor(function ($socket): array {
            DB::beginTransaction();
            $this->reserveLastUnit();
            $this->send($socket, ['event' => 'locked']);
            $this->receive($socket, 'commit');
            DB::commit();
            return ['reserved' => true];
        });
        $firstReady = $this->start($first);
        $this->receive($first['socket'], 'locked');
        $second = $this->actor(function ($socket): array {
            DB::beginTransaction();
            $this->send($socket, ['event' => 'entering',
                'connection_id' => (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id]);
            try {
                $this->reserveLastUnit();
                DB::commit();
                return ['reserved' => true, 'rejected' => false];
            } catch (ValidationException) {
                DB::rollBack();
                return ['reserved' => false, 'rejected' => true];
            }
        });
        $ready = $this->start($second);
        $this->assertNotSame($firstReady['connection_id'], $ready['connection_id']);
        $entering = $this->receive($second['socket'], 'entering');
        $this->assertSame($ready['connection_id'], $entering['connection_id']);
        $this->assertActualLockWait($ready['connection_id'], $second, $firstReady['connection_id'], 'items');
        $this->send($first['socket'], ['event' => 'commit']);
        $this->assertTrue($this->receive($first['socket'], 'result')['data']['reserved']);
        $result = $this->receive($second['socket'], 'result')['data'];
        $this->assertFalse($result['reserved']);
        $this->assertTrue($result['rejected']);
        $this->assertSame(0, (int) DB::table('items')->value('stock'));
        $this->assertActorsExitedCleanly();
    }

    private function reserveLastUnit(): void
    {
        $prototype = new Item();
        $prototype->setRawAttributes(['id' => 1, 'stock' => 1, 'variations' => '[]'], true);
        $prototype->exists = true;
        // Exercise the real lock/read/check/update trait with a stale prototype.
        // Unrelated catalog/cache events and flash campaigns are outside this gate.
        Item::withoutEvents(fn () => (new class { use ItemStockTrait; })::reserveItemStockAtomically([
            ['item' => $prototype, 'quantity' => 1],
        ], false, false));
    }

    private function checkoutRequest(string $key): Request
    {
        $request = Request::create('/api/v1/customer/order/place', 'POST', [
            'guest_id' => 7, 'store_id' => 10, 'order_type' => 'delivery', 'payment_method' => 'digital_payment',
        ]);
        $request->headers->set('moduleId', '1');
        $request->headers->set('Idempotency-Key', $key);
        return $request;
    }

    /** @return array{pid: int, socket: resource} */
    private function actor(Closure $work): array
    {
        // Never fork an open PDO: a child's disconnect/destructor must not send
        // COM_QUIT over a connection inherited from its parent or sibling.
        DB::purge('mysql');
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($sockets === false) throw new RuntimeException('Could not create actor channel.');
        $pid = pcntl_fork();
        if ($pid === -1) throw new RuntimeException('Could not fork actor.');
        if ($pid === 0) {
            fclose($sockets[0]);
            foreach ($this->actors as $actor) fclose($actor['socket']);
            $this->actors = [];
            try {
                DB::purge('mysql');
                DB::statement('SET SESSION innodb_lock_wait_timeout = 15');
                DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                $session = DB::selectOne('SELECT CONNECTION_ID() AS id, @@transaction_isolation AS isolation_level');
                $this->send($sockets[1], ['event' => 'ready', 'connection_id' => (int) $session->id,
                    'isolation_level' => $session->isolation_level]);
                $this->receive($sockets[1], 'run');
                $data = $work($sockets[1]);
                $this->send($sockets[1], ['event' => 'result', 'data' => $data]);
                DB::disconnect('mysql');
                fclose($sockets[1]);
                exit(0);
            } catch (Throwable $error) {
                // Do not serialize PDO messages, bindings, credentials or stacks.
                $this->send($sockets[1], ['event' => 'actor_error', 'type' => get_class($error), 'code' => (string) $error->getCode()]);
                DB::disconnect('mysql');
                fclose($sockets[1]);
                exit(1);
            }
        }
        fclose($sockets[1]);
        $actor = ['pid' => $pid, 'socket' => $sockets[0]];
        $this->actors[] = $actor;
        return $actor;
    }

    private function start(array $actor): array
    {
        $ready = $this->receive($actor['socket'], 'ready');
        $this->assertSame('REPEATABLE-READ', $ready['isolation_level']);
        $this->assertGreaterThan(0, $ready['connection_id']);
        $this->send($actor['socket'], ['event' => 'run']);
        return $ready;
    }

    private function send($socket, array $frame): void
    {
        $line = json_encode($frame, JSON_THROW_ON_ERROR)."\n";
        if (fwrite($socket, $line) !== strlen($line)) throw new RuntimeException('Actor channel write failed.');
        fflush($socket);
    }

    private function receive($socket, string $event): array
    {
        stream_set_timeout($socket, 10);
        $line = fgets($socket);
        if ($line === false) throw new RuntimeException('Actor channel timed out or closed while waiting for '.$event.'.');
        $frame = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        if (($frame['event'] ?? null) !== $event) {
            throw new RuntimeException('Unexpected actor event: '.json_encode($frame, JSON_THROW_ON_ERROR));
        }
        return $frame;
    }

    private function assertActualLockWait(int $connectionId, array $actor, int $blockerId, string $table): void
    {
        $deadline = microtime(true) + 8;
        do {
            $readable = [$actor['socket']]; $write = null; $except = null;
            if (stream_select($readable, $write, $except, 0, 0) > 0) {
                $frame = $this->receive($actor['socket'], 'result');
                $this->fail('Contender finished before its required lock wait: '.json_encode($frame));
            }
            // INNODB_TRX summaries can be stale/inconsistent with actual waits.
            // Require the live MySQL 8 wait graph instead: the exact contender
            // waiting on a RECORD held by the exact first actor on this table.
            // https://dev.mysql.com/doc/refman/8.0/en/performance-schema-data-lock-waits-table.html
            // https://dev.mysql.com/doc/refman/8.0/en/innodb-information-schema-internal-data.html
            $waiting = DB::selectOne(<<<'SQL'
                SELECT requested.LOCK_TYPE AS lock_type, requested.LOCK_STATUS AS requested_status,
                    held.LOCK_STATUS AS held_status, requested.OBJECT_NAME AS table_name,
                    waiter.PROCESSLIST_ID AS waiter_id, blocker.PROCESSLIST_ID AS blocker_id
                FROM performance_schema.data_lock_waits AS waits
                JOIN performance_schema.data_locks AS requested
                    ON requested.ENGINE = waits.ENGINE
                    AND requested.ENGINE_LOCK_ID = waits.REQUESTING_ENGINE_LOCK_ID
                JOIN performance_schema.data_locks AS held
                    ON held.ENGINE = waits.ENGINE
                    AND held.ENGINE_LOCK_ID = waits.BLOCKING_ENGINE_LOCK_ID
                JOIN performance_schema.threads AS waiter ON waiter.THREAD_ID = waits.REQUESTING_THREAD_ID
                JOIN performance_schema.threads AS blocker ON blocker.THREAD_ID = waits.BLOCKING_THREAD_ID
                WHERE waits.ENGINE = 'INNODB' AND waiter.PROCESSLIST_ID = ? AND blocker.PROCESSLIST_ID = ?
                    AND requested.OBJECT_SCHEMA = 'mili_checkout_test' AND requested.OBJECT_NAME = ?
                    AND held.OBJECT_SCHEMA = requested.OBJECT_SCHEMA AND held.OBJECT_NAME = requested.OBJECT_NAME
                    AND requested.LOCK_TYPE = 'RECORD' AND requested.LOCK_STATUS = 'WAITING'
                    AND held.LOCK_TYPE = 'RECORD' AND held.LOCK_STATUS = 'GRANTED'
                LIMIT 1
                SQL, [$connectionId, $blockerId, $table]);
            if ($waiting !== null) {
                $this->assertSame('RECORD', $waiting->lock_type);
                $this->assertSame('WAITING', $waiting->requested_status);
                $this->assertSame('GRANTED', $waiting->held_status);
                $this->assertSame($table, $waiting->table_name);
                $this->assertSame($connectionId, (int) $waiting->waiter_id);
                $this->assertSame($blockerId, (int) $waiting->blocker_id);
                return;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);
        $this->fail('The contender never entered a real InnoDB lock wait; concurrency was not exercised. '
            .'Safe observer diagnostics: '.json_encode($this->observerDiagnostics($connectionId), JSON_THROW_ON_ERROR));
    }

    private function observerDiagnostics(int $connectionId): array
    {
        // Deliberately omit process SQL, transaction queries, lock record DATA,
        // bindings, account names and credentials. These are fixture identities
        // and lock classifications only, queried on the disposable CI server.
        $queries = [
            'observer' => 'SELECT CONNECTION_ID() AS id, DATABASE() AS db',
            'sessions' => "SELECT ID AS id, COMMAND AS command, STATE AS state FROM information_schema.processlist WHERE DB = 'mili_checkout_test' ORDER BY ID",
            'transactions' => 'SELECT trx_mysql_thread_id AS id, trx_state AS state, trx_isolation_level AS isolation_level FROM information_schema.innodb_trx ORDER BY trx_mysql_thread_id',
            'row_locks' => "SELECT t.PROCESSLIST_ID AS id, l.OBJECT_NAME AS table_name, l.INDEX_NAME AS index_name, l.LOCK_TYPE AS lock_type, l.LOCK_MODE AS lock_mode, l.LOCK_STATUS AS lock_status FROM performance_schema.data_locks l LEFT JOIN performance_schema.threads t ON t.THREAD_ID = l.THREAD_ID WHERE l.OBJECT_SCHEMA = 'mili_checkout_test' ORDER BY t.PROCESSLIST_ID LIMIT 30",
            'metadata_waits' => "SELECT t.PROCESSLIST_ID AS id, l.OBJECT_NAME AS table_name, l.LOCK_TYPE AS lock_type, l.LOCK_STATUS AS lock_status FROM performance_schema.metadata_locks l LEFT JOIN performance_schema.threads t ON t.THREAD_ID = l.OWNER_THREAD_ID WHERE l.OBJECT_SCHEMA = 'mili_checkout_test' AND l.LOCK_STATUS = 'PENDING' LIMIT 20",
        ];
        $result = ['contender_id' => $connectionId];
        foreach ($queries as $key => $query) {
            try {
                $result[$key] = DB::select($query);
            } catch (Throwable $error) {
                $result[$key] = ['error_type' => get_class($error), 'error_code' => (string) $error->getCode()];
            }
        }
        return $result;
    }

    private function assertActorsExitedCleanly(): void
    {
        foreach ($this->actors as $index => $actor) {
            $deadline = microtime(true) + 5;
            do {
                $done = pcntl_waitpid($actor['pid'], $status, WNOHANG);
                if ($done === $actor['pid']) {
                    $this->assertTrue(pcntl_wifexited($status));
                    $this->assertSame(0, pcntl_wexitstatus($status));
                    fclose($actor['socket']);
                    unset($this->actors[$index]);
                    continue 2;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            $this->fail('A concurrency actor did not exit before its deadline.');
        }
    }

    private function stopActors(): void
    {
        foreach ($this->actors as $actor) {
            $done = pcntl_waitpid($actor['pid'], $status, WNOHANG);
            if ($done === 0) {
                posix_kill($actor['pid'], SIGKILL);
                pcntl_waitpid($actor['pid'], $status);
            }
            if (is_resource($actor['socket'])) fclose($actor['socket']);
        }
        $this->actors = [];
    }
}
