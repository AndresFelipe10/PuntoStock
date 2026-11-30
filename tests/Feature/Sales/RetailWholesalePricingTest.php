<?php

namespace Tests\Feature\Sales;

use App\AI\Tools\ProductAiTools;
use App\Models\Business;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SaleDetail;
use App\Models\SaleReturn;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class RetailWholesalePricingTest extends TestCase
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
            'name' => 'Distribuidora Retail Cali',
            'nit' => '900888777-1',
            'business_type' => 'retail',
            'tax_enabled' => true,
            'default_tax_rate' => 19.00,
            'tax_included' => true,
            'is_active' => true,
        ]);

        $this->restaurantBusiness = Business::create([
            'name' => 'Restaurante Sabor Cali',
            'nit' => '900555444-2',
            'business_type' => 'restaurant',
            'is_active' => true,
        ]);

        $this->retailAdmin = User::factory()->create(['name' => 'Admin Retail']);
        $this->retailBusiness->users()->attach($this->retailAdmin->id, ['role_id' => $this->adminRole->id, 'is_active' => true]);

        $this->retailCashier = User::factory()->create(['name' => 'Cajero Retail']);
        $this->retailBusiness->users()->attach($this->retailCashier->id, ['role_id' => $this->employeeRole->id, 'is_active' => true]);

        $this->restaurantAdmin = User::factory()->create(['name' => 'Admin Restaurante']);
        $this->restaurantBusiness->users()->attach($this->restaurantAdmin->id, ['role_id' => $this->adminRole->id, 'is_active' => true]);

        $this->retailCategory = Category::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Calzado',
            'is_active' => true,
        ]);
    }

    public function test_retail_product_stores_wholesale_price_and_min_qty_and_rejects_wholesale_higher_than_retail_or_in_restaurant(): void
    {
        // 1. Crear producto Retail con precio al por mayor y cantidad mínima sugerida
        $createResp = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('products.store'), [
                'name' => 'Tenis Cali Runner',
                'category_id' => $this->retailCategory->id,
                'sku' => 'TEN-001',
                'cost_price' => '25.000',
                'sale_price' => '50.000',
                'wholesale_price' => '38.000',
                'wholesale_min_qty' => '6',
                'stock' => 20,
                'min_stock' => 4,
                'is_active' => '1',
            ]);

        $createResp->assertRedirect(route('products.index'));
        $createResp->assertSessionHasNoErrors();

        $product = Product::withoutGlobalScopes()->where('business_id', $this->retailBusiness->id)->where('sku', 'TEN-001')->firstOrFail();
        $this->assertEquals(50000.00, (float) $product->sale_price);
        $this->assertEquals(38000.00, (float) $product->wholesale_price);
        $this->assertEquals(6.0, (float) $product->wholesale_min_qty);
        $this->assertTrue($product->hasWholesalePrice());
        $this->assertEquals(38000.0, $product->resolveUnitPrice('wholesale'));
        $this->assertEquals(50000.0, $product->resolveUnitPrice('retail'));

        $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('products.show', $product))
            ->assertOk()
            ->assertSee('Precio al por Mayor')
            ->assertSee('6 und');

        $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('products.index'))
            ->assertOk()
            ->assertSee('Mayor: $38.000');

        // 2. Rechazo 422 si wholesale_price > sale_price
        $invalidJsonResp = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->putJson(route('products.update', $product), [
                'name' => 'Tenis Cali Runner',
                'sku' => 'TEN-001',
                'cost_price' => '25000',
                'sale_price' => '50000',
                'wholesale_price' => '55000',
                'wholesale_min_qty' => '6',
                'stock' => 20,
                'min_stock' => 4,
            ]);

        $invalidJsonResp->assertStatus(422)
            ->assertJsonValidationErrors(['wholesale_price']);

        $this->assertEquals(38000.00, (float) $product->fresh()->wholesale_price);

        // 3. Limpiar precio al por mayor limpia también wholesale_min_qty
        $clearResp = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->put(route('products.update', $product), [
                'name' => 'Tenis Cali Runner',
                'sku' => 'TEN-001',
                'cost_price' => '25000',
                'sale_price' => '50000',
                'wholesale_price' => '',
                'wholesale_min_qty' => '6',
                'stock' => 20,
                'min_stock' => 4,
                'is_active' => '1',
            ]);
        $clearResp->assertRedirect(route('products.index'));
        $product->refresh();
        $this->assertNull($product->wholesale_price);
        $this->assertNull($product->wholesale_min_qty);

        // 4. Negocio tipo Restaurante: nunca persiste wholesale_price ni muestra sección mayorista
        $restResp = $this->actingAs($this->restaurantAdmin)
            ->withSession(['current_business_id' => $this->restaurantBusiness->id])
            ->post(route('products.store'), [
                'name' => 'Gaseosa Postobón',
                'product_type' => 'standard',
                'sku' => 'REST-GAS-01',
                'cost_price_standard' => '2000',
                'sale_price' => '4500',
                'wholesale_price' => '3200',
                'wholesale_min_qty' => '6',
                'stock_standard' => 24,
                'min_stock_standard' => 6,
            ]);
        $restResp->assertRedirect(route('products.index'));

        $restProd = Product::withoutGlobalScopes()->where('business_id', $this->restaurantBusiness->id)->where('sku', 'REST-GAS-01')->firstOrFail();
        $this->assertNull($restProd->wholesale_price);
        $this->assertNull($restProd->wholesale_min_qty);

        $this->actingAs($this->restaurantAdmin)
            ->withSession(['current_business_id' => $this->restaurantBusiness->id])
            ->get(route('products.create'))
            ->assertOk()
            ->assertDontSee('Tarifa al por Mayor');

        $this->actingAs($this->restaurantAdmin)
            ->withSession(['current_business_id' => $this->restaurantBusiness->id])
            ->get(route('sales.create'))
            ->assertOk()
            ->assertDontSee('id="posGlobalPriceTierToggle"', false)
            ->assertDontSee('Al por Mayor');
    }

    public function test_sale_resolves_wholesale_and_retail_prices_authoritatively_calculates_vat_and_blocks_tampering(): void
    {
        $prodWithWholesale = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'category_id' => $this->retailCategory->id,
            'name' => 'Jean Clásico',
            'sku' => 'JEA-001',
            'product_type' => 'standard',
            'base_unit' => 'unit',
            'cost_price' => 22000,
            'sale_price' => 50000,
            'wholesale_price' => 38000,
            'wholesale_min_qty' => 6,
            'tax_rate' => 19.00,
            'stock' => 30,
            'min_stock' => 5,
            'is_active' => true,
        ]);

        $prodRetailOnly = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'category_id' => $this->retailCategory->id,
            'name' => 'Correa Cuero',
            'sku' => 'COR-001',
            'product_type' => 'standard',
            'base_unit' => 'unit',
            'cost_price' => 15000,
            'sale_price' => 50000,
            'wholesale_price' => null,
            'tax_rate' => 0.00,
            'stock' => 15,
            'min_stock' => 3,
            'is_active' => true,
        ]);

        // 1. Intento de venta al por mayor sobre producto SIN tarifa mayorista -> rechazo 422
        $noWholesaleResp = $this->actingAs($this->retailCashier)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->postJson(route('sales.store'), [
                'sale_date' => now()->toDateTimeString(),
                'payment_method' => 'cash',
                'discount_percentage' => 0,
                'items' => [
                    [
                        'product_id' => $prodRetailOnly->id,
                        'quantity' => 2,
                        'price_type' => 'wholesale',
                    ],
                ],
            ]);
        $noWholesaleResp->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.price_type']);
        $this->assertSame(0, Sale::count());

        // 2. Restaurante intentando tarifa mayorista -> rechazo 422
        $restDish = Product::withoutGlobalScopes()->create([
            'business_id' => $this->restaurantBusiness->id,
            'name' => 'Bandeja Paisa',
            'sku' => 'MNU-001',
            'product_type' => 'dish',
            'sale_price' => 32000,
            'cost_price' => 0,
            'stock' => 0,
            'is_active' => true,
        ]);
        $this->actingAs($this->restaurantAdmin)
            ->withSession(['current_business_id' => $this->restaurantBusiness->id])
            ->postJson(route('sales.store'), [
                'sale_date' => now()->toDateTimeString(),
                'payment_method' => 'cash',
                'discount_percentage' => 0,
                'items' => [
                    [
                        'product_id' => $restDish->id,
                        'quantity' => 1,
                        'price_type' => 'wholesale',
                    ],
                ],
            ])->assertStatus(422);

        // 3. Venta Retail mixta con intento de tampering en unit_price:
        // Línea 1: wholesale (intenta enviar unit_price = 100 -> debe resolver 38.000 x 6 = 228.000 IVA 19% incluido)
        // Línea 2: retail (intenta enviar unit_price = 999999 -> debe resolver 50.000 x 1 = 50.000 Exento 0%)
        $saleResp = $this->actingAs($this->retailCashier)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('sales.store'), [
                'sale_date' => now('America/Bogota')->toDateTimeString(),
                'discount_percentage' => 0,
                'payments' => [
                    ['method' => 'cash', 'amount' => 278000, 'cash_received' => 300000],
                ],
                'items' => [
                    [
                        'product_id' => $prodWithWholesale->id,
                        'quantity' => 6,
                        'price_type' => 'wholesale',
                        'unit_price' => 100.00,
                    ],
                    [
                        'product_id' => $prodRetailOnly->id,
                        'quantity' => 1,
                        'price_type' => 'retail',
                        'unit_price' => 999999.00,
                    ],
                ],
            ]);

        $saleResp->assertSessionHasNoErrors();
        $sale = Sale::latest('id')->firstOrFail();

        $this->assertEquals(278000.00, (float) $sale->subtotal);
        $this->assertEquals(278000.00, (float) $sale->total);

        // IVA discriminado línea 1: 228000 / 1.19 = 191596.64 base, IVA = 36403.36
        // Línea 2 exenta 0%: base = 50000.00, IVA = 0.00
        $expectedBase1 = round(228000 / 1.19, 2);
        $expectedTax1 = round(228000 - $expectedBase1, 2);
        $this->assertEquals(round($expectedBase1 + 50000.00, 2), (float) $sale->tax_base);
        $this->assertEquals($expectedTax1, (float) $sale->tax_iva);

        $detailW = SaleDetail::where('sale_id', $sale->id)->where('product_id', $prodWithWholesale->id)->firstOrFail();
        $detailR = SaleDetail::where('sale_id', $sale->id)->where('product_id', $prodRetailOnly->id)->firstOrFail();

        $this->assertSame('wholesale', $detailW->price_type);
        $this->assertEquals(38000.00, (float) $detailW->unit_price);
        $this->assertEquals(228000.00, (float) $detailW->subtotal);
        $this->assertEquals($expectedTax1, (float) $detailW->tax_amount);

        $this->assertSame('retail', $detailR->price_type);
        $this->assertEquals(50000.00, (float) $detailR->unit_price);
        $this->assertEquals(50000.00, (float) $detailR->subtotal);

        // 4. Vistas de detalle y comprobantes 80mm / Carta muestran insignia Mayor sobria
        $this->actingAs($this->retailCashier)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('sales.show', $sale))
            ->assertOk()
            ->assertSee('<span class="badge bg-light text-dark border ms-1" style="font-size: 0.7rem;">Por Mayor</span>', false)
            ->assertDontSee('border-warning-subtle ms-1" style="font-size: 0.7rem;">Por Mayor', false);

        $this->actingAs($this->retailCashier)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('sales.print.receipt', $sale))
            ->assertOk()
            ->assertSee('(Mayor)');

        $this->actingAs($this->retailCashier)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('sales.print.invoice', $sale))
            ->assertOk()
            ->assertSee('Por Mayor')
            ->assertSee('wholesale-print-tag')
            ->assertDontSee('#fef3c7');

        // 5. Buscador POS y AI Tools exponen wholesale_price para Retail
        $apiSearch = $this->actingAs($this->retailCashier)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->getJson(route('api.products.search', ['q' => 'JEA-001']));
        $apiSearch->assertOk()
            ->assertJsonFragment([
                'sku' => 'JEA-001',
                'wholesale_price' => '38000.00',
                'wholesale_min_qty' => '6.000',
            ]);

        $aiResult = app(ProductAiTools::class)->margins($this->retailBusiness->id);
        $jeanAiRow = collect($aiResult->data)->firstWhere('sku', 'JEA-001');
        $this->assertNotNull($jeanAiRow);
        $this->assertArrayHasKey('wholesale_price', $jeanAiRow);
        $this->assertArrayHasKey('wholesale_margin_percent', $jeanAiRow);

        $aiListResult = app(ProductAiTools::class)->list($this->retailBusiness->id, ['search' => 'JEA-001']);
        $jeanListRow = collect($aiListResult->data)->firstWhere('sku', 'JEA-001');
        $this->assertNotNull($jeanListRow);
        $this->assertSame('$38.000', $jeanListRow['wholesale_price']);
        $this->assertSame('6', $jeanListRow['wholesale_min_qty']);
    }

    public function test_quotation_with_wholesale_items_preserves_wholesale_prices_when_converted_to_sale(): void
    {
        $product = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'category_id' => $this->retailCategory->id,
            'name' => 'Camiseta Polo Piqué',
            'sku' => 'CAM-001',
            'product_type' => 'standard',
            'base_unit' => 'unit',
            'cost_price' => 20000,
            'sale_price' => 50000,
            'wholesale_price' => 38000,
            'wholesale_min_qty' => 6,
            'tax_rate' => 19.00,
            'stock' => 25,
            'min_stock' => 5,
            'is_active' => true,
        ]);

        // Crear cotización con tarifa mayorista (10 x $38.000 = $380.000)
        $qResp = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('quotations.store'), [
                'valid_until' => now('America/Bogota')->addDays(15)->toDateString(),
                'discount_percentage' => 0,
                'items' => [
                    [
                        'product_id' => $product->id,
                        'quantity' => 10,
                        'price_type' => 'wholesale',
                        'unit_price' => 1000, // Debe ignorarse
                    ],
                ],
            ]);

        $qResp->assertSessionHasNoErrors();
        $quotation = Quotation::latest('id')->firstOrFail();
        $this->assertEquals(380000.00, (float) $quotation->total);

        $qItem = QuotationItem::where('quotation_id', $quotation->id)->firstOrFail();
        $this->assertSame('wholesale', $qItem->price_type);
        $this->assertEquals(38000.00, (float) $qItem->unit_price);

        // Verificar badge Por Mayor sobrio en detalle e impresión de cotización
        $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('<span class="badge bg-light text-dark border ms-1" style="font-size: 0.7rem;">Por Mayor</span>', false)
            ->assertDontSee('border-warning-subtle ms-1" style="font-size: 0.7rem;">Por Mayor', false);

        $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('quotations.print', $quotation))
            ->assertOk()
            ->assertSee('Por Mayor')
            ->assertSee('wholesale-print-tag')
            ->assertDontSee('#fef3c7');

        // Convertir cotización a venta (pagando exactamente $380.000 mayoristas)
        $convertResp = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->postJson(route('quotations.convert', $quotation), [
                'is_credit' => false,
                'payments' => [
                    ['method' => 'transfer', 'amount' => 380000, 'reference' => 'Nequi 315000'],
                ],
            ]);

        $convertResp->assertOk();
        $quotation->refresh();
        $this->assertSame('converted', $quotation->status);
        $this->assertNotNull($quotation->converted_sale_id);

        $sale = Sale::findOrFail($quotation->converted_sale_id);
        $this->assertEquals(380000.00, (float) $sale->total);

        $saleDetail = SaleDetail::where('sale_id', $sale->id)->firstOrFail();
        $this->assertSame('wholesale', $saleDetail->price_type);
        $this->assertEquals(38000.00, (float) $saleDetail->unit_price);
        $this->assertEquals(380000.00, (float) $saleDetail->subtotal);
        $this->assertEquals(15.0, (float) $product->fresh()->stock);
    }

    public function test_sale_return_refunds_historical_wholesale_price_and_exchange_supports_wholesale_tier(): void
    {
        $prodOriginal = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'category_id' => $this->retailCategory->id,
            'name' => 'Sudadera Deportiva',
            'sku' => 'SUD-001',
            'product_type' => 'standard',
            'base_unit' => 'unit',
            'cost_price' => 22000,
            'sale_price' => 50000,
            'wholesale_price' => 38000,
            'tax_rate' => 0.00,
            'stock' => 20,
            'min_stock' => 3,
            'is_active' => true,
        ]);

        $prodReplacement = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'category_id' => $this->retailCategory->id,
            'name' => 'Chaqueta Rompevientos',
            'sku' => 'CHA-001',
            'product_type' => 'standard',
            'base_unit' => 'unit',
            'cost_price' => 28000,
            'sale_price' => 60000,
            'wholesale_price' => 45000,
            'tax_rate' => 0.00,
            'stock' => 15,
            'min_stock' => 3,
            'is_active' => true,
        ]);

        // Vender 2 Sudaderas al por mayor ($38.000 c/u = $76.000)
        $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('sales.store'), [
                'sale_date' => now('America/Bogota')->toDateTimeString(),
                'discount_percentage' => 0,
                'payment_method' => 'cash',
                'items' => [
                    ['product_id' => $prodOriginal->id, 'quantity' => 2, 'price_type' => 'wholesale'],
                ],
            ])->assertSessionHasNoErrors();

        $sale = Sale::latest('id')->firstOrFail();
        $detail = SaleDetail::where('sale_id', $sale->id)->firstOrFail();

        // Devolver 1 Sudadera ($38.000) y cambiar por 1 Chaqueta en tarifa mayorista ($45.000 -> excedente $7.000)
        $returnResp = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('sales.returns.store', $sale), [
                'type' => 'exchange',
                'reason' => 'Cambio por preferencia del cliente',
                'items' => [
                    ['sale_detail_id' => $detail->id, 'quantity' => 1, 'restock_inventory' => true],
                ],
                'exchange_items' => [
                    ['product_id' => $prodReplacement->id, 'quantity' => 1, 'price_type' => 'wholesale'],
                ],
                'additional_payments' => [
                    ['method' => 'cash', 'amount' => 7000, 'cash_received' => 10000],
                ],
            ]);

        $returnResp->assertSessionHasNoErrors();

        $saleReturn = SaleReturn::with(['items', 'exchangeItems'])->latest('id')->firstOrFail();
        $this->assertEquals(38000.00, (float) $saleReturn->returned_total);
        $this->assertEquals(45000.00, (float) $saleReturn->exchange_total);
        $this->assertEquals(7000.00, (float) $saleReturn->additional_payment_amount);
        $this->assertSame('wholesale', $saleReturn->items->first()->price_type);
        $this->assertEquals(38000.00, (float) $saleReturn->items->first()->unit_price);
        $this->assertSame('wholesale', $saleReturn->exchangeItems->first()->price_type);
        $this->assertEquals(45000.00, (float) $saleReturn->exchangeItems->first()->unit_price);

        // Stock: Sudadera (20 - 2 + 1 = 19), Chaqueta (15 - 1 = 14)
        $this->assertEquals(19.0, (float) $prodOriginal->fresh()->stock);
        $this->assertEquals(14.0, (float) $prodReplacement->fresh()->stock);

        // Comprobantes muestran etiqueta Mayor
        $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('sale-returns.print-receipt', $saleReturn))
            ->assertOk()
            ->assertSee('(Mayor)');

        $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('sale-returns.print-invoice', $saleReturn))
            ->assertOk()
            ->assertSee('Por Mayor')
            ->assertSee('wholesale-print-tag')
            ->assertDontSee('#fef3c7');
    }

    public function test_purchase_optionally_updates_wholesale_price_and_excel_import_supports_optional_wholesale_columns_with_backward_compatibility(): void
    {
        $supplier = Supplier::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Textiles del Valle',
            'identification_number' => '800555666-1',
            'is_active' => true,
        ]);

        $product = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'category_id' => $this->retailCategory->id,
            'name' => 'Medias Compresión',
            'sku' => 'MED-001',
            'product_type' => 'standard',
            'base_unit' => 'unit',
            'cost_price' => 8000,
            'sale_price' => 20000,
            'wholesale_price' => 15000,
            'stock' => 10,
            'min_stock' => 2,
            'is_active' => true,
        ]);

        // 1. Compra actualiza costo + new_sale_price + new_wholesale_price
        $purchaseResp = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->postJson(route('purchases.store'), [
                'supplier_id' => $supplier->id,
                'is_credit' => false,
                'cost_update_mode' => 'last_cost',
                'items' => [
                    [
                        'product_id' => $product->id,
                        'quantity' => 10,
                        'unit_cost' => 10000,
                        'tax_rate' => 0,
                        'new_sale_price' => '24.000',
                        'new_wholesale_price' => '18.500',
                    ],
                ],
                'payments' => [
                    ['method' => 'cash', 'amount' => 100000],
                ],
            ]);

        $purchaseResp->assertStatus(201);
        $product->refresh();
        $this->assertEquals(20.0, (float) $product->stock);
        $this->assertEquals(24000.00, (float) $product->sale_price);
        $this->assertEquals(18500.00, (float) $product->wholesale_price);

        $purchaseItem = PurchaseItem::where('product_id', $product->id)->firstOrFail();
        $this->assertEquals(18500.00, (float) $purchaseItem->updated_wholesale_price);

        // 2. Importación Excel con NUEVO orden comercial oficial A..K
        $excelNew = $this->createExcelFile('retail_con_mayorista.xlsx', [
            ['PUNTOSTOCK'],
            ['Subtítulo'],
            [],
            [
                'Nombre del Producto *',
                'Categoría *',
                'Precio de Compra / Costo',
                'Precio de Venta (Al Detal) *',
                'Precio al por Mayor',
                'Cant. Mínima Mayorista',
                'Tarifa IVA (%)',
                'Stock Inicial *',
                'Stock Mínimo',
                'Código / SKU',
                'Descripción / Notas',
            ],
            ['Buso Hoodie Cali', 'Ropa', 48000, 90000, 72000, 6, '19%', 12, 3, 'HOO-001', 'Algodón perchado'],
            ['Gorra Clásica', 'Accesorios', 18000, 35000, '', '', '0%', 10, 2, 'GOR-002', 'Sin mayorista'],
            ['Fila Mayorista Inválida', 'Ropa', 20000, 40000, 45000, 4, '19%', 5, 1, 'INV-001', 'Mayor > Detal'],
        ]);

        $impResp = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('products.import'), [
                'file' => $excelNew,
                'update_existing' => '1',
            ]);
        $impResp->assertRedirect(route('products.index'));

        $result = session('import_result');
        $this->assertSame(2, $result['created_count']);
        $this->assertSame(1, $result['skipped_count']);
        $this->assertCount(1, $result['errors']);

        $hoodie = Product::withoutGlobalScopes()->where('business_id', $this->retailBusiness->id)->where('sku', 'HOO-001')->firstOrFail();
        $this->assertEquals(48000.00, (float) $hoodie->purchase_price);
        $this->assertEquals(90000.00, (float) $hoodie->sale_price);
        $this->assertEquals(72000.00, (float) $hoodie->wholesale_price);
        $this->assertEquals(6.0, (float) $hoodie->wholesale_min_qty);

        $gorra = Product::withoutGlobalScopes()->where('business_id', $this->retailBusiness->id)->where('sku', 'GOR-002')->firstOrFail();
        $this->assertNull($gorra->wholesale_price);
        $this->assertNull($gorra->wholesale_min_qty);

        // 2b. Retrocompatibilidad con formato anterior de 11 columnas (J=Mayor, K=Cant. Min)
        $excelPrevOrder = $this->createExcelFile('retail_prev_order_11col.xlsx', [
            ['PUNTOSTOCK'],
            ['Subtítulo'],
            [],
            [
                'Nombre del Producto *',
                'Categoría *',
                'Precio de Venta *',
                'Precio de Compra / Costo',
                'Stock Inicial *',
                'Stock Mínimo',
                'Código / SKU',
                'Descripción / Notas',
                'Tarifa IVA (%)',
                'Precio al por Mayor',
                'Cant. Mínima Mayorista',
            ],
            ['Chaqueta Denim', 'Ropa', 140000, 75000, 8, 2, 'CHA-001', 'Retrocompatible J/K', '19%', 118000, 4],
        ]);

        $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('products.import'), [
                'file' => $excelPrevOrder,
                'update_existing' => '1',
            ])->assertRedirect(route('products.index'));

        $chaqueta = Product::withoutGlobalScopes()->where('business_id', $this->retailBusiness->id)->where('sku', 'CHA-001')->firstOrFail();
        $this->assertEquals(140000.00, (float) $chaqueta->sale_price);
        $this->assertEquals(118000.00, (float) $chaqueta->wholesale_price);
        $this->assertEquals(4.0, (float) $chaqueta->wholesale_min_qty);

        // 3. Archivo clásico de 9 columnas conserva intactos wholesale_price y wholesale_min_qty al actualizar
        $excelLegacy = $this->createExcelFile('retail_clasica_9col.xlsx', [
            ['PUNTOSTOCK'],
            ['Subtítulo'],
            [],
            [
                'Nombre del Producto *',
                'Categoría *',
                'Precio de Venta *',
                'Precio de Compra / Costo',
                'Stock Inicial *',
                'Stock Mínimo',
                'Código / SKU',
                'Descripción / Notas',
                'Tarifa IVA (%)',
            ],
            ['Buso Hoodie Cali', 'Ropa', 95000, 50000, 15, 3, 'HOO-001', 'Actualizado 9 cols', '19%'],
        ]);

        $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('products.import'), [
                'file' => $excelLegacy,
                'update_existing' => '1',
            ])->assertRedirect(route('products.index'));

        $hoodie->refresh();
        $this->assertEquals(95000.00, (float) $hoodie->sale_price);
        $this->assertEquals(72000.00, (float) $hoodie->wholesale_price);
        $this->assertEquals(6.0, (float) $hoodie->wholesale_min_qty);
    }

    protected function createExcelFile(string $filename, array $rows): UploadedFile
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        foreach ($rows as $rIdx => $row) {
            $excelRow = $rIdx + 1;
            foreach ($row as $cIdx => $val) {
                $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($cIdx + 1);
                $sheet->setCellValue("{$colLetter}{$excelRow}", $val);
            }
        }

        $tmpPath = tempnam(sys_get_temp_dir(), 'wholesale_imp_') . '.xlsx';
        (new Xlsx($spreadsheet))->save($tmpPath);

        return new UploadedFile($tmpPath, $filename, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }
}
