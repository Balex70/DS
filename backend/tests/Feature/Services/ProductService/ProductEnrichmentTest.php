<?php

namespace Tests\Feature\Services;

use App\Actions\CreateAppLogAction;
use App\Dropshipping\Contracts\DropshippingProviderInterface;
use App\Dropshipping\DropshippingManager;
use App\Dropshipping\Mappers\CjProductMapper;
use App\Enums\AppLogLevelEnum;
use App\Enums\AppLogRealmEnum;
use App\Enums\ProductAiStatusEnum;
use App\Enums\ProductVariantAiStatusEnum;
use App\Models\Material;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\ProductImageService;
use App\Services\ProductSearchIndexer;
use App\Services\ProductService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class ProductEnrichmentTest extends TestCase
{
    use RefreshDatabase;

    protected ProductService $service;

    protected function setUp(): void
    {
        parent::setUp();

        // $this->service = app(ProductService::class);
    }

    public function test_enrichment_fails_when_provider_throws_exception()
    {
        $errorMessage = 'CJ API request failed';

        $product = Product::factory()->create();

        // Mock provider
        $provider = Mockery::mock(DropshippingProviderInterface::class);
        $provider->shouldReceive('getProductDetails')
            ->once()
            ->with($product->external_id)
            ->andThrow(new \RuntimeException($errorMessage));

        // Mock manager
        $manager = Mockery::mock(DropshippingManager::class);
        $manager->shouldReceive('driver')
            ->once()
            ->andReturn($provider);

        // Mock application logs
        $createAppLogAction = Mockery::mock(CreateAppLogAction::class);
        $createAppLogAction->shouldReceive('execute')
            ->twice()
            ->withArgs(function ($level, $realm, $message) use ($product, $errorMessage) {
                $this->assertSame(AppLogRealmEnum::PRODUCT, $realm);

                if ($level === AppLogLevelEnum::INFO) {
                    $this->assertStringContainsString('enrichment started', $message);
                } else {
                    $this->assertSame(AppLogLevelEnum::ERROR, $level);
                    $this->assertStringContainsString($errorMessage, $message);
                    $this->assertStringContainsString((string) $product->id, $message);
                }

                return true;
            });

        // Mock search indexing
        $productSearchIndexer = Mockery::mock(ProductSearchIndexer::class);
        $productSearchIndexer->shouldNotReceive('indexProduct');
        
        // Register dependencies
        $this->app->instance(DropshippingManager::class, $manager);
        $this->app->instance(CreateAppLogAction::class, $createAppLogAction);
        $this->app->instance(ProductSearchIndexer::class, $productSearchIndexer);

        // Resolve service after registering mocks
        $this->service = app(ProductService::class);

        // Execute
        $this->service->enrichProduct($product);

        // Assert
        $product->refresh();

        $this->assertNotNull($product->enrichment_failed_at);
        $this->assertSame($errorMessage, $product->enrichment_error);
    }
    
    public function test_enrichment_fails_when_mapping_throws_exception()
    {
        $errorMessage = 'Product mapping failed';

        $product = Product::factory()->create();

        // Mock provider
        $provider = Mockery::mock(DropshippingProviderInterface::class);

        $provider->shouldReceive('getProductDetails')
            ->once()
            ->with($product->external_id)
            ->andReturn([]);

        // Mock manager
        $manager = Mockery::mock(DropshippingManager::class);

        $manager->shouldReceive('driver')
            ->once()
            ->andReturn($provider);

        // Mock mapper
        $mapper = Mockery::mock(CjProductMapper::class);

        $mapper->shouldReceive('mapDetail')
            ->once()
            ->andThrow(new \RuntimeException($errorMessage));

        // Mock application logs
        $createAppLogAction = Mockery::mock(CreateAppLogAction::class);

        $createAppLogAction->shouldReceive('execute')
            ->twice()
            ->withArgs(function ($level, $realm, $message) use ($errorMessage) {
                $this->assertSame(AppLogRealmEnum::PRODUCT, $realm);

                if ($level === AppLogLevelEnum::ERROR) {
                    $this->assertStringContainsString($errorMessage, $message);
                    $this->assertStringContainsString('enrichment failed during processing', $message);
                }

                return true;
            });

        // Mock search indexing
        $productSearchIndexer = Mockery::mock(ProductSearchIndexer::class);

        $productSearchIndexer->shouldNotReceive('indexProduct');

        // Register dependencies
        $this->app->instance(DropshippingManager::class, $manager);
        $this->app->instance(CjProductMapper::class, $mapper);
        $this->app->instance(CreateAppLogAction::class, $createAppLogAction);
        $this->app->instance(ProductSearchIndexer::class, $productSearchIndexer);

        // Execute
        $service = app(ProductService::class);
        $service->enrichProduct($product);

        // Assert
        $product->refresh();

        $this->assertNotNull($product->enrichment_failed_at);
        $this->assertSame($errorMessage, $product->enrichment_error);
    }
    
    public function test_enrichment_updates_product_successfully()
    {
        $product = Product::factory()->create([
            'name_raw' => 'Original product name',
            'ai_status' => ProductAiStatusEnum::DONE->value,
            'enrichment_failed_at' => now(),
            'enrichment_error' => 'Previous error',
        ]);

        $mappedDetails = [
            'name_raw' => 'Updated product name',
            'sku' => 'UPDATED-SKU',
            'description_raw' => 'Updated description',
            'price' => 1000,
            'now_price' => 900,
            'suggested_price' => 1200,
            'add_mark_status' => false,
            'warehouse_inventory_num' => 50,
            'raw_data' => [],
            'product_weight' => 1.5,
            'packing_weight' => 2.0,
            'material' => [],
            'big_image' => null,
            'images' => [],
            'variants' => [],
        ];

        // Mock provider
        $provider = Mockery::mock(DropshippingProviderInterface::class);

        $provider->shouldReceive('getProductDetails')
            ->once()
            ->with($product->external_id)
            ->andReturn([]);

        // Mock manager
        $manager = Mockery::mock(DropshippingManager::class);

        $manager->shouldReceive('driver')
            ->once()
            ->andReturn($provider);

        // Mock mapper
        $mapper = Mockery::mock(CjProductMapper::class);

        $mapper->shouldReceive('mapDetail')
            ->once()
            ->andReturn($mappedDetails);

        // Mock application logs
        $createAppLogAction = Mockery::mock(CreateAppLogAction::class);

        $createAppLogAction->shouldReceive('execute')
            ->twice()
            ->withArgs(function ($level, $realm, $message) {
                $this->assertSame(AppLogRealmEnum::PRODUCT, $realm);

                $this->assertContains($level, [
                    AppLogLevelEnum::INFO,
                    AppLogLevelEnum::SUCCESS,
                ]);

                return true;
            });

        // Mock search indexing
        $productSearchIndexer = Mockery::mock(ProductSearchIndexer::class);

        $productSearchIndexer->shouldReceive('indexProduct')
            ->once()
            ->with($product->id);

        // Register dependencies
        $this->app->instance(DropshippingManager::class, $manager);
        $this->app->instance(CjProductMapper::class, $mapper);
        $this->app->instance(CreateAppLogAction::class, $createAppLogAction);
        $this->app->instance(ProductSearchIndexer::class, $productSearchIndexer);

        // Execute
        $service = app(ProductService::class);

        $service->enrichProduct($product);

        // Assert
        $product->refresh();
        
        $this->assertNull(
            $product->enrichment_failed_at,
            $product->enrichment_error ?? 'Unknown enrichment error'
        );

        $this->assertSame('Updated product name', $product->name_raw);
        $this->assertSame('UPDATED-SKU', $product->sku);
        $this->assertSame('Updated description', $product->description_raw);

        $this->assertEquals(1000, $product->cost_price);
        $this->assertEquals(1610, $product->price);
        $this->assertEquals(900, $product->now_price);
        $this->assertEquals(1200, $product->suggested_price);

        $this->assertEquals(50, $product->warehouse_inventory_num);
        $this->assertEquals(1.5, $product->product_weight);
        $this->assertEquals(2.0, $product->packing_weight);

        $this->assertNotNull($product->last_enrichment_at);
        $this->assertNull($product->enrichment_failed_at);
        $this->assertNull($product->enrichment_error);

        $this->assertSame(
            ProductAiStatusEnum::QUEUED->value,
            $product->ai_status
        );
    }
    
    public function test_enrichment_syncs_materials(): void
    {
        $product = Product::factory()->create();

        $existingMaterial = Material::factory()->create([
            'name' => 'Cotton',
        ]);
        
        // Mock provider
        $provider = Mockery::mock(DropshippingProviderInterface::class);

        $provider->shouldReceive('getProductDetails')
            ->once()
            ->with($product->external_id)
            ->andReturn([]);

        // Mock manager
        $manager = Mockery::mock(DropshippingManager::class);

        $manager->shouldReceive('driver')
            ->once()
            ->andReturn($provider);

        $mappedDetails = [
            'name_raw' => $product->name_raw,
            'sku' => $product->sku,
            'description_raw' => $product->description_raw,
            'price' => 1000,
            'now_price' => 900,
            'suggested_price' => 1200,
            'add_mark_status' => false,
            'warehouse_inventory_num' => 50,
            'raw_data' => [],
            'product_weight' => 1.5,
            'packing_weight' => 2.0,
            'material' => ['Cotton', 'Polyester'],
            'big_image' => null,
            'images' => [],
            'variants' => [],
        ];

        // Bind mocked provider, manager, mapper, logging action and indexer
        // in the same way as in test_enrichment_updates_product_successfully.

        $mapperMock = Mockery::mock(CjProductMapper::class);

        $mapperMock->shouldReceive('mapDetail')
            ->once()
            ->andReturn($mappedDetails);

        // Register dependencies
        $this->app->instance(DropshippingManager::class, $manager);
        $this->app->instance(CjProductMapper::class, $mapperMock);
        
        $this->assertSame(
            ['Cotton', 'Polyester'],
            $mappedDetails['material']
        );

        // Resolve ProductService after registering all mocks.
        $service = app(ProductService::class);
        $service->enrichProduct($product);

        $this->assertDatabaseHas('materials', [
            'id' => $existingMaterial->id,
            'name' => 'Cotton',
        ]);

        $this->assertDatabaseHas('materials', [
            'name' => 'Polyester',
        ]);

        $materials = $product->fresh()->materials->pluck('name')->all();

        $this->assertEqualsCanonicalizing(
            ['Cotton', 'Polyester'],
            $materials
        );
    }
    
    public function test_enrichment_syncs_images(): void
    {
        $product = Product::factory()->create();

        // Mock provider
        $provider = Mockery::mock(DropshippingProviderInterface::class);

        $provider->shouldReceive('getProductDetails')
            ->once()
            ->with($product->external_id)
            ->andReturn([]);

        // Mock manager
        $manager = Mockery::mock(DropshippingManager::class);

        $manager->shouldReceive('driver')
            ->once()
            ->andReturn($provider);

        // Image fixtures
        $bigImage = 'https://example.com/big-image.jpg';
        $image1 = 'https://example.com/image-1.jpg';
        $image2 = 'https://example.com/image-2.jpg';

        // Mock mapper
        $mappedDetails = [
            'name_raw' => $product->name_raw,
            'sku' => $product->sku,
            'description_raw' => $product->description_raw,
            'price' => 1000,
            'now_price' => 900,
            'suggested_price' => 1200,
            'add_mark_status' => false,
            'warehouse_inventory_num' => 50,
            'raw_data' => [],
            'product_weight' => 1.5,
            'packing_weight' => 2.0,
            'material' => [],
            'big_image' => $bigImage,
            'images' => [$image1, $image2],
            'variants' => [],
        ];

        $mapperMock = Mockery::mock(CjProductMapper::class);

        $mapperMock->shouldReceive('mapDetail')
            ->once()
            ->andReturn($mappedDetails);

        // Mock image service
        $imageService = Mockery::mock(ProductImageService::class);

        $imageService->shouldReceive('syncOriginal')
            ->once()
            ->with($product->id, $bigImage, 0, 'big');

        $imageService->shouldReceive('syncOriginal')
            ->once()
            ->with($product->id, $image1, 0, null);

        $imageService->shouldReceive('syncOriginal')
            ->once()
            ->with($product->id, $image2, 1, null);

        // Mock logging action
        $createAppLogAction = Mockery::mock(CreateAppLogAction::class);

        $createAppLogAction->shouldReceive('execute')
            ->twice();

        // Mock search indexer
        $productSearchIndexer = Mockery::mock(ProductSearchIndexer::class);

        $productSearchIndexer->shouldReceive('indexProduct')
            ->once()
            ->with($product->id);

        // Register dependencies
        $this->app->instance(DropshippingManager::class, $manager);
        $this->app->instance(CjProductMapper::class, $mapperMock);
        $this->app->instance(ProductImageService::class, $imageService);
        $this->app->instance(CreateAppLogAction::class, $createAppLogAction);
        $this->app->instance(ProductSearchIndexer::class, $productSearchIndexer);

        // Resolve service after registering mocks
        $service = app(ProductService::class);

        $service->enrichProduct($product);
    }
    
    public function test_enrichment_syncs_variants(): void
    {
        $product = Product::factory()->create();

        $existingVariant = ProductVariant::factory()->create([
            'product_id' => $product->id,
            'external_id' => 'EXISTING-001',
            'name' => 'Original variant',
            'ai_status' => ProductVariantAiStatusEnum::DONE,
            'cost_price' => 500,
        ]);

        // Mock provider
        $provider = Mockery::mock(DropshippingProviderInterface::class);

        $provider->shouldReceive('getProductDetails')
            ->once()
            ->with($product->external_id)
            ->andReturn([]);

        // Mock manager
        $manager = Mockery::mock(DropshippingManager::class);

        $manager->shouldReceive('driver')
            ->once()
            ->andReturn($provider);

        $mappedDetails = [
            'name_raw' => $product->name_raw,
            'sku' => $product->sku,
            'description_raw' => $product->description_raw,
            'price' => 1000,
            'now_price' => 900,
            'suggested_price' => 1200,
            'add_mark_status' => false,
            'warehouse_inventory_num' => 50,
            'raw_data' => [],
            'product_weight' => 1.5,
            'packing_weight' => 2.0,
            'material' => [],
            'big_image' => null,
            'images' => [],
            'variants' => [
                [
                    'external_id' => 'EXISTING-001',
                    'sku' => 'UPDATED-SKU-001',
                    'key' => 'Color: Red',
                    'name' => 'Original variant',
                    'price' => 500,
                    'stock' => 20,
                    'weight' => 1.0,
                    'volume' => 2.0,
                    'image' => null,
                ],
                [
                    'external_id' => 'NEW-001',
                    'sku' => 'NEW-SKU-001',
                    'key' => 'Color: Blue',
                    'name' => 'New variant',
                    'price' => 700,
                    'stock' => 15,
                    'weight' => 1.2,
                    'volume' => 2.5,
                    'image' => null,
                ],
            ],
        ];

        // Mock mapper
        $mapperMock = Mockery::mock(CjProductMapper::class);

        $mapperMock->shouldReceive('mapDetail')
            ->once()
            ->andReturn($mappedDetails);

        // Mock image service
        $imageService = Mockery::mock(ProductImageService::class);

        // Mock logging action
        $createAppLogAction = Mockery::mock(CreateAppLogAction::class);

        $createAppLogAction->shouldReceive('execute')
            ->twice();

        // Mock search indexer
        $productSearchIndexer = Mockery::mock(ProductSearchIndexer::class);

        $productSearchIndexer->shouldReceive('indexProduct')
            ->once()
            ->with($product->id);

        // Register dependencies
        $this->app->instance(DropshippingManager::class, $manager);
        $this->app->instance(CjProductMapper::class, $mapperMock);
        $this->app->instance(ProductImageService::class, $imageService);
        $this->app->instance(CreateAppLogAction::class, $createAppLogAction);
        $this->app->instance(ProductSearchIndexer::class, $productSearchIndexer);

        // Resolve service after registering mocks
        $service = app(ProductService::class);

        $service->enrichProduct($product);

        // Existing variant should be updated
        $this->assertDatabaseHas('product_variants', [
            'id' => $existingVariant->id,
            'external_id' => 'EXISTING-001',
            'sku' => 'UPDATED-SKU-001',
            'name' => 'Original variant',
            'cost_price' => 500,
            'ai_status' => ProductVariantAiStatusEnum::DONE->value,
        ]);

        // New variant should be created
        $this->assertDatabaseHas('product_variants', [
            'product_id' => $product->id,
            'external_id' => 'NEW-001',
            'sku' => 'NEW-SKU-001',
            'name' => 'New variant',
            'cost_price' => 700,
            'stock' => 15,
            'ai_status' => ProductVariantAiStatusEnum::QUEUED->value,
        ]);

        $this->assertDatabaseCount('product_variants', 2);
    }
    
    public function test_enrichment_queues_ai_when_product_name_changes(): void
    {
        $product = Product::factory()->create([
            'name_raw' => 'Original product name',
            'ai_status' => ProductAiStatusEnum::DONE->value,
        ]);

        // Mock provider
        $provider = Mockery::mock(DropshippingProviderInterface::class);

        $provider->shouldReceive('getProductDetails')
            ->once()
            ->with($product->external_id)
            ->andReturn([]);

        // Mock manager
        $manager = Mockery::mock(DropshippingManager::class);

        $manager->shouldReceive('driver')
            ->once()
            ->andReturn($provider);

        $mappedDetails = [
            'name_raw' => 'Updated product name',
            'sku' => $product->sku,
            'description_raw' => $product->description_raw,
            'price' => 1000,
            'now_price' => 900,
            'suggested_price' => 1200,
            'add_mark_status' => false,
            'warehouse_inventory_num' => 50,
            'raw_data' => [],
            'product_weight' => 1.5,
            'packing_weight' => 2.0,
            'material' => [],
            'big_image' => null,
            'images' => [],
            'variants' => [],
        ];

        // Mock mapper
        $mapperMock = Mockery::mock(CjProductMapper::class);

        $mapperMock->shouldReceive('mapDetail')
            ->once()
            ->andReturn($mappedDetails);

        // Mock image service
        $imageService = Mockery::mock(ProductImageService::class);

        // Mock logging action
        $createAppLogAction = Mockery::mock(CreateAppLogAction::class);

        $createAppLogAction->shouldReceive('execute')
            ->twice();

        // Mock search indexer
        $productSearchIndexer = Mockery::mock(ProductSearchIndexer::class);

        $productSearchIndexer->shouldReceive('indexProduct')
            ->once()
            ->with($product->id);

        // Register dependencies
        $this->app->instance(DropshippingManager::class, $manager);
        $this->app->instance(CjProductMapper::class, $mapperMock);
        $this->app->instance(ProductImageService::class, $imageService);
        $this->app->instance(CreateAppLogAction::class, $createAppLogAction);
        $this->app->instance(ProductSearchIndexer::class, $productSearchIndexer);

        // Resolve service after registering mocks
        $service = app(ProductService::class);

        $service->enrichProduct($product);

        $product->refresh();
        
        $this->assertSame('Updated product name', $product->name_raw);

        $this->assertSame(
            ProductAiStatusEnum::QUEUED->value,
            $product->ai_status
        );
    }
    
    public function test_enrichment_indexes_product_after_success(): void
    {
        $product = Product::factory()->create([
            'name_raw' => 'Original product name',
            'ai_status' => ProductAiStatusEnum::DONE->value,
        ]);

        $mappedDetails = [
            'name_raw' => 'Original product name',
            'sku' => $product->sku,
            'description_raw' => 'Updated description',
            'price' => 1000,
            'now_price' => 900,
            'suggested_price' => 1200,
            'add_mark_status' => false,
            'warehouse_inventory_num' => 50,
            'raw_data' => [],
            'product_weight' => 1.5,
            'packing_weight' => 2.0,
            'material' => [],
            'big_image' => null,
            'images' => [],
            'variants' => [],
        ];

        $provider = Mockery::mock(DropshippingProviderInterface::class);
        $provider->shouldReceive('getProductDetails')
            ->once()
            ->with($product->external_id)
            ->andReturn([]);

        $manager = Mockery::mock(DropshippingManager::class);
        $manager->shouldReceive('driver')->once()->andReturn($provider);

        $mapper = Mockery::mock(CjProductMapper::class);
        $mapper->shouldReceive('mapDetail')
            ->once()
            ->andReturn($mappedDetails);

        $imageService = Mockery::mock(ProductImageService::class);

        $logAction = Mockery::mock(CreateAppLogAction::class);
        $logAction->shouldReceive('execute')->twice();

        $indexer = Mockery::mock(ProductSearchIndexer::class);
        $indexer->shouldReceive('indexProduct')
            ->once()
            ->with($product->id);

        $this->app->instance(DropshippingManager::class, $manager);
        $this->app->instance(CjProductMapper::class, $mapper);
        $this->app->instance(ProductImageService::class, $imageService);
        $this->app->instance(CreateAppLogAction::class, $logAction);
        $this->app->instance(ProductSearchIndexer::class, $indexer);

        $service = app(ProductService::class);

        $service->enrichProduct($product);

        $this->assertNull($product->fresh()->enrichment_failed_at);
        $this->assertSame('Original product name', $product->fresh()->name_raw);
    }
}
