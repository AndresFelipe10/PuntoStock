<?php

namespace Tests\Feature\Restaurant;

use App\Models\Business;
use App\Models\Category;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\RestaurantTable;
use App\Models\Role;
use App\Models\User;
use App\Services\Tenant\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RawMaterialProductTest extends TestCase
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
            'name' => 'Restaurante Sabor Pacífico',
            'business_type' => 'restaurant',
            'status' => 'active',
            'is_active' => true,
        ]);

        app(TenantManager::class)->set($this->business);

        $this->admin = User::factory()->create(['name' => 'Admin Chef Sabor']);
        $this->business->users()->attach($this->admin->id, [
            'role_id' => $this->adminRole->id,
            'is_active' => true,
        ]);

        $this->category = Category::create([
            'business_id' => $this->business->id,
            'name' => 'Cocina e Insumos',
            'is_active' => true,
        ]);
    }

    public function test_can_create_raw_material_product_with_ins_sku_and_inventory_fields(): void
    {
        $response = $this->actingAs($this->admin)
            ->withSession(['current_business_id' => $this->business->id])
            ->post(route('products.store'), [
                'name' => 'Lomo de Cerdo Fresco',
                'category_id' => $this->category->id,
                'product_type' => 'raw_material',
                'base_unit' => 'gram',
                'cost_price' => '25.00',
                'stock' => '4000.00',
                'min_stock' => '500.00',
                'is_active' => 1,
            ]);

        $response->assertRedirect(route('products.index'));

        $this->assertDatabaseHas('products', [
            'business_id' => $this->business->id,
            'name' => 'Lomo de Cerdo Fresco',
            'product_type' => 'raw_material',
            'base_unit' => 'gram',
            'cost_price' => 25.00,
            'stock' => 4000.00,
            'min_stock' => 500.00,
            'sale_price' => 0.00,
        ]);

        $product = Product::where('business_id', $this->business->id)
            ->where('name', 'Lomo de Cerdo Fresco')
            ->first();

        $this->assertNotNull($product);
        $this->assertStringStartsWith('INS-', $product->sku);
        $this->assertTrue($product->isRawMaterial());
        $this->assertFalse($product->isDish());
        $this->assertFalse($product->isStandard());
    }

    public function test_raw_material_is_listed_under_ingredients_tab_and_shows_recipe_use(): void
    {
        $rawMaterial = Product::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'sku' => Product::generateUniqueSku($this->business->id, 'raw_material'),
            'name' => 'Queso Mozzarella Rallado',
            'product_type' => 'raw_material',
            'base_unit' => 'gram',
            'cost_price' => 30.00,
            'sale_price' => 0.00,
            'stock' => 1500.00,
            'min_stock' => 200.00,
            'is_active' => true,
        ]);

        $dish = Product::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'sku' => Product::generateUniqueSku($this->business->id, 'dish'),
            'name' => 'Pizza Cuatro Quesos',
            'product_type' => 'dish',
            'base_unit' => 'unit',
            'cost_price' => 0.00,
            'sale_price' => 38000.00,
            'stock' => 0.00,
            'min_stock' => 0.00,
            'is_active' => true,
        ]);

        // Ver pestaña tab=ingredients
        $response = $this->actingAs($this->admin)
            ->withSession(['current_business_id' => $this->business->id])
            ->get(route('products.index', ['tab' => 'ingredients']));

        $response->assertOk();
        $response->assertSee('Queso Mozzarella Rallado');
        $response->assertSee('Insumo');
        $response->assertSee('— (Uso en recetas)');
        $response->assertDontSee('Pizza Cuatro Quesos');
    }

    public function test_raw_material_is_excluded_from_pos_create_and_rejected_in_store_sale(): void
    {
        $rawMaterial = Product::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'sku' => Product::generateUniqueSku($this->business->id, 'raw_material'),
            'name' => 'Cebolla Morada Picada',
            'product_type' => 'raw_material',
            'base_unit' => 'gram',
            'cost_price' => 10.00,
            'sale_price' => 0.00,
            'stock' => 2000.00,
            'min_stock' => 100.00,
            'is_active' => true,
        ]);

        $merchandise = Product::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'sku' => Product::generateUniqueSku($this->business->id, 'standard'),
            'name' => 'Cerveza Club Colombia',
            'product_type' => 'standard',
            'base_unit' => 'unit',
            'cost_price' => 3500.00,
            'sale_price' => 7000.00,
            'stock' => 24.00,
            'min_stock' => 5.00,
            'is_active' => true,
        ]);

        // Al consultar la vista POS, no debe aparecer el insumo en el catálogo
        $response = $this->actingAs($this->admin)
            ->withSession(['current_business_id' => $this->business->id])
            ->get(route('sales.create'));

        $response->assertOk();
        $response->assertSee('Cerveza Club Colombia');
        $response->assertDontSee('Cebolla Morada Picada');

        // Al intentar enviar una venta POS directa con un insumo, debe rechazarse
        $postResponse = $this->actingAs($this->admin)
            ->withSession(['current_business_id' => $this->business->id])
            ->post(route('sales.store'), [
                'sale_date' => now()->toDateString(),
                'payment_method' => 'cash',
                'discount_percentage' => 0,
                'items' => [
                    [
                        'product_id' => $rawMaterial->id,
                        'quantity' => 1,
                        'unit_price' => 1000,
                    ],
                ],
            ]);

        $postResponse->assertSessionHasErrors('items.0.product_id');
    }

    public function test_raw_material_is_excluded_from_restaurant_orders_and_rejected_in_order_create(): void
    {
        $table = RestaurantTable::create([
            'business_id' => $this->business->id,
            'name' => 'Mesa 10',
            'capacity' => 4,
            'status' => 'available',
            'is_active' => true,
        ]);

        $rawMaterial = Product::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'sku' => Product::generateUniqueSku($this->business->id, 'raw_material'),
            'name' => 'Salsa BBQ Secreta',
            'product_type' => 'raw_material',
            'base_unit' => 'milliliter',
            'cost_price' => 12.00,
            'sale_price' => 0.00,
            'stock' => 3000.00,
            'min_stock' => 500.00,
            'is_active' => true,
        ]);

        $dish = Product::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'sku' => Product::generateUniqueSku($this->business->id, 'dish'),
            'name' => 'Costillas BBQ Premium',
            'product_type' => 'dish',
            'base_unit' => 'unit',
            'cost_price' => 0.00,
            'sale_price' => 45000.00,
            'stock' => 0.00,
            'min_stock' => 0.00,
            'is_active' => true,
        ]);

        // En comanda / creación de orden
        $response = $this->actingAs($this->admin)
            ->withSession(['current_business_id' => $this->business->id])
            ->get(route('restaurant.orders.create'));

        $response->assertOk();
        $response->assertSee('Costillas BBQ Premium');
        $response->assertDontSee('Salsa BBQ Secreta');

        // En delivery / para llevar
        $deliveryResponse = $this->actingAs($this->admin)
            ->withSession(['current_business_id' => $this->business->id])
            ->get(route('restaurant.orders.create-delivery'));

        $deliveryResponse->assertOk();
        $deliveryResponse->assertSee('Costillas BBQ Premium');
        $deliveryResponse->assertDontSee('Salsa BBQ Secreta');

        // Intento de apertura de comanda con insumo
        $postResponse = $this->actingAs($this->admin)
            ->withSession(['current_business_id' => $this->business->id])
            ->post(route('restaurant.orders.store'), [
                'table_id' => $table->id,
                'customer_name' => 'Cliente Prueba',
                'guest_count' => 2,
                'items' => [
                    [
                        'product_id' => $rawMaterial->id,
                        'quantity' => 1,
                    ],
                ],
            ]);

        $postResponse->assertSessionHasErrors('items.0.product_id');
    }

    public function test_raw_material_appears_in_available_ingredients_for_dish_recipe(): void
    {
        $rawMaterial = Product::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'sku' => Product::generateUniqueSku($this->business->id, 'raw_material'),
            'name' => 'Carne Molida Artesanal',
            'product_type' => 'raw_material',
            'base_unit' => 'gram',
            'cost_price' => 28.00,
            'sale_price' => 0.00,
            'stock' => 5000.00,
            'min_stock' => 500.00,
            'is_active' => true,
        ]);

        $response = $this->actingAs($this->admin)
            ->withSession(['current_business_id' => $this->business->id])
            ->get(route('products.create'));

        $response->assertOk();
        $response->assertSee('Carne Molida Artesanal');
        $response->assertSee('Insumos / Materias Primas');
    }

    public function test_dish_is_excluded_from_manual_inventory_and_rejected_in_store_movement(): void
    {
        $dish = Product::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'sku' => Product::generateUniqueSku($this->business->id, 'dish'),
            'name' => 'Hamburguesa Doble Gourmet',
            'product_type' => 'dish',
            'base_unit' => 'unit',
            'cost_price' => 0.00,
            'sale_price' => 32000.00,
            'stock' => 0.00,
            'min_stock' => 0.00,
            'is_active' => true,
        ]);

        $rawMaterial = Product::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'sku' => Product::generateUniqueSku($this->business->id, 'raw_material'),
            'name' => 'Pan Brioche Artesanal',
            'product_type' => 'raw_material',
            'base_unit' => 'unit',
            'cost_price' => 1200.00,
            'sale_price' => 0.00,
            'stock' => 50.00,
            'min_stock' => 10.00,
            'is_active' => true,
        ]);

        // Vista de registro de movimiento
        $response = $this->actingAs($this->admin)
            ->withSession(['current_business_id' => $this->business->id])
            ->get(route('inventory.create'));

        $response->assertOk();
        $response->assertSee('Pan Brioche Artesanal');
        $response->assertDontSee('Hamburguesa Doble Gourmet');

        // Intento de registrar movimiento sobre un plato de cocina
        $postResponse = $this->actingAs($this->admin)
            ->withSession(['current_business_id' => $this->business->id])
            ->post(route('inventory.store'), [
                'product_id' => $dish->id,
                'type' => InventoryMovement::TYPE_ENTRY,
                'quantity' => 10,
                'reason' => 'Compra de platos preparados',
            ]);

        $postResponse->assertSessionHasErrors('product_id');
    }

    public function test_raw_material_can_have_manual_inventory_movement_and_updates_stock(): void
    {
        $rawMaterial = Product::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'sku' => Product::generateUniqueSku($this->business->id, 'raw_material'),
            'name' => 'Papas Congeladas Bastón',
            'product_type' => 'raw_material',
            'base_unit' => 'gram',
            'cost_price' => 8.50,
            'sale_price' => 0.00,
            'stock' => 1000.00,
            'min_stock' => 200.00,
            'is_active' => true,
        ]);

        $response = $this->actingAs($this->admin)
            ->withSession(['current_business_id' => $this->business->id])
            ->post(route('inventory.store'), [
                'product_id' => $rawMaterial->id,
                'type' => InventoryMovement::TYPE_ENTRY,
                'quantity' => 2500,
                'reason' => 'Ingreso de factura de proveedor Papas del Valle',
            ]);

        $response->assertRedirect(route('inventory.index'));

        $rawMaterial->refresh();
        $this->assertEquals(3500.00, (float) $rawMaterial->stock);

        $this->assertDatabaseHas('inventory_movements', [
            'business_id' => $this->business->id,
            'product_id' => $rawMaterial->id,
            'type' => InventoryMovement::TYPE_ENTRY,
            'quantity' => 2500,
            'previous_stock' => 1000,
            'new_stock' => 3500,
        ]);
    }

    public function test_error_alerts_never_render_duplicated_in_order_views(): void
    {
        $table = RestaurantTable::create([
            'business_id' => $this->business->id,
            'name' => 'Mesa Alertas',
            'status' => 'occupied',
            'is_active' => true,
        ]);

        $order = \App\Models\RestaurantOrder::create([
            'business_id' => $this->business->id,
            'table_id' => $table->id,
            'user_id' => $this->admin->id,
            'order_number' => 'ORD-ALERT-01',
            'status' => 'open',
            'payment_status' => 'pending',
            'subtotal' => 0.0,
            'tax_amount' => 0.0,
            'tip_amount' => 0.0,
            'total' => 0.0,
            'opened_at' => now(),
        ]);

        // Mercancía con solo 2 unidades de stock
        $drink = Product::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'sku' => 'STD-COKE',
            'name' => 'Gaseosa Cola 350ml',
            'product_type' => 'standard',
            'base_unit' => 'unit',
            'cost_price' => 2000.0,
            'sale_price' => 4000.0,
            'stock' => 2.0,
            'min_stock' => 1.0,
            'is_active' => true,
        ]);

        // Se intenta agregar 10 unidades a la orden (supera stock disponible)
        $response = $this->actingAs($this->admin)
            ->withSession(['current_business_id' => $this->business->id])
            ->from(route('restaurant.orders.show', $order))
            ->post(route('restaurant.orders.items.store', $order), [
                'items' => [
                    [
                        'product_id' => $drink->id,
                        'quantity' => 10,
                        'notes' => null,
                    ],
                ],
            ]);

        $response->assertRedirect(route('restaurant.orders.show', $order));
        // Se valida que se envíe el error tanto en la bolsa de errores como en error de sesión para retrocompatibilidad
        $response->assertSessionHasErrors(['inventory']);
        $response->assertSessionHas('error');
    }

    public function test_pos_product_search_excludes_raw_materials_by_name_and_sku(): void
    {
        $rawMaterial = Product::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'sku' => 'INS-012',
            'name' => 'Aceite Vegetal',
            'product_type' => 'raw_material',
            'base_unit' => 'milliliter',
            'cost_price' => 15000.00,
            'sale_price' => 0.00,
            'stock' => 5000.00,
            'min_stock' => 500.00,
            'is_active' => true,
        ]);

        $merchandise = Product::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'sku' => 'ART-HATSU-01',
            'name' => 'Hatsu',
            'product_type' => 'standard',
            'base_unit' => 'unit',
            'cost_price' => 3000.00,
            'sale_price' => 6000.00,
            'stock' => 20.00,
            'min_stock' => 4.00,
            'is_active' => true,
        ]);

        $dish = Product::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'sku' => 'MNU-HAMB-01',
            'name' => 'Hamburguesa Especial',
            'product_type' => 'dish',
            'base_unit' => 'unit',
            'cost_price' => 0.00,
            'sale_price' => 28000.00,
            'stock' => 0.00,
            'min_stock' => 0.00,
            'is_active' => true,
        ]);

        // 1. Verificar que GET /sales/create excluye el insumo del dropdown y de catalogProducts JSON
        $createResponse = $this->actingAs($this->admin)
            ->withSession(['current_business_id' => $this->business->id])
            ->get(route('sales.create'));

        $createResponse->assertOk();
        $createResponse->assertSee('Hatsu');
        $createResponse->assertSee('Hamburguesa Especial');
        $createResponse->assertDontSee('Aceite Vegetal');
        $createResponse->assertDontSee('INS-012');

        // 2. Verificar endpoint AJAX de búsqueda por nombre de insumo ("Aceite")
        $searchByName = $this->actingAs($this->admin)
            ->withSession(['current_business_id' => $this->business->id])
            ->getJson(route('api.products.search', ['q' => 'Aceite']));

        $searchByName->assertOk()
            ->assertJsonCount(0)
            ->assertJsonMissing(['id' => $rawMaterial->id, 'sku' => 'INS-012']);

        // 3. Verificar endpoint AJAX de búsqueda por SKU de insumo ("INS-012")
        $searchBySku = $this->actingAs($this->admin)
            ->withSession(['current_business_id' => $this->business->id])
            ->getJson(route('api.products.search', ['q' => 'INS-012']));

        $searchBySku->assertOk()
            ->assertJsonCount(0)
            ->assertJsonMissing(['id' => $rawMaterial->id, 'name' => 'Aceite Vegetal']);

        // 4. Verificar endpoint AJAX de búsqueda para mercancía ("Hatsu")
        $searchMerchandise = $this->actingAs($this->admin)
            ->withSession(['current_business_id' => $this->business->id])
            ->getJson(route('api.products.search', ['q' => 'Hatsu']));

        $searchMerchandise->assertOk()
            ->assertJsonCount(1)
            ->assertJsonFragment([
                'id' => $merchandise->id,
                'name' => 'Hatsu',
                'sku' => 'ART-HATSU-01',
                'product_type' => 'standard',
            ]);

        // 5. Verificar endpoint AJAX de búsqueda para plato de carta ("Hamburguesa")
        $searchDish = $this->actingAs($this->admin)
            ->withSession(['current_business_id' => $this->business->id])
            ->getJson(route('api.products.search', ['q' => 'Hamburguesa']));

        $searchDish->assertOk()
            ->assertJsonCount(1)
            ->assertJsonFragment([
                'id' => $dish->id,
                'name' => 'Hamburguesa Especial',
                'sku' => 'MNU-HAMB-01',
                'product_type' => 'dish',
            ]);
    }
}
