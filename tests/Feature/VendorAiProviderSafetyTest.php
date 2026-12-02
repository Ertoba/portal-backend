<?php

namespace Tests\Feature;

use App\Services\System\BusinessSettingService;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Fluent;
use Mockery;
use Modules\AI\app\Core\Engines\OpenAIEngine;
use Modules\AI\app\Exceptions\AiProviderUnavailable;
use Modules\AI\app\Http\Controllers\Api\ProductAutoFillController;
use Modules\AI\app\Services\Products\Action\ProductAutoFillService;
use Modules\AI\app\Services\Products\Response\ProductResponse;
use OpenAI\Exceptions\ErrorException;
use OpenAI\Exceptions\TransporterException;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Responses\Chat\CreateResponse;
use Tests\TestCase;

final class VendorAiProviderSafetyTest extends TestCase
{
    private array $previousEnvironment = [];

    public function createApplication()
    {
        foreach (['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:'] as $key => $value) {
            $this->previousEnvironment[$key] ??= [getenv($key), $_SERVER[$key] ?? null, array_key_exists($key, $_SERVER), $_ENV[$key] ?? null, array_key_exists($key, $_ENV)];
            putenv($key.'='.$value);
            $_ENV[$key] = $_SERVER[$key] = $value;
        }

        return parent::createApplication();
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array', 'app.collect_translation_keys' => false]);
        DB::purge('sqlite');
        Http::preventStrayRequests();
        // No test may accidentally resolve a real OpenAI HTTP transport.
        OpenAI::fake();
        Schema::create('store_configs', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('store_id')->unique();
            $table->unsignedInteger('section_wise_ai_use_count')->default(0);
            $table->unsignedInteger('image_wise_ai_use_count')->default(0);
            $table->timestamps();
        });
        $settings = Mockery::mock(BusinessSettingService::class);
        $settings->shouldReceive('value')->andReturnUsing(fn ($key, ...$unused) => match ($key) {
            'section_wise_ai_limit', 'image_upload_limit_for_ai' => 10,
            default => null,
        });
        $this->app->instance(BusinessSettingService::class, $settings);
    }

    protected function tearDown(): void
    {
        try {
            DB::disconnect('sqlite');
            parent::tearDown();
        } finally {
            foreach ($this->previousEnvironment as $key => [$process, $server, $hasServer, $env, $hasEnv]) {
                putenv($process === false ? $key : $key.'='.$process);
                if ($hasServer) $_SERVER[$key] = $server; else unset($_SERVER[$key]);
                if ($hasEnv) $_ENV[$key] = $env; else unset($_ENV[$key]);
            }
        }
    }

    /** @dataProvider providerStatuses */
    public function test_provider_error_is_safe_503_and_never_vendor_401(int $status, string $kind): void
    {
        $canary = 'sk-test-secret-canary prompt-private-content';
        OpenAI::fake([new ErrorException(['message' => $canary, 'type' => $canary], new Response($status, ['Authorization' => $canary], $canary))]);
        try {
            (new OpenAIEngine())->core($canary);
            $this->fail('Provider failure must not become success.');
        } catch (AiProviderUnavailable $error) {
            $this->assertSame($kind, $error->kind);
            $this->assertSame($status, $error->providerStatus);
            $this->assertNull($error->getPrevious());
            $this->assertStringNotContainsString($canary, (string) $error);
            $request = Request::create('/api/v1/ai/generate-title-and-description');
            $response = $this->app->make(ExceptionHandler::class)->render($request, $error);
            $this->assertSame(503, $response->getStatusCode());
            $this->assertStringNotContainsString($canary, $response->getContent());
            $this->assertSame($kind === 'configuration' ? 'ai_configuration_unavailable' : 'ai_provider_unavailable', $response->getData(true)['errors'][0]['code']);
            Log::shouldReceive('warning')->once()->with('AI provider request failed', ['kind' => $kind, 'provider_status' => $status]);
            $this->assertTrue($error->report());
        }
    }

    public static function providerStatuses(): array
    {
        return [[401, 'configuration'], [403, 'configuration'], [429, 'provider'], [500, 'provider']];
    }

    public function test_transport_failure_drops_original_exception_and_request_headers(): void
    {
        $canary = 'transport-secret-canary';
        OpenAI::fake([new TransporterException(new ConnectException($canary, new PsrRequest('POST', 'https://example.invalid', ['Authorization' => $canary])))]);
        try {
            (new OpenAIEngine())->core('private prompt');
            $this->fail('Transport failure must not become success.');
        } catch (AiProviderUnavailable $error) {
            $this->assertSame('provider', $error->kind);
            $this->assertNull($error->getPrevious());
            $this->assertStringNotContainsString($canary, (string) $error);
        }
    }

    public function test_success_preserves_existing_model_and_request_shape(): void
    {
        $fake = OpenAI::fake([CreateResponse::fake(['choices' => [['message' => ['role' => 'assistant', 'content' => 'A safe title'], 'finish_reason' => 'stop', 'index' => 0]]])]);
        $this->assertSame('A safe title', (new OpenAIEngine())->core('fixture prompt'));
        $fake->chat()->assertSent(fn ($method, $parameters) => $method === 'create' && $parameters['model'] === 'gpt-4o' && $parameters['temperature'] === 0.3);
    }

    /** @dataProvider untrustedStoreIds */
    public function test_quota_uses_authorized_store_even_if_client_omits_or_spoofs_id(mixed $clientId): void
    {
        DB::table('store_configs')->insert(['store_id' => 20, 'section_wise_ai_use_count' => 10]);
        DB::table('store_configs')->insert(['store_id' => 999, 'section_wise_ai_use_count' => 0]);
        $service = Mockery::mock(ProductAutoFillService::class);
        $service->shouldNotReceive('titleAutoFill');
        $controller = new ProductAutoFillController($service, new ProductResponse());
        $request = $this->request(['store_id' => $clientId, 'module_type' => 'another-tenant']);
        $response = $controller->getTitleAndDescription($request);
        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(20, $request->store_id);
        $this->assertSame('ecommerce', $request->module_type);
        $this->assertSame(5, $request->module_id);
        $this->assertSame(0, DB::table('store_configs')->where('store_id', 999)->value('section_wise_ai_use_count'));
    }

    public static function untrustedStoreIds(): array
    {
        return [[null], [999], [7]]; // 7 is the legacy vendor ID, not store20.
    }

    public function test_success_counts_only_own_store_and_preserves_response_fields(): void
    {
        $service = Mockery::mock(ProductAutoFillService::class);
        $service->shouldReceive('titleAutoFill')->once()->with('Fixture', 'ka', 'ecommerce')->andReturn('Fixture title');
        $service->shouldReceive('descriptionAutoFill')->once()->with('Fixture', 'ka', 'ecommerce')->andReturn('Fixture description');
        $controller = new ProductAutoFillController($service, new ProductResponse());
        $request = $this->request(['store_id' => 7, 'vendor_employee' => new Fluent(['id' => 55])]);
        $response = $controller->getTitleAndDescription($request);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['title' => 'Fixture title', 'description' => 'Fixture description'], $response->getData(true));
        $this->assertSame(2, DB::table('store_configs')->where('store_id', 20)->value('section_wise_ai_use_count'));
        $this->assertSame(1, DB::table('store_configs')->count());
    }

    public function test_missing_authenticated_store_fails_closed_without_provider_or_counter(): void
    {
        $service = Mockery::mock(ProductAutoFillService::class);
        $service->shouldNotReceive('titleAutoFill');
        $controller = new ProductAutoFillController($service, new ProductResponse());
        try {
            $controller->getTitleAndDescription(Request::create('/api/v1/ai/test', 'GET', ['name' => 'Fixture', 'langCode' => 'ka', 'store_id' => 999]));
            $this->fail('Missing vendor context must not permit AI.');
        } catch (AuthorizationException $error) {
            $this->assertSame(0, DB::table('store_configs')->count());
        }
        OpenAI::assertNothingSent();
    }

    private function request(array $extra = []): Request
    {
        return Request::create('/api/v1/ai/generate-title-and-description', 'GET', array_merge([
            'name' => 'Fixture', 'langCode' => 'ka',
            'vendor' => new Fluent(['id' => 7, 'stores' => [new Fluent(['id' => 20, 'module_id' => 5, 'module' => new Fluent(['module_type' => 'ecommerce'])])]]),
        ], $extra));
    }
}
