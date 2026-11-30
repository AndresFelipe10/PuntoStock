<?php

namespace Tests\Feature\Sales;

use App\AI\Enums\AiIntent;
use App\Models\Business;
use App\Models\Category;
use App\Models\CreditPayment;
use App\Models\Customer;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SaleDetail;
use App\Models\SaleReturn;
use App\Models\SaleReturnPayment;
use App\Models\User;
use App\Services\Barcode\Code128SvgGenerator;
use App\Services\Dashboard\DashboardService;
use App\Services\Reports\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RetailCommercialDifferentialsTest extends TestCase
{
    use RefreshDatabase;

    protected Role $adminRole;
    protected Role $employeeRole;
    protected Business $retailBusiness;
    protected Business $otherRetailBusiness;
    protected Business $restaurantBusiness;
    protected User $admin;
    protected User $employee;
    protected User $otherAdmin;
    protected User $restaurantAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adminRole = Role::firstOrCreate(['slug' => Role::ROLE_ADMIN], ['name' => 'Administrador']);
        $this->employeeRole = Role::firstOrCreate(['slug' => Role::ROLE_EMPLOYEE], ['name' => 'Empleado']);

        $this->retailBusiness = Business::create([
            'name' => 'Comercializadora Retail Cali',
            'nit' => '900111222-1',
            'business_type' => 'retail',
            'tax_enabled' => true,
            'default_tax_rate' => 19.00,
            'tax_included' => true,
            'is_active' => true,
        ]);

        $this->otherRetailBusiness = Business::create([
            'name' => 'Otro Retail S.A.S.',
            'business_type' => 'retail',
            'is_active' => true,
        ]);

        $this->restaurantBusiness = Business::create([
            'name' => 'Restaurante Sabor Cali',
            'business_type' => 'restaurant',
            'is_active' => true,
        ]);

        $this->admin = User::factory()->create(['name' => 'Admin Retail']);
        $this->retailBusiness->users()->attach($this->admin->id, ['role_id' => $this->adminRole->id, 'is_active' => true]);

        $this->employee = User::factory()->create(['name' => 'Cajero Retail']);
        $this->retailBusiness->users()->attach($this->employee->id, ['role_id' => $this->employeeRole->id, 'is_active' => true]);

        $this->otherAdmin = User::factory()->create(['name' => 'Admin Otro']);
        $this->otherRetailBusiness->users()->attach($this->otherAdmin->id, ['role_id' => $this->adminRole->id, 'is_active' => true]);

        $this->restaurantAdmin = User::factory()->create(['name' => 'Admin Restaurante']);
        $this->restaurantBusiness->users()->attach($this->restaurantAdmin->id, ['role_id' => $this->adminRole->id, 'is_active' => true]);
    }

    public function test_code128_svg_generator_produces_valid_svg_with_exact_checksum_and_label_views_enforce_retail_middleware(): void
    {
        $generator = new Code128SvgGenerator();

        $this->assertSame(19, $generator->computeChecksum('ART-001'));

        $svg = $generator->generateSvg('ART-001');
        $this->assertStringContainsString('<svg', $svg);
        $this->assertStringContainsString('viewBox=', $svg);
        $this->assertStringContainsString('<rect', $svg);
        $this->assertStringContainsString('ART-001', $svg);

        $cat = Category::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'General',
            'is_active' => true,
        ]);

        $product = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'category_id' => $cat->id,
            'product_type' => 'standard',
            'name' => 'Camisa Polo',
            'sku' => 'ART-001',
            'cost_price' => 30000,
            'sale_price' => 59500,
            'stock' => 20,
            'min_stock' => 2,
            'is_active' => true,
        ]);

        // Employee y Admin Retail acceden sin problema (200)
        $this->actingAs($this->employee)
            ->get(route('products.labels.index', ['product_ids' => [$product->id]]))
            ->assertOk()
            ->assertSee('ART-001');

        $this->actingAs($this->employee)
            ->get(route('products.labels.single', $product))
            ->assertOk()
            ->assertSee('<svg', false)
            ->assertSee('ART-001');

        $this->actingAs($this->admin)
            ->post(route('products.labels.print'), [
                'layout' => 'letter_3col',
                'items' => [['product_id' => $product->id, 'copies' => 3]],
            ])
            ->assertOk()
            ->assertSee('Camisa Polo')
            ->assertSee('<svg', false);

        // Restaurante recibe 403 en rutas Retail
        $this->actingAs($this->restaurantAdmin)
            ->get(route('products.labels.index'))
            ->assertForbidden();
    }

    public function test_quotation_does_not_deduct_stock_and_converts_atomically_to_cash_or_credit_sale(): void
    {
        $product = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'product_type' => 'standard',
            'name' => 'Tenis Running',
            'sku' => 'ART-010',
            'cost_price' => 80000,
            'sale_price' => 119000,
            'tax_rate' => 19,
            'stock' => 10,
            'min_stock' => 2,
            'is_active' => true,
        ]);

        $customer = Customer::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Carlos Perez',
            'document' => null,
            'phone' => '3151234567',
            'is_active' => true,
        ]);

        // Empleado crea cotización: no descuenta stock ni afecta Dashboard/Caja
        $response = $this->actingAs($this->employee)
            ->post(route('quotations.store'), [
                'customer_id' => $customer->id,
                'valid_until' => now('America/Bogota')->addDays(10)->toDateString(),
                'discount_percentage' => 10,
                'notes' => 'Entrega en bodega',
                'items' => [
                    ['product_id' => $product->id, 'quantity' => 2],
                ],
            ]);

        $quotation = Quotation::withoutGlobalScopes()->firstOrFail();
        $response->assertRedirect(route('quotations.show', $quotation));

        $this->assertStringStartsWith('COT-', $quotation->quotation_number);
        $this->assertEquals('pending', $quotation->status);
        $this->assertEquals(214200.00, (float) $quotation->total);
        $this->assertEquals(10.0, (float) $product->fresh()->stock);
        $this->assertEquals(0, Sale::withoutGlobalScopes()->count());

        // Vista show incluye enlace WhatsApp wa.me/57... y vista print 200
        $this->actingAs($this->employee)
            ->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('https://wa.me/573151234567', false);

        $this->actingAs($this->employee)
            ->get(route('quotations.print', $quotation))
            ->assertOk()
            ->assertSee('Cotización / Proforma');

        // Restaurante bloqueado con 403
        $this->actingAs($this->restaurantAdmin)
            ->get(route('quotations.index'))
            ->assertForbidden();

        // Empleado recibe 403 al intentar anular cotización
        $this->actingAs($this->employee)
            ->delete(route('quotations.destroy', $quotation))
            ->assertForbidden();

        // Conversión atómica a venta de contado (en 1 clic)
        $convertResp = $this->actingAs($this->employee)
            ->post(route('quotations.convert', $quotation), [
                'is_credit' => false,
                'payment_method' => 'cash',
                'payments' => [
                    ['method' => 'cash', 'amount' => 214200],
                ],
            ]);

        $sale = Sale::withoutGlobalScopes()->firstOrFail();
        $convertResp->assertRedirect(route('sales.show', $sale));

        $quotation->refresh();
        $this->assertEquals('converted', $quotation->status);
        $this->assertEquals($sale->id, $quotation->converted_sale_id);
        $this->assertEquals(8.0, (float) $product->fresh()->stock);
        $this->assertEquals(214200.00, (float) $sale->total);

        // Intento de doble conversión bloqueado sin crear otra venta
        $this->actingAs($this->employee)
            ->post(route('quotations.convert', $quotation), [
                'is_credit' => false,
                'payment_method' => 'cash',
            ])
            ->assertRedirect();

        $this->assertEquals(1, Sale::withoutGlobalScopes()->count());

        // Otro negocio no puede ver la cotización (BelongsToTenant retorna 404)
        $this->actingAs($this->otherAdmin)
            ->get(route('quotations.show', $quotation))
            ->assertNotFound();
    }

    public function test_partial_return_prorates_discount_and_iva_restores_stock_and_adjusts_cash_register_and_reports(): void
    {
        $product = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'product_type' => 'standard',
            'name' => 'Chaqueta Impermeable',
            'sku' => 'ART-020',
            'cost_price' => 60000,
            'sale_price' => 119000,
            'tax_rate' => 19,
            'stock' => 10,
            'min_stock' => 1,
            'is_active' => true,
        ]);

        // Venta de 2 und. a $119.000 (IVA 19% incluido) con 10% descuento => $214.200 (base 180.000, iva 34.200)
        $this->actingAs($this->admin)->post(route('sales.store'), [
            'sale_date' => now('America/Bogota')->format('Y-m-d H:i:s'),
            'discount_percentage' => 10,
            'payment_method' => 'cash',
            'payments' => [
                ['method' => 'cash', 'amount' => 214200, 'cash_received' => 220000],
            ],
            'items' => [
                ['product_id' => $product->id, 'quantity' => 2],
            ],
        ])->assertRedirect();

        $sale = Sale::withoutGlobalScopes()->with('details')->firstOrFail();
        $detail = $sale->details->first();
        $this->assertEquals(8.0, (float) $product->fresh()->stock);
        $this->assertEquals(180000.00, (float) $detail->base_amount);
        $this->assertEquals(34200.00, (float) $detail->tax_amount);

        // Empleado recibe 403 al intentar registrar devolución
        $this->actingAs($this->employee)
            ->post(route('sales.returns.store', $sale), [
                'type' => 'return',
                'reason' => 'Talla incorrecta',
                'refund_method' => 'cash',
                'items' => [
                    ['sale_detail_id' => $detail->id, 'quantity' => 1, 'restock_inventory' => true],
                ],
            ])
            ->assertForbidden();

        // Admin devuelve 1 und. en efectivo
        $this->actingAs($this->admin)
            ->post(route('sales.returns.store', $sale), [
                'type' => 'return',
                'reason' => 'Cambio de talla no disponible',
                'refund_method' => 'cash',
                'items' => [
                    ['sale_detail_id' => $detail->id, 'quantity' => 1, 'restock_inventory' => true],
                ],
            ])
            ->assertRedirect(route('sales.show', $sale));

        $saleReturn = SaleReturn::withoutGlobalScopes()->firstOrFail();
        $this->assertStringStartsWith('DEV-', $saleReturn->return_number);
        $this->assertEquals(90000.00, (float) $saleReturn->returned_base);
        $this->assertEquals(17100.00, (float) $saleReturn->returned_tax_iva);
        $this->assertEquals(107100.00, (float) $saleReturn->returned_total);
        $this->assertEquals(107100.00, (float) $saleReturn->refund_amount);

        // Stock reintegrado en +1 y movimiento registrado en Kardex
        $this->assertEquals(9.0, (float) $product->fresh()->stock);
        $this->assertDatabaseHas('inventory_movements', [
            'business_id' => $this->retailBusiness->id,
            'product_id' => $product->id,
            'sale_id' => $sale->id,
            'type' => InventoryMovement::TYPE_ENTRY,
            'quantity' => 1.0,
        ]);

        // No puede devolver más de lo restante (> 1)
        $this->actingAs($this->admin)
            ->post(route('sales.returns.store', $sale), [
                'type' => 'return',
                'reason' => 'Exceso',
                'refund_method' => 'cash',
                'items' => [
                    ['sale_detail_id' => $detail->id, 'quantity' => 2, 'restock_inventory' => true],
                ],
            ])
            ->assertRedirect();
        $this->assertEquals(1, SaleReturn::withoutGlobalScopes()->count());

        // Anulación total DELETE /sales/{sale} bloqueada por tener nota crédito activa
        $this->actingAs($this->admin)
            ->delete(route('sales.destroy', $sale))
            ->assertRedirect();
        $this->assertEquals('completed', $sale->fresh()->status);

        // Cuadre de Caja, Reporte de Ventas y Dashboard exactos al peso
        $cashReport = app(ReportService::class)->getCashRegisterReport($this->retailBusiness->id, [
            'period_type' => 'daily',
            'date' => now('America/Bogota')->toDateString(),
        ]);
        $this->assertEquals(107100.00, (float) $cashReport['cash_refunds']);
        $this->assertEquals(107100.00, (float) $cashReport['net_cash_in_drawer']);
        $this->assertEquals(17100.00, (float) $cashReport['total_tax_iva']);

        $salesReport = app(ReportService::class)->getSalesReport($this->retailBusiness->id, [
            'date_from' => now('America/Bogota')->toDateString(),
            'date_to' => now('America/Bogota')->toDateString(),
        ]);
        $this->assertEquals(107100.00, (float) $salesReport['total_revenue']);
        $this->assertEquals(90000.00, (float) $salesReport['total_tax_base']);
        $this->assertEquals(17100.00, (float) $salesReport['total_tax_iva']);

        $dash = app(DashboardService::class)->getMetrics($this->retailBusiness->id, true);
        $this->assertEquals(107100.00, (float) $dash['today_sales_total']);
        $this->assertEquals(17100.00, (float) $dash['month_iva_total']);
    }

    public function test_return_on_credit_sale_offsets_receivable_balance_first_and_refunds_only_overflow(): void
    {
        $this->retailBusiness->update(['tax_enabled' => false]);

        $product = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'product_type' => 'standard',
            'name' => 'Jean Clásico',
            'sku' => 'ART-030',
            'cost_price' => 25000,
            'sale_price' => 50000,
            'stock' => 10,
            'min_stock' => 1,
            'is_active' => true,
        ]);

        $customer = Customer::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Marta Lucía',
            'document' => '31999888',
            'is_active' => true,
        ]);

        // Venta a crédito de $100.000 (2 x $50.000) con abono inicial de $60.000 -> balance $40.000
        $this->actingAs($this->admin)->post(route('sales.store'), [
            'sale_date' => now('America/Bogota')->format('Y-m-d H:i:s'),
            'customer_id' => $customer->id,
            'discount_percentage' => 0,
            'is_credit' => true,
            'due_date' => now('America/Bogota')->addDays(15)->toDateString(),
            'payments' => [
                ['method' => 'cash', 'amount' => 60000],
            ],
            'items' => [
                ['product_id' => $product->id, 'quantity' => 2],
            ],
        ])->assertRedirect();

        $sale = Sale::withoutGlobalScopes()->with('details')->firstOrFail();
        $this->assertEquals(40000.00, (float) $sale->balance);

        // Devuelve 1 und. ($50.000): primero cruza $40.000 de cartera y solo reembolsa $10.000 en efectivo
        $this->actingAs($this->admin)->post(route('sales.returns.store', $sale), [
            'type' => 'return',
            'reason' => 'Devolución parcial sobre crédito',
            'refund_method' => 'cash',
            'items' => [
                ['sale_detail_id' => $sale->details->first()->id, 'quantity' => 1, 'restock_inventory' => true],
            ],
        ])->assertRedirect(route('sales.show', $sale));

        $ret = SaleReturn::withoutGlobalScopes()->firstOrFail();
        $this->assertEquals(40000.00, (float) $ret->credit_offset_amount);
        $this->assertEquals(10000.00, (float) $ret->refund_amount);

        $sale->refresh();
        $this->assertEquals(0.00, (float) $sale->balance);
        $this->assertEquals('paid', $sale->payment_status);
        $this->assertEquals(0, CreditPayment::withoutGlobalScopes()->count());

        $cashReport = app(ReportService::class)->getCashRegisterReport($this->retailBusiness->id, [
            'period_type' => 'daily',
            'date' => now('America/Bogota')->toDateString(),
        ]);
        // Entraron $60.000 iniciales y salieron solo $10.000 reales de gaveta -> $50.000 netos
        $this->assertEquals(10000.00, (float) $cashReport['cash_refunds']);
        $this->assertEquals(50000.00, (float) $cashReport['net_cash_in_drawer']);
    }

    public function test_product_exchange_higher_and_lower_value_updates_inventory_and_cash_drawer_accurately(): void
    {
        $this->retailBusiness->update(['tax_enabled' => false]);

        $prodA = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'product_type' => 'standard',
            'name' => 'Gorra Básica',
            'sku' => 'ART-040',
            'cost_price' => 20000,
            'sale_price' => 50000,
            'stock' => 10,
            'min_stock' => 1,
            'is_active' => true,
        ]);

        $prodB = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'product_type' => 'standard',
            'name' => 'Bolso Premium',
            'sku' => 'ART-041',
            'cost_price' => 40000,
            'sale_price' => 80000,
            'stock' => 10,
            'min_stock' => 1,
            'is_active' => true,
        ]);

        // Venta 1: Gorra $50.000
        $this->actingAs($this->admin)->post(route('sales.store'), [
            'sale_date' => now('America/Bogota')->format('Y-m-d H:i:s'),
            'discount_percentage' => 0,
            'payment_method' => 'cash',
            'payments' => [['method' => 'cash', 'amount' => 50000]],
            'items' => [['product_id' => $prodA->id, 'quantity' => 1]],
        ])->assertRedirect();
        $sale1 = Sale::withoutGlobalScopes()->with('details')->firstOrFail();

        // Cambio 1: Gorra ($50.000) -> Bolso ($80.000) => cliente paga +$30.000 en efectivo
        $this->actingAs($this->admin)->post(route('sales.returns.store', $sale1), [
            'type' => 'exchange',
            'reason' => 'Upgrade de producto',
            'additional_payment_method' => 'cash',
            'additional_cash_received' => 50000,
            'items' => [['sale_detail_id' => $sale1->details->first()->id, 'quantity' => 1, 'restock_inventory' => true]],
            'exchange_items' => [['product_id' => $prodB->id, 'quantity' => 1]],
        ])->assertRedirect(route('sales.show', $sale1));

        $ret1 = SaleReturn::withoutGlobalScopes()->firstOrFail();
        $this->assertEquals(30000.00, (float) $ret1->additional_payment_amount);
        $this->assertEquals(20000.00, (float) $ret1->additional_change_given);
        $this->assertEquals(10.0, (float) $prodA->fresh()->stock); // 10 - 1 + 1
        $this->assertEquals(9.0, (float) $prodB->fresh()->stock);  // 10 - 1

        // Venta 2: Bolso $80.000
        $this->actingAs($this->admin)->post(route('sales.store'), [
            'sale_date' => now('America/Bogota')->format('Y-m-d H:i:s'),
            'discount_percentage' => 0,
            'payment_method' => 'cash',
            'payments' => [['method' => 'cash', 'amount' => 80000]],
            'items' => [['product_id' => $prodB->id, 'quantity' => 1]],
        ])->assertRedirect();
        $sale2 = Sale::withoutGlobalScopes()->with('details')->latest('id')->firstOrFail();

        // Cambio 2: Bolso ($80.000) -> Gorra ($50.000) => reembolso de $30.000 por transferencia
        $this->actingAs($this->admin)->post(route('sales.returns.store', $sale2), [
            'type' => 'exchange',
            'reason' => 'Cambio por artículo menor valor',
            'refund_method' => 'transfer',
            'items' => [['sale_detail_id' => $sale2->details->first()->id, 'quantity' => 1, 'restock_inventory' => true]],
            'exchange_items' => [['product_id' => $prodA->id, 'quantity' => 1]],
        ])->assertRedirect(route('sales.show', $sale2));

        $ret2 = SaleReturn::withoutGlobalScopes()->latest('id')->firstOrFail();
        $this->assertEquals(30000.00, (float) $ret2->refund_amount);
        $this->assertEquals('transfer', $ret2->refund_method);
        $this->assertEquals(9.0, (float) $prodA->fresh()->stock); // 10 - 1
        $this->assertEquals(9.0, (float) $prodB->fresh()->stock); // 9 - 1 + 1

        // Arqueo final: Cash entraron 50k + 30k + 80k = 160k, Digital salieron -30k => Neto turno = 130k
        $cashReport = app(ReportService::class)->getCashRegisterReport($this->retailBusiness->id, [
            'period_type' => 'daily',
            'date' => now('America/Bogota')->toDateString(),
        ]);
        $this->assertEquals(160000.00, (float) $cashReport['net_cash_in_drawer']);
        $this->assertEquals(30000.00, (float) $cashReport['digital_refunds']);
        $this->assertEquals(130000.00, (float) $cashReport['net_turn_balance']);

        // Impresión 80mm y Carta en 200 (y bloqueada a otro negocio por BelongsToTenant con 404)
        $this->actingAs($this->employee)->get(route('sale-returns.print-receipt', $ret1))->assertOk()->assertSee($ret1->return_number);
        $this->actingAs($this->employee)->get(route('sale-returns.print-invoice', $ret2))->assertOk()->assertSee($ret2->return_number);
        $this->actingAs($this->otherAdmin)->get(route('sale-returns.print-receipt', $ret1))->assertNotFound();

        // Verificar corrección de doble escaneo en vista POS (permite incrementar cantidad si ya está en carrito)
        $posContent = file_get_contents(resource_path('views/sales/create.blade.php'));
        $this->assertIsString($posContent);
        $this->assertStringContainsString('resolveBarcodeTarget', $posContent);
        $this->assertStringNotContainsString('!cart.find(c => c.product_id === products[0].id)', $posContent);
    }

    public function test_exchange_with_mixed_additional_payments_persists_breakdown_updates_cash_register_and_renders_receipts(): void
    {
        $this->retailBusiness->update(['tax_enabled' => false]);

        $prodA = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'product_type' => 'standard',
            'name' => 'Camiseta Básica',
            'sku' => 'ART-MIX-1',
            'cost_price' => 20000,
            'sale_price' => 50000,
            'stock' => 10,
            'min_stock' => 1,
            'is_active' => true,
        ]);

        $prodB = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'product_type' => 'standard',
            'name' => 'Chaqueta Impermeable',
            'sku' => 'ART-MIX-2',
            'cost_price' => 45000,
            'sale_price' => 90000,
            'stock' => 10,
            'min_stock' => 1,
            'is_active' => true,
        ]);

        // Venta inicial: Camiseta $50.000 pagada con Tarjeta
        $this->actingAs($this->admin)->post(route('sales.store'), [
            'sale_date' => now('America/Bogota')->format('Y-m-d H:i:s'),
            'discount_percentage' => 0,
            'payment_method' => 'card',
            'payments' => [['method' => 'card', 'amount' => 50000, 'reference' => 'AUTH-101']],
            'items' => [['product_id' => $prodA->id, 'quantity' => 1]],
        ])->assertRedirect();

        $sale = Sale::withoutGlobalScopes()->with('details')->latest('id')->firstOrFail();

        // Cambio: Camiseta ($50.000) -> Chaqueta ($90.000) => Excedente $40.000 en pago mixto:
        // $15.000 en Efectivo (recibe $20.000 -> cambio $5.000) + $25.000 por Nequi (transfer) con referencia
        $this->actingAs($this->admin)->post(route('sales.returns.store', $sale), [
            'type' => 'exchange',
            'reason' => 'Talla o referencia incorrecta',
            'additional_payments' => [
                ['method' => 'cash', 'amount' => 15000, 'cash_received' => 20000],
                ['method' => 'nequi', 'amount' => 25000, 'reference' => 'NEQUI-8899', 'cash_received' => 99999],
            ],
            'items' => [['sale_detail_id' => $sale->details->first()->id, 'quantity' => 1, 'restock_inventory' => true]],
            'exchange_items' => [['product_id' => $prodB->id, 'quantity' => 1]],
        ])->assertRedirect(route('sales.show', $sale));

        $ret = SaleReturn::withoutGlobalScopes()->with('payments')->latest('id')->firstOrFail();
        $this->assertEquals(40000.00, (float) $ret->additional_payment_amount);
        $this->assertEquals('mixed', $ret->additional_payment_method);
        $this->assertEquals(20000.00, (float) $ret->additional_cash_received);
        $this->assertEquals(5000.00, (float) $ret->additional_change_given);
        $this->assertCount(2, $ret->payments);

        $cashLine = $ret->payments->firstWhere('method.value', 'cash') ?? $ret->payments->first(fn ($p) => $p->method->value === 'cash');
        $transferLine = $ret->payments->first(fn ($p) => $p->method->value === 'transfer');
        $this->assertNotNull($cashLine);
        $this->assertNotNull($transferLine);
        $this->assertEquals(15000.00, (float) $cashLine->amount);
        $this->assertEquals(20000.00, (float) $cashLine->cash_received);
        $this->assertEquals(5000.00, (float) $cashLine->change_given);
        $this->assertEquals(25000.00, (float) $transferLine->amount);
        $this->assertEquals('NEQUI-8899', $transferLine->reference);
        $this->assertNull($transferLine->cash_received);
        $this->assertNull($transferLine->change_given);

        // Conciliación de Cuadre de Caja: Tarjeta 50k + Efectivo 15k + Transferencia 25k = 90k
        $cashReport = app(ReportService::class)->getCashRegisterReport($this->retailBusiness->id, [
            'period_type' => 'daily',
            'date' => now('America/Bogota')->toDateString(),
        ]);

        $this->assertEquals(50000.00, (float) ($cashReport['by_method']['card']['amount'] ?? 0));
        $this->assertEquals(15000.00, (float) ($cashReport['by_method']['cash']['amount'] ?? 0));
        $this->assertEquals(25000.00, (float) ($cashReport['by_method']['transfer']['amount'] ?? 0));
        $this->assertEquals(15000.00, (float) $cashReport['net_cash_in_drawer']);
        $this->assertEquals(90000.00, (float) $cashReport['net_turn_balance']);
        $this->assertEquals(20000.00, (float) $cashReport['by_method']['cash']['nominal_received']);
        $this->assertEquals(5000.00, (float) $cashReport['by_method']['cash']['change_given']);

        // Vistas de detalle, cuadre e impresión 80mm / Carta muestran el desglose mixto y referencia
        $this->actingAs($this->employee)->get(route('sales.show', $sale))
            ->assertOk()
            ->assertSee('Mixto')
            ->assertSee('NEQUI-8899');

        $this->actingAs($this->employee)->get(route('reports.cash-register', ['date' => now('America/Bogota')->toDateString()]))
            ->assertOk()
            ->assertSee('Mixto: Efectivo $15.000', false)
            ->assertSee('table-layout: fixed', false)
            ->assertSee('display: table-header-group', false)
            ->assertSee('overflow: visible', false)
            ->assertDontSee('(Mixto (', false);

        $this->actingAs($this->employee)->get(route('sale-returns.print-receipt', $ret))
            ->assertOk()
            ->assertSee($ret->return_number)
            ->assertSee('MIXTO')
            ->assertSee('NEQUI-8899')
            ->assertSee('Recibido: $20.000')
            ->assertSee('Cambio: $5.000');

        $this->actingAs($this->employee)->get(route('sale-returns.print-invoice', $ret))
            ->assertOk()
            ->assertSee($ret->return_number)
            ->assertSee('Mixto')
            ->assertSee('NEQUI-8899');

        // Aislamiento multi-tenant: otro negocio recibe 404
        $this->actingAs($this->otherAdmin)->get(route('sale-returns.print-invoice', $ret))->assertNotFound();
    }

    public function test_exchange_rejects_mismatched_mixed_payment_totals_duplicate_cash_lines_and_strips_cash_received_on_transfer(): void
    {
        $this->retailBusiness->update(['tax_enabled' => false]);

        $prodA = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'product_type' => 'standard',
            'name' => 'Gorra Deportiva',
            'sku' => 'ART-VAL-1',
            'cost_price' => 15000,
            'sale_price' => 40000,
            'stock' => 10,
            'min_stock' => 1,
            'is_active' => true,
        ]);

        $prodB = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'product_type' => 'standard',
            'name' => 'Morral Viajero',
            'sku' => 'ART-VAL-2',
            'cost_price' => 40000,
            'sale_price' => 80000,
            'stock' => 10,
            'min_stock' => 1,
            'is_active' => true,
        ]);

        $this->actingAs($this->admin)->post(route('sales.store'), [
            'sale_date' => now('America/Bogota')->format('Y-m-d H:i:s'),
            'discount_percentage' => 0,
            'payment_method' => 'cash',
            'payments' => [['method' => 'cash', 'amount' => 40000]],
            'items' => [['product_id' => $prodA->id, 'quantity' => 1]],
        ])->assertRedirect();

        $sale = Sale::withoutGlobalScopes()->with('details')->latest('id')->firstOrFail();
        $detailId = $sale->details->first()->id;

        // 1. Suma de pagos mixtos no cubre el excedente de $40.000
        $this->actingAs($this->admin)->postJson(route('sales.returns.store', $sale), [
            'type' => 'exchange',
            'reason' => 'Cambio por preferencia del cliente',
            'additional_payments' => [
                ['method' => 'cash', 'amount' => 10000, 'cash_received' => 10000],
                ['method' => 'transfer', 'amount' => 20000],
            ],
            'items' => [['sale_detail_id' => $detailId, 'quantity' => 1, 'restock_inventory' => true]],
            'exchange_items' => [['product_id' => $prodB->id, 'quantity' => 1]],
        ])->assertStatus(422);

        // 2. Más de una línea en efectivo
        $this->actingAs($this->admin)->postJson(route('sales.returns.store', $sale), [
            'type' => 'exchange',
            'reason' => 'Cambio por preferencia del cliente',
            'additional_payments' => [
                ['method' => 'cash', 'amount' => 20000, 'cash_received' => 20000],
                ['method' => 'cash', 'amount' => 20000, 'cash_received' => 20000],
            ],
            'items' => [['sale_detail_id' => $detailId, 'quantity' => 1, 'restock_inventory' => true]],
            'exchange_items' => [['product_id' => $prodB->id, 'quantity' => 1]],
        ])->assertStatus(422);

        // 3. Efectivo recibido menor al monto en efectivo
        $this->actingAs($this->admin)->postJson(route('sales.returns.store', $sale), [
            'type' => 'exchange',
            'reason' => 'Cambio por preferencia del cliente',
            'additional_payments' => [
                ['method' => 'cash', 'amount' => 20000, 'cash_received' => 10000],
                ['method' => 'transfer', 'amount' => 20000],
            ],
            'items' => [['sale_detail_id' => $detailId, 'quantity' => 1, 'restock_inventory' => true]],
            'exchange_items' => [['product_id' => $prodB->id, 'quantity' => 1]],
        ])->assertStatus(422);

        $this->assertSame(0, SaleReturn::withoutGlobalScopes()->count());

        // 4. Transferencia con cash_received residual en payload debe aceptarse pero limpiar cash_received/change_given
        $this->actingAs($this->admin)->post(route('sales.returns.store', $sale), [
            'type' => 'exchange',
            'reason' => 'Defecto de fábrica / Garantía',
            'additional_payment_method' => 'transfer',
            'additional_cash_received' => 5000,
            'additional_payments' => [
                ['method' => 'transfer', 'amount' => 40000, 'reference' => 'DAVI-550', 'cash_received' => 5000],
            ],
            'items' => [['sale_detail_id' => $detailId, 'quantity' => 1, 'restock_inventory' => true]],
            'exchange_items' => [['product_id' => $prodB->id, 'quantity' => 1]],
        ])->assertRedirect(route('sales.show', $sale));

        $ret = SaleReturn::withoutGlobalScopes()->with('payments')->latest('id')->firstOrFail();
        $this->assertEquals('transfer', $ret->additional_payment_method);
        $this->assertNull($ret->additional_cash_received);
        $this->assertEquals(0.0, (float) ($ret->additional_change_given ?? 0));
        $paymentRow = $ret->payments->first();
        $this->assertNotNull($paymentRow);
        $this->assertEquals('DAVI-550', $paymentRow->reference);
        $this->assertNull($paymentRow->cash_received);
        $this->assertNull($paymentRow->change_given);
    }

    public function test_sale_return_create_view_renders_reason_quick_shortcuts_and_mixed_payment_controls(): void
    {
        $this->retailBusiness->update(['tax_enabled' => false]);

        $prod = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'product_type' => 'standard',
            'name' => 'Pantalón Drill',
            'sku' => 'ART-UX-1',
            'cost_price' => 30000,
            'sale_price' => 60000,
            'stock' => 5,
            'min_stock' => 1,
            'is_active' => true,
        ]);

        $this->actingAs($this->admin)->post(route('sales.store'), [
            'sale_date' => now('America/Bogota')->format('Y-m-d H:i:s'),
            'discount_percentage' => 0,
            'payment_method' => 'cash',
            'payments' => [['method' => 'cash', 'amount' => 60000]],
            'items' => [['product_id' => $prod->id, 'quantity' => 1]],
        ])->assertRedirect();

        $sale = Sale::withoutGlobalScopes()->latest('id')->firstOrFail();

        $this->actingAs($this->admin)->get(route('sales.returns.create', $sale))
            ->assertOk()
            ->assertSee('Describe el motivo o selecciona un atajo...')
            ->assertSee('Talla o referencia incorrecta')
            ->assertSee('Defecto de fábrica / Garantía', false)
            ->assertSee('Cambio por preferencia del cliente')
            ->assertSee('Medios de Pago del Excedente')
            ->assertSee('Agregar método')
            ->assertSee('excessPaymentLinesContainer');
    }

    public function test_quotation_converts_to_cash_sale_with_mixed_payments_and_conciliates_cash_register(): void
    {
        $this->retailBusiness->update(['tax_enabled' => false]);

        $product = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'product_type' => 'standard',
            'name' => 'Portátil Corporativo',
            'sku' => 'LAP-1050',
            'cost_price' => 700000,
            'sale_price' => 1050000,
            'stock' => 5,
            'min_stock' => 1,
            'is_active' => true,
        ]);

        $this->actingAs($this->employee)->post(route('quotations.store'), [
            'valid_until' => now('America/Bogota')->addDays(15)->toDateString(),
            'discount_percentage' => 0,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $quotation = Quotation::withoutGlobalScopes()->latest('id')->firstOrFail();
        $this->assertEquals(1050000.0, (float) $quotation->total);

        // Conversión a Contado con pago mixto: $600.000 cash ($650k recibido -> $50k cambio) + $450.000 Nequi
        $this->actingAs($this->employee)->post(route('quotations.convert', $quotation), [
            'is_credit' => false,
            'payments' => [
                ['method' => 'cash', 'amount' => 600000, 'cash_received' => 650000],
                ['method' => 'nequi', 'amount' => 450000],
            ],
        ])->assertRedirect();

        $quotation->refresh();
        $sale = Sale::withoutGlobalScopes()->with('payments')->findOrFail($quotation->converted_sale_id);
        $this->assertSame('converted', $quotation->status);
        $this->assertSame('mixed', $sale->payment_method);
        $this->assertCount(2, $sale->payments);

        $cashPay = $sale->payments->first(fn ($p) => $p->method->value === 'cash');
        $transferPay = $sale->payments->first(fn ($p) => $p->method->value === 'transfer');
        $this->assertNotNull($cashPay);
        $this->assertNotNull($transferPay);
        $this->assertEquals(600000.0, (float) $cashPay->amount);
        $this->assertEquals(650000.0, (float) $cashPay->cash_received);
        $this->assertEquals(50000.0, (float) $cashPay->change_given);
        $this->assertEquals(450000.0, (float) $transferPay->amount);
        $this->assertSame('Nequi', $transferPay->reference);

        $cashReport = app(ReportService::class)->getCashRegisterReport($this->retailBusiness->id, [
            'period_type' => 'daily',
            'date' => now('America/Bogota')->toDateString(),
        ]);

        $this->assertEquals(600000.0, (float) $cashReport['net_cash_in_drawer']);
        $this->assertEquals(450000.0, (float) $cashReport['net_digital_money']);
        $this->assertEquals(650000.0, (float) $cashReport['by_method']['cash']['nominal_received']);
        $this->assertEquals(50000.0, (float) $cashReport['by_method']['cash']['change_given']);
    }

    public function test_quotation_converts_to_credit_sale_with_zero_down_payment_and_with_mixed_initial_payment(): void
    {
        $this->retailBusiness->update(['tax_enabled' => false]);

        $product = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'product_type' => 'standard',
            'name' => 'Monitor UltraWide 34',
            'sku' => 'MON-1050',
            'cost_price' => 650000,
            'sale_price' => 1050000,
            'stock' => 10,
            'min_stock' => 1,
            'is_active' => true,
        ]);

        $customer = Customer::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Comercial Andina SAS',
            'document' => '900888777',
            'is_active' => true,
        ]);

        // Caso A: Crédito con abono inicial $0 y sin payments (fechada hace 2 días para aislar arqueo de hoy)
        $this->actingAs($this->employee)->post(route('quotations.store'), [
            'customer_id' => $customer->id,
            'valid_until' => now('America/Bogota')->addDays(15)->toDateString(),
            'discount_percentage' => 0,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $cotA = Quotation::withoutGlobalScopes()->latest('id')->firstOrFail();

        $this->actingAs($this->employee)->post(route('quotations.convert', $cotA), [
            'sale_date' => now('America/Bogota')->subDays(2)->format('Y-m-d H:i:s'),
            'is_credit' => true,
            'customer_id' => $customer->id,
            'due_date' => now('America/Bogota')->addDays(15)->toDateString(),
            'initial_payment' => 0,
        ])->assertRedirect();

        $saleA = Sale::withoutGlobalScopes()->with('payments')->findOrFail($cotA->fresh()->converted_sale_id);
        $this->assertTrue((bool) $saleA->is_credit);
        $this->assertEquals(0.0, (float) $saleA->paid_amount);
        $this->assertEquals(1050000.0, (float) $saleA->balance);
        $this->assertSame('pending', $saleA->payment_status);
        $this->assertCount(0, $saleA->payments);

        // Caso B: Cotización $1.050.000 convertida hoy a Crédito con abono inicial mixto $300.000 ($150k cash + $150k Daviplata)
        $this->actingAs($this->employee)->post(route('quotations.store'), [
            'customer_id' => $customer->id,
            'valid_until' => now('America/Bogota')->addDays(15)->toDateString(),
            'discount_percentage' => 0,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $cotB = Quotation::withoutGlobalScopes()->latest('id')->firstOrFail();

        $this->actingAs($this->employee)->post(route('quotations.convert', $cotB), [
            'is_credit' => true,
            'customer_id' => $customer->id,
            'due_date' => now('America/Bogota')->addDays(30)->toDateString(),
            'initial_payment' => 300000,
            'payments' => [
                ['method' => 'cash', 'amount' => 150000, 'cash_received' => 200000],
                ['method' => 'daviplata', 'amount' => 150000],
            ],
        ])->assertRedirect();

        $saleB = Sale::withoutGlobalScopes()->with('payments')->findOrFail($cotB->fresh()->converted_sale_id);
        $this->assertTrue((bool) $saleB->is_credit);
        $this->assertEquals(300000.0, (float) $saleB->paid_amount);
        $this->assertEquals(750000.0, (float) $saleB->balance);
        $this->assertSame('partial', $saleB->payment_status);
        $this->assertCount(2, $saleB->payments);

        $cashLine = $saleB->payments->first(fn ($p) => $p->method->value === 'cash');
        $transferLine = $saleB->payments->first(fn ($p) => $p->method->value === 'transfer');
        $this->assertNotNull($cashLine);
        $this->assertNotNull($transferLine);
        $this->assertEquals(150000.0, (float) $cashLine->amount);
        $this->assertEquals(200000.0, (float) $cashLine->cash_received);
        $this->assertEquals(50000.0, (float) $cashLine->change_given);
        $this->assertEquals(150000.0, (float) $transferLine->amount);
        $this->assertSame('Daviplata', $transferLine->reference);

        $cashReportToday = app(ReportService::class)->getCashRegisterReport($this->retailBusiness->id, [
            'period_type' => 'daily',
            'date' => now('America/Bogota')->toDateString(),
        ]);

        $this->assertEquals(150000.0, (float) $cashReportToday['net_cash_in_drawer']);
        $this->assertEquals(150000.0, (float) $cashReportToday['net_digital_money']);
        $this->assertEquals(750000.0, (float) $cashReportToday['credit_pending_sales']);
    }

    public function test_quotation_conversion_rejects_invalid_mixed_payments_strips_cash_received_on_transfer_and_renders_scrollable_modal(): void
    {
        $this->retailBusiness->update(['tax_enabled' => false]);

        $product = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'product_type' => 'standard',
            'name' => 'Escáner Láser 2D',
            'sku' => 'ESC-400',
            'cost_price' => 200000,
            'sale_price' => 400000,
            'stock' => 10,
            'min_stock' => 1,
            'is_active' => true,
        ]);

        $customer = Customer::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Cliente Modal Cotización',
            'document' => '1010202030',
            'is_active' => true,
        ]);

        $this->actingAs($this->employee)->post(route('quotations.store'), [
            'customer_id' => $customer->id,
            'valid_until' => now('America/Bogota')->addDays(15)->toDateString(),
            'discount_percentage' => 0,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $quotation = Quotation::withoutGlobalScopes()->latest('id')->firstOrFail();

        // Verificar estructura scrollable y controles de pago mixto en vista show
        $this->actingAs($this->employee)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('id="convertQuotationForm" class="modal-content', false)
            ->assertSee('overflow-y: auto;', false)
            ->assertSee('flex-shrink: 0;', false)
            ->assertSee('btnAddConvPayment')
            ->assertSee('convPaymentLinesContainer')
            ->assertSee('btnConfirmConvert')
            ->assertSee('+8 días');

        // 1. Suma descuadrada en Contado -> 422
        $this->actingAs($this->employee)->postJson(route('quotations.convert', $quotation), [
            'is_credit' => false,
            'payments' => [
                ['method' => 'cash', 'amount' => 100000],
                ['method' => 'transfer', 'amount' => 200000],
            ],
        ])->assertStatus(422);

        // 2. Más de una línea en efectivo -> 422
        $this->actingAs($this->employee)->postJson(route('quotations.convert', $quotation), [
            'is_credit' => false,
            'payments' => [
                ['method' => 'cash', 'amount' => 200000],
                ['method' => 'cash', 'amount' => 200000],
            ],
        ])->assertStatus(422);

        // 3. Abono inicial >= total en Crédito -> 422
        $this->actingAs($this->employee)->postJson(route('quotations.convert', $quotation), [
            'is_credit' => true,
            'customer_id' => $customer->id,
            'due_date' => now('America/Bogota')->addDays(15)->toDateString(),
            'initial_payment' => 400000,
            'payments' => [
                ['method' => 'cash', 'amount' => 400000],
            ],
        ])->assertStatus(422);

        $this->assertSame('pending', $quotation->fresh()->status);

        // 4. Transferencia con cash_received residual=5000 -> limpia a null en sale_payments
        $this->actingAs($this->employee)->post(route('quotations.convert', $quotation), [
            'is_credit' => false,
            'payments' => [
                ['method' => 'transfer', 'amount' => 400000, 'reference' => 'TRX-900', 'cash_received' => 5000],
            ],
        ])->assertRedirect();

        $sale = Sale::withoutGlobalScopes()->with('payments')->findOrFail($quotation->fresh()->converted_sale_id);
        $payment = $sale->payments->first();
        $this->assertNotNull($payment);
        $this->assertSame('transfer', $payment->method->value);
        $this->assertSame('TRX-900', $payment->reference);
        $this->assertNull($payment->cash_received);
        $this->assertNull($payment->change_given);
    }

    public function test_quotations_create_renders_quick_customer_button_and_modal_and_supports_registered_or_manual_prospect(): void
    {
        $product = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'product_type' => 'standard',
            'name' => 'Bolso Urbano',
            'sku' => 'BOL-100',
            'cost_price' => 45000,
            'sale_price' => 95000,
            'tax_rate' => 0,
            'stock' => 12,
            'min_stock' => 2,
            'is_active' => true,
        ]);

        // Vista quotations/create renderiza el botón estándar + modal reutilizable + autocompletado
        $createResp = $this->actingAs($this->employee)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('quotations.create'));

        $createResp->assertOk()
            ->assertSee('id="btnOpenQuickCustomer"', false)
            ->assertSee('bi-person-plus', false)
            ->assertSee('data-bs-target="#quickCustomerModal"', false)
            ->assertSee('id="quickCustomerModal"', false)
            ->assertSee('initQuickCustomerModal')
            ->assertSee('initCustomerSearchAutocomplete');

        // 1. Crear cliente rápido vía POST /customers (JSON) y cotizar asociando ese cliente
        $quickResp = $this->actingAs($this->employee)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->postJson(route('customers.store'), [
                'name' => 'Valentina Rojas Rápida',
                'document' => '1144887766',
                'phone' => '3175554433',
                'email' => 'valentina@cali.co',
                'is_active' => true,
            ]);

        $quickResp->assertCreated()
            ->assertJsonFragment([
                'name' => 'Valentina Rojas Rápida',
                'document' => '1144887766',
                'phone' => '3175554433',
            ]);

        $registeredCustomerId = (int) $quickResp->json('id');

        $this->actingAs($this->employee)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('quotations.store'), [
                'customer_id' => $registeredCustomerId,
                'customer_name' => 'Valentina Rojas Rápida',
                'customer_document' => '1144887766',
                'customer_phone' => '3175554433',
                'valid_until' => now('America/Bogota')->addDays(15)->toDateString(),
                'items' => [
                    ['product_id' => $product->id, 'quantity' => 2],
                ],
            ])
            ->assertRedirect();

        $registeredQuotation = Quotation::withoutGlobalScopes()->latest('id')->firstOrFail();
        $this->assertSame($registeredCustomerId, $registeredQuotation->customer_id);
        $this->assertSame('Valentina Rojas Rápida', $registeredQuotation->customer_name);

        // 2. Cotización a prospecto manual sin cliente registrado sigue funcionando normalmente
        $this->actingAs($this->employee)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('quotations.store'), [
                'customer_id' => '',
                'customer_name' => 'Prospecto Manual Feria',
                'customer_document' => '901222333-4',
                'customer_phone' => '3160009988',
                'valid_until' => now('America/Bogota')->addDays(7)->toDateString(),
                'items' => [
                    ['product_id' => $product->id, 'quantity' => 1],
                ],
            ])
            ->assertRedirect();

        $manualQuotation = Quotation::withoutGlobalScopes()->latest('id')->firstOrFail();
        $this->assertNull($manualQuotation->customer_id);
        $this->assertSame('Prospecto Manual Feria', $manualQuotation->customer_name);
        $this->assertEquals(12.0, (float) $product->fresh()->stock);
    }
}
