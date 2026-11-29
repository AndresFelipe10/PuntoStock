<?php

namespace Tests\Feature\AI;

use App\AI\Contracts\AiProviderInterface;
use App\AI\Enums\AiIntent;
use App\AI\Providers\FakeAiProvider;
use App\AI\Services\DeterministicAiResolver;
use App\Enums\PaymentMethod;
use App\Mail\DailyBusinessSummaryMail;
use App\Models\Business;
use App\Models\Product;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SaleDetail;
use App\Models\SalePayment;
use App\Models\User;
use App\Services\DailySummaryService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AiAssistantAndSummaryTest extends TestCase
{
    use RefreshDatabase;

    protected Role $adminRole;
    protected Business $businessA;
    protected Business $businessB;
    protected User $adminUserA;
    protected FakeAiProvider $fakeProvider;

    protected function setUp(): void
    {
        parent::setUp();

        config(['ai.enabled' => true]);

        $this->fakeProvider = new FakeAiProvider();
        $this->app->instance(AiProviderInterface::class, $this->fakeProvider);

        $this->adminRole = Role::firstOrCreate(
            ['slug' => Role::ROLE_ADMIN],
            ['name' => 'Administrador']
        );

        $this->businessA = Business::create([
            'name' => 'Restaurante Gourmet A',
            'business_type' => 'restaurant',
            'email' => 'admin@gourmet-a.com',
            'is_active' => true,
        ]);

        $this->businessB = Business::create([
            'name' => 'Restaurante B',
            'business_type' => 'restaurant',
            'email' => 'admin@gourmet-b.com',
            'is_active' => true,
        ]);

        $this->adminUserA = User::factory()->create([
            'email' => 'propietario@gourmet-a.com',
        ]);
        $this->businessA->users()->attach($this->adminUserA->id, [
            'role_id' => $this->adminRole->id,
            'is_active' => true,
        ]);
    }

    public function test_shift_and_relative_date_sales_comparison_with_tenant_isolation(): void
    {
        $tz = 'America/Bogota';
        $today = Carbon::now($tz);
        $lastTuesday = $today->copy()->previous(Carbon::TUESDAY);

        // Ventas Negocio A: Hoy en el turno de la tarde (14:30)
        Sale::withoutGlobalScopes()->create([
            'business_id' => $this->businessA->id,
            'user_id' => $this->adminUserA->id,
            'invoice_number' => 'FAC-A-001',
            'status' => 'completed',
            'total' => 150000,
            'subtotal' => 150000,
            'payment_method' => 'cash',
            'sale_date' => $today->copy()->setTime(14, 30, 0),
        ]);

        // Venta Negocio A: Hoy en turno mañana (10:00) - No debe contarse en turno tarde
        Sale::withoutGlobalScopes()->create([
            'business_id' => $this->businessA->id,
            'user_id' => $this->adminUserA->id,
            'invoice_number' => 'FAC-A-002',
            'status' => 'completed',
            'total' => 80000,
            'subtotal' => 80000,
            'payment_method' => 'cash',
            'sale_date' => $today->copy()->setTime(10, 0, 0),
        ]);

        // Venta Negocio A: Martes pasado en turno de la tarde (15:00)
        Sale::withoutGlobalScopes()->create([
            'business_id' => $this->businessA->id,
            'user_id' => $this->adminUserA->id,
            'invoice_number' => 'FAC-A-003',
            'status' => 'completed',
            'total' => 100000,
            'subtotal' => 100000,
            'payment_method' => 'card',
            'sale_date' => $lastTuesday->copy()->setTime(15, 0, 0),
        ]);

        // Venta Negocio B: Hoy en turno tarde (14:30) - Aislamiento estricto
        Sale::withoutGlobalScopes()->create([
            'business_id' => $this->businessB->id,
            'user_id' => $this->adminUserA->id,
            'invoice_number' => 'FAC-B-001',
            'status' => 'completed',
            'total' => 999000,
            'subtotal' => 999000,
            'payment_method' => 'cash',
            'sale_date' => $today->copy()->setTime(14, 30, 0),
        ]);

        $this->fakeProvider->setNextIntent(AiIntent::SALES_COMPARISON, [
            'shift' => 'afternoon',
            'target_date' => 'today',
            'compare_to' => 'previous_tuesday',
        ]);

        $response = $this->actingAs($this->adminUserA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->postJson('/ai/ask', [
                'query' => '¿Cuánto vendimos en el turno de la tarde comparado con el martes pasado?',
            ]);

        $response->assertStatus(200);
        $response->assertJson([
            'intent' => 'sales_comparison',
            'success' => true,
        ]);

        $meta = $response->json('meta');
        $this->assertEquals(150000, $meta['current_total']);
        $this->assertEquals(100000, $meta['compare_total']);
        $this->assertEquals(50000, $meta['difference_total']);
        $this->assertEquals('+50,0%', $meta['percentage_variation']);

        // Verificar que no se contamina con datos de Negocio B
        $this->assertStringNotContainsString('999.000', $response->getContent());
    }

    public function test_product_margins_analysis_with_strict_limit_enforcement(): void
    {
        // Crear 5 platos en Negocio A con márgenes ascendentes
        $dishes = [
            ['name' => 'Sopa del Día', 'cost' => 8000, 'sale' => 10000],   // Margen: 2.000 (20%)
            ['name' => 'Empanada Criolla', 'cost' => 2500, 'sale' => 5000], // Margen: 2.500 (50%)
            ['name' => 'Bandeja Paisa', 'cost' => 18000, 'sale' => 25000],  // Margen: 7.000 (28%)
            ['name' => 'Churrasco 300g', 'cost' => 25000, 'sale' => 45000], // Margen: 20.000 (44.4%)
            ['name' => 'Salmón Grillé', 'cost' => 30000, 'sale' => 60000],  // Margen: 30.000 (50%)
        ];

        foreach ($dishes as $idx => $d) {
            Product::withoutGlobalScopes()->create([
                'business_id' => $this->businessA->id,
                'name' => $d['name'],
                'sku' => 'PLT-' . str_pad($idx + 1, 3, '0', STR_PAD_LEFT),
                'product_type' => 'dish',
                'cost_price' => $d['cost'],
                'sale_price' => $d['sale'],
                'stock' => 50,
                'min_stock' => 10,
                'is_active' => true,
            ]);
        }

        $this->fakeProvider->setNextIntent(AiIntent::PRODUCT_MARGINS, [
            'order' => 'asc',
            'limit' => 3,
            'product_type' => 'dish',
        ]);

        $response = $this->actingAs($this->adminUserA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->postJson('/ai/ask', [
                'query' => '¿Cuáles son los 3 platos con menor margen de ganancia?',
            ]);

        $response->assertStatus(200);
        $response->assertJson([
            'intent' => 'product_margins',
            'success' => true,
        ]);

        $data = $response->json('data');
        $this->assertCount(3, $data, 'Debe devolver estrictamente 3 platos y no el catálogo completo');

        // El primero debe ser 'Sopa del Día' (margen unitario $2.000)
        $this->assertEquals('Sopa del Día', $data[0]['name']);
        $this->assertEquals('$2.000', $data[0]['margin_amount']);
    }

    public function test_product_margins_identifies_zero_cost_items_with_disclaimer(): void
    {
        Product::withoutGlobalScopes()->create([
            'business_id' => $this->businessA->id,
            'name' => 'Limonada de la Casa',
            'sku' => 'PLT-LIM',
            'product_type' => 'dish',
            'cost_price' => 0.00,
            'sale_price' => 4000,
            'stock' => 100,
            'min_stock' => 10,
            'is_active' => true,
        ]);

        $this->fakeProvider->setNextIntent(AiIntent::PRODUCT_MARGINS, [
            'order' => 'asc',
            'limit' => 1,
            'product_type' => 'dish',
        ]);

        $response = $this->actingAs($this->adminUserA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->postJson('/ai/ask', [
                'query' => 'platos menor margen',
            ]);

        $response->assertStatus(200);
        $summary = $response->json('summary');
        $this->assertStringContainsString('costo en $0', $summary);
    }

    public function test_deterministic_resolver_autonomously_resolves_key_intents(): void
    {
        $resolver = new DeterministicAiResolver();

        // 1. Comparativa de turnos y fechas relativas
        $intent1 = $resolver->resolve('¿Cuánto vendimos en el turno de la tarde comparado con el martes pasado?');
        $this->assertNotNull($intent1);
        $this->assertEquals(AiIntent::SALES_COMPARISON, $intent1->intent);
        $this->assertEquals('afternoon', $intent1->filters['shift']);
        $this->assertEquals('previous_tuesday', $intent1->filters['compare_to']);

        // 2. Ranking de márgenes con límite 3
        $intent2 = $resolver->resolve('¿Cuáles son los 3 platos con menor margen de ganancia?');
        $this->assertNotNull($intent2);
        $this->assertEquals(AiIntent::PRODUCT_MARGINS, $intent2->intent);
        $this->assertEquals(3, $intent2->filters['limit']);
        $this->assertEquals('asc', $intent2->filters['order']);
        $this->assertEquals('dish', $intent2->filters['product_type']);

        // 3. Top 5 más vendidos
        $intent3 = $resolver->resolve('¿Cuáles son los 5 productos más vendidos?');
        $this->assertNotNull($intent3);
        $this->assertEquals(AiIntent::TOP_SELLING_PRODUCTS, $intent3->intent);
        $this->assertEquals(5, $intent3->filters['limit']);

        // 4. Stock crítico proveedor
        $intent4 = $resolver->resolve('¿Qué productos tienen bajo stock o requieren reposición?');
        $this->assertNotNull($intent4);
        $this->assertEquals(AiIntent::LOW_STOCK_PRODUCTS, $intent4->intent);

        // 5. Ventas de hoy vs ayer
        $intent5 = $resolver->resolve('Ventas de hoy vs ayer');
        $this->assertNotNull($intent5);
        $this->assertEquals(AiIntent::SALES_COMPARISON, $intent5->intent);
    }

    public function test_daily_summary_service_generates_accurate_financial_and_operational_data(): void
    {
        $tz = 'America/Bogota';
        $today = Carbon::now($tz);
        $yesterday = $today->copy()->subDay();

        // Producto estrella
        $product = Product::withoutGlobalScopes()->create([
            'business_id' => $this->businessA->id,
            'name' => 'Arepa Especial',
            'sku' => 'ARP-001',
            'cost_price' => 2000,
            'sale_price' => 5000,
            'stock' => 2,
            'min_stock' => 10, // En stock crítico
            'is_active' => true,
        ]);

        // Venta de hoy
        $saleToday = Sale::withoutGlobalScopes()->create([
            'business_id' => $this->businessA->id,
            'user_id' => $this->adminUserA->id,
            'invoice_number' => 'FAC-001',
            'status' => 'completed',
            'total' => 25000,
            'subtotal' => 25000,
            'payment_method' => 'cash',
            'sale_date' => $today->copy()->setTime(13, 0, 0),
        ]);

        SaleDetail::withoutGlobalScopes()->create([
            'sale_id' => $saleToday->id,
            'product_id' => $product->id,
            'quantity' => 5,
            'unit_price' => 5000,
            'subtotal' => 25000,
        ]);

        SalePayment::withoutGlobalScopes()->create([
            'business_id' => $this->businessA->id,
            'sale_id' => $saleToday->id,
            'method' => PaymentMethod::Cash,
            'amount' => 25000,
        ]);

        // Venta de ayer
        Sale::withoutGlobalScopes()->create([
            'business_id' => $this->businessA->id,
            'user_id' => $this->adminUserA->id,
            'invoice_number' => 'FAC-000',
            'status' => 'completed',
            'total' => 20000,
            'subtotal' => 20000,
            'payment_method' => 'cash',
            'sale_date' => $yesterday->copy()->setTime(13, 0, 0),
        ]);

        $service = app(DailySummaryService::class);
        $summary = $service->generateSummary($this->businessA, $today);

        $this->assertEquals(25000, $summary['revenue_today']);
        $this->assertEquals(20000, $summary['revenue_yesterday']);
        $this->assertEquals('+25,0%', $summary['percentage_variation']);
        $this->assertEquals(1, $summary['sales_count']);
        $this->assertEquals(25000, $summary['average_ticket']);
        $this->assertNotEmpty($summary['payment_breakdown']);
        $this->assertEquals('Efectivo', $summary['payment_breakdown'][0]['label']);
        $this->assertEquals(1, $summary['critical_stock_count']);
        $this->assertStringContainsString('Arepa Especial', $summary['ai_conclusion']);
    }

    public function test_send_daily_summary_command_sends_email_with_mail_fake(): void
    {
        Mail::fake();

        $this->artisan('pos:send-daily-summary', ['--business_id' => $this->businessA->id])
            ->expectsOutputToContain('PuntoStock POS - Envío Automatizado de Resumen Diario')
            ->expectsOutputToContain('Resumen diario enviado exitosamente')
            ->assertExitCode(0);

        Mail::assertSent(DailyBusinessSummaryMail::class, function ($mail) {
            return $mail->hasTo($this->adminUserA->email)
                && $mail->business->id === $this->businessA->id
                && isset($mail->summary['revenue_today']);
        });
    }

    public function test_top_selling_formats_integers_cleanly_and_filters_by_product_type(): void
    {
        $standard = Product::withoutGlobalScopes()->create([
            'business_id' => $this->businessA->id,
            'name' => 'Gaseosa 400ml',
            'sku' => 'ART-099',
            'product_type' => 'standard',
            'cost_price' => 2000,
            'sale_price' => 3500,
            'stock' => 50,
            'is_active' => true,
        ]);

        $dish = Product::withoutGlobalScopes()->create([
            'business_id' => $this->businessA->id,
            'name' => 'Hamburguesa Clásica',
            'sku' => 'MNU-099',
            'product_type' => 'dish',
            'cost_price' => 8000,
            'sale_price' => 18000,
            'stock' => 0,
            'is_active' => true,
        ]);

        $rawMaterial = Product::withoutGlobalScopes()->create([
            'business_id' => $this->businessA->id,
            'name' => 'Carne Molida',
            'sku' => 'INS-099',
            'product_type' => 'raw_material',
            'base_unit' => 'gram',
            'cost_price' => 15000,
            'cost_reference_qty' => 500,
            'stock' => 5000,
            'is_active' => true,
        ]);

        $sale = Sale::withoutGlobalScopes()->create([
            'business_id' => $this->businessA->id,
            'user_id' => $this->adminUserA->id,
            'invoice_number' => 'VTA-TOP-01',
            'status' => 'completed',
            'total' => 100000,
            'subtotal' => 100000,
            'payment_method' => 'cash',
            'sale_date' => now('America/Bogota'),
        ]);

        // Simular cantidad fraccionaria producto de división de cuentas (ej. 34.82)
        SaleDetail::withoutGlobalScopes()->create([
            'sale_id' => $sale->id,
            'product_id' => $dish->id,
            'quantity' => 34.82,
            'unit_price' => 18000,
            'subtotal' => 626760,
        ]);

        SaleDetail::withoutGlobalScopes()->create([
            'sale_id' => $sale->id,
            'product_id' => $standard->id,
            'quantity' => 12.0,
            'unit_price' => 3500,
            'subtotal' => 42000,
        ]);

        $saleTools = app(\App\AI\Tools\SaleAiTools::class);

        // 1. General: redondea a entero (35 unidades vendidas, nunca 34.82)
        $resAll = $saleTools->topSelling($this->businessA->id);
        $this->assertEquals(35, $resAll->data[0]['quantity_sold']);
        $this->assertStringContainsString('35 unidades vendidas', $resAll->summary);

        // 2. Filtro mercancía: solo estándar
        $resStd = $saleTools->topSelling($this->businessA->id, ['product_type' => 'standard']);
        $this->assertCount(1, $resStd->data);
        $this->assertEquals('Gaseosa 400ml', $resStd->data[0]['name']);
        $this->assertEquals(12, $resStd->data[0]['quantity_sold']);
        $this->assertStringContainsString('mercancía más vendida', $resStd->summary);

        // 3. Filtro platos: solo dish
        $resDish = $saleTools->topSelling($this->businessA->id, ['product_type' => 'dish']);
        $this->assertCount(1, $resDish->data);
        $this->assertEquals('Hamburguesa Clásica', $resDish->data[0]['name']);
        $this->assertStringContainsString('plato estrella', $resDish->summary);
    }

    public function test_deterministic_resolver_typo_tolerance_and_raw_material_costs_resolution(): void
    {
        $resolver = new DeterministicAiResolver();

        // Typos en insumo
        $intent1 = $resolver->resolve('¿cuál es el inusmo más costoso?');
        $this->assertNotNull($intent1);
        $this->assertEquals(AiIntent::RAW_MATERIAL_COSTS, $intent1->intent);
        $this->assertEquals('desc', $intent1->filters['order']);

        $intent2 = $resolver->resolve('insumos mas baratos');
        $this->assertNotNull($intent2);
        $this->assertEquals(AiIntent::RAW_MATERIAL_COSTS, $intent2->intent);
        $this->assertEquals('asc', $intent2->filters['order']);

        // Typos en mercancía
        $intent3 = $resolver->resolve('cual es la mercacia mas vendida');
        $this->assertNotNull($intent3);
        $this->assertEquals(AiIntent::TOP_SELLING_PRODUCTS, $intent3->intent);
        $this->assertEquals('standard', $intent3->filters['product_type']);

        // Costo de receta
        $intent4 = $resolver->resolve('plato más costoso de producir');
        $this->assertNotNull($intent4);
        $this->assertEquals(AiIntent::RECIPE_COSTS, $intent4->intent);
        $this->assertEquals('desc', $intent4->filters['order']);
    }

    public function test_raw_material_costs_and_recipe_costs_tools_return_expected_structure(): void
    {
        $insumo = Product::withoutGlobalScopes()->create([
            'business_id' => $this->businessA->id,
            'name' => 'Queso Costeño',
            'sku' => 'INS-200',
            'product_type' => 'raw_material',
            'base_unit' => 'gram',
            'cost_price' => 18000,
            'cost_reference_qty' => 500,
            'stock' => 2500,
            'is_active' => true,
        ]);

        $dish = Product::withoutGlobalScopes()->create([
            'business_id' => $this->businessA->id,
            'name' => 'Empanada de Queso',
            'sku' => 'MNU-200',
            'product_type' => 'dish',
            'sale_price' => 4500,
            'is_active' => true,
        ]);

        \App\Models\ProductRecipe::create([
            'business_id' => $this->businessA->id,
            'product_id' => $dish->id,
            'ingredient_id' => $insumo->id,
            'quantity' => 50,
            'unit' => 'gram',
        ]);

        $productTools = app(\App\AI\Tools\ProductAiTools::class);

        // Raw material costs
        $rawRes = $productTools->rawMaterialCosts($this->businessA->id);
        $this->assertNotEmpty($rawRes->data);
        $this->assertEquals('Queso Costeño', $rawRes->data[0]['name']);
        $this->assertArrayHasKey('purchase_cost', $rawRes->data[0]);
        $this->assertArrayHasKey('base_unit_cost', $rawRes->data[0]);
        $this->assertArrayHasKey('current_stock', $rawRes->data[0]);
        $this->assertStringContainsString('36,00 / g', $rawRes->data[0]['base_unit_cost']);

        // Recipe costs
        $recipeRes = $productTools->recipeCosts($this->businessA->id);
        $this->assertNotEmpty($recipeRes->data);
        $this->assertEquals('Empanada de Queso', $recipeRes->data[0]['name']);
        $this->assertArrayHasKey('recipe_cost', $recipeRes->data[0]);
        $this->assertArrayHasKey('sale_price', $recipeRes->data[0]);
        $this->assertArrayHasKey('margin', $recipeRes->data[0]);
    }

    public function test_ai_assistant_answers_vat_tax_summary_query_with_rate_breakdown(): void
    {
        $tz = 'America/Bogota';
        $today = Carbon::now($tz);

        $retailBusiness = Business::create([
            'name' => 'Tienda Retail IVA',
            'business_type' => 'retail',
            'tax_enabled' => true,
            'default_tax_rate' => 19.00,
            'tax_included' => true,
            'is_active' => true,
        ]);

        $retailAdmin = User::factory()->create(['email' => 'retail-iva@example.com']);
        $retailBusiness->users()->attach($retailAdmin->id, [
            'role_id' => $this->adminRole->id,
            'is_active' => true,
        ]);

        $otherRetail = Business::create([
            'name' => 'Competidor Retail',
            'business_type' => 'retail',
            'tax_enabled' => true,
            'default_tax_rate' => 19.00,
            'tax_included' => true,
            'is_active' => true,
        ]);

        $prod19 = Product::withoutGlobalScopes()->create([
            'business_id' => $retailBusiness->id,
            'name' => 'Zapatillas 19%',
            'sku' => 'ZAP-19',
            'sale_price' => 119000,
            'cost_price' => 60000,
            'tax_rate' => 19.00,
            'stock' => 20,
            'is_active' => true,
        ]);

        $prod5 = Product::withoutGlobalScopes()->create([
            'business_id' => $retailBusiness->id,
            'name' => 'Avena 5%',
            'sku' => 'AVE-05',
            'sale_price' => 10500,
            'cost_price' => 5000,
            'tax_rate' => 5.00,
            'stock' => 20,
            'is_active' => true,
        ]);

        $sale = Sale::withoutGlobalScopes()->create([
            'business_id' => $retailBusiness->id,
            'user_id' => $retailAdmin->id,
            'invoice_number' => 'FAC-IVA-001',
            'status' => 'completed',
            'subtotal' => 129500,
            'tax_base' => 110000,
            'tax_iva' => 19500,
            'tax_included' => true,
            'total' => 129500,
            'payment_method' => 'cash',
            'sale_date' => $today,
        ]);

        SaleDetail::create([
            'sale_id' => $sale->id,
            'product_id' => $prod19->id,
            'quantity' => 1,
            'unit_price' => 119000,
            'subtotal' => 119000,
            'tax_rate' => 19.00,
            'base_amount' => 100000,
            'tax_amount' => 19000,
        ]);

        SaleDetail::create([
            'sale_id' => $sale->id,
            'product_id' => $prod5->id,
            'quantity' => 1,
            'unit_price' => 10500,
            'subtotal' => 10500,
            'tax_rate' => 5.00,
            'base_amount' => 10000,
            'tax_amount' => 500,
        ]);

        // Venta de otro tenant que NO debe contaminar
        Sale::withoutGlobalScopes()->create([
            'business_id' => $otherRetail->id,
            'user_id' => $this->adminUserA->id,
            'invoice_number' => 'FAC-OTRO-999',
            'status' => 'completed',
            'subtotal' => 952000,
            'tax_base' => 800000,
            'tax_iva' => 152000,
            'tax_included' => true,
            'total' => 952000,
            'payment_method' => 'cash',
            'sale_date' => $today,
        ]);

        // 1. Resolver determinístico identifica la intención TAX_SUMMARY y el periodo
        $resolver = new DeterministicAiResolver();
        $intentToday = $resolver->resolve('¿Cuánto IVA recaudé hoy?');
        $this->assertNotNull($intentToday);
        $this->assertSame(AiIntent::TAX_SUMMARY, $intentToday->intent);
        $this->assertSame('today', $intentToday->filters['period']);

        // 2. Endpoint HTTP del asistente responde con desglose por tarifa y aislamiento por tenant
        $response = $this->actingAs($retailAdmin)
            ->withSession(['current_business_id' => $retailBusiness->id])
            ->postJson(route('ai.ask'), [
                'query' => '¿Cuánto IVA recaudé este mes?',
            ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('intent', AiIntent::TAX_SUMMARY)
            ->assertJsonPath('meta.total_tax_base', 110000)
            ->assertJsonPath('meta.total_tax_iva', 19500);

        $summary = $response->json('summary');
        $this->assertStringContainsString('110.000', $summary);
        $this->assertStringContainsString('19.500', $summary);
        $this->assertStringContainsString('19%', $summary);
        $this->assertStringContainsString('5%', $summary);
        $this->assertStringNotContainsString('152.000', $summary);

        // 3. Tool tolera filtros malformados sin lanzar excepción y aísla por business_id
        $saleTools = app(\App\AI\Tools\SaleAiTools::class);
        $malformedRes = $saleTools->taxSummary($retailBusiness->id, [
            'period' => 'invalid_period',
            'date_from' => 'not-a-date',
            'date_to' => 12345,
        ]);
        $this->assertSame('tax_summary', $malformedRes->intent);
        $this->assertSame(19500.0, $malformedRes->meta['total_tax_iva']);
    }

    public function test_ai_assistant_answers_receivables_summary_and_top_debtors_with_strict_tenant_isolation(): void
    {
        $tz = 'America/Bogota';
        $today = Carbon::now($tz);

        $retailA = Business::create([
            'name' => 'Retail Cartera A',
            'business_type' => 'retail',
            'is_active' => true,
        ]);
        $retailAdminA = User::factory()->create(['email' => 'admin-cartera-a@example.com']);
        $retailA->users()->attach($retailAdminA->id, [
            'role_id' => $this->adminRole->id,
            'is_active' => true,
        ]);

        $retailB = Business::create([
            'name' => 'Retail Cartera B',
            'business_type' => 'retail',
            'is_active' => true,
        ]);
        $retailAdminB = User::factory()->create(['email' => 'admin-cartera-b@example.com']);
        $retailB->users()->attach($retailAdminB->id, [
            'role_id' => $this->adminRole->id,
            'is_active' => true,
        ]);

        $cust1 = \App\Models\Customer::withoutGlobalScopes()->create([
            'business_id' => $retailA->id,
            'name' => 'Deudor Mayor',
            'document' => '1144000001',
            'phone' => '3151112233',
            'is_active' => true,
        ]);

        $cust2 = \App\Models\Customer::withoutGlobalScopes()->create([
            'business_id' => $retailA->id,
            'name' => 'Deudor Menor',
            'document' => '1144000002',
            'phone' => '3164445566',
            'is_active' => true,
        ]);

        $custOther = \App\Models\Customer::withoutGlobalScopes()->create([
            'business_id' => $retailB->id,
            'name' => 'Deudor Secreto Otro Tenant',
            'document' => '1144999999',
            'is_active' => true,
        ]);

        // Factura vencida en A: $180.000
        Sale::withoutGlobalScopes()->create([
            'business_id' => $retailA->id,
            'user_id' => $retailAdminA->id,
            'customer_id' => $cust1->id,
            'customer_name' => $cust1->name,
            'customer_document' => $cust1->document,
            'invoice_number' => 'VTA-CAR-001',
            'status' => 'completed',
            'is_credit' => true,
            'payment_method' => 'credit',
            'payment_status' => 'pending',
            'due_date' => $today->copy()->subDays(3)->toDateString(),
            'total' => 180000,
            'paid_amount' => 0,
            'balance' => 180000,
            'sale_date' => $today->copy()->subDays(18),
        ]);

        // Factura vigente en A: $70.000 + abono $30.000
        $sale2 = Sale::withoutGlobalScopes()->create([
            'business_id' => $retailA->id,
            'user_id' => $retailAdminA->id,
            'customer_id' => $cust2->id,
            'customer_name' => $cust2->name,
            'customer_document' => $cust2->document,
            'invoice_number' => 'VTA-CAR-002',
            'status' => 'completed',
            'is_credit' => true,
            'payment_method' => 'credit',
            'payment_status' => 'partial',
            'due_date' => $today->copy()->addDays(10)->toDateString(),
            'total' => 100000,
            'paid_amount' => 30000,
            'balance' => 70000,
            'sale_date' => $today->copy()->subDays(2),
        ]);

        \App\Models\CreditPayment::withoutGlobalScopes()->create([
            'business_id' => $retailA->id,
            'sale_id' => $sale2->id,
            'customer_id' => $cust2->id,
            'user_id' => $retailAdminA->id,
            'receipt_number' => 'ABN-202611-0001',
            'method' => 'cash',
            'amount' => 30000,
            'payment_date' => $today,
            'status' => 'completed',
        ]);

        // Venta a crédito millonaria en Tenant B (no debe filtrarse a Tenant A)
        Sale::withoutGlobalScopes()->create([
            'business_id' => $retailB->id,
            'user_id' => $retailAdminB->id,
            'customer_id' => $custOther->id,
            'customer_name' => $custOther->name,
            'customer_document' => $custOther->document,
            'invoice_number' => 'VTA-OTRO-999',
            'status' => 'completed',
            'is_credit' => true,
            'payment_method' => 'credit',
            'payment_status' => 'pending',
            'due_date' => $today->copy()->subDays(5)->toDateString(),
            'total' => 5000000,
            'paid_amount' => 0,
            'balance' => 5000000,
            'sale_date' => $today->copy()->subDays(10),
        ]);

        // 1. Consulta de resumen de cartera
        $resSummary = $this->actingAs($retailAdminA)
            ->withSession(['current_business_id' => $retailA->id])
            ->postJson(route('ai.ask'), [
                'query' => '¿Cuánto tengo en cartera vencida?',
            ]);

        $resSummary->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('intent', AiIntent::RECEIVABLES_SUMMARY)
            ->assertJsonPath('meta.total_active_balance', 250000)
            ->assertJsonPath('meta.overdue_balance', 180000)
            ->assertJsonPath('meta.collected_this_month', 30000);
        $this->assertStringNotContainsString('5.000.000', $resSummary->json('summary'));

        // 2. Consulta de mayores deudores
        $resDebtors = $this->actingAs($retailAdminA)
            ->withSession(['current_business_id' => $retailA->id])
            ->postJson(route('ai.ask'), [
                'query' => '¿Qué clientes me deben más dinero?',
            ]);

        $resDebtors->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('intent', AiIntent::TOP_DEBTORS)
            ->assertJsonPath('meta.debtors_count', 2);

        $data = $resDebtors->json('data');
        $this->assertSame('Deudor Mayor', $data[0]['CLIENTE']);
        $this->assertSame('Vencida', $data[0]['ESTADO']);
        $this->assertSame('Deudor Menor', $data[1]['CLIENTE']);
        $this->assertStringNotContainsString('Deudor Secreto Otro Tenant', $resDebtors->json('summary'));

        // 3. Resiliencia ante filtros malformados en ReceivableAiTools
        $tools = app(\App\AI\Tools\ReceivableAiTools::class);
        $malformed = $tools->topDebtors($retailA->id, ['limit' => 'not-an-int']);
        $this->assertSame('top_debtors', $malformed->intent);
        $this->assertSame(2, $malformed->meta['debtors_count']);
    }

    public function test_ai_assistant_answers_quotations_summary_and_returns_summary_queries_with_tenant_isolation(): void
    {
        $tz = 'America/Bogota';
        $today = Carbon::now($tz);

        $retailA = Business::create([
            'name' => 'Retail A Com',
            'business_type' => 'retail',
            'is_active' => true,
        ]);
        $retailB = Business::create([
            'name' => 'Retail B Com',
            'business_type' => 'retail',
            'is_active' => true,
        ]);

        $adminA = User::factory()->create(['email' => 'admin-com-a@test.com']);
        $adminB = User::factory()->create(['email' => 'admin-com-b@test.com']);
        $retailA->users()->attach($adminA->id, ['role_id' => $this->adminRole->id, 'is_active' => true]);
        $retailB->users()->attach($adminB->id, ['role_id' => $this->adminRole->id, 'is_active' => true]);

        \App\Models\Quotation::withoutGlobalScopes()->create([
            'business_id' => $retailA->id,
            'user_id' => $adminA->id,
            'customer_name' => 'Empresa Cliente A',
            'quotation_number' => 'COT-202611-0001',
            'quotation_date' => $today,
            'valid_until' => $today->copy()->addDays(10)->toDateString(),
            'status' => 'pending',
            'subtotal' => 250000,
            'total' => 250000,
        ]);

        \App\Models\Quotation::withoutGlobalScopes()->create([
            'business_id' => $retailB->id,
            'user_id' => $adminB->id,
            'customer_name' => 'Secreto B',
            'quotation_number' => 'COT-202611-0999',
            'quotation_date' => $today,
            'valid_until' => $today->copy()->addDays(10)->toDateString(),
            'status' => 'pending',
            'subtotal' => 9999000,
            'total' => 9999000,
        ]);

        $saleA = Sale::withoutGlobalScopes()->create([
            'business_id' => $retailA->id,
            'user_id' => $adminA->id,
            'invoice_number' => 'VTA-RET-001',
            'status' => 'completed',
            'total' => 150000,
            'subtotal' => 150000,
            'payment_method' => 'cash',
            'sale_date' => $today,
        ]);

        $saleB = Sale::withoutGlobalScopes()->create([
            'business_id' => $retailB->id,
            'user_id' => $adminB->id,
            'invoice_number' => 'VTA-RET-999',
            'status' => 'completed',
            'total' => 8800000,
            'subtotal' => 8800000,
            'payment_method' => 'cash',
            'sale_date' => $today,
        ]);

        \App\Models\SaleReturn::withoutGlobalScopes()->create([
            'business_id' => $retailA->id,
            'sale_id' => $saleA->id,
            'user_id' => $adminA->id,
            'return_number' => 'DEV-202611-0001',
            'type' => 'return',
            'return_date' => $today,
            'reason' => 'Cambio talla',
            'returned_base' => 50000,
            'returned_tax_iva' => 0,
            'returned_total' => 50000,
            'refund_amount' => 50000,
            'refund_method' => 'cash',
            'status' => 'completed',
        ]);

        \App\Models\SaleReturn::withoutGlobalScopes()->create([
            'business_id' => $retailB->id,
            'sale_id' => $saleB->id,
            'user_id' => $adminB->id,
            'return_number' => 'DEV-202611-0999',
            'type' => 'return',
            'return_date' => $today,
            'reason' => 'Secreto otro negocio',
            'returned_base' => 4000000,
            'returned_tax_iva' => 0,
            'returned_total' => 4000000,
            'refund_amount' => 4000000,
            'refund_method' => 'cash',
            'status' => 'completed',
        ]);

        $qResp = $this->actingAs($adminA)
            ->withSession(['current_business_id' => $retailA->id])
            ->postJson(route('ai.ask'), ['query' => '¿Qué cotizaciones tengo vigentes?']);

        $qResp->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('intent', AiIntent::QUOTATIONS_SUMMARY)
            ->assertJsonPath('meta.active_count', 1)
            ->assertJsonPath('meta.active_total', 250000);
        $this->assertStringNotContainsString('9.999.000', $qResp->json('summary'));

        $rResp = $this->actingAs($adminA)
            ->withSession(['current_business_id' => $retailA->id])
            ->postJson(route('ai.ask'), ['query' => '¿Cuántas devoluciones y notas crédito hubo este mes?']);

        $rResp->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('intent', AiIntent::RETURNS_SUMMARY)
            ->assertJsonPath('meta.count', 1)
            ->assertJsonPath('meta.total_returned', 50000)
            ->assertJsonPath('meta.total_refunded', 50000);
        $this->assertStringNotContainsString('4.000.000', $rResp->json('summary'));

        // Resiliencia ante filtros malformados
        $tools = app(\App\AI\Tools\RetailCommercialAiTools::class);
        $malformed = $tools->returnsSummary($retailA->id, ['period' => 'invalid-period-123']);
        $this->assertSame('returns_summary', $malformed->intent);
        $this->assertSame(1, $malformed->meta['count']);
    }

    public function test_ai_assistant_answers_purchases_summary_and_payables_summary_with_tenant_isolation(): void
    {
        $tz = 'America/Bogota';
        $today = Carbon::now($tz);

        $retailA = Business::create([
            'name' => 'Retail A Compras AI',
            'business_type' => 'retail',
            'is_active' => true,
        ]);
        $retailB = Business::create([
            'name' => 'Retail B Compras AI',
            'business_type' => 'retail',
            'is_active' => true,
        ]);

        $adminA = User::factory()->create(['email' => 'admin-pur-ai-a@test.com']);
        $adminB = User::factory()->create(['email' => 'admin-pur-ai-b@test.com']);
        $retailA->users()->attach($adminA->id, ['role_id' => $this->adminRole->id, 'is_active' => true]);
        $retailB->users()->attach($adminB->id, ['role_id' => $this->adminRole->id, 'is_active' => true]);

        $supA = \App\Models\Supplier::withoutGlobalScopes()->create([
            'business_id' => $retailA->id,
            'name' => 'Proveedor Confianza A',
            'is_active' => true,
        ]);
        $supB = \App\Models\Supplier::withoutGlobalScopes()->create([
            'business_id' => $retailB->id,
            'name' => 'Proveedor Secreto B',
            'is_active' => true,
        ]);

        \App\Models\Purchase::withoutGlobalScopes()->create([
            'business_id' => $retailA->id,
            'supplier_id' => $supA->id,
            'user_id' => $adminA->id,
            'purchase_number' => 'COM-202611-0001',
            'supplier_invoice_number' => 'FA-100',
            'purchase_date' => $today,
            'due_date' => $today->copy()->subDays(4)->toDateString(),
            'is_credit' => true,
            'cost_update_mode' => 'weighted_average',
            'subtotal' => 200000,
            'tax_iva' => 0,
            'total' => 200000,
            'paid_amount' => 50000,
            'balance' => 150000,
            'payment_status' => 'partial',
            'status' => 'completed',
        ]);

        // Compra en otro tenant que jamás debe aparecer en las respuestas de A
        \App\Models\Purchase::withoutGlobalScopes()->create([
            'business_id' => $retailB->id,
            'supplier_id' => $supB->id,
            'user_id' => $adminB->id,
            'purchase_number' => 'COM-202611-0999',
            'supplier_invoice_number' => 'FA-999',
            'purchase_date' => $today,
            'due_date' => $today->copy()->subDays(10)->toDateString(),
            'is_credit' => true,
            'cost_update_mode' => 'last_cost',
            'subtotal' => 9500000,
            'tax_iva' => 0,
            'total' => 9500000,
            'paid_amount' => 0,
            'balance' => 9500000,
            'payment_status' => 'pending',
            'status' => 'completed',
        ]);

        // 1. Consulta de compras del mes
        $purResp = $this->actingAs($adminA)
            ->withSession(['current_business_id' => $retailA->id])
            ->postJson(route('ai.ask'), [
                'query' => '¿Cuánto he comprado a proveedores este mes?',
            ]);

        $purResp->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('intent', AiIntent::PURCHASES_SUMMARY)
            ->assertJsonPath('meta.count', 1)
            ->assertJsonPath('meta.total_amount', 200000)
            ->assertJsonPath('meta.paid_amount', 50000)
            ->assertJsonPath('meta.balance_amount', 150000);
        $this->assertStringNotContainsString('9.500.000', $purResp->json('summary'));

        // 2. Consulta de cuentas por pagar (CxP)
        $payResp = $this->actingAs($adminA)
            ->withSession(['current_business_id' => $retailA->id])
            ->postJson(route('ai.ask'), [
                'query' => '¿Cuánto le debo a proveedores en cuentas por pagar?',
            ]);

        $payResp->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('intent', AiIntent::PAYABLES_SUMMARY)
            ->assertJsonPath('meta.total_balance', 150000)
            ->assertJsonPath('meta.overdue_balance', 150000)
            ->assertJsonPath('meta.overdue_count', 1);
        $this->assertStringNotContainsString('Proveedor Secreto B', $payResp->json('summary'));

        // 3. Resiliencia ante filtros malformados en PurchaseAiTools
        $tools = app(\App\AI\Tools\PurchaseAiTools::class);
        $malformed = $tools->purchasesSummary($retailA->id, ['period' => 'non-existent-period']);
        $this->assertSame('purchases_summary', $malformed->intent);
        $this->assertSame(1, $malformed->meta['count']);
    }
}
