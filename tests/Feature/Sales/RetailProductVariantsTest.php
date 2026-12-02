<?php

namespace Tests\Feature\Sales;

use App\AI\Tools\InventoryAiTools;
use App\AI\Tools\ProductAiTools;
use App\Models\Business;
use App\Models\Category;
use App\Models\Customer;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Purchase;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SaleDetail;
use App\Models\SaleReturn;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Inventory\InventoryIntelligenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RetailProductVariantsTest extends TestCase
{
    use RefreshDatabase;

    protected Role $adminRole;

    protected Role $employeeRole;

    protected Business $retailBusiness;

    protected Business $restaurantBusiness;

    protected User $retailAdmin;

    protected User $retailCashier;

    protected User $restaurantAdmin;

    protected Category $retailCategory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adminRole = Role::firstOrCreate(['slug' => Role::ROLE_ADMIN], ['name' => 'Administrador']);
        $this->employeeRole = Role::firstOrCreate(['slug' => Role::ROLE_EMPLOYEE], ['name' => 'Empleado']);

        $this->retailBusiness = Business::create([
            'name' => 'Moda Urbana Cali',
            'nit' => '901222333-4',
            'business_type' => 'retail',
            'tax_enabled' => true,
            'default_tax_rate' => 19.00,
            'tax_included' => true,
            'is_active' => true,
        ]);

        $this->restaurantBusiness = Business::create([
            'name' => 'Brasa y Sabor Cali',
            'nit' => '901999888-5',
            'business_type' => 'restaurant',
            'is_active' => true,
        ]);

        $this->retailAdmin = User::factory()->create(['name' => 'Admin Retail Variantes']);
        $this->retailBusiness->users()->attach($this->retailAdmin->id, ['role_id' => $this->adminRole->id, 'is_active' => true]);

        $this->retailCashier = User::factory()->create(['name' => 'Cajero Retail Variantes']);
        $this->retailBusiness->users()->attach($this->retailCashier->id, ['role_id' => $this->employeeRole->id, 'is_active' => true]);

        $this->restaurantAdmin = User::factory()->create(['name' => 'Admin Restaurante Variantes']);
        $this->restaurantBusiness->users()->attach($this->restaurantAdmin->id, ['role_id' => $this->adminRole->id, 'is_active' => true]);

        $this->retailCategory = Category::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Camisetas',
            'is_active' => true,
        ]);
    }

    public function test_catalog_variant_creation_auto_skus_cross_uniqueness_and_destruction_guards(): void
    {
        // Producto simple existente para validar unicidad cruzada products <-> product_variants
        $simple = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'category_id' => $this->retailCategory->id,
            'name' => 'Media Deportiva',
            'sku' => 'MED-001',
            'cost_price' => 4000,
            'sale_price' => 10000,
            'stock' => 20,
            'min_stock' => 5,
            'has_variants' => false,
            'is_active' => true,
        ]);

        // Rechazar SKU de variante igual al SKU de otro producto
        $collisionResp = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('products.store'), [
                'name' => 'Camisa Polo Classic',
                'sku' => 'POLO-01',
                'category_id' => $this->retailCategory->id,
                'cost_price' => '35000',
                'sale_price' => '79000',
                'has_variants' => '1',
                'is_active' => '1',
                'variants' => [
                    ['size_label' => 'S', 'sku' => 'MED-001', 'stock' => 5, 'min_stock' => 2, 'is_active' => '1'],
                ],
            ]);
        $collisionResp->assertSessionHasErrors(['variants.0.sku']);

        // Crear producto con múltiples tallas (SKU manual + autogenerado)
        $createResp = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('products.store'), [
                'name' => 'Camisa Polo Classic',
                'sku' => 'POLO-01',
                'category_id' => $this->retailCategory->id,
                'cost_price' => '35000',
                'sale_price' => '79000',
                'wholesale_price' => '65000',
                'wholesale_min_qty' => 4,
                'has_variants' => '1',
                'is_active' => '1',
                'variants' => [
                    ['size_label' => 'S', 'sku' => 'POLO-S-CUSTOM', 'stock' => 10, 'min_stock' => 2, 'is_active' => '1'],
                    ['size_label' => 'M', 'sku' => '', 'stock' => 6, 'min_stock' => 2, 'is_active' => '1'],
                    ['size_label' => 'L', 'sku' => '', 'stock' => 0, 'min_stock' => 2, 'is_active' => '1'],
                ],
            ]);
        $createResp->assertRedirect(route('products.index'));

        $product = Product::where('business_id', $this->retailBusiness->id)->where('sku', 'POLO-01')->firstOrFail();
        $this->assertTrue((bool) $product->has_variants);
        $this->assertEquals(16.0, (float) $product->stock); // 10 + 6 + 0

        $variants = $product->variants()->orderBy('sort_order')->get()->keyBy('size_label');
        $this->assertCount(3, $variants);
        $this->assertSame('POLO-S-CUSTOM', $variants['S']->sku);
        $this->assertSame('POLO-01', $variants['M']->sku);
        $this->assertSame('POLO-01', $variants['L']->sku);

        // Registrar movimiento manual en Kardex sobre talla S para crear historial
        $invResp = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('inventory.store'), [
                'product_id' => $product->id,
                'product_variant_id' => $variants['S']->id,
                'type' => InventoryMovement::TYPE_ENTRY,
                'quantity' => 5,
                'reason' => 'Reposición inicial talla S',
            ]);
        $invResp->assertRedirect(route('inventory.index'));

        $variants['S']->refresh();
        $product->refresh();
        $this->assertEquals(15.0, (float) $variants['S']->stock);
        $this->assertEquals(21.0, (float) $product->stock); // 15 + 6 + 0

        // Intentar desactivar has_variants teniendo historial debe ser bloqueado
        $disableResp = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->put(route('products.update', $product), [
                'name' => $product->name,
                'sku' => $product->sku,
                'category_id' => $this->retailCategory->id,
                'cost_price' => '35000',
                'sale_price' => '79000',
                'stock' => 21,
                'min_stock' => 2,
                'has_variants' => '0',
                'is_active' => '1',
            ]);
        $disableResp->assertSessionHasErrors(['has_variants']);

        // Rechazar movimiento de inventario sin product_variant_id o con variante ajena
        $missingVarResp = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('inventory.store'), [
                'product_id' => $product->id,
                'type' => InventoryMovement::TYPE_ENTRY,
                'quantity' => 1,
                'reason' => 'Falta talla',
            ]);
        $missingVarResp->assertSessionHasErrors(['product_variant_id']);

        $simpleVarResp = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('inventory.store'), [
                'product_id' => $simple->id,
                'product_variant_id' => $variants['S']->id,
                'type' => InventoryMovement::TYPE_ENTRY,
                'quantity' => 1,
                'reason' => 'Simple con talla ajena',
            ]);
        $simpleVarResp->assertSessionHasErrors(['product_variant_id']);

        // Eliminar producto con historial lo desactiva (y desactiva variantes) en lugar de borrarlo
        $delResp = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->delete(route('products.destroy', $product));
        $delResp->assertRedirect(route('products.index'));

        $product->refresh();
        $this->assertFalse((bool) $product->is_active);
        $this->assertSame(0, $product->variants()->where('is_active', true)->count());
    }

    public function test_pos_barcode_search_multi_size_sale_price_tampering_and_cancellation(): void
    {
        $product = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'category_id' => $this->retailCategory->id,
            'name' => 'Chaqueta Bomber',
            'sku' => 'CHQ-10',
            'cost_price' => 80000,
            'sale_price' => 150000,
            'wholesale_price' => 125000,
            'wholesale_min_qty' => 3,
            'tax_rate' => 19,
            'stock' => 10,
            'min_stock' => 2,
            'has_variants' => true,
            'is_active' => true,
        ]);

        $varS = ProductVariant::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'product_id' => $product->id,
            'size_label' => 'S',
            'sku' => 'CHQ-10-S',
            'stock' => 6,
            'min_stock' => 2,
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $varM = ProductVariant::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'product_id' => $product->id,
            'size_label' => 'M',
            'sku' => 'CHQ-10-M',
            'stock' => 4,
            'min_stock' => 2,
            'sort_order' => 2,
            'is_active' => true,
        ]);

        // 1. Buscar por SKU de talla retorna matched_variant_id exacto
        $searchResp = $this->actingAs($this->retailCashier)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->getJson(route('api.products.search', ['q' => 'CHQ-10-M']));

        $searchResp->assertOk()
            ->assertJsonPath('0.id', $product->id)
            ->assertJsonPath('0.matched_variant_id', $varM->id)
            ->assertJsonPath('0.matched_variant_label', 'M')
            ->assertJsonPath('0.matched_variant_sku', 'CHQ-10-M');

        // 2. Venta multi-talla en misma factura e intento de tampering de precio unitario
        $saleResp = $this->actingAs($this->retailCashier)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('sales.store'), [
                'sale_date' => now()->toDateTimeString(),
                'is_credit' => false,
                'discount_percentage' => 0,
                'items' => [
                    [
                        'product_id' => $product->id,
                        'product_variant_id' => $varS->id,
                        'quantity' => 2,
                        'price_type' => 'retail',
                        'unit_price' => 1000, // intento de manipulación: ignorado
                    ],
                    [
                        'product_id' => $product->id,
                        'product_variant_id' => $varM->id,
                        'quantity' => 1,
                        'price_type' => 'wholesale',
                        'unit_price' => 500, // intento de manipulación: ignorado
                    ],
                ],
                'payments' => [
                    ['method' => 'cash', 'amount' => 425000, 'cash_received' => 430000], // (2 * 150000) + (1 * 125000)
                ],
            ]);

        $sale = Sale::latest('id')->with(['details'])->firstOrFail();
        $saleResp->assertRedirect(route('sales.show', $sale));
        $this->assertEquals(425000.0, (float) $sale->total);
        $this->assertCount(2, $sale->details);

        $detailS = $sale->details->firstWhere('product_variant_id', $varS->id);
        $detailM = $sale->details->firstWhere('product_variant_id', $varM->id);
        $this->assertSame('S', $detailS->variant_label);
        $this->assertSame('CHQ-10-S', $detailS->product_sku);
        $this->assertEquals(150000.0, (float) $detailS->unit_price);
        $this->assertSame('M', $detailM->variant_label);
        $this->assertSame('CHQ-10-M', $detailM->product_sku);
        $this->assertEquals(125000.0, (float) $detailM->unit_price);

        $varS->refresh();
        $varM->refresh();
        $product->refresh();
        $this->assertEquals(4.0, (float) $varS->stock); // 6 - 2
        $this->assertEquals(3.0, (float) $varM->stock); // 4 - 1
        $this->assertEquals(7.0, (float) $product->stock);

        // Verificar renderizado de tallas y SKU de variante en factura y tirilla
        $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('sales.print.invoice', $sale))
            ->assertOk()
            ->assertSee('Talla: S')
            ->assertSee('Talla: M')
            ->assertSee('CHQ-10-S')
            ->assertSee('CHQ-10-M');

        $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('sales.print.receipt', $sale))
            ->assertOk()
            ->assertSee('(Talla: S)')
            ->assertSee('(Talla: M)');

        // 3. Venta con exceso de stock en talla M revierte toda la transacción sin descontar S
        $failSale = $this->actingAs($this->retailCashier)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('sales.store'), [
                'sale_date' => now()->toDateTimeString(),
                'is_credit' => false,
                'discount_percentage' => 0,
                'items' => [
                    ['product_id' => $product->id, 'product_variant_id' => $varS->id, 'quantity' => 1, 'price_type' => 'retail'],
                    ['product_id' => $product->id, 'product_variant_id' => $varM->id, 'quantity' => 10, 'price_type' => 'retail'],
                ],
                'payments' => [
                    ['method' => 'cash', 'amount' => 1650000],
                ],
            ]);
        $failSale->assertSessionHasErrors('inventory');
        $varS->refresh();
        $varM->refresh();
        $this->assertEquals(4.0, (float) $varS->stock);
        $this->assertEquals(3.0, (float) $varM->stock);

        // 4. Anular venta restaura stock a cada talla exacta
        $cancelResp = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->delete(route('sales.destroy', $sale));
        $cancelResp->assertRedirect(route('sales.index'));

        $varS->refresh();
        $varM->refresh();
        $product->refresh();
        $this->assertEquals(6.0, (float) $varS->stock);
        $this->assertEquals(4.0, (float) $varM->stock);
        $this->assertEquals(10.0, (float) $product->stock);
    }

    public function test_quotation_conversion_and_size_for_size_exchange_workflow(): void
    {
        $customer = Customer::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Carlos Pineda',
            'document' => '1144099888',
            'phone' => '3001112233',
            'is_active' => true,
        ]);

        $product = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'category_id' => $this->retailCategory->id,
            'name' => 'Jean Slim Fit',
            'sku' => 'JEAN-09',
            'cost_price' => 55000,
            'sale_price' => 119000,
            'tax_rate' => 19,
            'stock' => 5,
            'min_stock' => 2,
            'has_variants' => true,
            'is_active' => true,
        ]);

        $size30 = ProductVariant::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'product_id' => $product->id,
            'size_label' => '30',
            'sku' => 'JEAN-09-30',
            'stock' => 0,
            'min_stock' => 2,
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $size32 = ProductVariant::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'product_id' => $product->id,
            'size_label' => '32',
            'sku' => 'JEAN-09-32',
            'stock' => 5,
            'min_stock' => 2,
            'sort_order' => 2,
            'is_active' => true,
        ]);

        // 1. Cotización permite incluir talla con stock 0 sin descontar inventario
        $quoteResp = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('quotations.store'), [
                'customer_id' => $customer->id,
                'valid_until' => now()->addDays(10)->toDateString(),
                'discount_percentage' => 0,
                'items' => [
                    [
                        'product_id' => $product->id,
                        'product_variant_id' => $size30->id,
                        'quantity' => 2,
                        'price_type' => 'retail',
                    ],
                ],
            ]);

        $quote = Quotation::latest('id')->firstOrFail();
        $quoteResp->assertRedirect(route('quotations.show', $quote));
        $qItem = $quote->items()->firstOrFail();
        $this->assertSame($size30->id, $qItem->product_variant_id);
        $this->assertSame('30', $qItem->variant_label);
        $this->assertSame('JEAN-09-30', $qItem->product_sku);

        // Conversión falla si talla 30 aún está en stock 0
        $failConvert = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('quotations.convert', $quote), [
                'payment_method' => 'cash',
                'cash_received' => 238000,
                'payments' => [['method' => 'cash', 'amount' => 238000, 'cash_received' => 238000]],
            ]);
        $failConvert->assertSessionHas('error');
        $quote->refresh();
        $this->assertSame('pending', $quote->status);

        // Reponer stock talla 30 y convertir a venta
        $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('inventory.store'), [
                'product_id' => $product->id,
                'product_variant_id' => $size30->id,
                'type' => InventoryMovement::TYPE_ENTRY,
                'quantity' => 4,
                'reason' => 'Entrada para cotización',
            ]);

        $convertOk = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('quotations.convert', $quote), [
                'payments' => [['method' => 'cash', 'amount' => 238000, 'cash_received' => 238000]],
            ]);
        $quote->refresh();
        $this->assertSame('converted', $quote->status);
        $convertedSale = Sale::findOrFail($quote->converted_sale_id);
        $convertOk->assertRedirect(route('sales.show', $convertedSale));

        $size30->refresh();
        $product->refresh();
        $this->assertEquals(2.0, (float) $size30->stock); // 4 - 2
        $this->assertEquals(7.0, (float) $product->stock); // 2 + 5

        // 2. Cambio de talla: devuelve 1 de talla 30 y se lleva 1 de talla 32
        $soldDetail = SaleDetail::where('sale_id', $convertedSale->id)->firstOrFail();
        $exchangeResp = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->postJson(route('sales.returns.store', $convertedSale), [
                'type' => 'exchange',
                'reason' => 'Cambio de talla 30 por talla 32',
                'items' => [
                    [
                        'sale_detail_id' => $soldDetail->id,
                        'quantity' => 1,
                        'restock_inventory' => true,
                    ],
                ],
                'exchange_items' => [
                    [
                        'product_id' => $product->id,
                        'product_variant_id' => $size32->id,
                        'quantity' => 1,
                        'price_type' => 'retail',
                    ],
                ],
            ]);

        $exchangeResp->assertCreated();
        $saleReturn = SaleReturn::latest('id')->with(['items', 'exchangeItems'])->firstOrFail();
        $this->assertSame($size30->id, $saleReturn->items->first()->product_variant_id);
        $this->assertSame('30', $saleReturn->items->first()->variant_label);
        $this->assertSame($size32->id, $saleReturn->exchangeItems->first()->product_variant_id);
        $this->assertSame('32', $saleReturn->exchangeItems->first()->variant_label);

        $size30->refresh();
        $size32->refresh();
        $product->refresh();
        $this->assertEquals(3.0, (float) $size30->stock); // 2 + 1
        $this->assertEquals(4.0, (float) $size32->stock); // 5 - 1
        $this->assertEquals(7.0, (float) $product->stock);

        $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('sale-returns.print-receipt', $saleReturn))
            ->assertOk()
            ->assertSee('(Talla: 30)')
            ->assertSee('(Talla: 32)');
    }

    public function test_supplier_purchase_multi_variant_grouped_cancellation_labels_alerts_ai_and_restaurant_isolation(): void
    {
        $supplier = Supplier::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Textiles del Valle SAS',
            'identification_number' => '900333111-9',
            'is_active' => true,
        ]);

        $product = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'category_id' => $this->retailCategory->id,
            'name' => 'Buzo Hoodie',
            'sku' => 'BUZ-01',
            'cost_price' => 40000,
            'sale_price' => 95000,
            'tax_rate' => 0,
            'stock' => 4,
            'min_stock' => 2,
            'has_variants' => true,
            'is_active' => true,
        ]);

        $varM = ProductVariant::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'product_id' => $product->id,
            'size_label' => 'M',
            'sku' => 'BUZ-01-M',
            'stock' => 4,
            'min_stock' => 3,
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $varXL = ProductVariant::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'product_id' => $product->id,
            'size_label' => 'XL',
            'sku' => 'BUZ-01-XL',
            'stock' => 0, // agotada antes de la compra
            'min_stock' => 2,
            'sort_order' => 2,
            'is_active' => true,
        ]);

        // Verificar alertas por talla y herramientas IA ANTES de la compra
        $intel = app(InventoryIntelligenceService::class)->getInventoryAnalysis($this->retailBusiness->id);
        $this->assertSame(1, $intel['out_of_stock_count']); // talla XL en 0
        $aiOut = app(InventoryAiTools::class)->outOfStock($this->retailBusiness->id);
        $this->assertSame(1, $aiOut->meta['count']);
        $this->assertSame('BUZ-01-XL', $aiOut->data[0]['sku']);

        // Dashboard también reporta la talla XL agotada
        $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('low_stock_count', 1)
            ->assertViewHas('out_of_stock_count', 1)
            ->assertSee('Buzo Hoodie — Talla: XL');

        // 1. Compra con múltiples tallas del mismo producto padre (incluyendo talla XL con stock 0)
        // Inicial: 4 @ 40.000 = 160.000. Compra M (6 @ 50.000 = 300.000) + XL (10 @ 50.000 = 500.000)
        // Nuevo total = 20 unids; CPP = (160k + 800k) / 20 = 48.000
        $totalExpected = (6 * 50000) + (10 * 50000);
        $purchaseResp = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->postJson(route('purchases.store'), [
                'supplier_id' => $supplier->id,
                'supplier_invoice_number' => 'FV-9001',
                'purchase_date' => now()->toDateString(),
                'is_credit' => false,
                'cost_update_mode' => 'weighted_average',
                'items' => [
                    [
                        'product_id' => $product->id,
                        'product_variant_id' => $varM->id,
                        'quantity' => 6,
                        'unit_cost' => 50000,
                        'tax_rate' => 0,
                    ],
                    [
                        'product_id' => $product->id,
                        'product_variant_id' => $varXL->id,
                        'quantity' => 10,
                        'unit_cost' => 50000,
                        'tax_rate' => 0,
                    ],
                ],
                'payments' => [
                    ['method' => 'transfer', 'amount' => $totalExpected, 'reference' => 'TR-9001'],
                ],
            ]);

        $purchaseResp->assertCreated();
        $purchase = Purchase::latest('id')->with(['items', 'payments'])->firstOrFail();
        $this->assertCount(2, $purchase->items);

        $varM->refresh();
        $varXL->refresh();
        $product->refresh();
        $this->assertEquals(10.0, (float) $varM->stock);
        $this->assertEquals(10.0, (float) $varXL->stock);
        $this->assertEquals(20.0, (float) $product->stock);
        $this->assertEquals(48000.0, (float) $product->cost_price);

        // AI Product list expone tallas y SKUs
        $aiList = app(ProductAiTools::class)->list($this->retailBusiness->id, ['search' => 'BUZ-01-XL']);
        $this->assertSame(1, $aiList->meta['count']);
        $this->assertArrayHasKey('sizes', $aiList->data[0]);
        $this->assertStringContainsString('XL (BUZ-01-XL)', $aiList->data[0]['sizes']);

        // 2. Etiquetas de código de barras por lote e individual por talla
        $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('products.labels.single', [$product, 'variant_id' => $varXL->id]))
            ->assertOk()
            ->assertSee('Talla: XL')
            ->assertSee('BUZ-01-XL');

        $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('products.labels.print'), [
                'layout' => 'thermal_50x25',
                'items' => [
                    ['product_id' => $product->id, 'variant_id' => $varM->id, 'copies' => 1],
                    ['product_id' => $product->id, 'variant_id' => $varXL->id, 'copies' => 2],
                ],
            ])
            ->assertOk()
            ->assertSee('BUZ-01-M')
            ->assertSee('BUZ-01-XL');

        // 3. Anular pago + anular compra revierte ambas tallas y restaura exactamente costo anterior 40.000
        $payment = $purchase->payments->firstOrFail();
        $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->delete(route('purchases.payments.destroy', [$purchase, $payment]))
            ->assertRedirect();

        $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->delete(route('purchases.destroy', $purchase))
            ->assertRedirect(route('purchases.show', $purchase));

        $purchase->refresh();
        $varM->refresh();
        $varXL->refresh();
        $product->refresh();
        $this->assertSame('cancelled', $purchase->status);
        $this->assertEquals(4.0, (float) $varM->stock);
        $this->assertEquals(0.0, (float) $varXL->stock);
        $this->assertEquals(4.0, (float) $product->stock);
        $this->assertEquals(40000.0, (float) $product->cost_price);
    }

    public function test_restaurant_isolation_forces_has_variants_false_and_hides_variant_ui(): void
    {
        $restCat = Category::withoutGlobalScopes()->create([
            'business_id' => $this->restaurantBusiness->id,
            'name' => 'Platos Fuertes',
            'is_active' => true,
        ]);

        $restResp = $this->actingAs($this->restaurantAdmin)
            ->withSession(['current_business_id' => $this->restaurantBusiness->id])
            ->post(route('products.store'), [
                'name' => 'Bandeja Paisa',
                'product_type' => 'standard',
                'cost_price' => '18000',
                'sale_price' => '36000',
                'stock' => '25',
                'min_stock' => '5',
                'category_id' => $restCat->id,
                'has_variants' => '1', // intento desde restaurante debe quedar forzado en false
                'is_active' => '1',
                'variants' => [
                    ['size_label' => 'Grande', 'sku' => 'BP-G', 'stock' => 25, 'min_stock' => 5],
                ],
            ]);
        $restResp->assertRedirect(route('products.index'));

        $dish = Product::where('business_id', $this->restaurantBusiness->id)->where('name', 'Bandeja Paisa')->firstOrFail();
        $this->assertFalse((bool) $dish->has_variants);
        $this->assertSame(0, $dish->variants()->count());

        // La vista de creación de producto en Restaurante no renderiza el constructor de tallas
        $this->actingAs($this->restaurantAdmin)
            ->withSession(['current_business_id' => $this->restaurantBusiness->id])
            ->get(route('products.create'))
            ->assertOk()
            ->assertDontSee('Este producto maneja tallas o variantes');
    }

    public function test_retail_pos_view_renders_clean_corporate_variant_picker_modal(): void
    {
        $response = $this->actingAs($this->retailCashier)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('sales.create'));

        $response->assertOk()
            ->assertSee('id="retailVariantPickerModal"', false)
            ->assertSee('modal-header bg-white border-bottom px-4 py-3', false)
            ->assertSee('bi bi-rulers text-primary me-2', false)
            ->assertSee('modal-footer border-top bg-light px-4 py-3 d-flex justify-content-between align-items-center', false)
            ->assertSee('window.openVariantPickerModal', false)
            ->assertDontSee('style="background-color: #1B2A49; color: #FFFFFF;"', false)
            ->assertDontSee('style="color: #E8A317;"', false);
    }

    public function test_retail_product_create_and_edit_render_clean_variant_builder_ui_and_copy(): void
    {
        $createResponse = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('products.create'));

        $createResponse->assertOk()
            ->assertDontSee('{SKU_PADRE}-{TALLA}', false)
            ->assertDontSee('btn-outline-secondary bg-white', false)
            ->assertDontSee('btn-outline-primary bg-white', false)
            ->assertDontSee('style="color: #E8A317;"', false)
            ->assertSee('Por defecto todas las tallas comparten el mismo código SKU del producto (ideal para control de referencias y DIAN). Solo escribe en esta columna si deseas asignar un código diferente a una talla específica.', false)
            ->assertSee("return parentRaw || 'Mismo del producto';", false)
            ->assertSee('bi bi-rulers text-primary me-1', false)
            ->assertSee('variant-preset-btn variant-preset-pill', false)
            ->assertSee('variant-custom-btn', false)
            ->assertSee('id="btnAddCustomVariantRow"', false)
            ->assertSee('id="variantPresetNotice"', false)
            ->assertSee('const persistedRows = variantRows.filter(r => Boolean(r.id));', false)
            ->assertSee('lastInput.scrollIntoView', false);

        $product = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'category_id' => $this->retailCategory->id,
            'name' => 'Buzo Urban Fit',
            'sku' => 'BUZ-UF',
            'cost_price' => 30000,
            'sale_price' => 65000,
            'stock' => 4,
            'min_stock' => 2,
            'has_variants' => true,
            'is_active' => true,
        ]);

        ProductVariant::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'product_id' => $product->id,
            'size_label' => 'M',
            'sku' => 'BUZ-UF',
            'stock' => 4,
            'min_stock' => 2,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $editResponse = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('products.edit', $product));

        $editResponse->assertOk()
            ->assertDontSee('{SKU_PADRE}-{TALLA}', false)
            ->assertSee('Por defecto todas las tallas comparten el mismo código SKU del producto (ideal para control de referencias y DIAN). Solo escribe en esta columna si deseas asignar un código diferente a una talla específica.', false)
            ->assertSee('variant-preset-btn variant-preset-pill', false)
            ->assertSee('variant-custom-btn', false);
    }

    public function test_manual_product_create_and_edit_allow_shared_sku_across_sizes_and_block_collision_with_other_products(): void
    {
        // 1. Crear producto manual con SKU CAM-O001 y tallas S, M, L con SKU vacío => todas heredan CAM-O001
        $createResp = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('products.store'), [
                'name' => 'Camiseta Oversize Manual',
                'sku' => 'CAM-O001',
                'category_id' => $this->retailCategory->id,
                'cost_price' => '25000',
                'sale_price' => '60000',
                'has_variants' => '1',
                'is_active' => '1',
                'variants' => [
                    ['size_label' => 'S', 'sku' => '', 'stock' => 5, 'min_stock' => 2, 'is_active' => '1'],
                    ['size_label' => 'M', 'sku' => '', 'stock' => 7, 'min_stock' => 2, 'is_active' => '1'],
                    ['size_label' => 'L', 'sku' => '', 'stock' => 4, 'min_stock' => 2, 'is_active' => '1'],
                ],
            ]);
        $createResp->assertRedirect(route('products.index'));

        $camiseta = Product::where('business_id', $this->retailBusiness->id)
            ->where('sku', 'CAM-O001')
            ->firstOrFail();
        $this->assertEquals(16.0, (float) $camiseta->stock);
        foreach ($camiseta->variants()->orderBy('sort_order')->get() as $variant) {
            $this->assertSame('CAM-O001', $variant->sku);
        }

        // 2. Producto creado previamente con prefijo legado ART-002 y variante ART-002-M unificado en edit a UNI-O002
        $legacyProd = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'category_id' => $this->retailCategory->id,
            'name' => 'Saco Tejido',
            'sku' => 'ART-002',
            'cost_price' => 40000,
            'sale_price' => 92000,
            'stock' => 6,
            'min_stock' => 0,
            'has_variants' => true,
            'is_active' => true,
        ]);
        $legVarS = ProductVariant::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'product_id' => $legacyProd->id,
            'size_label' => 'S',
            'sku' => 'ART-002',
            'stock' => 3,
            'min_stock' => 1,
            'sort_order' => 0,
            'is_active' => true,
        ]);
        $legVarM = ProductVariant::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'product_id' => $legacyProd->id,
            'size_label' => 'M',
            'sku' => 'ART-002-M',
            'stock' => 3,
            'min_stock' => 1,
            'sort_order' => 1,
            'is_active' => true,
        ]);

        // Cambia padre de ART-002 -> UNI-O002; S tenía ART-002 (se sincroniza automáticamente) y M se unifica explícitamente a UNI-O002
        $unifyResp = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->put(route('products.update', $legacyProd), [
                'name' => 'Saco Tejido',
                'sku' => 'UNI-O002',
                'category_id' => $this->retailCategory->id,
                'cost_price' => '40000',
                'sale_price' => '92000',
                'has_variants' => '1',
                'is_active' => '1',
                'variants' => [
                    ['id' => $legVarS->id, 'size_label' => 'S', 'sku' => 'ART-002', 'stock' => 3, 'min_stock' => 1, 'is_active' => '1'],
                    ['id' => $legVarM->id, 'size_label' => 'M', 'sku' => 'UNI-O002', 'stock' => 3, 'min_stock' => 1, 'is_active' => '1'],
                ],
            ]);
        $unifyResp->assertRedirect(route('products.index'));

        $legacyProd->refresh();
        $legVarS->refresh();
        $legVarM->refresh();
        $this->assertSame('UNI-O002', $legacyProd->sku);
        $this->assertSame('UNI-O002', $legVarS->sku);
        $this->assertSame('UNI-O002', $legVarM->sku);

        // 3. Colisión contra OTRO producto debe rechazarse con 422 / error en sesión (tanto en padre como en variante)
        $parentCollisionResp = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('products.store'), [
                'name' => 'Otro Producto Diferente',
                'sku' => 'CAM-O001',
                'category_id' => $this->retailCategory->id,
                'cost_price' => '10000',
                'sale_price' => '25000',
                'stock' => 5,
                'min_stock' => 1,
                'is_active' => '1',
            ]);
        $parentCollisionResp->assertSessionHasErrors(['sku']);

        $variantCollisionResp = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->put(route('products.update', $legacyProd), [
                'name' => 'Saco Tejido',
                'sku' => 'UNI-O002',
                'category_id' => $this->retailCategory->id,
                'cost_price' => '40000',
                'sale_price' => '92000',
                'has_variants' => '1',
                'is_active' => '1',
                'variants' => [
                    ['id' => $legVarS->id, 'size_label' => 'S', 'sku' => 'CAM-O001', 'stock' => 3, 'min_stock' => 1, 'is_active' => '1'],
                    ['id' => $legVarM->id, 'size_label' => 'M', 'sku' => 'UNI-O002', 'stock' => 3, 'min_stock' => 1, 'is_active' => '1'],
                ],
            ]);
        $variantCollisionResp->assertSessionHasErrors(['variants.0.sku']);
    }

    public function test_barcode_search_opens_variant_picker_for_shared_sku_and_direct_matches_unique_variant_sku(): void
    {
        $oversize = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'category_id' => $this->retailCategory->id,
            'name' => 'Camiseta Oversize',
            'sku' => 'CAM-O001',
            'cost_price' => 25000,
            'sale_price' => 60000,
            'stock' => 20,
            'min_stock' => 0,
            'has_variants' => true,
            'is_active' => true,
        ]);

        $sharedVariants = [];
        foreach (['S', 'M', 'L', 'XXL'] as $idx => $sz) {
            $sharedVariants[$sz] = ProductVariant::withoutGlobalScopes()->create([
                'business_id' => $this->retailBusiness->id,
                'product_id' => $oversize->id,
                'size_label' => $sz,
                'sku' => 'CAM-O001',
                'stock' => 5,
                'min_stock' => 2,
                'sort_order' => $idx,
                'is_active' => true,
            ]);
        }

        $gorra = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'category_id' => $this->retailCategory->id,
            'name' => 'Gorra Edición',
            'sku' => 'GOR-ED',
            'cost_price' => 18000,
            'sale_price' => 42000,
            'stock' => 7,
            'min_stock' => 0,
            'has_variants' => true,
            'is_active' => true,
        ]);

        $uniqueVar = ProductVariant::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'product_id' => $gorra->id,
            'size_label' => 'XL',
            'sku' => 'UNICO-XL',
            'stock' => 7,
            'min_stock' => 2,
            'sort_order' => 0,
            'is_active' => true,
        ]);

        // SKU compartido en POS -> 1 sola entrada padre sin auto-seleccionar talla (matched_variant_id = null)
        $posShared = $this->actingAs($this->retailCashier)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->getJson(route('api.products.search', ['q' => 'CAM-O001']));
        $posShared->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $oversize->id)
            ->assertJsonPath('0.has_variants', true)
            ->assertJsonPath('0.matched_variant_id', null)
            ->assertJsonCount(4, '0.variants');

        // SKU compartido en Compras -> 1 sola entrada padre sin auto-seleccionar talla
        $purchaseShared = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->getJson(route('api.purchases.products.search', ['q' => 'CAM-O001']));
        $purchaseShared->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $oversize->id)
            ->assertJsonPath('0.has_variants', true)
            ->assertJsonPath('0.matched_variant_id', null)
            ->assertJsonCount(4, '0.variants');

        // SKU único de una sola talla en POS y Compras -> matched_variant_id directo
        $posUnique = $this->actingAs($this->retailCashier)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->getJson(route('api.products.search', ['q' => 'UNICO-XL']));
        $posUnique->assertOk()
            ->assertJsonPath('0.id', $gorra->id)
            ->assertJsonPath('0.matched_variant_id', $uniqueVar->id)
            ->assertJsonPath('0.matched_variant_sku', 'UNICO-XL');

        $purchaseUnique = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->getJson(route('api.purchases.products.search', ['q' => 'UNICO-XL']));
        $purchaseUnique->assertOk()
            ->assertJsonPath('0.id', $gorra->id)
            ->assertJsonPath('0.matched_variant_id', $uniqueVar->id)
            ->assertJsonPath('0.matched_variant_sku', 'UNICO-XL');

        // Etiquetas Code 128B con SKU compartido siguen imprimiendo cada talla cleanly
        $labelsResp = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('products.labels.print'), [
                'layout' => 'thermal_50x25',
                'items' => [
                    ['product_id' => $oversize->id, 'variant_id' => $sharedVariants['S']->id, 'copies' => 1],
                    ['product_id' => $oversize->id, 'variant_id' => $sharedVariants['M']->id, 'copies' => 1],
                ],
            ]);
        $labelsResp->assertOk()
            ->assertSee('CAM-O001')
            ->assertSee('Talla: S')
            ->assertSee('Talla: M');
    }

    public function test_shared_sku_product_supports_sale_quotation_conversion_size_exchange_and_purchase_workflows(): void
    {
        $oversize = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'category_id' => $this->retailCategory->id,
            'name' => 'Camiseta Oversize DIAN',
            'sku' => 'CAM-O001',
            'cost_price' => 25000,
            'sale_price' => 60000,
            'tax_rate' => 0,
            'stock' => 10,
            'min_stock' => 0,
            'has_variants' => true,
            'is_active' => true,
        ]);

        $varM = ProductVariant::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'product_id' => $oversize->id,
            'size_label' => 'M',
            'sku' => 'CAM-O001',
            'stock' => 5,
            'min_stock' => 1,
            'sort_order' => 0,
            'is_active' => true,
        ]);

        $varL = ProductVariant::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'product_id' => $oversize->id,
            'size_label' => 'L',
            'sku' => 'CAM-O001',
            'stock' => 5,
            'min_stock' => 1,
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $supplier = Supplier::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Textiles del Valle',
            'identification_number' => '900111222-3',
            'is_active' => true,
        ]);

        // 1. Compra multi-talla sobre SKU compartido
        $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->postJson(route('purchases.store'), [
                'supplier_id' => $supplier->id,
                'supplier_invoice_number' => 'FV-DIAN-001',
                'purchase_date' => now()->toDateString(),
                'is_credit' => false,
                'cost_update_mode' => 'keep_current',
                'items' => [
                    ['product_id' => $oversize->id, 'product_variant_id' => $varM->id, 'quantity' => 4, 'unit_cost' => 25000, 'tax_rate' => 0],
                    ['product_id' => $oversize->id, 'product_variant_id' => $varL->id, 'quantity' => 3, 'unit_cost' => 25000, 'tax_rate' => 0],
                ],
                'payments' => [
                    ['method' => 'cash', 'amount' => 175000],
                ],
            ])
            ->assertCreated();

        $varM->refresh();
        $varL->refresh();
        $this->assertEquals(9.0, (float) $varM->stock);
        $this->assertEquals(8.0, (float) $varL->stock);

        // 2. Cotización y conversión 1-clic COT -> VTA con CAM-O001 en talla M
        $customer = Customer::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Cliente DIAN Prueba',
            'document' => '1144000999',
            'phone' => '3001112233',
            'is_active' => true,
        ]);

        $this->actingAs($this->retailCashier)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('quotations.store'), [
                'customer_id' => $customer->id,
                'valid_until' => now()->addDays(10)->toDateString(),
                'discount_percentage' => 0,
                'items' => [
                    ['product_id' => $oversize->id, 'product_variant_id' => $varM->id, 'quantity' => 2, 'price_type' => 'retail'],
                ],
            ])
            ->assertRedirect();

        $quotation = Quotation::latest('id')->firstOrFail();

        $this->actingAs($this->retailCashier)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('quotations.convert', $quotation), [
                'payments' => [
                    ['method' => 'cash', 'amount' => 120000, 'cash_received' => 120000],
                ],
            ])
            ->assertRedirect();

        $varM->refresh();
        $this->assertEquals(7.0, (float) $varM->stock);

        $sale = Sale::latest('id')->with('details')->firstOrFail();
        $saleDetail = $sale->details->firstOrFail();
        $this->assertSame('M', $saleDetail->variant_label);
        $this->assertSame('CAM-O001', $saleDetail->product_sku);

        // 3. Cambio talla-por-talla (M -> L) sobre SKU compartido CAM-O001
        $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->postJson(route('sales.returns.store', $sale), [
                'type' => 'exchange',
                'reason' => 'Cambio a talla L',
                'items' => [
                    ['sale_detail_id' => $saleDetail->id, 'quantity' => 1, 'restock_inventory' => true],
                ],
                'exchange_items' => [
                    ['product_id' => $oversize->id, 'product_variant_id' => $varL->id, 'quantity' => 1, 'price_type' => 'retail'],
                ],
            ])
            ->assertCreated();

        $varM->refresh();
        $varL->refresh();
        $oversize->refresh();
        $this->assertEquals(8.0, (float) $varM->stock); // 7 + 1 devuelta
        $this->assertEquals(7.0, (float) $varL->stock); // 8 - 1 entregada
        $this->assertEquals(15.0, (float) $oversize->stock);
    }
}
