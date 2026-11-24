<?php

namespace Tests\Feature\Restaurant;

use App\Console\Commands\SendDailyBusinessSummaryCommand;
use App\Mail\DailyBusinessSummaryMail;
use App\Models\Business;
use App\Models\Category;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\ProductRecipe;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\RestaurantTable;
use App\Models\Role;
use App\Models\User;
use App\Services\DailySummaryService;
use App\Services\Restaurant\RestaurantOrderService;
use App\Services\Tenant\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ImmediateStockDeductionAndRestorationTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;
    protected User $admin;
    protected Role $adminRole;
    protected Category $category;
    protected RestaurantTable $table;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adminRole = Role::firstOrCreate(
            ['slug' => Role::ROLE_ADMIN],
            ['name' => 'Administrador']
        );

        $this->business = Business::create([
            'name' => 'Parrilla & Sabor Cali',
            'business_type' => 'restaurant',
            'status' => 'active',
            'is_active' => true,
            'nightly_report_enabled' => true,
        ]);

        app(TenantManager::class)->set($this->business);

        $this->admin = User::factory()->create(['name' => 'Gerente Parrilla']);
        $this->business->users()->attach($this->admin->id, [
            'role_id' => $this->adminRole->id,
            'is_active' => true,
        ]);

        $this->category = Category::create([
            'business_id' => $this->business->id,
            'name' => 'Carnes & Bebidas',
            'is_active' => true,
        ]);

        $this->table = RestaurantTable::create([
            'business_id' => $this->business->id,
            'name' => 'Mesa 1',
            'capacity' => 4,
            'status' => 'available',
            'is_active' => true,
        ]);
    }

    public function test_standard_product_is_deducted_immediately_upon_ordering_with_payload(): void
    {
        $gaseosa = Product::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'sku' => 'BEB-COCA-400',
            'name' => 'Coca Cola 400ml',
            'product_type' => 'standard',
            'base_unit' => 'unit',
            'stock' => 20,
            'min_stock' => 5,
            'cost_price' => 2500,
            'sale_price' => 4500,
            'is_active' => true,
        ]);

        $response = $this->actingAs($this->admin)
            ->withSession(['current_business_id' => $this->business->id])
            ->post(route('restaurant.orders.store'), [
                'table_id' => $this->table->id,
                'customer_name' => 'Juan Carlos',
                'items' => [
                    [
                        'product_id' => $gaseosa->id,
                        'quantity' => 3,
                        'notes' => 'Bien fría',
                    ],
                ],
            ]);

        $response->assertRedirect();

        // 1. Stock se redujo inmediatamente de 20 a 17
        $gaseosa->refresh();
        $this->assertEquals(17.0, (float) $gaseosa->stock);

        // 2. Movimiento de salida registrado en Kardex
        $order = RestaurantOrder::where('business_id', $this->business->id)->firstOrFail();
        $this->assertDatabaseHas('inventory_movements', [
            'business_id' => $this->business->id,
            'product_id' => $gaseosa->id,
            'type' => InventoryMovement::TYPE_EXIT,
            'quantity' => 3.0,
            'previous_stock' => 20.0,
            'new_stock' => 17.0,
        ]);

        // 3. El ítem tiene stock_deducted = true y deducted_stock_payload guardado
        $item = $order->items()->firstOrFail();
        $this->assertTrue((bool) $item->stock_deducted);
        $this->assertIsArray($item->deducted_stock_payload);
        $this->assertEquals([
            ['product_id' => $gaseosa->id, 'quantity' => 3.0],
        ], $item->deducted_stock_payload);

        // 4. Facturación de la comanda NO descuenta nuevamente
        $orderService = app(RestaurantOrderService::class);
        $orderService->billOrder($order, [
            'customer_name' => 'Juan Carlos',
            'payment_method' => 'cash',
            'amount_paid' => 13500,
            'payments' => [
                ['method' => 'cash', 'amount' => 13500, 'cash_received' => 15000, 'change_given' => 1500],
            ],
        ], $this->admin);

        $gaseosa->refresh();
        $this->assertEquals(17.0, (float) $gaseosa->stock); // Sigue en 17, no en 14
    }

    public function test_dish_with_recipe_deducts_ingredients_immediately_and_avoids_phantom_stock_on_cancel(): void
    {
        // Insumo carne: 500g disponibles
        $carne = Product::create([
            'business_id' => $this->business->id,
            'sku' => 'INS-CARNE-01',
            'name' => 'Carne de Res Insumo',
            'product_type' => 'raw_material',
            'base_unit' => 'gram',
            'stock' => 500,
            'initial_stock' => 1000,
            'min_stock' => 100,
            'cost_price' => 30000,
            'cost_per_unit' => 30.0,
            'sale_price' => 0,
            'is_active' => true,
        ]);

        // Insumo salsa: solo 40ml disponibles (requiere 100ml -> ajustado a 40ml de forma no bloqueante)
        $salsa = Product::create([
            'business_id' => $this->business->id,
            'sku' => 'INS-SALSA-01',
            'name' => 'Salsa BBQ Insumo',
            'product_type' => 'raw_material',
            'base_unit' => 'milliliter',
            'stock' => 40,
            'initial_stock' => 500,
            'min_stock' => 50,
            'cost_price' => 10000,
            'cost_per_unit' => 20.0,
            'sale_price' => 0,
            'is_active' => true,
        ]);

        // Plato que consume 200g de carne y 50ml de salsa por unidad
        $churrasco = Product::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'sku' => 'PLA-CHURRASCO-01',
            'name' => 'Churrasco Especial',
            'product_type' => 'dish',
            'base_unit' => 'unit',
            'stock' => 0,
            'sale_price' => 38000,
            'is_active' => true,
        ]);

        ProductRecipe::create([
            'business_id' => $this->business->id,
            'product_id' => $churrasco->id,
            'ingredient_id' => $carne->id,
            'quantity' => 200,
            'unit' => 'g',
        ]);
        ProductRecipe::create([
            'business_id' => $this->business->id,
            'product_id' => $churrasco->id,
            'ingredient_id' => $salsa->id,
            'quantity' => 50,
            'unit' => 'ml',
        ]);

        // Se comandan 2 unidades de Churrasco (requiere 400g carne y 100ml salsa)
        $response = $this->actingAs($this->admin)
            ->withSession(['current_business_id' => $this->business->id])
            ->post(route('restaurant.orders.store'), [
                'table_id' => $this->table->id,
                'customer_name' => 'Familia Pérez',
                'items' => [
                    [
                        'product_id' => $churrasco->id,
                        'quantity' => 2,
                        'notes' => 'Término medio',
                    ],
                ],
            ]);

        $response->assertRedirect();

        // 1. Verificación inmediata de stock de insumos:
        // Carne: 500 - 400 = 100g
        $carne->refresh();
        $this->assertEquals(100.0, (float) $carne->stock);

        // Salsa: 40 disponibles - 40 deducidos = 0ml (no bloqueante, no negativo)
        $salsa->refresh();
        $this->assertEquals(0.0, (float) $salsa->stock);

        $order = RestaurantOrder::where('business_id', $this->business->id)->firstOrFail();
        $item = $order->items()->firstOrFail();

        // 2. El payload guardado registra exactamente lo que fue físicamente deducido (400g carne, 40ml salsa)
        $this->assertTrue((bool) $item->stock_deducted);
        $this->assertEquals([
            ['product_id' => $carne->id, 'quantity' => 400.0],
            ['product_id' => $salsa->id, 'quantity' => 40.0],
        ], $item->deducted_stock_payload);

        // 3. ANULACIÓN DE LA COMANDA: debe restaurar ÚNICAMENTE los 40ml de salsa y 400g de carne
        // NO debe generar inventario fantasma restaurando los 100ml teóricos
        $orderService = app(RestaurantOrderService::class);
        $orderService->cancelOrder($order, 'Error en comanda por cliente', $this->admin);

        $carne->refresh();
        $salsa->refresh();

        $this->assertEquals(500.0, (float) $carne->stock);
        $this->assertEquals(40.0, (float) $salsa->stock); // Exactamente los 40ml originales, CERO inventario fantasma!
    }

    public function test_opening_table_without_initial_dishes_succeeds_smoothly(): void
    {
        // En el formulario de salón, la primera fila puede dejarse en blanco sin seleccionar plato
        $response = $this->actingAs($this->admin)
            ->withSession(['current_business_id' => $this->business->id])
            ->post(route('restaurant.orders.store'), [
                'table_id' => $this->table->id,
                'customer_name' => 'Mesa Solo Bebidas',
                'guest_count' => 2,
                'items' => [
                    [
                        'product_id' => '', // Fila en blanco
                        'quantity' => 1,
                        'notes' => '',
                    ],
                ],
            ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('restaurant_orders', [
            'business_id' => $this->business->id,
            'table_id' => $this->table->id,
            'status' => 'open',
        ]);
        $this->assertEquals(0, RestaurantOrderItem::count());
    }

    public function test_nightly_summary_formats_units_and_sends_email(): void
    {
        Mail::fake();

        $harina = Product::create([
            'business_id' => $this->business->id,
            'sku' => 'INS-HARINA-01',
            'name' => 'Harina de Trigo',
            'product_type' => 'raw_material',
            'base_unit' => 'gram',
            'stock' => 300,
            'min_stock' => 500, // En stock crítico
            'cost_price' => 5000,
            'cost_per_unit' => 5.0,
            'sale_price' => 0,
            'is_active' => true,
        ]);

        $summaryService = app(DailySummaryService::class);
        $summary = $summaryService->generateSummary($this->business);

        $this->assertNotEmpty($summary['critical_stock']);
        $criticalItem = collect($summary['critical_stock'])->firstWhere('name', 'Harina de Trigo');
        $this->assertNotNull($criticalItem);
        $this->assertStringContainsString('g', $criticalItem['stock']);
        $this->assertStringContainsString('g', $criticalItem['min_stock']);
        $this->assertStringContainsString('g', $criticalItem['deficit']);

        $this->artisan('pos:send-daily-summary', [
            '--business_id' => $this->business->id,
            '--email' => 'gerencia@parrillaysabor.com',
        ])->assertExitCode(0);

        Mail::assertSent(DailyBusinessSummaryMail::class, function ($mail) {
            return $mail->hasTo('gerencia@parrillaysabor.com');
        });
    }

    public function test_splitting_item_in_split_bill_prorates_payload_and_avoids_double_deduction(): void
    {
        $jugo = Product::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'sku' => 'BEB-JUGO-01',
            'name' => 'Jugo Natural',
            'product_type' => 'standard',
            'base_unit' => 'unit',
            'stock' => 10,
            'min_stock' => 2,
            'cost_price' => 2000,
            'sale_price' => 6000,
            'is_active' => true,
        ]);

        $orderService = app(RestaurantOrderService::class);
        $order = $orderService->openTableOrder($this->business->id, $this->admin->id, [
            'table_id' => $this->table->id,
            'customer_name' => 'Mesa Jugos',
            'items' => [
                [
                    'product_id' => $jugo->id,
                    'quantity' => 3,
                    'notes' => 'En agua',
                ],
            ],
        ]);

        // Stock bajó inmediatamente de 10 a 7
        $jugo->refresh();
        $this->assertEquals(7.0, (float) $jugo->stock);

        $item = $order->items()->firstOrFail();
        $this->assertTrue((bool) $item->stock_deducted);
        $this->assertEquals([['product_id' => $jugo->id, 'quantity' => 3.0]], $item->deducted_stock_payload);

        // Cliente 1 paga 1 jugo ($6.000) vía split payment
        $this->actingAs($this->admin)
            ->withSession(['current_business_id' => $this->business->id])
            ->post(route('restaurant.orders.split-payment', $order), [
                'split_mode' => 'items',
                'items' => [$item->id],
                'item_quantities' => [
                    $item->id => 1,
                ],
                'payments' => [
                    [
                        'method' => 'cash',
                        'amount' => 6000,
                        'cash_received' => 6000,
                    ],
                ],
            ])
            ->assertRedirect(route('restaurant.orders.show', $order));

        // Stock NO debe descontarse nuevamente (debe permanecer en 7.0)
        $jugo->refresh();
        $this->assertEquals(7.0, (float) $jugo->stock);

        // El ítem pendiente debe quedar con 2 unidades y payload prorrateado a 2.0
        $pendingItem = RestaurantOrderItem::where('order_id', $order->id)
            ->where('payment_status', 'pending')
            ->firstOrFail();
        $this->assertEquals(2.0, (float) $pendingItem->quantity);
        $this->assertTrue((bool) $pendingItem->stock_deducted);
        $this->assertEquals([['product_id' => $jugo->id, 'quantity' => 2.0]], $pendingItem->deducted_stock_payload);

        // El ítem pagado debe tener 1 unidad y payload prorrateado a 1.0
        $paidItem = RestaurantOrderItem::where('order_id', $order->id)
            ->where('payment_status', 'paid')
            ->firstOrFail();
        $this->assertEquals(1.0, (float) $paidItem->quantity);
        $this->assertTrue((bool) $paidItem->stock_deducted);
        $this->assertEquals([['product_id' => $jugo->id, 'quantity' => 1.0]], $paidItem->deducted_stock_payload);

        // Si se cancela o retira el ítem pendiente de 2 unidades, debe restaurar exactamente 2.0 al stock
        $orderService->removeItemFromOrder($order, $pendingItem, 'Cliente se retiró antes de tomar los otros 2', $this->admin, 2);

        $jugo->refresh();
        $this->assertEquals(9.0, (float) $jugo->stock); // 7 + 2 = 9 (los 1 pagados siguen consumidos)
    }

    public function test_delivery_order_validation_failure_rehydrates_items_in_blade(): void
    {
        $gaseosa = Product::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'sku' => 'BEB-SPRITE-01',
            'name' => 'Sprite 400ml',
            'product_type' => 'standard',
            'base_unit' => 'unit',
            'stock' => 15,
            'min_stock' => 2,
            'cost_price' => 2000,
            'sale_price' => 5000,
            'is_active' => true,
        ]);

        // POST con teléfono inválido (menos de 7 dígitos) para forzar error de validación del servidor
        $response = $this->actingAs($this->admin)
            ->withSession(['current_business_id' => $this->business->id])
            ->from(route('restaurant.orders.create-delivery'))
            ->post(route('restaurant.orders.store-delivery'), [
                'order_type' => 'delivery',
                'customer_name' => 'Carlos Andrés',
                'delivery_phone' => '123', // Inválido
                'delivery_address' => 'Calle 5 # 20-30',
                'items' => [
                    [
                        'product_id' => $gaseosa->id,
                        'quantity' => 2,
                        'notes' => 'Con hielo aparte',
                    ],
                ],
            ]);

        $response->assertRedirect(route('restaurant.orders.create-delivery'));
        $response->assertSessionHasErrors(['delivery_phone']);

        // Al renderizar la vista de nuevo, se rehidratan los ítems, cantidades y notas
        $viewResponse = $this->actingAs($this->admin)
            ->withSession(['current_business_id' => $this->business->id])
            ->get(route('restaurant.orders.create-delivery'));

        $viewResponse->assertOk();
        $html = $viewResponse->getContent();

        $this->assertStringContainsString('Carlos Andrés', $html);
        $this->assertStringContainsString('Con hielo aparte', $html);
        $this->assertStringContainsString('value="' . $gaseosa->id . '"', $html);
        $this->assertStringContainsString('selected', $html);
    }
}
