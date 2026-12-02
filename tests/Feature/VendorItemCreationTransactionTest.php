<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Http\Requests\Vendor\Item\ItemUpdateRequest;
use App\Services\Item\ItemService;
use App\Services\Store\StoreCategoryService;
use App\Services\System\BusinessSettingService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Fluent;
use Mockery;
use RuntimeException;
use Tests\TestCase;

final class VendorItemCreationTransactionTest extends TestCase
{
    private bool $approvalRequired = false;
    private bool $categoryRequired = false;
    private array $previousEnvironment = [];

    public function createApplication()
    {
        // Pin the connection BEFORE providers boot: this fixture must never touch
        // a configured development or production database, even when run alone.
        foreach (['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:'] as $key => $value) {
            if (! array_key_exists($key, $this->previousEnvironment)) {
                $this->previousEnvironment[$key] = [
                    'process' => getenv($key),
                    'server' => $_SERVER[$key] ?? null,
                    'server_exists' => array_key_exists($key, $_SERVER),
                    'env' => $_ENV[$key] ?? null,
                    'env_exists' => array_key_exists($key, $_ENV),
                ];
            }
            putenv($key.'='.$value);
            $_ENV[$key] = $_SERVER[$key] = $value;
        }

        return parent::createApplication();
    }

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array',
            'api_cache.store' => 'array',
            'app.collect_translation_keys' => false,
        ]);
        DB::purge('sqlite');
        Http::preventStrayRequests();

        $this->createSchema();
        $settings = Mockery::mock(BusinessSettingService::class);
        $settings->shouldReceive('value')->andReturnUsing(function ($key, ...$unused) {
            return match ($key) {
                'local_storage' => 1,
                'product_approval' => $this->approvalRequired ? 1 : 0,
                'product_approval_datas' => json_encode(['Add_new_product' => 1]),
                'store_category_status' => 1,
                default => null,
            };
        });
        $this->app->instance(BusinessSettingService::class, $settings);
        $categories = Mockery::mock(StoreCategoryService::class);
        $categories->shouldReceive('existsForResolvedStore')->with(1)->andReturnUsing(fn () => $this->categoryRequired);
        $this->app->instance(StoreCategoryService::class, $categories);
    }

    protected function tearDown(): void
    {
        try {
            try {
                DB::disconnect('sqlite');
            } finally {
                parent::tearDown();
            }
        } finally {
            foreach ($this->previousEnvironment as $key => $previous) {
                putenv($previous['process'] === false ? $key : $key.'='.$previous['process']);
                if ($previous['server_exists']) {
                    $_SERVER[$key] = $previous['server'];
                } else {
                    unset($_SERVER[$key]);
                }
                if ($previous['env_exists']) {
                    $_ENV[$key] = $previous['env'];
                } else {
                    unset($_ENV[$key]);
                }
            }
        }
    }

    public function test_post_insert_failure_rolls_back_item_and_all_related_database_rows(): void
    {
        $service = new class extends ItemService
        {
            protected function createTaxables(\Illuminate\Database\Eloquent\Model $model, array $taxIds): void
            {
                if ($model instanceof Item) {
                    self::assertPersistedBeforeFailure();
                    // This is the same post-insert stage as the missing tax-service
                    // failure, after taxonomy, pivots, storage and translations exist.
                    DB::table('taxables')->insert(['taxable_id' => $model->id, 'taxable_type' => Item::class]);
                    throw new RuntimeException('Injected post-insert tax failure');
                }
            }

            private static function assertPersistedBeforeFailure(): void
            {
                foreach (['items', 'tags', 'nutritions', 'allergies', 'generic_names', 'item_tag', 'item_nutrition', 'allergy_item', 'storages', 'translations'] as $table) {
                    if (DB::table($table)->count() === 0) {
                        throw new RuntimeException('Fixture did not reach persisted stage: '.$table);
                    }
                }
            }
        };

        try {
            $service->createForStore($this->payload(), $this->store(subscription: true));
            $this->fail('The injected error must propagate, not become a success response.');
        } catch (RuntimeException $error) {
            $this->assertSame('Injected post-insert tax failure', $error->getMessage());
        }

        foreach (['items', 'tags', 'nutritions', 'allergies', 'generic_names', 'item_tag', 'item_nutrition', 'allergy_item', 'storages', 'translations', 'taxables', 'temp_products'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table.' must roll back with the item.');
        }
        $this->assertSame(1, (int) DB::table('stores')->where('id', 1)->value('item_section'));
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_normal_creation_keeps_http_201_and_commits_related_rows(): void
    {
        $result = $this->serviceWithoutTaxSetup()->createForStore($this->payload(), $this->store());

        $this->assertSame(201, $result['status_code']);
        $this->assertSame(1, DB::table('items')->count());
        $this->assertSame('transaction-test-item', DB::table('items')->value('slug'));
        $this->assertSame(2, DB::table('translations')->count());
        $this->assertSame(1, DB::table('item_tag')->count());
        $this->assertGreaterThan(0, DB::table('storages')->count());
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_approval_creation_keeps_http_200_and_commits_pending_item(): void
    {
        $this->approvalRequired = true;
        $result = $this->serviceWithoutTaxSetup()->createForStore($this->payload(), $this->store());

        $this->assertSame(200, $result['status_code']);
        $this->assertSame(0, (int) DB::table('items')->value('is_approved'));
        $this->assertSame(1, DB::table('temp_products')->count());
        $this->assertSame(4, DB::table('translations')->count());
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_validation_failure_keeps_http_422_without_creating_an_item(): void
    {
        $result = $this->serviceWithoutTaxSetup()->createForStore($this->payload() + [
            'choice' => '["Size"]', 'choice_no' => '[1]', 'choice_options_1' => '[]',
        ], $this->store());

        $this->assertSame(422, $result['status_code']);
        $this->assertSame(0, DB::table('items')->count());
        $this->assertSame(0, DB::table('tags')->count());
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_metadata_edit_without_current_stock_preserves_inventory(): void
    {
        $store = $this->store();
        $service = $this->serviceWithoutTaxSetup();
        $service->createForStore($this->payload() + ['current_stock' => 5], $store);
        $id = DB::table('items')->value('id');

        $result = $service->updateForStore($this->payload() + ['id' => $id], $store);

        $this->assertSame(200, $result['status_code']);
        $this->assertSame(5, (int) DB::table('items')->where('id', $id)->value('stock'));
    }

    public function test_explicit_zero_and_restock_are_still_applied(): void
    {
        $store = $this->store();
        $service = $this->serviceWithoutTaxSetup();
        $service->createForStore($this->payload() + ['current_stock' => 5], $store);
        $id = DB::table('items')->value('id');

        foreach ([0, 7] as $quantity) {
            $result = $service->updateForStore($this->payload() + ['id' => $id, 'current_stock' => $quantity], $store);
            $this->assertSame(200, $result['status_code']);
            $this->assertSame($quantity, (int) DB::table('items')->where('id', $id)->value('stock'));
        }
    }

    public function test_legacy_zero_category_becomes_null_but_real_ids_remain_tenant_scoped(): void
    {
        DB::table('store_categories')->insert([['id' => 11, 'store_id' => 1], ['id' => 12, 'store_id' => 2]]);
        $zero = $this->inputRequest(['store_category_id' => '0']);
        $this->assertNull($zero->input('store_category_id'));
        $this->assertFalse($this->inputValidator($zero)->fails());

        $this->categoryRequired = true;
        $this->assertTrue($this->inputValidator($this->inputRequest(['store_category_id' => 0]))->fails());
        $this->assertFalse($this->inputValidator($this->inputRequest(['store_category_id' => 11]))->fails());
        $this->assertTrue($this->inputValidator($this->inputRequest(['store_category_id' => 12]))->fails());
        $this->assertTrue($this->inputValidator($this->inputRequest(['store_category_id' => 999]))->fails());
    }

    public function test_stock_field_is_optional_on_metadata_edit_but_validates_any_supplied_quantity(): void
    {
        $this->assertFalse($this->inputValidator($this->inputRequest([]))->fails());
        foreach ([0, '0', 7, '7'] as $valid) {
            $this->assertFalse($this->inputValidator($this->inputRequest(['current_stock' => $valid]))->fails());
        }
        foreach ([-1, 'bad', 1.5, null] as $invalid) {
            $this->assertTrue($this->inputValidator($this->inputRequest(['current_stock' => $invalid]))->fails());
        }
    }

    private function inputRequest(array $input): ItemUpdateRequest
    {
        $request = new class extends ItemUpdateRequest
        {
            public function normalize(): void { parent::prepareForValidation(); }
            public function vendorStore(): mixed { return new Fluent(['id' => 1]); }
        };
        $request->initialize([], $input);
        $request->setMethod('POST');
        $request->normalize();

        return $request;
    }

    private function inputValidator(ItemUpdateRequest $request): \Illuminate\Contracts\Validation\Validator
    {
        return Validator::make($request->all(), array_intersect_key($request->rules(), array_flip(['store_category_id', 'current_stock'])));
    }

    private function serviceWithoutTaxSetup(): ItemService
    {
        return new class extends ItemService
        {
            protected function productWiseTaxSetup(): mixed
            {
                return null;
            }
        };
    }

    private function payload(): array
    {
        return [
            'category_id' => 1, 'price' => 10,
            'tags' => 'transaction-tag', 'nutritions' => 'transaction-nutrition',
            'allergies' => 'transaction-allergy', 'generic_name' => 'transaction-generic',
            'translations' => [
                ['locale' => 'en', 'key' => 'name', 'value' => 'Transaction Test Item'],
                ['locale' => 'en', 'key' => 'description', 'value' => 'Regression fixture'],
            ],
        ];
    }

    private function store(bool $subscription = false): Fluent
    {
        DB::table('stores')->insert(['id' => 1, 'zone_id' => 1, 'item_section' => 1]);

        return new class([
            'id' => 1, 'item_section' => 1, 'module_id' => 1,
            'module' => new Fluent(['module_type' => 'food']),
            'store_business_model' => $subscription ? 'subscription' : 'commission',
            'store_sub' => new Fluent(['max_product' => 1]),
        ]) extends Fluent
        {
            public function update(array $attributes): void
            {
                DB::table('stores')->where('id', $this->id)->update($attributes);
                foreach ($attributes as $key => $value) {
                    $this[$key] = $value;
                }
            }
        };
    }

    private function createSchema(): void
    {
        Schema::create('stores', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('zone_id');
            $table->boolean('item_section')->default(true);
        });
        Schema::create('store_configs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('store_id');
        });
        Schema::create('categories', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('parent_id')->default(0);
        });
        DB::table('categories')->insert(['id' => 1]);
        Schema::create('store_categories', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('store_id');
        });

        foreach (['items', 'temp_products'] as $name) {
            Schema::create($name, function (Blueprint $table): void {
                $table->id();
                foreach (['name', 'description', 'slug', 'category_ids', 'choice_options', 'variations', 'food_variations', 'image', 'video', 'video_link', 'available_time_starts', 'available_time_ends', 'discount_type', 'attributes', 'add_ons', 'images', 'tag_ids', 'nutrition_ids', 'allergy_ids', 'generic_ids'] as $column) {
                    $table->text($column)->nullable();
                }
                foreach (['category_id', 'store_category_id', 'store_id', 'module_id', 'top_category_id', 'zone_id', 'unit_id', 'stock', 'maximum_cart_quantity', 'veg', 'organic', 'is_halal', 'item_id', 'common_condition_id', 'brand_id', 'is_prescription_required', 'basic'] as $column) {
                    $table->integer($column)->nullable();
                }
                $table->float('price')->nullable();
                $table->float('discount')->nullable();
                $table->boolean('is_approved')->default(true);
                $table->timestamps();
            });
        }
        foreach (['tags' => 'tag', 'nutritions' => 'nutrition', 'allergies' => 'allergy', 'generic_names' => 'generic_name'] as $name => $column) {
            Schema::create($name, function (Blueprint $table) use ($column): void {
                $table->id();
                $table->string($column);
                $table->timestamps();
            });
        }
        foreach (['item_tag' => 'tag_id', 'item_nutrition' => 'nutrition_id', 'allergy_item' => 'allergy_id', 'item_generic_names' => 'generic_name_id'] as $name => $column) {
            Schema::create($name, function (Blueprint $table) use ($column): void {
                $table->id();
                $table->unsignedBigInteger('item_id');
                $table->unsignedBigInteger($column);
            });
        }
        Schema::create('translations', function (Blueprint $table): void {
            $table->id();
            $table->string('translationable_type');
            $table->unsignedBigInteger('translationable_id');
            $table->string('locale');
            $table->string('key');
            $table->text('value');
            $table->timestamps();
        });
        Schema::create('storages', function (Blueprint $table): void {
            $table->id();
            $table->string('data_type');
            $table->unsignedBigInteger('data_id');
            $table->string('key');
            $table->string('value');
            $table->timestamps();
        });
        Schema::create('taxables', function (Blueprint $table): void {
            $table->id();
            $table->string('taxable_type');
            $table->unsignedBigInteger('taxable_id');
        });
    }
}
