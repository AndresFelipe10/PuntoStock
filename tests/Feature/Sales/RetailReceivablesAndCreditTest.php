<?php

namespace Tests\Feature\Sales;

use App\Mail\DailyBusinessSummaryMail;
use App\Models\Business;
use App\Models\CreditPayment;
use App\Models\CreditPaymentLine;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\Product;
use App\Models\Role;
use App\Models\Sale;
use App\Models\User;
use App\Services\DailySummaryService;
use App\Services\Reports\ReportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class RetailReceivablesAndCreditTest extends TestCase
{
    use RefreshDatabase;

    protected Role $adminRole;
    protected Role $employeeRole;
    protected Business $retailBusiness;
    protected Business $restaurantBusiness;
    protected User $retailAdmin;
    protected User $retailEmployee;
    protected User $restaurantAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adminRole = Role::firstOrCreate(
            ['slug' => Role::ROLE_ADMIN],
            ['name' => 'Administrador']
        );

        $this->employeeRole = Role::firstOrCreate(
            ['slug' => Role::ROLE_EMPLOYEE],
            ['name' => 'Empleado']
        );

        $this->retailBusiness = Business::create([
            'name' => 'Comercializadora Retail Cali',
            'business_type' => 'retail',
            'tax_enabled' => true,
            'default_tax_rate' => 19.00,
            'tax_included' => true,
            'status' => 'active',
            'is_active' => true,
        ]);

        $this->restaurantBusiness = Business::create([
            'name' => 'Restaurante Sabor Cali',
            'business_type' => 'restaurant',
            'status' => 'active',
            'is_active' => true,
        ]);

        $this->retailAdmin = User::factory()->create(['email' => 'admin-retail-credit@example.com']);
        $this->retailBusiness->users()->attach($this->retailAdmin->id, [
            'role_id' => $this->adminRole->id,
            'is_active' => true,
        ]);

        $this->retailEmployee = User::factory()->create(['email' => 'emp-retail-credit@example.com']);
        $this->retailBusiness->users()->attach($this->retailEmployee->id, [
            'role_id' => $this->employeeRole->id,
            'is_active' => true,
        ]);

        $this->restaurantAdmin = User::factory()->create(['email' => 'admin-rest-credit@example.com']);
        $this->restaurantBusiness->users()->attach($this->restaurantAdmin->id, [
            'role_id' => $this->adminRole->id,
            'is_active' => true,
        ]);
    }

    public function test_credit_sale_requires_real_customer_and_rejects_consumidor_final_and_restaurant_businesses(): void
    {
        $product = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Licuadora Industrial',
            'sku' => 'LIC-001',
            'sale_price' => 200000,
            'cost_price' => 100000,
            'tax_rate' => 19.00,
            'stock' => 10,
            'is_active' => true,
        ]);

        $consumidorFinal = Customer::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'CONSUMIDOR FINAL',
            'document' => '222222222222',
            'is_active' => true,
        ]);

        $realCustomer = Customer::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Carlos Ramírez',
            'document' => '1144001234',
            'phone' => '3151234567',
            'is_active' => true,
        ]);

        // 1. Rechaza venta a crédito con customer_id null (Consumidor Final implícito)
        $resNull = $this->actingAs($this->retailEmployee)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('sales.store'), [
                'sale_date' => Carbon::now('America/Bogota')->format('Y-m-d\TH:i'),
                'discount_percentage' => 0,
                'is_credit' => '1',
                'due_date' => Carbon::now('America/Bogota')->addDays(15)->toDateString(),
                'items' => [['product_id' => $product->id, 'quantity' => 1]],
            ]);
        $resNull->assertSessionHasErrors('customer_id');

        // 2. Rechaza venta a crédito con documento 222222222222
        $resCf = $this->actingAs($this->retailEmployee)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('sales.store'), [
                'sale_date' => Carbon::now('America/Bogota')->format('Y-m-d\TH:i'),
                'customer_id' => $consumidorFinal->id,
                'discount_percentage' => 0,
                'is_credit' => '1',
                'due_date' => Carbon::now('America/Bogota')->addDays(15)->toDateString(),
                'items' => [['product_id' => $product->id, 'quantity' => 1]],
            ]);
        $resCf->assertSessionHasErrors('customer_id');

        // 3. Rechaza abono inicial >= total de la venta
        $resFullPaid = $this->actingAs($this->retailEmployee)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('sales.store'), [
                'sale_date' => Carbon::now('America/Bogota')->format('Y-m-d\TH:i'),
                'customer_id' => $realCustomer->id,
                'discount_percentage' => 0,
                'is_credit' => '1',
                'due_date' => Carbon::now('America/Bogota')->addDays(15)->toDateString(),
                'items' => [['product_id' => $product->id, 'quantity' => 1]],
                'payments' => [
                    ['method' => 'cash', 'amount' => 200000, 'cash_received' => 200000],
                ],
            ]);
        $resFullPaid->assertSessionHasErrors('payments');

        // 4. Negocio tipo restaurante recibe 403 en /receivables
        $this->actingAs($this->restaurantAdmin)
            ->withSession(['current_business_id' => $this->restaurantBusiness->id])
            ->get(route('receivables.index'))
            ->assertForbidden();
    }

    public function test_credit_sale_with_initial_payment_and_partial_and_final_abonos_updates_balance_and_receipts(): void
    {
        $product = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Batería de Cocina',
            'sku' => 'BAT-200',
            'sale_price' => 200000,
            'cost_price' => 110000,
            'tax_rate' => 19.00,
            'stock' => 10,
            'is_active' => true,
        ]);

        $customer = Customer::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'María Fernanda López',
            'document' => '1130654321',
            'phone' => '3109876543',
            'is_active' => true,
        ]);

        // 1. Venta a crédito por $200.000 (IVA incluido) con $50.000 abono inicial en efectivo
        $dueDate = Carbon::now('America/Bogota')->addDays(15)->toDateString();
        $resSale = $this->actingAs($this->retailEmployee)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('sales.store'), [
                'sale_date' => Carbon::now('America/Bogota')->format('Y-m-d\TH:i'),
                'customer_id' => $customer->id,
                'discount_percentage' => 0,
                'is_credit' => '1',
                'due_date' => $dueDate,
                'items' => [['product_id' => $product->id, 'quantity' => 1]],
                'payments' => [
                    ['method' => 'cash', 'amount' => 50000, 'cash_received' => 50000],
                ],
            ]);

        $resSale->assertRedirect();
        $sale = Sale::withoutGlobalScopes()->latest('id')->firstOrFail();

        $this->assertTrue((bool) $sale->is_credit);
        $this->assertSame('credit', $sale->payment_method);
        $this->assertSame('partial', $sale->payment_status);
        $this->assertEquals(50000.0, (float) $sale->paid_amount);
        $this->assertEquals(150000.0, (float) $sale->balance);
        $this->assertGreaterThan(0, (float) $sale->tax_iva);

        // Tirilla térmica 80 mm de factura a crédito renderiza OK con saldo pendiente y firma
        $this->actingAs($this->retailEmployee)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('sales.print.receipt', $sale))
            ->assertOk()
            ->assertSee('CRÉDITO')
            ->assertSee('SALDO PENDIENTE')
            ->assertSee('150.000');

        // 2. Abono 1: $60.000 vía Nequi -> se normaliza a transfer + ref Nequi, balance = 90.000
        $resAb1 = $this->actingAs($this->retailEmployee)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('receivables.payments.store', $sale), [
                'amount' => 60000,
                'method' => 'nequi',
            ]);
        $resAb1->assertRedirect();

        $sale->refresh();
        $cp1 = CreditPayment::withoutGlobalScopes()->orderBy('id')->firstOrFail();
        $this->assertStringStartsWith('ABN-', $cp1->receipt_number);
        $this->assertStringEndsWith('-0001', $cp1->receipt_number);
        $this->assertSame('transfer', $cp1->method);
        $this->assertSame('Nequi', $cp1->reference);
        $this->assertEquals(110000.0, (float) $sale->paid_amount);
        $this->assertEquals(90000.0, (float) $sale->balance);
        $this->assertSame('partial', $sale->payment_status);

        // 3. Abono 2 (final): $90.000 efectivo con $100.000 recibido ($10.000 vuelto) -> balance = 0, paid
        $resAb2 = $this->actingAs($this->retailEmployee)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('receivables.payments.store', $sale), [
                'amount' => 90000,
                'method' => 'cash',
                'cash_received' => 100000,
            ]);
        $resAb2->assertRedirect();

        $sale->refresh();
        $cp2 = CreditPayment::withoutGlobalScopes()->latest('id')->firstOrFail();
        $this->assertStringEndsWith('-0002', $cp2->receipt_number);
        $this->assertEquals(100000.0, (float) $cp2->cash_received);
        $this->assertEquals(10000.0, (float) $cp2->change_given);
        $this->assertEquals(200000.0, (float) $sale->paid_amount);
        $this->assertEquals(0.0, (float) $sale->balance);
        $this->assertSame('paid', $sale->payment_status);

        // Comprobante térmico 80 mm de abono ABN-... renderiza OK
        $this->actingAs($this->retailEmployee)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('receivables.payments.print-receipt', $cp2))
            ->assertOk()
            ->assertSee($cp2->receipt_number)
            ->assertSee('COMPROBANTE DE ABONO')
            ->assertSee('FACTURA SALDADA');
    }

    public function test_credit_limit_enforcement_blocks_excess_debt_and_whatsapp_url_formats_colombian_phones(): void
    {
        $product = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Horno Eléctrico',
            'sku' => 'HOR-100',
            'sale_price' => 100000,
            'cost_price' => 50000,
            'tax_rate' => 0.00,
            'stock' => 10,
            'is_active' => true,
        ]);

        // Empleado NO puede definir credit_limit; Admin SÍ puede
        $customer = Customer::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Pedro Gómez',
            'document' => '1144998877',
            'phone' => '315 123-4567',
            'credit_limit' => 150000,
            'is_active' => true,
        ]);

        $this->assertSame('573151234567', $customer->whatsappPhone());
        $waUrl = $customer->whatsappReminderUrl('Hola Pedro');
        $this->assertNotNull($waUrl);
        $this->assertStringStartsWith('https://wa.me/573151234567?text=', $waUrl);

        $customerSinTel = Customer::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Cliente Tel Corto',
            'phone' => '5551234',
            'is_active' => true,
        ]);
        $this->assertNull($customerSinTel->whatsappPhone());
        $this->assertNull($customerSinTel->whatsappReminderUrl('Hola'));

        // Primera venta a crédito por $100.000 (deuda pasa a $100.000, disponible $50.000)
        $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('sales.store'), [
                'sale_date' => Carbon::now('America/Bogota')->format('Y-m-d\TH:i'),
                'customer_id' => $customer->id,
                'discount_percentage' => 0,
                'is_credit' => '1',
                'due_date' => Carbon::now('America/Bogota')->addDays(15)->toDateString(),
                'items' => [['product_id' => $product->id, 'quantity' => 1]],
            ])
            ->assertRedirect();

        $this->assertEquals(100000.0, $customer->activeDebt());

        // Segunda venta a crédito sin abono por $100.000 excede el cupo ($150.000) -> bloqueada
        $resExcess = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('sales.store'), [
                'sale_date' => Carbon::now('America/Bogota')->format('Y-m-d\TH:i'),
                'customer_id' => $customer->id,
                'discount_percentage' => 0,
                'is_credit' => '1',
                'due_date' => Carbon::now('America/Bogota')->addDays(15)->toDateString(),
                'items' => [['product_id' => $product->id, 'quantity' => 1]],
            ]);
        $resExcess->assertSessionHasErrors('payments');
        $this->assertEquals(1, Sale::withoutGlobalScopes()->where('customer_id', $customer->id)->count());
    }

    public function test_cash_register_separates_credit_pending_balance_and_includes_credit_payments_in_real_drawer(): void
    {
        $prod100 = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Producto Contado 100k',
            'sku' => 'CON-100',
            'sale_price' => 100000,
            'cost_price' => 50000,
            'stock' => 20,
            'is_active' => true,
        ]);

        $prod200 = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Producto Crédito 200k',
            'sku' => 'CRE-200',
            'sale_price' => 200000,
            'cost_price' => 100000,
            'stock' => 20,
            'is_active' => true,
        ]);

        $customer = Customer::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Ana María Torres',
            'document' => '1099887766',
            'is_active' => true,
        ]);

        $day1 = Carbon::now('America/Bogota')->subDays(10);
        $day10 = Carbon::now('America/Bogota');

        // Día 1: Venta contado $100.000 efectivo
        $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('sales.store'), [
                'sale_date' => $day1->format('Y-m-d\TH:i'),
                'discount_percentage' => 0,
                'items' => [['product_id' => $prod100->id, 'quantity' => 1]],
                'payments' => [['method' => 'cash', 'amount' => 100000, 'cash_received' => 100000]],
            ])->assertRedirect();

        // Día 1: Venta crédito $200.000 con $50.000 abono inicial efectivo ($150.000 fiado)
        $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('sales.store'), [
                'sale_date' => $day1->format('Y-m-d\TH:i'),
                'customer_id' => $customer->id,
                'discount_percentage' => 0,
                'is_credit' => '1',
                'due_date' => $day10->copy()->addDays(5)->toDateString(),
                'items' => [['product_id' => $prod200->id, 'quantity' => 1]],
                'payments' => [['method' => 'cash', 'amount' => 50000, 'cash_received' => 50000]],
            ])->assertRedirect();

        $creditSale = Sale::withoutGlobalScopes()->where('is_credit', true)->latest('id')->firstOrFail();

        // Día 1: Gasto operativo en efectivo $20.000
        Expense::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'created_by' => $this->retailAdmin->id,
            'description' => 'Domicilios menores',
            'category' => \App\Enums\ExpenseCategory::Other->value,
            'amount' => 20000,
            'issue_date' => $day1->toDateString(),
            'paid_at' => $day1->toDateString(),
            'payment_method' => 'cash',
            'status' => 'paid',
        ]);

        // Día 10: Abonos de cartera ($90.000 efectivo + $60.000 Nequi)
        app(\App\Services\Sales\CreditService::class)->registerPayment($creditSale, [
            'amount' => 90000,
            'method' => 'cash',
            'payment_date' => $day10->format('Y-m-d H:i:s'),
        ], $this->retailAdmin);

        app(\App\Services\Sales\CreditService::class)->registerPayment($creditSale, [
            'amount' => 60000,
            'method' => 'nequi',
            'payment_date' => $day10->format('Y-m-d H:i:s'),
        ], $this->retailAdmin);

        $reportService = app(ReportService::class);

        // Validar Día 1: efectivo real $150.000 - gasto $20.000 = $130.000 (NO $280.000)
        $reportDay1 = $reportService->getCashRegisterReport($this->retailBusiness->id, [
            'period_type' => 'daily',
            'date' => $day1->toDateString(),
        ]);
        $this->assertEquals(150000.0, $reportDay1['cash_collected']);
        $this->assertEquals(130000.0, $reportDay1['net_cash_in_drawer']);
        $this->assertEquals(150000.0, $reportDay1['credit_pending_sales']);
        $this->assertEquals(0.0, $reportDay1['credit_payments_total']);

        // Validar Día 10: sin ventas nuevas + abonos $150.000 ($90.000 cash + $60.000 transfer)
        $reportDay10 = $reportService->getCashRegisterReport($this->retailBusiness->id, [
            'period_type' => 'daily',
            'date' => $day10->toDateString(),
        ]);
        $this->assertEquals(150000.0, $reportDay10['credit_payments_total']);
        $this->assertEquals(90000.0, $reportDay10['cash_collected']);
        $this->assertEquals(60000.0, $reportDay10['digital_collected']);
        $this->assertEquals(150000.0, $reportDay10['total_collected']);
    }

    public function test_cannot_cancel_credit_sale_with_active_abonos_until_admin_cancels_abonos_first(): void
    {
        $product = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Televisor Smart 43',
            'sku' => 'TV-043',
            'sale_price' => 150000,
            'cost_price' => 90000,
            'stock' => 5,
            'is_active' => true,
        ]);

        $customer = Customer::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Jorge Eliecer',
            'document' => '16777888',
            'is_active' => true,
        ]);

        $sale = app(\App\Services\Sales\SaleService::class)->processSale([
            'sale_date' => Carbon::now('America/Bogota')->format('Y-m-d H:i:s'),
            'customer_id' => $customer->id,
            'discount_percentage' => 0,
            'is_credit' => true,
            'due_date' => Carbon::now('America/Bogota')->addDays(15)->toDateString(),
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payments' => [['method' => 'cash', 'amount' => 50000, 'cash_received' => 50000]],
        ], $this->retailBusiness->id, $this->retailAdmin->id);

        $cp = app(\App\Services\Sales\CreditService::class)->registerPayment($sale, [
            'amount' => 40000,
            'method' => 'cash',
        ], $this->retailEmployee);

        $sale->refresh();
        $this->assertEquals(90000.0, (float) $sale->paid_amount);
        $this->assertEquals(60000.0, (float) $sale->balance);

        // 1. Intento de anular factura mientras tiene abono activo -> bloqueado
        $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->delete(route('sales.destroy', $sale))
            ->assertRedirect();

        $sale->refresh();
        $this->assertSame('completed', $sale->status);

        // 2. Empleado NO puede anular abono (403)
        $this->actingAs($this->retailEmployee)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->delete(route('receivables.payments.destroy', $cp))
            ->assertForbidden();

        // 3. Admin anula abono -> balance regresa exactamente a $100.000
        $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->delete(route('receivables.payments.destroy', $cp))
            ->assertRedirect();

        $sale->refresh();
        $cp->refresh();
        $this->assertSame('cancelled', $cp->status);
        $this->assertEquals(50000.0, (float) $sale->paid_amount);
        $this->assertEquals(100000.0, (float) $sale->balance);
        $this->assertSame('partial', $sale->payment_status);

        // 4. Ahora sí se puede anular la factura y se restaura el stock
        $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->delete(route('sales.destroy', $sale))
            ->assertRedirect(route('sales.index'));

        $sale->refresh();
        $product->refresh();
        $this->assertSame('cancelled', $sale->status);
        $this->assertEquals(0.0, (float) $sale->balance);
        $this->assertEquals(5.0, (float) $product->stock);
    }

    public function test_nightly_summary_includes_receivables_block_only_for_retail_with_portfolio_and_not_restaurant(): void
    {
        Mail::fake();

        $customer = Customer::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Cliente Cartera Mail',
            'document' => '1144112233',
            'is_active' => true,
        ]);

        $product = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Impresora POS',
            'sku' => 'IMP-01',
            'sale_price' => 300000,
            'cost_price' => 150000,
            'stock' => 10,
            'is_active' => true,
        ]);

        $sale = app(\App\Services\Sales\SaleService::class)->processSale([
            'sale_date' => Carbon::now('America/Bogota')->subDays(20)->format('Y-m-d H:i:s'),
            'customer_id' => $customer->id,
            'discount_percentage' => 0,
            'is_credit' => true,
            'due_date' => Carbon::now('America/Bogota')->subDays(2)->toDateString(),
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ], $this->retailBusiness->id, $this->retailAdmin->id);

        app(\App\Services\Sales\CreditService::class)->registerPayment($sale, [
            'amount' => 100000,
            'method' => 'cash',
            'payment_date' => Carbon::now('America/Bogota')->format('Y-m-d H:i:s'),
        ], $this->retailAdmin);

        $summaryRetail = app(DailySummaryService::class)->generateSummary($this->retailBusiness);
        $this->assertNotNull($summaryRetail['receivables_summary']);
        $this->assertEquals(100000.0, $summaryRetail['receivables_summary']['collected_today']);
        $this->assertEquals(200000.0, $summaryRetail['receivables_summary']['total_active_balance']);
        $this->assertEquals(200000.0, $summaryRetail['receivables_summary']['overdue_balance']);

        $htmlRetail = (new DailyBusinessSummaryMail($summaryRetail, $this->retailBusiness))->render();
        $this->assertStringContainsString('Estado de Cartera', $htmlRetail);
        $this->assertStringContainsString('$100.000', $htmlRetail);
        $this->assertStringContainsString('$200.000', $htmlRetail);

        $summaryRest = app(DailySummaryService::class)->generateSummary($this->restaurantBusiness);
        $this->assertNull($summaryRest['receivables_summary']);
        $htmlRest = (new DailyBusinessSummaryMail($summaryRest, $this->restaurantBusiness))->render();
        $this->assertStringNotContainsString('Estado de Cartera', $htmlRest);
    }

    public function test_credit_sale_for_quick_customer_without_document_preserves_real_name_in_sales_receivables_and_whatsapp(): void
    {
        $product = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Mouse Inalámbrico',
            'sku' => 'MOU-001',
            'sale_price' => 40000,
            'cost_price' => 20000,
            'tax_rate' => 0.00,
            'stock' => 20,
            'is_active' => true,
        ]);

        // 1. Crear cliente vía POST /customers (JSON AJAX, simulando Crear Cliente Rápido sin cédula)
        $custResponse = $this->actingAs($this->retailEmployee)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->postJson(route('customers.store'), [
                'name' => 'Beto Asaber',
                'document' => null,
                'phone' => '3163765939',
                'is_active' => true,
            ]);

        $custResponse->assertCreated()
            ->assertJsonPath('name', 'Beto Asaber')
            ->assertJsonPath('document', null);

        $customerId = (int) $custResponse->json('id');
        $customer = Customer::withoutGlobalScopes()->findOrFail($customerId);
        $this->assertNull($customer->document);

        // 2. Registrar venta a crédito de $40.000 asociada a Beto Asaber (sin abono inicial)
        $this->actingAs($this->retailEmployee)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('sales.store'), [
                'sale_date' => Carbon::now('America/Bogota')->format('Y-m-d\TH:i'),
                'customer_id' => $customer->id,
                'discount_percentage' => 0,
                'is_credit' => '1',
                'due_date' => Carbon::now('America/Bogota')->addDays(15)->toDateString(),
                'items' => [['product_id' => $product->id, 'quantity' => 1]],
            ])
            ->assertRedirect();

        $creditSale = Sale::withoutGlobalScopes()->where('customer_id', $customer->id)->latest('id')->firstOrFail();

        // Certificar persistencia exacta sin sobrescritura de CONSUMIDOR FINAL / 222222222222
        $this->assertSame($customer->id, $creditSale->customer_id);
        $this->assertSame('Beto Asaber', $creditSale->getRawOriginal('customer_name'));
        $this->assertNull($creditSale->getRawOriginal('customer_document'));
        $this->assertNull($creditSale->display_customer_document);

        // 3. Registrar abono parcial de $20.000 -> balance = $20.000
        $this->actingAs($this->retailEmployee)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('receivables.payments.store', $creditSale), [
                'amount' => 20000,
                'method' => 'cash',
            ])
            ->assertRedirect();

        // 4. Certificar vista Por Facturas en /receivables y enlace WhatsApp con saldo exacto ($20.000)
        $receivablesView = $this->actingAs($this->retailEmployee)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('receivables.index'));

        $receivablesView->assertOk()
            ->assertSee('Beto Asaber')
            ->assertSee('Sin documento')
            ->assertDontSee('CONSUMIDOR FINAL')
            ->assertDontSee('222222222222');

        $expectedEncodedGreeting = rawurlencode('Hola Beto Asaber');
        $expectedEncodedBalance = rawurlencode('$20.000');
        $receivablesView->assertSee($expectedEncodedGreeting, false);
        $receivablesView->assertSee($expectedEncodedBalance, false);

        // 5. Venta de CONTADO a cliente nominal sin documento conserva su nombre y document = null;
        //    Venta sin customer_id conserva CONSUMIDOR FINAL / 222222222222.
        $this->actingAs($this->retailEmployee)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('sales.store'), [
                'sale_date' => Carbon::now('America/Bogota')->format('Y-m-d\TH:i'),
                'customer_id' => $customer->id,
                'discount_percentage' => 0,
                'items' => [['product_id' => $product->id, 'quantity' => 1]],
                'payments' => [['method' => 'cash', 'amount' => 40000, 'cash_received' => 40000]],
            ])
            ->assertRedirect();

        $cashNominalSale = Sale::withoutGlobalScopes()->where('customer_id', $customer->id)->where('is_credit', false)->latest('id')->firstOrFail();
        $this->assertSame('Beto Asaber', $cashNominalSale->getRawOriginal('customer_name'));
        $this->assertNull($cashNominalSale->getRawOriginal('customer_document'));

        $this->actingAs($this->retailEmployee)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('sales.store'), [
                'sale_date' => Carbon::now('America/Bogota')->format('Y-m-d\TH:i'),
                'discount_percentage' => 0,
                'items' => [['product_id' => $product->id, 'quantity' => 1]],
                'payments' => [['method' => 'cash', 'amount' => 40000, 'cash_received' => 40000]],
            ])
            ->assertRedirect();

        $cfSale = Sale::withoutGlobalScopes()->whereNull('customer_id')->latest('id')->firstOrFail();
        $this->assertSame('CONSUMIDOR FINAL', $cfSale->getRawOriginal('customer_name'));
        $this->assertSame('222222222222', $cfSale->getRawOriginal('customer_document'));
    }

    public function test_credit_payment_with_mixed_methods_persists_lines_updates_balance_cash_register_and_renders_80mm_receipt(): void
    {
        $this->retailBusiness->update(['tax_enabled' => false]);

        $product = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Taladro Percutor',
            'sku' => 'TAL-100',
            'sale_price' => 100000,
            'cost_price' => 55000,
            'stock' => 10,
            'is_active' => true,
        ]);

        $customer = Customer::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Carlos Méndez',
            'document' => '1130654321',
            'is_active' => true,
        ]);

        $saleDate = Carbon::now('America/Bogota')->subDays(3);
        $sale = app(\App\Services\Sales\SaleService::class)->processSale([
            'sale_date' => $saleDate->format('Y-m-d H:i:s'),
            'customer_id' => $customer->id,
            'discount_percentage' => 0,
            'is_credit' => true,
            'due_date' => Carbon::now('America/Bogota')->addDays(15)->toDateString(),
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payments' => [['method' => 'cash', 'amount' => 50000, 'cash_received' => 50000]],
        ], $this->retailBusiness->id, $this->retailAdmin->id);

        $this->assertEquals(50000.0, (float) $sale->balance);

        // Registrar abono mixto hoy ($25.000 = $15.000 efectivo recibiendo $20.000 + $10.000 Nequi)
        $this->actingAs($this->retailEmployee)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('receivables.payments.store', $sale), [
                'amount' => 25000,
                'payments' => [
                    ['method' => 'cash', 'amount' => 15000, 'cash_received' => 20000],
                    ['method' => 'nequi', 'amount' => 10000],
                ],
                'notes' => 'Abono combinado efectivo y Nequi',
            ])
            ->assertRedirect();

        $cp = CreditPayment::withoutGlobalScopes()->with('lines')->latest('id')->firstOrFail();
        $this->assertEquals(25000.0, (float) $cp->amount);
        $this->assertSame('mixed', $cp->method);
        $this->assertEquals(20000.0, (float) $cp->cash_received);
        $this->assertEquals(5000.0, (float) $cp->change_given);
        $this->assertCount(2, $cp->lines);

        $cashLine = $cp->lines->first(fn ($l) => $l->method->value === 'cash');
        $transferLine = $cp->lines->first(fn ($l) => $l->method->value === 'transfer');
        $this->assertNotNull($cashLine);
        $this->assertNotNull($transferLine);
        $this->assertEquals(15000.0, (float) $cashLine->amount);
        $this->assertEquals(20000.0, (float) $cashLine->cash_received);
        $this->assertEquals(5000.0, (float) $cashLine->change_given);
        $this->assertEquals(10000.0, (float) $transferLine->amount);
        $this->assertSame('Nequi', $transferLine->reference);
        $this->assertNull($transferLine->cash_received);
        $this->assertNull($transferLine->change_given);

        $sale->refresh();
        $this->assertEquals(75000.0, (float) $sale->paid_amount);
        $this->assertEquals(25000.0, (float) $sale->balance);
        $this->assertSame('partial', $sale->payment_status);

        // Cuadre de Caja del día del abono: +$15.000 efectivo en gaveta, +$10.000 digital, $25.000 abonos
        $todayStr = Carbon::now('America/Bogota')->toDateString();
        $reportToday = app(ReportService::class)->getCashRegisterReport($this->retailBusiness->id, [
            'period_type' => 'daily',
            'date' => $todayStr,
        ]);

        $this->assertEquals(25000.0, (float) $reportToday['credit_payments_total']);
        $this->assertEquals(15000.0, (float) $reportToday['net_cash_in_drawer']);
        $this->assertEquals(10000.0, (float) $reportToday['net_digital_money']);
        $this->assertEquals(15000.0, (float) $reportToday['by_method']['cash']['amount']);
        $this->assertEquals(10000.0, (float) $reportToday['by_method']['transfer']['amount']);
        $this->assertEquals(20000.0, (float) $reportToday['by_method']['cash']['nominal_received']);
        $this->assertEquals(5000.0, (float) $reportToday['by_method']['cash']['change_given']);

        // Comprobante 80mm, vista de venta, estado de cuenta de cliente y Cuadre de Caja muestran el desglose mixto
        $this->actingAs($this->retailEmployee)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('receivables.payments.print-receipt', $cp))
            ->assertOk()
            ->assertSee($cp->receipt_number)
            ->assertSee('DETALLE DE PAGO (MIXTO)')
            ->assertSee('Efectivo:')
            ->assertSee('$15.000')
            ->assertSee('Transferencia (Nequi):')
            ->assertSee('$10.000')
            ->assertSee('$20.000')
            ->assertSee('$5.000');

        $this->actingAs($this->retailEmployee)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('sales.show', $sale))
            ->assertOk()
            ->assertSee('Mixto');

        $this->actingAs($this->retailEmployee)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('receivables.customer', $customer))
            ->assertOk()
            ->assertSee('Mixto');

        $this->actingAs($this->retailEmployee)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('reports.cash-register', ['date' => $todayStr]))
            ->assertOk()
            ->assertSee('Mixto')
            ->assertSee('table-layout: fixed', false)
            ->assertSee('display: table-header-group', false)
            ->assertSee('overflow: visible', false)
            ->assertDontSee('(Mixto (', false);

        // Al anular ese abono mixto como admin, el saldo regresa a $50.000 y ambas líneas desaparecen del Cuadre
        $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->delete(route('receivables.payments.destroy', $cp))
            ->assertRedirect();

        $sale->refresh();
        $this->assertEquals(50000.0, (float) $sale->balance);
        $this->assertEquals(50000.0, (float) $sale->paid_amount);

        $reportAfterCancel = app(ReportService::class)->getCashRegisterReport($this->retailBusiness->id, [
            'period_type' => 'daily',
            'date' => $todayStr,
        ]);
        $this->assertEquals(0.0, (float) $reportAfterCancel['credit_payments_total']);
        $this->assertEquals(0.0, (float) $reportAfterCancel['net_cash_in_drawer']);
        $this->assertEquals(0.0, (float) $reportAfterCancel['net_digital_money']);
    }

    public function test_mixed_credit_payment_rejects_mismatched_totals_duplicate_cash_lines_excess_balance_and_strips_cash_received_on_transfer(): void
    {
        $this->retailBusiness->update(['tax_enabled' => false]);

        $product = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Pulidora Angular',
            'sku' => 'PUL-200',
            'sale_price' => 80000,
            'cost_price' => 45000,
            'stock' => 10,
            'is_active' => true,
        ]);

        $customer = Customer::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'María Fernanda',
            'document' => '66889900',
            'is_active' => true,
        ]);

        $sale = app(\App\Services\Sales\SaleService::class)->processSale([
            'sale_date' => Carbon::now('America/Bogota')->format('Y-m-d H:i:s'),
            'customer_id' => $customer->id,
            'discount_percentage' => 0,
            'is_credit' => true,
            'due_date' => Carbon::now('America/Bogota')->addDays(10)->toDateString(),
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ], $this->retailBusiness->id, $this->retailAdmin->id);

        // 1. Suma de payments no coincide con amount global
        $this->actingAs($this->retailEmployee)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->postJson(route('receivables.payments.store', $sale), [
                'amount' => 50000,
                'payments' => [
                    ['method' => 'cash', 'amount' => 20000],
                    ['method' => 'transfer', 'amount' => 10000],
                ],
            ])
            ->assertStatus(422);

        // 2. Más de una línea en efectivo
        $this->actingAs($this->retailEmployee)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->postJson(route('receivables.payments.store', $sale), [
                'amount' => 40000,
                'payments' => [
                    ['method' => 'cash', 'amount' => 20000],
                    ['method' => 'cash', 'amount' => 20000],
                ],
            ])
            ->assertStatus(422);

        // 3. Abono mixto supera el saldo pendiente ($80.000)
        $this->actingAs($this->retailEmployee)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->postJson(route('receivables.payments.store', $sale), [
                'amount' => 90000,
                'payments' => [
                    ['method' => 'cash', 'amount' => 50000],
                    ['method' => 'transfer', 'amount' => 40000],
                ],
            ])
            ->assertStatus(422);

        $this->assertSame(0, CreditPayment::withoutGlobalScopes()->count());

        // 4. Transferencia con cash_received residual=5000 -> se acepta normalizada y limpia cash_received a null
        $this->actingAs($this->retailEmployee)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('receivables.payments.store', $sale), [
                'amount' => 30000,
                'payments' => [
                    ['method' => 'daviplata', 'amount' => 30000, 'cash_received' => 5000],
                ],
            ])
            ->assertRedirect();

        $cp = CreditPayment::withoutGlobalScopes()->with('lines')->latest('id')->firstOrFail();
        $this->assertSame('transfer', $cp->method);
        $this->assertNull($cp->cash_received);
        $this->assertNull($cp->change_given);
        $line = $cp->lines->first();
        $this->assertNotNull($line);
        $this->assertSame('transfer', $line->method->value);
        $this->assertSame('Daviplata', $line->reference);
        $this->assertNull($line->cash_received);
        $this->assertNull($line->change_given);
    }

    public function test_abono_modal_renders_mixed_payment_controls_in_receivables_and_sale_show(): void
    {
        $product = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Lijadora Orbital',
            'sku' => 'LIJ-300',
            'sale_price' => 70000,
            'cost_price' => 40000,
            'stock' => 5,
            'is_active' => true,
        ]);

        $customer = Customer::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Andrés Felipe',
            'document' => '1005554433',
            'is_active' => true,
        ]);

        $sale = app(\App\Services\Sales\SaleService::class)->processSale([
            'sale_date' => Carbon::now('America/Bogota')->format('Y-m-d H:i:s'),
            'customer_id' => $customer->id,
            'discount_percentage' => 0,
            'is_credit' => true,
            'due_date' => Carbon::now('America/Bogota')->addDays(7)->toDateString(),
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ], $this->retailBusiness->id, $this->retailAdmin->id);

        $this->actingAs($this->retailEmployee)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('receivables.index'))
            ->assertOk()
            ->assertSee('Medios de Pago del Abono')
            ->assertSee('btnAddAbonoPayment')
            ->assertSee('abonoPaymentLinesContainer')
            ->assertSee('btnSaveAbono')
            ->assertSee('id="registerAbonoForm" class="modal-content', false)
            ->assertSee('overflow-y: auto;', false)
            ->assertSee('flex-shrink: 0;', false);

        $this->actingAs($this->retailEmployee)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('sales.show', $sale))
            ->assertOk()
            ->assertSee('Medios de Pago del Abono')
            ->assertSee('btnAddAbonoPayment')
            ->assertSee('abonoPaymentLinesContainer')
            ->assertSee('btnSaveAbono')
            ->assertSee('id="registerAbonoForm" class="modal-content', false);
    }
}
