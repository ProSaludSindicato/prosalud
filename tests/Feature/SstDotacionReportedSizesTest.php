<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\InventoryCategory;
use App\Models\InventoryProduct;
use App\Models\InventorySubcategory;
use App\Models\InventoryVariant;
use App\Models\SocioDemographicSurvey;
use App\Models\User;
use App\Services\AfiliadoService;
use App\Services\SstDotacionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Mockery;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class SstDotacionReportedSizesTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_returns_sizes_from_latest_survey(): void
    {
        $this->createSurvey('1234567890', ['talla_vestimenta' => 's', 'talla_calzado' => '36', 'created_at' => now()->subYear()]);
        $this->createSurvey('1234567890', ['talla_vestimenta' => 'xl', 'talla_calzado' => 'Talla 41', 'created_at' => now()]);

        $sizes = app(SstDotacionService::class)->findReportedSizes('CC', '1234567890');

        $this->assertSame('XL', $sizes['clothing']);
        $this->assertSame('41', $sizes['footwear']);
        $this->assertNotNull($sizes['surveyDate']);
    }

    public function test_ignores_surveys_without_sizes(): void
    {
        $this->createSurvey('1234567890', ['talla_vestimenta' => 'm', 'talla_calzado' => null, 'created_at' => now()->subMonth()]);
        $this->createSurvey('1234567890', ['talla_vestimenta' => null, 'talla_calzado' => null, 'created_at' => now()]);

        $sizes = app(SstDotacionService::class)->findReportedSizes('CC', '1234567890');

        $this->assertSame('M', $sizes['clothing']);
        $this->assertNull($sizes['footwear']);
    }

    public function test_prefers_survey_with_same_document_type(): void
    {
        $this->createSurvey('555', ['tipo_documento' => 'CC', 'talla_vestimenta' => 'm', 'created_at' => now()->subMonth()]);
        $this->createSurvey('555', ['tipo_documento' => 'PT', 'talla_vestimenta' => 'l', 'created_at' => now()]);

        $this->assertSame('M', app(SstDotacionService::class)->findReportedSizes('cc', '555')['clothing']);
    }

    public function test_returns_null_when_affiliate_has_no_survey_or_unreadable_sizes(): void
    {
        $this->createSurvey('999', ['talla_vestimenta' => null, 'talla_calzado' => 'no sé']);

        $service = app(SstDotacionService::class);

        $this->assertNull($service->findReportedSizes('CC', '111'));
        $this->assertNull($service->findReportedSizes('CC', '999'));
        $this->assertNull($service->findReportedSizes('CC', '  '));
    }

    public function test_affiliate_endpoint_includes_reported_sizes(): void
    {
        $this->createSurvey('1234567890', ['talla_vestimenta' => 'xxl', 'talla_calzado' => '38']);
        $this->mockAffiliateLookup();

        $this->authenticatedGet('/api/dotacion-epp/affiliates/CC/1234567890')
            ->assertOk()
            ->assertJsonPath('id', 'CC-1234567890')
            ->assertJsonPath('reportedSizes.clothing', 'XXL')
            ->assertJsonPath('reportedSizes.footwear', '38');
    }

    public function test_affiliate_endpoint_returns_null_reported_sizes_without_survey(): void
    {
        $this->mockAffiliateLookup();

        $this->authenticatedGet('/api/dotacion-epp/affiliates/CC/1234567890')
            ->assertOk()
            ->assertJsonPath('reportedSizes', null);
    }

    public function test_inventory_items_expose_size_type(): void
    {
        Cache::flush();

        $category = InventoryCategory::query()->create(['name' => 'Dotación']);
        $footwear = InventorySubcategory::query()->create(['name' => 'Zapatos', 'category_id' => $category->id]);

        $this->createProduct($category, 'Pijama', null, ['S', 'M']);
        $this->createProduct($category, 'Zapato Auxiliar', $footwear, ['38', '39']);
        $this->createProduct($category, 'Gorro', null, []);

        $items = collect(app(SstDotacionService::class)->getInventoryItems())->keyBy('name');

        $this->assertSame('clothing', $items['Pijama']['sizeType']);
        $this->assertSame('footwear', $items['Zapato Auxiliar']['sizeType']);
        $this->assertArrayNotHasKey('sizeType', $items['Gorro']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createSurvey(string $documentNumber, array $attributes = []): SocioDemographicSurvey
    {
        return SocioDemographicSurvey::query()->create(array_merge([
            'survey_type' => 'new_entry',
            'correo' => fake()->safeEmail(),
            'tipo_documento' => 'CC',
            'numero_documento' => $documentNumber,
            'hospital' => 'HOSPITAL TEST',
            'profesion' => 'ENFERMERA',
            'datos_sociodemograficos' => [],
            'datos_consumo' => [],
            'condiciones_salud' => [],
            'limitaciones_fisicas' => [],
            'recomendacion_restriccion_laboral' => 'no',
            'numero_documento_firma' => $documentNumber,
        ], $attributes));
    }

    /**
     * @param  list<string>  $sizes
     */
    private function createProduct(InventoryCategory $category, string $name, ?InventorySubcategory $subcategory, array $sizes): void
    {
        $product = InventoryProduct::query()->create([
            'name' => $name,
            'category_id' => $category->id,
            'subcategory_id' => $subcategory?->id,
            'variant_mode' => $sizes === [] ? 'simple' : 'size',
            'gender' => 'mixto',
        ]);

        foreach ($sizes === [] ? [null] : $sizes as $size) {
            InventoryVariant::query()->create([
                'product_id' => $product->id,
                'size' => $size,
                'stock' => 1,
                'min_stock' => 0,
                'max_stock' => 10,
                'sku' => 'TEST-'.Str::upper(Str::random(10)),
            ]);
        }
    }

    private function mockAffiliateLookup(): void
    {
        $afiliadoMock = Mockery::mock(AfiliadoService::class);
        $afiliadoMock->shouldReceive('isProsanetApiEnabled')->andReturn(true);
        $afiliadoMock->shouldReceive('getAfiliadoBasicWithConvenios')->andReturn([
            'tipo_documento' => 'CC',
            'documento' => '1234567890',
            'nombres' => 'Ana',
            'apellidos' => 'Lopez',
            'estado' => 'ACTIVO',
            'convenios' => [],
        ]);

        $this->app->instance(AfiliadoService::class, $afiliadoMock);
    }

    private function authenticatedGet(string $uri): \Illuminate\Testing\TestResponse
    {
        $user = User::factory()->create();
        Permission::findOrCreate('dotacion.view');
        $user->givePermissionTo('dotacion.view');

        $plainToken = 'test-plain-'.Str::random(48);
        ApiToken::query()->create([
            'user_id' => $user->id,
            'name' => 'phpunit',
            'token' => hash('sha256', $plainToken),
            'expires_at' => now()->addDay(),
        ]);

        return $this->withUnencryptedCookie('prosalud_auth_token', $plainToken)
            ->get($uri, ['Accept' => 'application/json']);
    }
}
