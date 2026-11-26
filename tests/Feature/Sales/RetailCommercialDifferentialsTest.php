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
}
