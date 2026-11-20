<?php

namespace Tests\Feature\Restaurant;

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
use App\Services\Restaurant\RestaurantOrderService;
use App\Services\Sales\SaleService;
use App\Services\Tenant\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RecipeBOMStockDeductionTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;
    protected User $admin;
    protected Role $adminRole;
    protected Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adminRole = Role::firstOrCreate(
            ['slug' => Role::ROLE_ADMIN],
            ['name' => 'Administrador']
        );

        $this->business = Business::create([
            'name' => 'Restaurante Gourmet Cali',
            'business_type' => 'restaurant',
            'status' => 'active',
            'is_active' => true,
        ]);

        app(TenantManager::class)->set($this->business);

        $this->admin = User::factory()->create(['name' => 'Admin Restaurante Gourmet']);
        $this->business->users()->attach($this->admin->id, [
            'role_id' => $this->adminRole->id,
            'is_active' => true,
        ]);

        $this->category = Category::create([
            'business_id' => $this->business->id,
            'name' => 'Platos Fuertes',
            'is_active' => true,
        ]);
    }

    /**
     * Helper para crear insumos (materias primas) con stock y costo.
     */
    protected function createIngredient(string $name, float $stock, float $costPrice, string $baseUnit = 'unit', ?float $initialStock = null): Product
    {
        $initStock = $initialStock ?? $stock;
        // Para unidades fraccionarias ('gram', 'milliliter'), cost_price almacena el costo total de adquisición
        // del lote registrado con ese stock inicial (stock * costo unitario base).
        $totalCost = in_array($baseUnit, ['gram', 'milliliter']) ? ($costPrice * $initStock) : $costPrice;

        return Product::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'sku' => 'INS-' . uniqid(),
            'name' => $name,
            'product_type' => 'raw_material',
            'base_unit' => $baseUnit,
            'cost_price' => $totalCost,
            'purchase_price' => $totalCost,
            'sale_price' => 0.0,
            'stock' => $stock,
            'initial_stock' => $initStock,
            'min_stock' => 5,
            'is_active' => true,
        ]);
    }

    /**
     * Test 1: Crear plato con receta e insumos asociados vía formulario / HTTP y verificar costo teórico.
     */
    public function test_can_create_dish_with_recipe_and_calculate_theoretical_cost(): void
    {
        $meat = $this->createIngredient('Carne Molida Premium', 1000.0, 25.0, 'gram'); // $25/g
        $bun = $this->createIngredient('Pan Brioche Artesanal', 50.0, 1500.0, 'unit'); // $1,500/und
        $cheese = $this->createIngredient('Queso Cheddar Fundido', 500.0, 30.0, 'gram'); // $30/g

        $response = $this->actingAs($this->admin)
            ->withSession(['current_business_id' => $this->business->id])
            ->post(route('products.store'), [
                'name' => 'Hamburguesa Especial de la Casa',
                'product_type' => 'dish',
                'category_id' => $this->category->id,
                'sale_price' => '28.000',
                'is_active' => '1',
                'recipe_items' => [
                    [
                        'ingredient_id' => $meat->id,
                        'quantity' => '150', // 150g * $25 = $3,750
                        'unit' => 'gram',
                    ],
                    [
                        'ingredient_id' => $bun->id,
                        'quantity' => '1', // 1 und * $1,500 = $1,500
                        'unit' => 'unit',
                    ],
                    [
                        'ingredient_id' => $cheese->id,
                        'quantity' => '30', // 30g * $30 = $900
                        'unit' => 'gram',
                    ],
                ],
            ]);

        $response->assertRedirect(route('products.index'));

        $dish = Product::where('name', 'Hamburguesa Especial de la Casa')->first();
        $this->assertNotNull($dish);
        $this->assertTrue($dish->hasRecipe());
        $this->assertCount(3, $dish->recipeItems);

        // Costo teórico esperado = 3,750 + 1,500 + 900 = 6,150.00
        $this->assertEquals(6150.0, $dish->calculateRecipeCost());
    }

    /**
     * Test 2: Facturación de comanda en mesa descuenta proporcionalmente el stock de los insumos de la receta.
     */
    public function test_billing_table_order_deducts_recipe_ingredients_proportionally(): void
    {
        $meat = $this->createIngredient('Carne Molida', 1000.0, 20.0, 'gram');
        $bun = $this->createIngredient('Pan Artesanal', 50.0, 1200.0, 'unit');

        $dish = Product::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'sku' => 'MNU-' . uniqid(),
            'name' => 'Burger Clásica',
            'product_type' => 'dish',
            'base_unit' => 'unit',
            'cost_price' => 0,
            'sale_price' => 20000,
            'stock' => 0,
            'min_stock' => 0,
            'is_active' => true,
        ]);

        $dish->syncRecipeItems([
            ['ingredient_id' => $meat->id, 'quantity' => 150, 'unit' => 'gram'],
            ['ingredient_id' => $bun->id, 'quantity' => 1, 'unit' => 'unit'],
        ]);

        $table = RestaurantTable::create([
            'business_id' => $this->business->id,
            'name' => 'Mesa 5',
            'capacity' => 4,
            'status' => 'occupied',
        ]);

        $order = RestaurantOrder::create([
            'business_id' => $this->business->id,
            'table_id' => $table->id,
            'user_id' => $this->admin->id,
            'order_type' => 'table',
            'status' => 'open',
            'order_number' => 'ORD-BOM-001',
        ]);

        // Se piden 2 Burger Clásicas (requiere 300g carne y 2 panes)
        RestaurantOrderItem::create([
            'business_id' => $this->business->id,
            'order_id' => $order->id,
            'product_id' => $dish->id,
            'quantity' => 2,
            'unit_price' => 20000,
            'subtotal' => 40000,
            'status' => 'served',
            'payment_status' => 'pending',
        ]);

        $service = app(RestaurantOrderService::class);
        $service->billOrder($order, [
            'payment_method' => 'cash',
            'amount' => 40000,
            'payment_reference' => 'EFECTIVO-01',
        ], $this->admin);

        // Verificación de descuento en stock de insumos
        $meat->refresh();
        $bun->refresh();

        $this->assertEquals(700.0, (float) $meat->stock, 'La carne debió descontar 300g (1000 - 300 = 700).');
        $this->assertEquals(48.0, (float) $bun->stock, 'El pan debió descontar 2 unidades (50 - 2 = 48).');

        // Verificación de movimientos de inventario tipo EXIT para los insumos
        $this->assertDatabaseHas('inventory_movements', [
            'business_id' => $this->business->id,
            'product_id' => $meat->id,
            'type' => InventoryMovement::TYPE_EXIT,
            'quantity' => 300.0,
        ]);

        $this->assertDatabaseHas('inventory_movements', [
            'business_id' => $this->business->id,
            'product_id' => $bun->id,
            'type' => InventoryMovement::TYPE_EXIT,
            'quantity' => 2.0,
        ]);

        // El plato en sí no tiene movimientos porque es preparado
        $this->assertDatabaseMissing('inventory_movements', [
            'business_id' => $this->business->id,
            'product_id' => $dish->id,
        ]);
    }

    /**
     * Test 3: División de cuenta por platos descuenta los insumos del plato liquidado.
     */
    public function test_split_bill_by_items_deducts_recipe_ingredients(): void
    {
        $meat = $this->createIngredient('Carne Res', 500.0, 20.0, 'gram');

        $dish = Product::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'sku' => 'MNU-' . uniqid(),
            'name' => 'Parrillada',
            'product_type' => 'dish',
            'base_unit' => 'unit',
            'cost_price' => 0,
            'sale_price' => 35000,
            'stock' => 0,
            'min_stock' => 0,
            'is_active' => true,
        ]);

        $dish->syncRecipeItems([
            ['ingredient_id' => $meat->id, 'quantity' => 200, 'unit' => 'gram'],
        ]);

        $table = RestaurantTable::create([
            'business_id' => $this->business->id,
            'name' => 'Mesa 10',
            'capacity' => 2,
            'status' => 'occupied',
        ]);

        $order = RestaurantOrder::create([
            'business_id' => $this->business->id,
            'table_id' => $table->id,
            'user_id' => $this->admin->id,
            'order_type' => 'table',
            'status' => 'open',
            'order_number' => 'ORD-SPLIT-01',
        ]);

        $item = RestaurantOrderItem::create([
            'business_id' => $this->business->id,
            'order_id' => $order->id,
            'product_id' => $dish->id,
            'quantity' => 1,
            'unit_price' => 35000,
            'subtotal' => 35000,
            'status' => 'served',
            'payment_status' => 'pending',
        ]);

        $this->actingAs($this->admin);
        $service = app(RestaurantOrderService::class);
        $service->paySplitItems($order, [
            'split_mode' => 'items',
            'items' => [$item->id],
            'item_quantities' => [$item->id => 1],
            'payments' => [
                ['method' => 'cash', 'amount' => 35000],
            ],
        ], null, 0.0, null, $this->admin);

        $meat->refresh();
        $this->assertEquals(300.0, (float) $meat->stock, 'La carne debió descontar 200g (500 - 200 = 300).');
    }

    /**
     * Test 4: Venta directa en POS descuenta insumos de la receta y la anulación restaura los insumos.
     */
    public function test_direct_pos_sale_deducts_and_cancellation_restores_recipe_ingredients(): void
    {
        $cheese = $this->createIngredient('Queso Mozzarella', 1000.0, 22.0, 'gram');

        $pizza = Product::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'sku' => 'MNU-' . uniqid(),
            'name' => 'Pizza Personal',
            'product_type' => 'dish',
            'base_unit' => 'unit',
            'cost_price' => 0,
            'sale_price' => 15000,
            'stock' => 0,
            'min_stock' => 0,
            'is_active' => true,
        ]);

        $pizza->syncRecipeItems([
            ['ingredient_id' => $cheese->id, 'quantity' => 120, 'unit' => 'gram'], // 120g por pizza
        ]);

        $saleService = app(SaleService::class);

        // Vender 2 pizzas directamente en mostrador
        $sale = $saleService->processSale([
            'sale_date' => now()->toDateString(),
            'items' => [
                ['product_id' => $pizza->id, 'quantity' => 2, 'unit_price' => 15000],
            ],
            'payments' => [
                ['method' => 'cash', 'amount' => 30000],
            ],
        ], $this->business->id, $this->admin->id);

        $cheese->refresh();
        $this->assertEquals(760.0, (float) $cheese->stock, 'El queso debió reducirse en 240g (1000 - 240 = 760).');

        // Anular la venta
        $saleService->cancelSale($sale, $this->admin->id);

        $cheese->refresh();
        $this->assertEquals(1000.0, (float) $cheese->stock, 'Al anular la venta, el queso debió restaurarse a 1000g.');

        $this->assertDatabaseHas('inventory_movements', [
            'business_id' => $this->business->id,
            'product_id' => $cheese->id,
            'type' => InventoryMovement::TYPE_ENTRY,
            'quantity' => 240.0,
        ]);
    }

    /**
     * Test 5: Plato sin receta se liquida limpiamente sin alterar inventario ni generar errores.
     */
    public function test_dish_without_recipe_settles_cleanly_without_stock_movement(): void
    {
        $simpleDish = Product::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'sku' => 'MNU-' . uniqid(),
            'name' => 'Plato Tradicional Sin Receta',
            'product_type' => 'dish',
            'base_unit' => 'unit',
            'cost_price' => 0,
            'sale_price' => 12000,
            'stock' => 0,
            'min_stock' => 0,
            'is_active' => true,
        ]);

        $table = RestaurantTable::create([
            'business_id' => $this->business->id,
            'name' => 'Mesa 1',
            'capacity' => 2,
            'status' => 'occupied',
        ]);

        $order = RestaurantOrder::create([
            'business_id' => $this->business->id,
            'table_id' => $table->id,
            'user_id' => $this->admin->id,
            'order_type' => 'table',
            'status' => 'open',
            'order_number' => 'ORD-NO-RECIPE',
        ]);

        RestaurantOrderItem::create([
            'business_id' => $this->business->id,
            'order_id' => $order->id,
            'product_id' => $simpleDish->id,
            'quantity' => 1,
            'unit_price' => 12000,
            'subtotal' => 12000,
            'status' => 'served',
            'payment_status' => 'pending',
        ]);

        $service = app(RestaurantOrderService::class);
        $service->billOrder($order, [
            'payment_method' => 'cash',
            'amount' => 12000,
        ], $this->admin);

        $this->assertDatabaseMissing('inventory_movements', [
            'business_id' => $this->business->id,
            'product_id' => $simpleDish->id,
        ]);
    }

    /**
     * Test 6: Aislamiento multi-tenant estricto rechaza insumos de otro negocio en la receta.
     */
    public function test_multi_tenant_isolation_rejects_ingredients_from_another_business(): void
    {
        $otherBusiness = Business::create([
            'name' => 'Otro Restaurante S.A.S.',
            'business_type' => 'restaurant',
            'status' => 'active',
            'is_active' => true,
        ]);

        // Crear insumo en el otro negocio cambiando temporalmente de tenant
        app(TenantManager::class)->set($otherBusiness);
        $foreignIngredient = Product::create([
            'business_id' => $otherBusiness->id,
            'sku' => 'INS-' . uniqid(),
            'name' => 'Insumo de Otro Negocio',
            'product_type' => 'raw_material',
            'base_unit' => 'unit',
            'cost_price' => 5000,
            'purchase_price' => 5000,
            'sale_price' => 8000,
            'stock' => 100,
            'min_stock' => 10,
            'is_active' => true,
        ]);
        app(TenantManager::class)->set($this->business);

        $response = $this->actingAs($this->admin)
            ->withSession(['current_business_id' => $this->business->id])
            ->post(route('products.store'), [
                'name' => 'Plato con Insumo Ajeno',
                'product_type' => 'dish',
                'category_id' => $this->category->id,
                'sale_price' => '25.000',
                'is_active' => '1',
                'recipe_items' => [
                    [
                        'ingredient_id' => $foreignIngredient->id,
                        'quantity' => '1',
                        'unit' => 'unit',
                    ],
                ],
            ]);

        $response->assertSessionHasErrors(['recipe_items.0.ingredient_id']);
        $this->assertDatabaseMissing('products', [
            'name' => 'Plato con Insumo Ajeno',
        ]);
    }

    /**
     * Test 7: Cálculo proporcional de costo unitario para materias primas adquiridas en bultos/lotes fraccionarios.
     */
    public function test_proportional_unit_cost_calculation_for_bulk_lot_raw_materials(): void
    {
        // Se adquiere un bulto de 1,000 gramos de carne por $30,000 en total ($30/g)
        $bulkMeat = Product::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'sku' => 'INS-' . uniqid(),
            'name' => 'Carne Molida Especial en Bloque',
            'product_type' => 'raw_material',
            'base_unit' => 'gram',
            'cost_price' => 30000.0, // Costo total del paquete de 1,000g
            'purchase_price' => 30000.0,
            'sale_price' => 0.0,
            'stock' => 1000.0,
            'initial_stock' => 1000.0,
            'min_stock' => 100,
            'is_active' => true,
        ]);

        // Verificamos costo unitario derivado = $30,000 / 1,000 = $30.00 / gramo
        $this->assertEquals(30.0, $bulkMeat->getBaseUnitCost());

        // Se crea un plato que requiere una porción de 250 gramos
        $dish = Product::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'sku' => 'MNU-' . uniqid(),
            'name' => 'Hamburguesa Cuarto de Libra',
            'product_type' => 'dish',
            'base_unit' => 'unit',
            'cost_price' => 0,
            'sale_price' => 22000,
            'stock' => 0,
            'min_stock' => 0,
            'is_active' => true,
        ]);

        $dish->syncRecipeItems([
            ['ingredient_id' => $bulkMeat->id, 'quantity' => 250, 'unit' => 'gram'],
        ]);

        // El costo teórico de la receta debe ser 250 * $30 = $7,500.00 (NO $7,500,000)
        $this->assertEquals(7500.0, $dish->calculateRecipeCost());

        // Al consumirse inventario por ventas y bajar el stock físico a 250g, el costo unitario base permanece $30.00
        $bulkMeat->decrement('stock', 750);
        $this->assertEquals(250.0, (float) $bulkMeat->fresh()->stock);
        $this->assertEquals(30.0, $bulkMeat->fresh()->getBaseUnitCost());
        $this->assertEquals(7500.0, $dish->fresh()->calculateRecipeCost());
    }

    /**
     * Test 8: Desacoplamiento estricto del costo de insumos: entradas de inventario no diluyen el costo unitario por gramo.
     */
    public function test_standard_merchandise_always_uses_unit_measure_and_raw_material_preserves_reference_unit_cost_after_inventory_entries(): void
    {
        // 1. Insumo Papa amarilla: $2.000 por 500 gramos ($4,00/g)
        $potato = Product::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'sku' => 'INS-003',
            'name' => 'Papa amarilla',
            'product_type' => 'raw_material',
            'base_unit' => 'gram',
            'cost_price' => 2000.0,
            'cost_reference_qty' => 500.0,
            'cost_reference_label' => '500 g (1 Libra)',
            'cost_per_unit' => 4.00,
            'sale_price' => 0.0,
            'stock' => 500.0,
            'initial_stock' => 500.0,
            'min_stock' => 100.0,
            'is_active' => true,
        ]);

        $this->assertEquals(4.0, $potato->getBaseUnitCost());

        // 2. Plato Salchipapa maicitos con receta de 500 gramos de Papa amarilla
        $dish = Product::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'sku' => 'PLT-004',
            'name' => 'Salchipapa maicitos',
            'product_type' => 'dish',
            'base_unit' => 'unit',
            'cost_price' => 0,
            'sale_price' => 25000.0,
            'stock' => 0,
            'min_stock' => 0,
            'is_active' => true,
        ]);

        $dish->syncRecipeItems([
            ['ingredient_id' => $potato->id, 'quantity' => 500, 'unit' => 'gram'],
        ]);

        // Costo teórico inicial = 500g * $4.00/g = $2.000,00
        $this->assertEquals(2000.0, $dish->calculateRecipeCost());

        // 3. Llega compra de abastecimiento de +3.000 gramos de papa
        $inventoryService = app(\App\Services\Inventory\InventoryService::class);
        $inventoryService->registerMovement(
            product: $potato,
            type: InventoryMovement::TYPE_ENTRY,
            quantity: 3000.0,
            reason: 'Compra a distribuidor mayorista',
            userId: $this->admin->id
        );

        // El stock físico aumenta a 3.500 g
        $this->assertEquals(3500.0, (float) $potato->fresh()->stock);

        // El costo unitario base PERMANECE INTACTO en $4,00/g (desacoplado del stock)
        $this->assertEquals(4.0, $potato->fresh()->getBaseUnitCost());

        // El costo teórico de la receta sigue siendo exactamente $2.000,00 (y jamás $286)
        $this->assertEquals(2000.0, $dish->fresh()->calculateRecipeCost());
    }

    /**
     * Test 9: Liquidación y cobro no bloqueante: comanda con insumos de receta agotados (0g) se cobra y liquida exitosamente.
     */
    public function test_can_settle_and_bill_order_when_recipe_ingredient_has_zero_stock_without_blocking_cashier(): void
    {
        $table = RestaurantTable::create([
            'business_id' => $this->business->id,
            'name' => 'Mesa 7 Balcón',
            'status' => 'occupied',
            'is_active' => true,
        ]);

        // Insumo con stock 0 (olvido de registrar compra en back-office)
        $sauce = Product::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'sku' => 'INS-SAUCE-01',
            'name' => 'Salsa Tártara Especial',
            'product_type' => 'raw_material',
            'base_unit' => 'milliliter',
            'cost_price' => 5000.0,
            'cost_reference_qty' => 1000.0,
            'cost_per_unit' => 5.0,
            'sale_price' => 0.0,
            'stock' => 0.0,
            'initial_stock' => 0.0,
            'min_stock' => 100.0,
            'is_active' => true,
        ]);

        $dish = Product::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'sku' => 'PLT-BURGER-01',
            'name' => 'Hamburguesa Especial',
            'product_type' => 'dish',
            'base_unit' => 'unit',
            'cost_price' => 0,
            'sale_price' => 30000.0,
            'stock' => 0,
            'min_stock' => 0,
            'is_active' => true,
        ]);

        $dish->syncRecipeItems([
            ['ingredient_id' => $sauce->id, 'quantity' => 50, 'unit' => 'milliliter'],
        ]);

        // Comanda abierta
        $order = RestaurantOrder::create([
            'business_id' => $this->business->id,
            'table_id' => $table->id,
            'user_id' => $this->admin->id,
            'order_number' => 'ORD-TEST-001',
            'status' => 'in_kitchen',
            'payment_status' => 'pending',
            'subtotal' => 30000.0,
            'tax_amount' => 0.0,
            'tip_amount' => 0.0,
            'total' => 30000.0,
            'opened_at' => now(),
        ]);

        RestaurantOrderItem::create([
            'business_id' => $this->business->id,
            'order_id' => $order->id,
            'product_id' => $dish->id,
            'quantity' => 1,
            'unit_price' => 30000.0,
            'subtotal' => 30000.0,
            'notes' => null,
            'status' => 'served',
            'payment_status' => 'pending',
            'batch_number' => 1,
        ]);

        // Se ejecuta el cobro de la cuenta en caja
        $response = $this->actingAs($this->admin)
            ->withSession(['current_business_id' => $this->business->id])
            ->post(route('restaurant.orders.charge', $order), [
                'payment_method' => 'cash',
                'amount_paid' => 30000.0,
                'tip_amount' => 0,
                'service_fee_type' => 'none',
                'inc_tax_amount' => 0,
                'apply_inc' => 0,
            ]);

        $response->assertSessionHasNoErrors();
        $response->assertRedirect(route('restaurant.orders.show', $order));

        $order->refresh();
        $this->assertEquals('billed', $order->status);
        $this->assertEquals('paid', $order->items()->first()->payment_status);
        $this->assertNotNull($order->sale_id);

        $table->refresh();
        $this->assertEquals('available', $table->status);
    }

    /**
     * Test 10: products.index no renderiza el sub-badge ruidoso de costo unitario ($X,XX/g).
     */
    public function test_products_index_raw_material_does_not_render_unit_cost_sub_badge(): void
    {
        $meat = Product::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'sku' => 'INS-TEST-MEAT',
            'name' => 'Carne Molida Especial',
            'product_type' => 'raw_material',
            'base_unit' => 'gram',
            'cost_price' => 18000,
            'cost_reference_qty' => 500,
            'cost_reference_label' => 'Por Libra (500 g)',
            'cost_per_unit' => 36.0,
            'stock' => 2000,
            'min_stock' => 500,
            'is_active' => true,
        ]);

        $response = $this->actingAs($this->admin)
            ->withSession(['current_business_id' => $this->business->id])
            ->get(route('products.index', ['tab' => 'ingredients']));

        $response->assertOk();
        $response->assertSee('$18.000');
        $response->assertSee('Libra (500 g)');
        // Certifica que la píldora inferior con el costo por gramo ($36,00/g) fue retirada de la tabla
        $response->assertDontSee('$36,00/g');
        $response->assertDontSee('$36.00/g');
    }

    /**
     * Test 11: Al editar un plato con receta de insumos en gramos, las opciones pasan el costo base unitario
     * real (data-cost="36") y el costo teórico calculado es exactamente $9.500 (nunca inflado en millones).
     */
    public function test_editing_dish_with_recipe_calculates_exact_theoretical_cost_without_inflation(): void
    {
        $meat = Product::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'sku' => 'INS-TEST-01',
            'name' => 'Carne hamburguesa',
            'product_type' => 'raw_material',
            'base_unit' => 'gram',
            'cost_price' => 18000,
            'cost_reference_qty' => 500,
            'cost_reference_label' => 'Por Libra (500 g)',
            'cost_per_unit' => 36.0,
            'stock' => 5000,
            'min_stock' => 1000,
            'is_active' => true,
        ]);

        $cheese = Product::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'sku' => 'INS-TEST-02',
            'name' => 'Queso cheddar',
            'product_type' => 'raw_material',
            'base_unit' => 'gram',
            'cost_price' => 5000,
            'cost_reference_qty' => 500,
            'cost_reference_label' => 'Por Libra (500 g)',
            'cost_per_unit' => 10.0,
            'stock' => 2000,
            'min_stock' => 500,
            'is_active' => true,
        ]);

        $burger = Product::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'sku' => 'MNU-BURGER-TEST',
            'name' => 'Hamburguesa Doble Especial',
            'product_type' => 'dish',
            'base_unit' => 'unit',
            'cost_price' => 0,
            'sale_price' => 28000,
            'stock' => 0,
            'min_stock' => 0,
            'is_active' => true,
        ]);

        // Receta: 250g de carne (250 * $36 = $9.000) y 50g de queso (50 * $10 = $500) -> Total $9.500
        $burger->syncRecipeItems([
            ['ingredient_id' => $meat->id, 'quantity' => 250, 'unit' => 'gram'],
            ['ingredient_id' => $cheese->id, 'quantity' => 50, 'unit' => 'gram'],
        ]);

        // Verificación en modelo
        $theoreticalCost = $burger->calculateRecipeCost();
        $this->assertEquals(9500.0, $theoreticalCost);
        $this->assertNotEquals(4750000.0, $theoreticalCost);

        // Verificación en vista de edición (HTML renderizado por ProductController@edit)
        $response = $this->actingAs($this->admin)
            ->withSession(['current_business_id' => $this->business->id])
            ->get(route('products.edit', $burger));

        $response->assertOk();
        // data-cost debe ser el costo unitario por gramo real (36 y 10)
        $response->assertSee('data-cost="36"', false);
        $response->assertSee('data-cost="10"', false);
        // NUNCA debe pasar el costo total de la libra sin dividir (18000 o 5000) en data-cost
        $response->assertDontSee('data-cost="18000"', false);
        $response->assertDontSee('data-cost="5000"', false);
    }
}
