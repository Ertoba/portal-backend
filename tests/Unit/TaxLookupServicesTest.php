<?php

namespace Tests\Unit;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Facade;
use Modules\TaxModule\Entities\SystemTaxSetup;
use Modules\TaxModule\Entities\Tax;
use Modules\TaxModule\Services\SystemTaxSetupService;
use Modules\TaxModule\Services\TaxService;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class TaxLookupServicesTest extends TestCase
{
    private Application $application;
    private Capsule $database;
    private mixed $previousContainer;
    private mixed $previousFacadeApplication;
    private mixed $previousResolver;
    private mixed $previousDispatcher;
    private array $previousEnvironment = [];
    private array $previousPaginationResolvers = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Pin SQLite before creating any container. Do not boot the real application's
        // kernel, load its .env, run its providers, or touch its configured database.
        foreach (['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:'] as $key => $value) {
            $this->previousEnvironment[$key] = [
                'process' => getenv($key),
                'server' => $_SERVER[$key] ?? null,
                'server_exists' => array_key_exists($key, $_SERVER),
                'env' => $_ENV[$key] ?? null,
                'env_exists' => array_key_exists($key, $_ENV),
            ];
            putenv($key.'='.$value);
            $_SERVER[$key] = $_ENV[$key] = $value;
        }

        $this->previousContainer = Container::getInstance();
        $this->previousFacadeApplication = Facade::getFacadeApplication();
        $this->previousResolver = Model::getConnectionResolver();
        $this->previousDispatcher = Model::getEventDispatcher();

        // A preceding application-backed test may leave paginator callbacks that
        // capture its now-flushed request container. Keep this fixture independent
        // of that test order and restore the exact callbacks, including nulls.
        foreach (['currentPathResolver', 'currentPageResolver', 'queryStringResolver'] as $property) {
            $this->previousPaginationResolvers[$property] = (new ReflectionProperty(AbstractPaginator::class, $property))->getValue();
        }
        Paginator::currentPathResolver(static fn (): string => '/tax-service-fixture');
        Paginator::currentPageResolver(static fn (string $pageName = 'page'): int => 1);
        Paginator::queryStringResolver(static fn (): array => []);

        $this->application = new Application(dirname(__DIR__, 2));
        $this->application->instance('config', new Repository(['default_pagination' => 2]));
        $this->database = new Capsule($this->application);
        $this->database->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $this->database->bootEloquent();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->application);

        $schema = $this->database->getConnection()->getSchemaBuilder();
        $schema->create('system_tax_setups', function (Blueprint $table): void {
            $table->id();
            $table->string('tax_payer')->default('vendor');
            $table->string('tax_type')->default('product_wise');
            $table->boolean('is_active')->default(true);
            $table->boolean('is_default')->default(true);
            $table->boolean('is_included')->default(false);
            $table->string('country_code')->nullable();
            $table->timestamps();
        });
        $schema->create('tax_additional_setups', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('system_tax_setup_id');
            $table->string('name')->default('delivery_charge');
            $table->timestamps();
        });
        $schema->create('taxes', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->decimal('tax_rate', 10, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_default')->default(true);
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        $this->database->getDatabaseManager()->disconnect();

        if ($this->previousResolver) {
            Model::setConnectionResolver($this->previousResolver);
        } else {
            Model::unsetConnectionResolver();
        }
        if ($this->previousDispatcher) {
            Model::setEventDispatcher($this->previousDispatcher);
        } else {
            Model::unsetEventDispatcher();
        }
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->previousFacadeApplication);
        Container::setInstance($this->previousContainer);

        foreach ($this->previousPaginationResolvers as $property => $resolver) {
            (new ReflectionProperty(AbstractPaginator::class, $property))->setValue(null, $resolver);
        }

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

        parent::tearDown();
    }

    private function setupService(bool $published = true): SystemTaxSetupService
    {
        return new class($published) extends SystemTaxSetupService
        {
            public function __construct(private bool $published) {}

            protected function isTaxModulePublished(): bool
            {
                return $this->published;
            }
        };
    }

    private function insertSetup(array $attributes = []): int
    {
        return $this->database->getConnection()->table('system_tax_setups')->insertGetId($attributes + [
            'tax_payer' => 'vendor', 'tax_type' => 'product_wise', 'is_active' => 1, 'is_default' => 1,
        ]);
    }

    private function insertTax(array $attributes = []): int
    {
        return $this->database->getConnection()->table('taxes')->insertGetId($attributes + [
            'name' => 'VAT', 'tax_rate' => 18, 'is_active' => 1, 'is_default' => 1,
        ]);
    }

    public function test_services_resolve_through_the_existing_container_autoload_contract(): void
    {
        $this->assertInstanceOf(SystemTaxSetupService::class, $this->application->make(SystemTaxSetupService::class));
        $this->assertInstanceOf(TaxService::class, $this->application->make(TaxService::class));
    }

    public function test_unpublished_module_returns_empty_contract_without_database_queries(): void
    {
        $this->database->getConnection()->enableQueryLog();

        $service = $this->setupService(published: false);
        $this->assertSame(['productWiseTax' => false, 'categoryWiseTax' => false, 'taxVats' => []], $service->getTaxSystemType());
        $this->assertSame([], $this->database->getConnection()->getQueryLog());
    }

    public function test_real_published_guard_handles_absent_module_without_database_queries(): void
    {
        // The existing tests directory has no addon registration. Never create or
        // modify an entitlement/activation file merely to configure this fixture.
        $this->application->setBasePath(__DIR__);
        $this->database->getConnection()->enableQueryLog();

        $service = new SystemTaxSetupService;
        $this->assertSame(['productWiseTax' => false, 'categoryWiseTax' => false, 'taxVats' => []], $service->getTaxSystemType());
        $this->assertSame([], $this->database->getConnection()->getQueryLog());
    }

    public function test_absent_active_default_setup_returns_empty_contract_without_tax_lookup(): void
    {
        $this->insertSetup(['is_active' => 0]);
        $this->insertSetup(['is_default' => 0]);
        $this->insertSetup(['tax_payer' => 'parcel']);
        $this->database->getConnection()->enableQueryLog();

        $this->assertSame(['productWiseTax' => false, 'categoryWiseTax' => false, 'taxVats' => []], $this->setupService()->getTaxSystemType());
        $this->assertCount(1, $this->database->getConnection()->getQueryLog());
    }

    public function test_product_setup_lists_only_active_default_rates_and_expected_columns(): void
    {
        $this->insertSetup();
        $selectedId = $this->insertTax();
        $this->insertTax(['is_active' => 0]);
        $this->insertTax(['is_default' => 0]);

        $result = $this->setupService()->getTaxSystemType();

        $this->assertTrue($result['productWiseTax']);
        $this->assertFalse($result['categoryWiseTax']);
        $this->assertInstanceOf(Collection::class, $result['taxVats']);
        $this->assertSame([$selectedId], $result['taxVats']->modelKeys());
        $this->assertSame(['id', 'name', 'tax_rate'], array_keys($result['taxVats']->first()->getAttributes()));
    }

    public function test_tax_list_can_be_omitted_without_querying_rates(): void
    {
        $this->insertSetup();
        $this->database->getConnection()->enableQueryLog();

        $this->assertSame(['productWiseTax' => true, 'categoryWiseTax' => false, 'taxVats' => []], $this->setupService()->getTaxSystemType(getTaxVatList: false));
        $this->assertCount(1, $this->database->getConnection()->getQueryLog());
    }

    public function test_included_tax_disables_product_category_flags_and_skips_the_rate_lookup(): void
    {
        $this->insertSetup(['is_included' => 1, 'tax_type' => 'category_wise']);
        $this->insertTax();
        $this->database->getConnection()->enableQueryLog();

        $this->assertSame(['productWiseTax' => false, 'categoryWiseTax' => false, 'taxVats' => []], $this->setupService()->getTaxSystemType());
        $this->assertCount(1, $this->database->getConnection()->getQueryLog());
    }

    public function test_category_setup_uses_requested_payer_without_crossing_vendor_parcel_or_service(): void
    {
        $this->insertSetup(['tax_payer' => 'vendor']);
        $this->insertSetup(['tax_payer' => 'parcel', 'tax_type' => 'category_wise']);
        $this->insertSetup(['tax_payer' => 'service_provider', 'tax_type' => 'order_wise']);
        $service = $this->setupService();

        $this->assertSame(['productWiseTax' => false, 'categoryWiseTax' => true, 'taxVats' => []], $service->getTaxSystemType(getTaxVatList: false, taxPayer: 'parcel'));
        $this->assertSame(['productWiseTax' => true, 'categoryWiseTax' => false, 'taxVats' => []], $service->getTaxSystemType(getTaxVatList: false));
        $this->assertSame(['productWiseTax' => false, 'categoryWiseTax' => false, 'taxVats' => []], $service->getTaxSystemType(getTaxVatList: false, taxPayer: 'service_provider'));
    }

    public function test_non_product_category_setup_still_returns_the_requested_rate_list(): void
    {
        $this->insertSetup(['tax_type' => 'order_wise']);
        $taxId = $this->insertTax();

        $result = $this->setupService()->getTaxSystemType();

        $this->assertFalse($result['productWiseTax']);
        $this->assertFalse($result['categoryWiseTax']);
        $this->assertSame([$taxId], $result['taxVats']->modelKeys());
    }

    public function test_product_default_lookup_preserves_the_existing_active_default_selection(): void
    {
        $this->insertSetup(['is_active' => 0]);
        $this->insertSetup(['is_default' => 0]);
        $setupId = $this->insertSetup();

        $setup = $this->setupService()->findProductWiseDefault();

        $this->assertInstanceOf(SystemTaxSetup::class, $setup);
        $this->assertSame($setupId, $setup->id);
    }

    public function test_product_default_lookup_does_not_skip_a_selected_category_setup(): void
    {
        $this->insertSetup(['tax_type' => 'category_wise']);
        $this->insertSetup(['tax_type' => 'product_wise']);

        $this->assertNull($this->setupService()->findProductWiseDefault());
    }

    public function test_product_default_lookup_returns_null_when_no_setup_exists(): void
    {
        $this->assertNull($this->setupService()->findProductWiseDefault());
    }

    public function test_default_lookup_preserves_the_official_non_payer_specific_selection(): void
    {
        $this->insertSetup(['is_active' => 0]);
        $this->insertSetup(['is_default' => 0]);
        $parcelId = $this->insertSetup(['tax_payer' => 'parcel']);
        $this->insertSetup(['tax_payer' => 'vendor']);

        $setup = (new SystemTaxSetupService)->findDefault();

        $this->assertSame($parcelId, $setup->id);
        $this->assertSame('parcel', $setup->tax_payer);
    }

    public function test_active_payer_lookup_does_not_require_default_status(): void
    {
        $this->insertSetup(['tax_payer' => 'parcel']);
        $this->insertSetup(['tax_payer' => 'vendor', 'is_active' => 0]);
        $vendorId = $this->insertSetup(['tax_payer' => 'vendor', 'is_default' => 0]);

        $service = new SystemTaxSetupService;

        $this->assertSame($vendorId, $service->findActiveByTaxPayer('vendor')->id);
        $this->assertNull($service->findActiveByTaxPayer('service_provider'));
    }

    public function test_active_payer_lookup_with_data_filters_optional_country_and_loads_relation(): void
    {
        $usId = $this->insertSetup(['tax_payer' => 'vendor', 'country_code' => 'US', 'is_default' => 0]);
        $this->insertSetup(['tax_payer' => 'vendor', 'country_code' => 'GE', 'is_active' => 0]);
        $geId = $this->insertSetup(['tax_payer' => 'vendor', 'country_code' => 'GE']);
        $this->database->getConnection()->table('tax_additional_setups')->insert(['system_tax_setup_id' => $geId]);
        $service = new SystemTaxSetupService;

        $setup = $service->findActiveByTaxPayerWithData('vendor', 'GE');

        $this->assertSame($geId, $setup->id);
        $this->assertTrue($setup->relationLoaded('additionalData'));
        $this->assertCount(1, $setup->additionalData);
        $this->assertSame($usId, $service->findActiveByTaxPayerWithData('vendor')->id);
        $this->assertNull($service->findActiveByTaxPayerWithData('parcel', 'GE'));
    }

    public function test_id_lookup_is_keyed_and_preserves_inactive_and_non_default_existing_rates(): void
    {
        $activeId = $this->insertTax();
        $inactiveId = $this->insertTax(['is_active' => 0]);
        $nonDefaultId = $this->insertTax(['is_default' => 0]);
        $this->insertTax(['name' => 'Unrelated rate']);

        $result = (new TaxService)->getByIds([$inactiveId, $activeId, $nonDefaultId, $inactiveId, 999999]);

        $this->assertInstanceOf(Collection::class, $result);
        $this->assertCount(3, $result);
        foreach ([$activeId, $inactiveId, $nonDefaultId] as $id) {
            $this->assertInstanceOf(Tax::class, $result->get($id));
            $this->assertSame($id, $result->get($id)->id);
        }
        $this->assertSame(['id', 'name', 'tax_rate'], array_keys($result->get($inactiveId)->getAttributes()));
        $this->assertSame(['id', 'name', 'tax_rate'], array_keys($result->get($nonDefaultId)->getAttributes()));
        $this->assertNull($result->get(999999));
    }

    public function test_active_rate_lookup_filters_ids_and_active_status_but_not_default_status(): void
    {
        $activeId = $this->insertTax();
        $inactiveId = $this->insertTax(['is_active' => 0]);
        $nonDefaultId = $this->insertTax(['is_default' => 0]);
        $this->insertTax(['name' => 'Unrelated rate']);

        $result = (new TaxService)->getActiveRates([$activeId, $inactiveId, $nonDefaultId]);

        $this->assertInstanceOf(Collection::class, $result);
        $this->assertSame([$activeId, $nonDefaultId], $result->modelKeys());
        $this->assertSame(['id', 'name', 'tax_rate'], array_keys($result->first()->getAttributes()));
    }

    public function test_rate_list_paginates_only_active_rates_newest_first(): void
    {
        $oldestId = $this->insertTax(['created_at' => '2026-01-01 00:00:00']);
        $middleId = $this->insertTax(['created_at' => '2026-02-01 00:00:00', 'is_default' => 0]);
        $newestId = $this->insertTax(['created_at' => '2026-03-01 00:00:00']);
        $this->insertTax(['created_at' => '2026-04-01 00:00:00', 'is_active' => 0]);
        $service = new TaxService;

        $firstPage = $service->getList();
        $secondPage = $service->getList(paginate: ['per_page' => 2, 'page' => 2]);

        $this->assertSame(3, $firstPage->total());
        $this->assertSame(2, $firstPage->perPage());
        $this->assertSame('/tax-service-fixture', $firstPage->path());
        $this->assertSame([$newestId, $middleId], $firstPage->getCollection()->modelKeys());
        $this->assertSame([$oldestId], $secondPage->getCollection()->modelKeys());
        $this->assertSame(2, $secondPage->currentPage());
    }

    public function test_empty_id_lookup_returns_empty_eloquent_collection_without_query(): void
    {
        $this->database->getConnection()->enableQueryLog();

        $result = (new TaxService)->getByIds([]);

        $this->assertInstanceOf(Collection::class, $result);
        $this->assertCount(0, $result);
        $this->assertSame([], $this->database->getConnection()->getQueryLog());
    }
}
