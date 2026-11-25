<?php

namespace Tests\Feature\Sales;

use App\Models\Business;
use App\Models\Expense;
use App\Models\Product;
use App\Models\Role;
use App\Models\Sale;
use App\Models\User;
use App\Services\Dashboard\DashboardService;
use App\Services\Reports\ReportService;
use App\Services\Sales\SaleService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RetailVatDiscriminationTest extends TestCase
{
    use RefreshDatabase;

    protected Role $adminRole;
    protected Business $retailBusiness;
    protected Business $restaurantBusiness;
    protected User $retailAdmin;
    protected User $restaurantAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adminRole = Role::firstOrCreate(
            ['slug' => Role::ROLE_ADMIN],
            ['name' => 'Administrador']
        );

        $this->retailBusiness = Business::create([
            'name' => 'Tienda Retail Cali',
            'business_type' => 'retail',
            'status' => 'active',
            'is_active' => true,
        ]);

        $this->restaurantBusiness = Business::create([
            'name' => 'Restaurante Cali',
            'business_type' => 'restaurant',
            'status' => 'active',
            'is_active' => true,
        ]);

        $this->retailAdmin = User::factory()->create(['email' => 'admin-retail-vat@example.com']);
        $this->retailBusiness->users()->attach($this->retailAdmin->id, [
            'role_id' => $this->adminRole->id,
            'is_active' => true,
        ]);

        $this->restaurantAdmin = User::factory()->create(['email' => 'admin-rest-vat@example.com']);
        $this->restaurantBusiness->users()->attach($this->restaurantAdmin->id, [
            'role_id' => $this->adminRole->id,
            'is_active' => true,
        ]);
    }

    public function test_retail_business_can_enable_and_configure_vat_in_my_business_while_restaurant_remains_unaffected(): void
    {
        // Negocio por defecto inicia con IVA deshabilitado y defaults retrocompatibles en BD
        $this->retailBusiness->refresh();
        $this->assertFalse($this->retailBusiness->isVatResponsible());
        $this->assertEquals(19.0, (float) $this->retailBusiness->default_tax_rate);
        $this->assertTrue((bool) $this->retailBusiness->tax_included);

        // Retail ve la tarjeta tributaria en Mi Negocio y puede activarla
        $editRetail = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('businesses.edit'));

        $editRetail->assertOk()
            ->assertSee('Configuración Tributaria (IVA)');

        $updateRetail = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->put(route('businesses.update'), [
                'name' => 'Tienda Retail Cali',
                'tax_enabled' => '1',
                'default_tax_rate' => '5',
                'tax_included' => '0',
            ]);

        $updateRetail->assertRedirect(route('businesses.edit'));
        $this->retailBusiness->refresh();

        $this->assertTrue($this->retailBusiness->isVatResponsible());
        $this->assertEquals(5.0, (float) $this->retailBusiness->default_tax_rate);
        $this->assertFalse((bool) $this->retailBusiness->tax_included);

        // Restaurante NO muestra tarjeta IVA y aunque se envíe en el POST el backend lo fuerza a false
        $editRest = $this->actingAs($this->restaurantAdmin)
            ->withSession(['current_business_id' => $this->restaurantBusiness->id])
            ->get(route('businesses.edit'));

        $editRest->assertOk()
            ->assertDontSee('Configuración Tributaria (IVA)');

        $this->actingAs($this->restaurantAdmin)
            ->withSession(['current_business_id' => $this->restaurantBusiness->id])
            ->put(route('businesses.update'), [
                'name' => 'Restaurante Cali',
                'tax_enabled' => '1',
                'default_tax_rate' => '19',
                'tax_included' => '0',
            ])
            ->assertRedirect(route('businesses.edit'));

        $this->restaurantBusiness->refresh();
        $this->assertFalse($this->restaurantBusiness->isVatResponsible());
    }

    public function test_sale_with_vat_included_calculates_exact_base_and_iva_with_and_without_discount(): void
    {
        $this->retailBusiness->update([
            'tax_enabled' => true,
            'default_tax_rate' => 19.00,
            'tax_included' => true,
        ]);

        $product = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Camiseta Estampada',
            'sku' => 'CAM-119',
            'sale_price' => 119000,
            'cost_price' => 50000,
            'tax_rate' => 19.00,
            'stock' => 20,
            'is_active' => true,
        ]);

        // 1. Venta sin descuento: 119.000 IVA incluido -> Base 100.000, IVA 19.000, Total 119.000
        $resNoDiscount = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('sales.store'), [
                'sale_date' => Carbon::now('America/Bogota')->format('Y-m-d\TH:i'),
                'discount_percentage' => 0,
                'items' => [
                    ['product_id' => $product->id, 'quantity' => 1],
                ],
                'payments' => [
                    ['method' => 'cash', 'amount' => 119000, 'cash_received' => 120000],
                ],
            ]);

        $resNoDiscount->assertRedirect();
        $sale1 = Sale::withoutGlobalScopes()->latest('id')->firstOrFail();

        $this->assertEquals(119000.0, (float) $sale1->subtotal);
        $this->assertEquals(100000.0, (float) $sale1->tax_base);
        $this->assertEquals(19000.0, (float) $sale1->tax_iva);
        $this->assertTrue((bool) $sale1->tax_included);
        $this->assertEquals(119000.0, (float) $sale1->total);

        $detail1 = $sale1->details()->firstOrFail();
        $this->assertEquals(19.0, (float) $detail1->tax_rate);
        $this->assertEquals(100000.0, (float) $detail1->base_amount);
        $this->assertEquals(19000.0, (float) $detail1->tax_amount);

        // 2. Venta con descuento 10%: Subtotal 119.000, Desc 11.900 -> Neto 107.100 -> Base 90.000, IVA 17.100
        $resWithDiscount = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('sales.store'), [
                'sale_date' => Carbon::now('America/Bogota')->format('Y-m-d\TH:i'),
                'discount_percentage' => 10,
                'items' => [
                    ['product_id' => $product->id, 'quantity' => 1],
                ],
                'payments' => [
                    ['method' => 'transfer', 'amount' => 107100],
                ],
            ]);

        $resWithDiscount->assertRedirect();
        $sale2 = Sale::withoutGlobalScopes()->latest('id')->firstOrFail();

        $this->assertEquals(119000.0, (float) $sale2->subtotal);
        $this->assertEquals(11900.0, (float) $sale2->discount);
        $this->assertEquals(90000.0, (float) $sale2->tax_base);
        $this->assertEquals(17100.0, (float) $sale2->tax_iva);
        $this->assertEquals(107100.0, (float) $sale2->total);
    }

    public function test_sale_with_vat_excluded_adds_iva_on_top_of_discounted_base(): void
    {
        $this->retailBusiness->update([
            'tax_enabled' => true,
            'default_tax_rate' => 19.00,
            'tax_included' => false,
        ]);

        // Producto hereda default_tax_rate = 19% cuando tax_rate es NULL
        $product = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Zapatos Cuero',
            'sku' => 'ZAP-BASE',
            'sale_price' => 100000,
            'cost_price' => 45000,
            'tax_rate' => null,
            'stock' => 10,
            'is_active' => true,
        ]);

        // Base 100.000 con descuento 10% = 90.000 + IVA 19% (17.100) = Total 107.100
        $res = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('sales.store'), [
                'sale_date' => Carbon::now('America/Bogota')->format('Y-m-d\TH:i'),
                'discount_percentage' => 10,
                'items' => [
                    ['product_id' => $product->id, 'quantity' => 1],
                ],
                'payments' => [
                    ['method' => 'card', 'amount' => 107100],
                ],
            ]);

        $res->assertRedirect();
        $sale = Sale::withoutGlobalScopes()->latest('id')->firstOrFail();

        $this->assertEquals(100000.0, (float) $sale->subtotal);
        $this->assertEquals(10000.0, (float) $sale->discount);
        $this->assertEquals(90000.0, (float) $sale->tax_base);
        $this->assertEquals(17100.0, (float) $sale->tax_iva);
        $this->assertFalse((bool) $sale->tax_included);
        $this->assertEquals(107100.0, (float) $sale->total);

        $detail = $sale->details()->firstOrFail();
        $this->assertEquals(19.0, (float) $detail->tax_rate);
        $this->assertEquals(90000.0, (float) $detail->base_amount);
        $this->assertEquals(17100.0, (float) $detail->tax_amount);
    }

    public function test_mixed_vat_rates_19_5_and_0_produce_exact_line_snapshots_receipt_breakdown_and_sales_report(): void
    {
        $this->retailBusiness->update([
            'tax_enabled' => true,
            'default_tax_rate' => 19.00,
            'tax_included' => true,
        ]);

        $prod19 = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Audífonos BT',
            'sku' => 'AUD-19',
            'sale_price' => 119000,
            'cost_price' => 50000,
            'tax_rate' => 19.00,
            'stock' => 10,
            'is_active' => true,
        ]);

        $prod5 = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Café Orgánico 500g',
            'sku' => 'CAF-05',
            'sale_price' => 21000,
            'cost_price' => 11000,
            'tax_rate' => 5.00,
            'stock' => 10,
            'is_active' => true,
        ]);

        $prod0 = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Cuaderno Escolar Exento',
            'sku' => 'CUA-00',
            'sale_price' => 15000,
            'cost_price' => 8000,
            'tax_rate' => 0.00,
            'stock' => 10,
            'is_active' => true,
        ]);

        // Total: 119.000 (Base 100k + IVA 19k) + 21.000 (Base 20k + IVA 1k) + 15.000 (Base 15k + IVA 0) = 155.000
        // Base Total = 135.000, IVA Total = 20.000
        $sale = app(SaleService::class)->processSale(
            data: [
                'sale_date' => Carbon::now('America/Bogota')->format('Y-m-d H:i:s'),
                'discount_percentage' => 0,
                'items' => [
                    ['product_id' => $prod19->id, 'quantity' => 1],
                    ['product_id' => $prod5->id, 'quantity' => 1],
                    ['product_id' => $prod0->id, 'quantity' => 1],
                ],
                'payments' => [
                    ['method' => 'cash', 'amount' => 155000, 'cash_received' => 160000],
                ],
            ],
            businessId: $this->retailBusiness->id,
            userId: $this->retailAdmin->id
        );

        $this->assertEquals(135000.0, (float) $sale->tax_base);
        $this->assertEquals(20000.0, (float) $sale->tax_iva);
        $this->assertEquals(155000.0, (float) $sale->total);

        $breakdown = $sale->ivaBreakdownByRate();
        $this->assertCount(3, $breakdown);
        $this->assertSame(19.0, $breakdown[0]['rate']);
        $this->assertSame(100000.0, $breakdown[0]['base_amount']);
        $this->assertSame(19000.0, $breakdown[0]['tax_amount']);
        $this->assertSame(5.0, $breakdown[1]['rate']);
        $this->assertSame(20000.0, $breakdown[1]['base_amount']);
        $this->assertSame(1000.0, $breakdown[1]['tax_amount']);
        $this->assertSame(0.0, $breakdown[2]['rate']);
        $this->assertSame(15000.0, $breakdown[2]['base_amount']);
        $this->assertSame(0.0, $breakdown[2]['tax_amount']);

        // Verificar vistas show, tirilla térmica 80mm e impresión carta
        $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('sales.show', $sale))
            ->assertOk()
            ->assertSee('Base Gravable')
            ->assertSee('Resumen Tributario (IVA)');

        $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('sales.print.receipt', $sale))
            ->assertOk()
            ->assertSee('Responsable de IVA')
            ->assertSee('19%')
            ->assertSee('5%')
            ->assertSee('0%');

        $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('sales.print.invoice', $sale))
            ->assertOk()
            ->assertSee('Responsable de IVA')
            ->assertSee('Base Gravable')
            ->assertSee('19%')
            ->assertSee('5%')
            ->assertSee('0%');

        // Reporte de ventas + CSV export
        $report = app(ReportService::class)->getSalesReport($this->retailBusiness->id);
        $this->assertEquals(135000.0, $report['total_tax_base']);
        $this->assertEquals(20000.0, $report['total_tax_iva']);

        $csvResponse = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('reports.sales', ['export' => 'csv']));

        $csvResponse->assertOk();
        $csvContent = $csvResponse->getContent();
        $this->assertStringContainsString('Base Gravable', $csvContent);
        $this->assertStringContainsString('IVA', $csvContent);
        $this->assertStringContainsString('135000', $csvContent);
        $this->assertStringContainsString('20000', $csvContent);
    }

    public function test_dashboard_estimated_net_profit_excludes_collected_vat_and_historical_sales_remain_immutable_when_settings_change(): void
    {
        $this->retailBusiness->update([
            'tax_enabled' => true,
            'default_tax_rate' => 19.00,
            'tax_included' => true,
        ]);

        $product = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Reloj Digital',
            'sku' => 'REL-19',
            'sale_price' => 119000,
            'cost_price' => 40000,
            'tax_rate' => 19.00,
            'stock' => 10,
            'is_active' => true,
        ]);

        $sale = app(SaleService::class)->processSale(
            data: [
                'sale_date' => Carbon::now('America/Bogota')->format('Y-m-d H:i:s'),
                'discount_percentage' => 0,
                'items' => [
                    ['product_id' => $product->id, 'quantity' => 1],
                ],
                'payments' => [
                    ['method' => 'cash', 'amount' => 119000, 'cash_received' => 119000],
                ],
            ],
            businessId: $this->retailBusiness->id,
            userId: $this->retailAdmin->id
        );

        Expense::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'created_by' => $this->retailAdmin->id,
            'description' => 'Arriendo Local',
            'category' => \App\Enums\ExpenseCategory::Rent->value,
            'amount' => 20000,
            'issue_date' => Carbon::now('America/Bogota')->toDateString(),
            'paid_at' => Carbon::now('America/Bogota')->toDateString(),
            'status' => 'paid',
        ]);

        // Utilidad neta estimada: Ventas (119.000) - IVA recaudado (19.000) - Gastos (20.000) = 80.000
        $metrics = app(DashboardService::class)->getMetrics($this->retailBusiness->id, true);
        $this->assertEquals(19000.0, $metrics['month_iva_total']);
        $this->assertEquals(80000.0, $metrics['estimated_net_profit']);

        // Cambiar configuración del negocio posteriormente NO altera la venta histórica
        $this->retailBusiness->update([
            'tax_enabled' => false,
            'default_tax_rate' => 5.00,
            'tax_included' => false,
        ]);
        $product->update(['tax_rate' => 0.00, 'sale_price' => 50000]);

        $sale->refresh();
        $detail = $sale->details()->firstOrFail();

        $this->assertEquals(100000.0, (float) $sale->tax_base);
        $this->assertEquals(19000.0, (float) $sale->tax_iva);
        $this->assertTrue((bool) $sale->tax_included);
        $this->assertEquals(19.0, (float) $detail->tax_rate);
        $this->assertEquals(100000.0, (float) $detail->base_amount);
        $this->assertEquals(19000.0, (float) $detail->tax_amount);
    }
}
