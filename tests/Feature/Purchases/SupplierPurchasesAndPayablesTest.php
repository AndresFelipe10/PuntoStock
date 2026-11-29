<?php

namespace Tests\Feature\Purchases;

use App\Enums\ExpenseCategory;
use App\Enums\PaymentMethod;
use App\Models\Business;
use App\Models\Expense;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\ProductRecipe;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\PurchasePayment;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SaleDetail;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Dashboard\DashboardService;
use App\Services\Reports\ReportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SupplierPurchasesAndPayablesTest extends TestCase
{
    use RefreshDatabase;

    protected Role $adminRole;

    protected Role $employeeRole;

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
    }

    public function test_admin_can_create_cash_purchase_updating_kardex_weighted_average_cost_and_sale_price_and_blocks_dish(): void
    {
        $retail = Business::create(['name' => 'Ferretería Cali', 'business_type' => 'retail', 'is_active' => true]);
        $admin = User::factory()->create(['email' => 'admin-ferr@test.com']);
        $retail->users()->attach($admin->id, ['role_id' => $this->adminRole->id, 'is_active' => true]);

        $supplier = Supplier::withoutGlobalScopes()->create([
            'business_id' => $retail->id,
            'name' => 'Distribuidora Mayorista S.A.S.',
            'identification_number' => '900123456-7',
            'is_active' => true,
        ]);

        $product = Product::withoutGlobalScopes()->create([
            'business_id' => $retail->id,
            'name' => 'Taladro Percutor 1/2',
            'sku' => 'ART-001',
            'product_type' => 'standard',
            'base_unit' => 'unit',
            'cost_price' => 10000,
            'sale_price' => 15000,
            'stock' => 10,
            'min_stock' => 2,
            'is_active' => true,
        ]);

        $zeroStockProd = Product::withoutGlobalScopes()->create([
            'business_id' => $retail->id,
            'name' => 'Broca Acero 3/8',
            'sku' => 'ART-002',
            'product_type' => 'standard',
            'base_unit' => 'unit',
            'cost_price' => 2000,
            'sale_price' => 4500,
            'stock' => 0,
            'min_stock' => 5,
            'is_active' => true,
        ]);

        $dish = Product::withoutGlobalScopes()->create([
            'business_id' => $retail->id,
            'name' => 'Plato No Comprable',
            'sku' => 'MNU-001',
            'product_type' => 'dish',
            'cost_price' => 5000,
            'sale_price' => 18000,
            'stock' => 0,
            'is_active' => true,
        ]);

        // 1. El buscador de compras incluye productos en stock 0 y excluye 'dish'
        $searchResp = $this->actingAs($admin)
            ->withSession(['current_business_id' => $retail->id])
            ->getJson(route('api.purchases.products.search'));

        $searchResp->assertOk();
        $ids = collect($searchResp->json())->pluck('id')->all();
        $this->assertContains($product->id, $ids);
        $this->assertContains($zeroStockProd->id, $ids);
        $this->assertNotContains($dish->id, $ids);

        // 2. Registrar un 'dish' es rechazado por validación
        $dishAttempt = $this->actingAs($admin)
            ->withSession(['current_business_id' => $retail->id])
            ->postJson(route('purchases.store'), [
                'supplier_id' => $supplier->id,
                'is_credit' => false,
                'cost_update_mode' => 'weighted_average',
                'items' => [
                    ['product_id' => $dish->id, 'quantity' => 5, 'unit_cost' => 1000, 'tax_rate' => 0],
                ],
                'payments' => [
                    ['method' => 'cash', 'amount' => 5000],
                ],
            ]);
        $dishAttempt->assertStatus(422);

        // 3. Compra de contado con CPP (Weighted Average) y nuevo PVP
        $resp = $this->actingAs($admin)
            ->withSession(['current_business_id' => $retail->id])
            ->post(route('purchases.store'), [
                'supplier_id' => $supplier->id,
                'supplier_invoice_number' => 'FAC-001',
                'is_credit' => false,
                'cost_update_mode' => 'weighted_average',
                'items' => [
                    [
                        'product_id' => $product->id,
                        'quantity' => 10,
                        'unit_cost' => '14.000',
                        'tax_rate' => 0,
                        'new_sale_price' => '20.000',
                    ],
                ],
                'payments' => [
                    ['method' => 'cash', 'amount' => '140.000'],
                ],
            ]);

        $purchase = Purchase::withoutGlobalScopes()->where('business_id', $retail->id)->first();
        $this->assertNotNull($purchase);
        $resp->assertRedirect(route('purchases.show', $purchase));

        $this->assertMatchesRegularExpression('/^COM-\d{6}-\d{4}$/', $purchase->purchase_number);
        $this->assertSame('paid', $purchase->payment_status);
        $this->assertSame(0.0, (float) $purchase->balance);
        $this->assertSame(140000.0, (float) $purchase->total);

        $product->refresh();
        // CPP: ((10 * 10000) + (10 * 14000)) / 20 = 12000
        $this->assertSame(20.0, (float) $product->stock);
        $this->assertSame(12000.0, (float) $product->cost_price);
        $this->assertSame(20000.0, (float) $product->sale_price);

        $item = PurchaseItem::where('purchase_id', $purchase->id)->first();
        $this->assertSame(10000.0, (float) $item->previous_cost_price);
        $this->assertSame(12000.0, (float) $item->new_cost_price);
        $this->assertSame(20000.0, (float) $item->updated_sale_price);

        $kardex = InventoryMovement::where('purchase_id', $purchase->id)->first();
        $this->assertNotNull($kardex);
        $this->assertSame(InventoryMovement::TYPE_ENTRY, $kardex->type);
        $this->assertSame(10.0, (float) $kardex->quantity);

        $payment = PurchasePayment::where('purchase_id', $purchase->id)->first();
        $this->assertNotNull($payment);
        $this->assertMatchesRegularExpression('/^PAG-\d{6}-\d{4}$/', $payment->receipt_number);
        $this->assertTrue($payment->is_initial_payment);
        $this->assertSame('cash', $payment->method);

        // 4. Factura duplicada para mismo proveedor rechazada (422)
        $dupAttempt = $this->actingAs($admin)
            ->withSession(['current_business_id' => $retail->id])
            ->postJson(route('purchases.store'), [
                'supplier_id' => $supplier->id,
                'supplier_invoice_number' => 'fac-001',
                'is_credit' => false,
                'cost_update_mode' => 'last_cost',
                'items' => [
                    ['product_id' => $zeroStockProd->id, 'quantity' => 5, 'unit_cost' => 2500, 'tax_rate' => 0],
                ],
                'payments' => [
                    ['method' => 'cash', 'amount' => 12500],
                ],
            ]);
        $dupAttempt->assertStatus(422);

        // 5. Compra con 'keep_current' sobre stock 0 conserva costo anterior y suma stock
        $keepAttempt = $this->actingAs($admin)
            ->withSession(['current_business_id' => $retail->id])
            ->postJson(route('purchases.store'), [
                'supplier_id' => $supplier->id,
                'supplier_invoice_number' => 'FAC-002',
                'is_credit' => false,
                'cost_update_mode' => 'keep_current',
                'items' => [
                    ['product_id' => $zeroStockProd->id, 'quantity' => 5, 'unit_cost' => 3000, 'tax_rate' => 19],
                ],
                'payments' => [
                    ['method' => 'transfer', 'amount' => 17850, 'reference' => 'TRX-551'],
                ],
            ]);
        $keepAttempt->assertStatus(201);
        $zeroStockProd->refresh();
        $this->assertSame(5.0, (float) $zeroStockProd->stock);
        $this->assertSame(2000.0, (float) $zeroStockProd->cost_price);
    }

    public function test_restaurant_raw_material_purchase_syncs_cost_per_unit_and_cost_price_and_updates_recipe_cost(): void
    {
        $restaurant = Business::create(['name' => 'Pizzería Cali', 'business_type' => 'restaurant', 'is_active' => true]);
        $admin = User::factory()->create(['email' => 'admin-rest-pur@test.com']);
        $restaurant->users()->attach($admin->id, ['role_id' => $this->adminRole->id, 'is_active' => true]);

        $supplier = Supplier::withoutGlobalScopes()->create([
            'business_id' => $restaurant->id,
            'name' => 'Molinos del Valle',
            'is_active' => true,
        ]);

        $flour = Product::withoutGlobalScopes()->create([
            'business_id' => $restaurant->id,
            'name' => 'Harina de Trigo',
            'sku' => 'INS-001',
            'product_type' => 'raw_material',
            'base_unit' => 'gram',
            'stock' => 1000,
            'initial_stock' => 1000,
            'cost_reference_qty' => 1000,
            'cost_reference_label' => '1 Kg (1000 g)',
            'cost_price' => 5000,
            'cost_per_unit' => 5.0,
            'sale_price' => 0,
            'is_active' => true,
        ]);

        $pizza = Product::withoutGlobalScopes()->create([
            'business_id' => $restaurant->id,
            'name' => 'Masa Artesanal Pizza',
            'sku' => 'MNU-010',
            'product_type' => 'dish',
            'sale_price' => 24000,
            'is_active' => true,
        ]);

        ProductRecipe::create([
            'business_id' => $restaurant->id,
            'product_id' => $pizza->id,
            'ingredient_id' => $flour->id,
            'quantity' => 500,
            'unit' => 'g',
        ]);

        $this->assertSame(2500.0, $pizza->calculateRecipeCost());

        // Compra de 1000 g a $7/g (total $7.000) con Promedio Ponderado -> nuevo costo/g = $6.0, cost_price = $6.000
        $resp = $this->actingAs($admin)
            ->withSession(['current_business_id' => $restaurant->id])
            ->postJson(route('purchases.store'), [
                'supplier_id' => $supplier->id,
                'supplier_invoice_number' => 'MOL-889',
                'is_credit' => false,
                'cost_update_mode' => 'weighted_average',
                'items' => [
                    [
                        'product_id' => $flour->id,
                        'quantity' => 1000,
                        'unit_cost' => 7.0,
                        'tax_rate' => 0,
                    ],
                ],
                'payments' => [
                    ['method' => 'cash', 'amount' => 7000],
                ],
            ]);

        $resp->assertStatus(201);

        $flour->refresh();
        $pizza->unsetRelation('recipeItems');
        $this->assertSame(2000.0, (float) $flour->stock);
        $this->assertSame(6.0, (float) $flour->cost_per_unit);
        $this->assertSame(6000.0, (float) $flour->cost_price);
        $this->assertSame(3000.0, $pizza->calculateRecipeCost());
    }

    public function test_credit_purchase_with_zero_and_mixed_partial_payments_subsequent_payables_and_receipts(): void
    {
        $retail = Business::create(['name' => 'Tienda Crédito Prov', 'business_type' => 'retail', 'is_active' => true]);
        $admin = User::factory()->create(['email' => 'admin-cred-pur@test.com']);
        $retail->users()->attach($admin->id, ['role_id' => $this->adminRole->id, 'is_active' => true]);

        $supplier = Supplier::withoutGlobalScopes()->create([
            'business_id' => $retail->id,
            'name' => 'Textiles Colombia',
            'identification_number' => '800555111',
            'is_active' => true,
        ]);

        $shirt = Product::withoutGlobalScopes()->create([
            'business_id' => $retail->id,
            'name' => 'Camiseta Básica',
            'sku' => 'ART-101',
            'product_type' => 'standard',
            'cost_price' => 25000,
            'sale_price' => 45000,
            'stock' => 0,
            'is_active' => true,
        ]);

        // 1. Compra a crédito con $0 abono inicial
        $resCreate = $this->actingAs($admin)
            ->withSession(['current_business_id' => $retail->id])
            ->post(route('purchases.store'), [
                'supplier_id' => $supplier->id,
                'supplier_invoice_number' => 'TEX-300',
                'is_credit' => 1,
                'due_date' => Carbon::now('America/Bogota')->addDays(15)->toDateString(),
                'initial_payment_mode' => 'none',
                'cost_update_mode' => 'last_cost',
                'items' => [
                    ['product_id' => $shirt->id, 'quantity' => 10, 'unit_cost' => 30000, 'tax_rate' => 0],
                ],
            ]);

        $purchase = Purchase::withoutGlobalScopes()->firstOrFail();
        $resCreate->assertRedirect(route('purchases.show', $purchase));
        $this->assertSame('pending', $purchase->payment_status);
        $this->assertSame(0.0, (float) $purchase->paid_amount);
        $this->assertSame(300000.0, (float) $purchase->balance);
        $this->assertSame(0, $purchase->payments()->count());

        // 2. Registrar abono mixto parcial (cash 100.000 + nequi 50.000 -> normalizado a transfer)
        $resPay1 = $this->actingAs($admin)
            ->withSession(['current_business_id' => $retail->id])
            ->post(route('purchases.payments.store', $purchase), [
                'amount' => '150.000',
                'payments' => [
                    ['method' => 'cash', 'amount' => '100.000', 'reference' => 'SHOULD_BE_STRIPPED'],
                    ['method' => 'nequi', 'amount' => '50.000', 'reference' => 'NEQ-778'],
                ],
                'notes' => 'Primer abono quincenal',
            ]);

        $resPay1->assertRedirect(route('purchases.show', $purchase));

        $purchase->refresh();
        $this->assertSame('partial', $purchase->payment_status);
        $this->assertSame(150000.0, (float) $purchase->paid_amount);
        $this->assertSame(150000.0, (float) $purchase->balance);

        $payment1 = PurchasePayment::with('lines')->where('purchase_id', $purchase->id)->firstOrFail();
        $this->assertSame('mixed', $payment1->method);
        $this->assertCount(2, $payment1->lines);
        $cashLine = $payment1->lines->firstWhere('method', PaymentMethod::Cash);
        $transferLine = $payment1->lines->firstWhere('method', PaymentMethod::Transfer);
        $this->assertNull($cashLine->reference);
        $this->assertSame(100000.0, (float) $cashLine->amount);
        $this->assertSame('NEQ-778', $transferLine->reference);
        $this->assertSame(50000.0, (float) $transferLine->amount);

        // Verificar recibos imprimibles Carta y 80 mm
        $this->actingAs($admin)
            ->withSession(['current_business_id' => $retail->id])
            ->get(route('purchases.print', $purchase))
            ->assertOk()
            ->assertSee($purchase->purchase_number)
            ->assertSee('Textiles Colombia');

        $this->actingAs($admin)
            ->withSession(['current_business_id' => $retail->id])
            ->get(route('purchases.payments.receipt', [$purchase, $payment1]))
            ->assertOk()
            ->assertSee($payment1->receipt_number)
            ->assertSee('NEQ-778');

        // 3. Intentar sobrepago > saldo ($160.000) es bloqueado
        $resOverpay = $this->actingAs($admin)
            ->withSession(['current_business_id' => $retail->id])
            ->postJson(route('purchases.payments.store', $purchase), [
                'payments' => [
                    ['method' => 'cash', 'amount' => 160000],
                ],
            ]);
        $resOverpay->assertStatus(422);

        // 4. Saldar saldo completo con segundo pago
        $resPay2 = $this->actingAs($admin)
            ->withSession(['current_business_id' => $retail->id])
            ->postJson(route('purchases.payments.store', $purchase), [
                'payments' => [
                    ['method' => 'transfer', 'amount' => 150000, 'reference' => 'BAN-202'],
                ],
            ]);
        $resPay2->assertStatus(201);

        $purchase->refresh();
        $this->assertSame('paid', $purchase->payment_status);
        $this->assertSame(300000.0, (float) $purchase->paid_amount);
        $this->assertSame(0.0, (float) $purchase->balance);
    }

    public function test_payment_voiding_recalculates_balance_and_purchase_cancellation_requires_no_payments_and_sufficient_stock(): void
    {
        $retail = Business::create(['name' => 'Bodega Anulación', 'business_type' => 'retail', 'is_active' => true]);
        $admin = User::factory()->create(['email' => 'admin-cancel-pur@test.com']);
        $retail->users()->attach($admin->id, ['role_id' => $this->adminRole->id, 'is_active' => true]);

        $supplier = Supplier::withoutGlobalScopes()->create([
            'business_id' => $retail->id,
            'name' => 'Proveedor Insumos',
            'is_active' => true,
        ]);

        $product = Product::withoutGlobalScopes()->create([
            'business_id' => $retail->id,
            'name' => 'Silla Plegable',
            'sku' => 'ART-200',
            'product_type' => 'standard',
            'cost_price' => 40000,
            'sale_price' => 70000,
            'stock' => 0,
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->withSession(['current_business_id' => $retail->id])
            ->post(route('purchases.store'), [
                'supplier_id' => $supplier->id,
                'supplier_invoice_number' => 'SILL-01',
                'is_credit' => false,
                'cost_update_mode' => 'last_cost',
                'items' => [
                    ['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 40000, 'tax_rate' => 0],
                ],
                'payments' => [
                    ['method' => 'cash', 'amount' => 200000],
                ],
            ])->assertRedirect();

        $purchase = Purchase::withoutGlobalScopes()->firstOrFail();
        $payment = PurchasePayment::where('purchase_id', $purchase->id)->firstOrFail();

        // 1. No permite anular la compra mientras exista un pago activo
        $this->actingAs($admin)
            ->withSession(['current_business_id' => $retail->id])
            ->delete(route('purchases.destroy', $purchase))
            ->assertRedirect(route('purchases.show', $purchase))
            ->assertSessionHas('error');

        $this->assertSame('completed', $purchase->fresh()->status);

        // 2. Anular pago (idempotente) recalcula saldo pendiente
        $this->actingAs($admin)
            ->withSession(['current_business_id' => $retail->id])
            ->delete(route('purchases.payments.destroy', [$purchase, $payment]))
            ->assertRedirect(route('purchases.show', $purchase))
            ->assertSessionHas('status');

        $purchase->refresh();
        $this->assertSame('cancelled', $payment->fresh()->status);
        $this->assertSame(0.0, (float) $purchase->paid_amount);
        $this->assertSame(200000.0, (float) $purchase->balance);
        $this->assertSame('pending', $purchase->payment_status);

        // Repetir anulación es idempotente
        $this->actingAs($admin)
            ->withSession(['current_business_id' => $retail->id])
            ->delete(route('purchases.payments.destroy', [$purchase, $payment]))
            ->assertRedirect(route('purchases.show', $purchase));

        // 3. Reducir stock manualmente para validar bloqueo por stock insuficiente
        $product->update(['stock' => 3]);
        $this->actingAs($admin)
            ->withSession(['current_business_id' => $retail->id])
            ->delete(route('purchases.destroy', $purchase))
            ->assertRedirect(route('purchases.show', $purchase))
            ->assertSessionHas('error');

        $this->assertSame('completed', $purchase->fresh()->status);
        $this->assertSame(3.0, (float) $product->fresh()->stock);

        // 4. Con stock suficiente, anula y genera salida de reverso en Kardex
        $product->update(['stock' => 5]);
        $this->actingAs($admin)
            ->withSession(['current_business_id' => $retail->id])
            ->delete(route('purchases.destroy', $purchase))
            ->assertRedirect(route('purchases.show', $purchase))
            ->assertSessionHas('status');

        $purchase->refresh();
        $product->refresh();
        $this->assertSame('cancelled', $purchase->status);
        $this->assertSame(0.0, (float) $purchase->balance);
        $this->assertSame(0.0, (float) $product->stock);

        $reverseMovement = InventoryMovement::where('purchase_id', $purchase->id)
            ->where('type', InventoryMovement::TYPE_EXIT)
            ->first();
        $this->assertNotNull($reverseMovement);
        $this->assertSame(5.0, (float) $reverseMovement->quantity);

        // 5. Eliminar proveedor con historial de compras lo desactiva suavemente en lugar de eliminarlo
        $this->actingAs($admin)
            ->withSession(['current_business_id' => $retail->id])
            ->delete(route('suppliers.destroy', $supplier))
            ->assertRedirect(route('suppliers.index'))
            ->assertSessionHas('info');

        $this->assertNotNull(Supplier::find($supplier->id));
        $this->assertFalse((bool) $supplier->fresh()->is_active);
    }

    public function test_cash_register_dashboard_and_multi_tenant_role_isolation_with_purchases(): void
    {
        $today = Carbon::now('America/Bogota');

        $businessA = Business::create(['name' => 'Comercio A', 'business_type' => 'retail', 'is_active' => true]);
        $businessB = Business::create(['name' => 'Comercio B', 'business_type' => 'retail', 'is_active' => true]);

        $adminA = User::factory()->create(['email' => 'admin-a-iso@test.com']);
        $employeeA = User::factory()->create(['email' => 'emp-a-iso@test.com']);
        $adminB = User::factory()->create(['email' => 'admin-b-iso@test.com']);

        $businessA->users()->attach($adminA->id, ['role_id' => $this->adminRole->id, 'is_active' => true]);
        $businessA->users()->attach($employeeA->id, ['role_id' => $this->employeeRole->id, 'is_active' => true]);
        $businessB->users()->attach($adminB->id, ['role_id' => $this->adminRole->id, 'is_active' => true]);

        $supplierA = Supplier::withoutGlobalScopes()->create([
            'business_id' => $businessA->id,
            'name' => 'Proveedor Alfa',
            'is_active' => true,
        ]);
        $supplierB = Supplier::withoutGlobalScopes()->create([
            'business_id' => $businessB->id,
            'name' => 'Proveedor Beta Secreto',
            'is_active' => true,
        ]);

        $prodA = Product::withoutGlobalScopes()->create([
            'business_id' => $businessA->id,
            'name' => 'Café Molido 500g',
            'sku' => 'ART-900',
            'product_type' => 'standard',
            'cost_price' => 10000,
            'sale_price' => 25000,
            'stock' => 20,
            'is_active' => true,
        ]);

        // Ventas de hoy: $200.000 efectivo + $100.000 transferencia = $300.000
        $saleCash = Sale::withoutGlobalScopes()->create([
            'business_id' => $businessA->id,
            'user_id' => $adminA->id,
            'invoice_number' => 'VTA-A1',
            'status' => 'completed',
            'payment_method' => 'cash',
            'subtotal' => 200000,
            'total' => 200000,
            'paid_amount' => 200000,
            'balance' => 0,
            'sale_date' => $today,
        ]);
        SaleDetail::create([
            'sale_id' => $saleCash->id,
            'product_id' => $prodA->id,
            'quantity' => 8,
            'unit_price' => 25000,
            'subtotal' => 200000,
        ]);

        Sale::withoutGlobalScopes()->create([
            'business_id' => $businessA->id,
            'user_id' => $adminA->id,
            'invoice_number' => 'VTA-A2',
            'status' => 'completed',
            'payment_method' => 'transfer',
            'subtotal' => 100000,
            'total' => 100000,
            'paid_amount' => 100000,
            'balance' => 0,
            'sale_date' => $today,
        ]);

        // Gasto operativo en efectivo: $10.000
        Expense::withoutGlobalScopes()->create([
            'business_id' => $businessA->id,
            'created_by' => $adminA->id,
            'category' => ExpenseCategory::Utilities,
            'description' => 'Aseo local',
            'amount' => 10000,
            'issue_date' => $today->toDateString(),
            'paid_at' => $today,
            'status' => 'paid',
            'payment_method' => PaymentMethod::Cash,
        ]);

        // Compra con pago mixto hoy: $40.000 efectivo + $60.000 transferencia = $100.000
        $this->actingAs($adminA)
            ->withSession(['current_business_id' => $businessA->id])
            ->postJson(route('purchases.store'), [
                'supplier_id' => $supplierA->id,
                'supplier_invoice_number' => 'COM-MIX-01',
                'purchase_date' => $today->format('Y-m-d\TH:i'),
                'is_credit' => false,
                'cost_update_mode' => 'last_cost',
                'items' => [
                    ['product_id' => $prodA->id, 'quantity' => 10, 'unit_cost' => 10000, 'tax_rate' => 0],
                ],
                'payments' => [
                    ['method' => 'cash', 'amount' => 40000],
                    ['method' => 'transfer', 'amount' => 60000, 'reference' => 'NEQ-404'],
                ],
            ])->assertStatus(201);

        // Compra a crédito vencida ($50.000 pendientes) para probar Dashboard CxP
        $this->actingAs($adminA)
            ->withSession(['current_business_id' => $businessA->id])
            ->postJson(route('purchases.store'), [
                'supplier_id' => $supplierA->id,
                'supplier_invoice_number' => 'COM-CXP-02',
                'purchase_date' => $today->format('Y-m-d\TH:i'),
                'due_date' => $today->copy()->subDays(3)->toDateString(),
                'is_credit' => true,
                'initial_payment_mode' => 'none',
                'cost_update_mode' => 'keep_current',
                'items' => [
                    ['product_id' => $prodA->id, 'quantity' => 5, 'unit_cost' => 10000, 'tax_rate' => 0],
                ],
            ])->assertStatus(201);

        $purchaseA = Purchase::withoutGlobalScopes()
            ->where('business_id', $businessA->id)
            ->firstOrFail();

        // 1. Verificar Cuadre de Caja (descuento exacto por método sin mezclar con expenses)
        $cashRegister = app(ReportService::class)->getCashRegisterReport($businessA->id, [
            'period_type' => 'daily',
            'date' => $today->toDateString(),
        ]);

        $this->assertSame(10000.0, $cashRegister['cash_expenses']);
        $this->assertSame(40000.0, $cashRegister['cash_purchase_payments']);
        $this->assertSame(60000.0, $cashRegister['digital_purchase_payments']);
        $this->assertSame(100000.0, $cashRegister['total_purchase_payments']);
        $this->assertSame(150000.0, $cashRegister['net_cash_in_drawer']); // 200k - 10k - 40k
        $this->assertSame(40000.0, $cashRegister['net_digital_money']);   // 100k - 60k
        $this->assertSame(190000.0, $cashRegister['net_turn_balance']);   // 300k - 10k - 100k

        // Vista Web y CSV Cuadre de Caja
        $this->actingAs($adminA)
            ->withSession(['current_business_id' => $businessA->id])
            ->get(route('reports.cash-register', ['period_type' => 'daily', 'date' => $today->toDateString()]))
            ->assertOk()
            ->assertSee('Pagos a Proveedores (Compras)')
            ->assertSee('Proveedor Alfa');

        $csvResp = $this->actingAs($adminA)
            ->withSession(['current_business_id' => $businessA->id])
            ->get(route('reports.cash-register', [
                'period_type' => 'daily',
                'date' => $today->toDateString(),
                'export' => 'csv',
            ]));
        $csvResp->assertOk();
        $this->assertStringContainsString('PAGOS A PROVEEDORES (COMPRAS)', $csvResp->getContent());

        // Vistas principales del módulo compras renderizan 200 OK
        $this->actingAs($adminA)
            ->withSession(['current_business_id' => $businessA->id])
            ->get(route('purchases.index'))
            ->assertOk()
            ->assertSee($purchaseA->purchase_number)
            ->assertSee('Proveedor Alfa');

        $this->actingAs($adminA)
            ->withSession(['current_business_id' => $businessA->id])
            ->get(route('purchases.create'))
            ->assertOk()
            ->assertSee('Registrar Compra a Proveedor');

        // Creación rápida de proveedor vía JSON (201)
        $this->actingAs($adminA)
            ->withSession(['current_business_id' => $businessA->id])
            ->postJson(route('suppliers.store'), [
                'name' => 'Proveedor Express AJAX',
                'identification_number' => '901222333',
                'is_active' => 1,
            ])
            ->assertStatus(201)
            ->assertJsonPath('supplier.name', 'Proveedor Express AJAX');

        // 2. Verificar DashboardService sin doble contabilización
        $dash = app(DashboardService::class)->getMetrics($businessA->id, true);
        $this->assertSame(10000.0, $dash['month_expenses_total']);
        $this->assertSame(150000.0, $dash['month_purchases_total']);
        $this->assertSame(160000.0, $dash['month_outflows_total']);
        $this->assertSame(50000.0, $dash['payables_total_balance']);
        $this->assertSame(50000.0, $dash['payables_overdue_balance']);
        $this->assertSame(1, $dash['payables_overdue_count']);
        $this->assertSame(140000.0, $dash['estimated_net_profit']); // 300k - 160k

        // Ficha del proveedor muestra sus compras
        $this->actingAs($adminA)
            ->withSession(['current_business_id' => $businessA->id])
            ->get(route('suppliers.show', $supplierA))
            ->assertOk()
            ->assertSee($purchaseA->purchase_number)
            ->assertSee('COM-CXP-02');

        // 3. Aislamiento por rol (Empleado -> 403 Forbidden)
        $this->actingAs($employeeA)
            ->withSession(['current_business_id' => $businessA->id])
            ->get(route('purchases.index'))
            ->assertStatus(403);

        $this->actingAs($employeeA)
            ->withSession(['current_business_id' => $businessA->id])
            ->get(route('api.purchases.products.search'))
            ->assertStatus(403);

        $this->actingAs($employeeA)
            ->withSession(['current_business_id' => $businessA->id])
            ->post(route('purchases.store'), [])
            ->assertStatus(403);

        // 4. Aislamiento Multi-Tenant (Admin B no puede ver, pagar ni usar IDs de Business A — TenantScope devuelve 404)
        $this->actingAs($adminB)
            ->withSession(['current_business_id' => $businessB->id])
            ->get(route('purchases.show', $purchaseA))
            ->assertStatus(404);

        $this->actingAs($adminB)
            ->withSession(['current_business_id' => $businessB->id])
            ->postJson(route('purchases.payments.store', $purchaseA), [
                'payments' => [['method' => 'cash', 'amount' => 1000]],
            ])
            ->assertStatus(404);

        $this->actingAs($adminB)
            ->withSession(['current_business_id' => $businessB->id])
            ->postJson(route('purchases.store'), [
                'supplier_id' => $supplierA->id, // Proveedor de otro tenant
                'is_credit' => false,
                'cost_update_mode' => 'last_cost',
                'items' => [
                    ['product_id' => $prodA->id, 'quantity' => 1, 'unit_cost' => 10000, 'tax_rate' => 0],
                ],
                'payments' => [
                    ['method' => 'cash', 'amount' => 10000],
                ],
            ])
            ->assertStatus(422);

        $this->assertDatabaseMissing('purchases', [
            'business_id' => $businessB->id,
            'supplier_id' => $supplierA->id,
        ]);
        $this->assertDatabaseMissing('purchases', [
            'business_id' => $businessA->id,
            'supplier_id' => $supplierB->id,
        ]);
    }

    public function test_cancelling_weighted_average_purchase_restores_exact_previous_cost_and_recalculates_reverse_cpp_when_newer_purchase_exists(): void
    {
        $retail = Business::create(['name' => 'Comercializadora Romero', 'business_type' => 'retail', 'is_active' => true]);
        $adminRetail = User::factory()->create(['email' => 'admin-romero@test.com']);
        $retail->users()->attach($adminRetail->id, ['role_id' => $this->adminRole->id, 'is_active' => true]);

        $supplier = Supplier::withoutGlobalScopes()->create([
            'business_id' => $retail->id,
            'name' => 'Mayorista Romero SAS',
            'is_active' => true,
        ]);

        // Caso 1 (Escenario Romero): 10 und. @ $25.000 + compra 5 und. @ $30.000 => $26.666,67 -> anular => $25.000,00 exactos
        $romeroProduct = Product::withoutGlobalScopes()->create([
            'business_id' => $retail->id,
            'name' => 'Producto Romero Test',
            'sku' => 'ROM-001',
            'product_type' => 'standard',
            'cost_price' => 25000.00,
            'sale_price' => 45000.00,
            'stock' => 10,
            'is_active' => true,
        ]);

        $this->actingAs($adminRetail)
            ->withSession(['current_business_id' => $retail->id])
            ->postJson(route('purchases.store'), [
                'supplier_id' => $supplier->id,
                'supplier_invoice_number' => 'ROM-FAC-01',
                'is_credit' => false,
                'cost_update_mode' => 'weighted_average',
                'items' => [
                    ['product_id' => $romeroProduct->id, 'quantity' => 5, 'unit_cost' => 30000, 'tax_rate' => 0],
                ],
                'payments' => [
                    ['method' => 'cash', 'amount' => 150000],
                ],
            ])->assertStatus(201);

        $purchaseRomero = Purchase::withoutGlobalScopes()
            ->where('business_id', $retail->id)
            ->where('supplier_invoice_number', 'ROM-FAC-01')
            ->firstOrFail();

        $romeroProduct->refresh();
        $this->assertSame(15.0, (float) $romeroProduct->stock);
        $this->assertSame(26666.67, (float) $romeroProduct->cost_price);

        $paymentRomero = PurchasePayment::where('purchase_id', $purchaseRomero->id)->firstOrFail();
        $this->actingAs($adminRetail)
            ->withSession(['current_business_id' => $retail->id])
            ->delete(route('purchases.payments.destroy', [$purchaseRomero, $paymentRomero]))
            ->assertRedirect();

        $this->actingAs($adminRetail)
            ->withSession(['current_business_id' => $retail->id])
            ->delete(route('purchases.destroy', $purchaseRomero))
            ->assertRedirect();

        $romeroProduct->refresh();
        $this->assertSame(10.0, (float) $romeroProduct->stock);
        $this->assertSame(25000.00, (float) $romeroProduct->cost_price);

        // Caso 2 (Compra posterior + CPP inverso):
        // 10 @ $25.000 + P1 (5 @ $30.000 -> 15 @ $26.666,67) + P2 (5 @ $35.000 -> 20 @ $28.750,00) -> anular P1 => 15 @ $28.333,33
        $baseDate = Carbon::now('America/Bogota')->subDays(2);

        $this->actingAs($adminRetail)
            ->withSession(['current_business_id' => $retail->id])
            ->postJson(route('purchases.store'), [
                'supplier_id' => $supplier->id,
                'supplier_invoice_number' => 'ROM-P1',
                'purchase_date' => $baseDate->format('Y-m-d\TH:i'),
                'is_credit' => true,
                'initial_payment_mode' => 'none',
                'cost_update_mode' => 'weighted_average',
                'items' => [
                    ['product_id' => $romeroProduct->id, 'quantity' => 5, 'unit_cost' => 30000, 'tax_rate' => 0],
                ],
            ])->assertStatus(201);

        $p1 = Purchase::withoutGlobalScopes()->where('supplier_invoice_number', 'ROM-P1')->firstOrFail();
        $this->assertSame(15.0, (float) $romeroProduct->fresh()->stock);
        $this->assertSame(26666.67, (float) $romeroProduct->fresh()->cost_price);

        $this->actingAs($adminRetail)
            ->withSession(['current_business_id' => $retail->id])
            ->postJson(route('purchases.store'), [
                'supplier_id' => $supplier->id,
                'supplier_invoice_number' => 'ROM-P2',
                'purchase_date' => $baseDate->copy()->addHours(2)->format('Y-m-d\TH:i'),
                'is_credit' => true,
                'initial_payment_mode' => 'none',
                'cost_update_mode' => 'weighted_average',
                'items' => [
                    ['product_id' => $romeroProduct->id, 'quantity' => 5, 'unit_cost' => 35000, 'tax_rate' => 0],
                ],
            ])->assertStatus(201);

        $romeroProduct->refresh();
        $this->assertSame(20.0, (float) $romeroProduct->stock);
        $this->assertSame(28750.00, (float) $romeroProduct->cost_price);

        $this->actingAs($adminRetail)
            ->withSession(['current_business_id' => $retail->id])
            ->delete(route('purchases.destroy', $p1))
            ->assertRedirect();

        $romeroProduct->refresh();
        $this->assertSame(15.0, (float) $romeroProduct->stock);
        $this->assertSame(28333.33, (float) $romeroProduct->cost_price);

        // Caso 3 (raw_material en Restaurante): 1000g @ $10/g + compra 1000g @ $12/g => 2000g @ $11/g -> anular => 1000g, $10.000, $10/g
        app(\App\Services\Tenant\TenantManager::class)->clear();
        $restaurant = Business::create(['name' => 'Cocina Costo Exacto', 'business_type' => 'restaurant', 'is_active' => true]);
        $adminRest = User::factory()->create(['email' => 'admin-rest-rev@test.com']);
        $restaurant->users()->attach($adminRest->id, ['role_id' => $this->adminRole->id, 'is_active' => true]);

        $supRest = Supplier::withoutGlobalScopes()->create([
            'business_id' => $restaurant->id,
            'name' => 'Abastos Valle',
            'is_active' => true,
        ]);

        $insumo = Product::withoutGlobalScopes()->create([
            'business_id' => $restaurant->id,
            'name' => 'Queso Mozzarella',
            'sku' => 'INS-Q01',
            'product_type' => 'raw_material',
            'base_unit' => 'gram',
            'stock' => 1000,
            'initial_stock' => 1000,
            'cost_reference_qty' => 1000,
            'cost_reference_label' => '1 Kg (1000 g)',
            'cost_price' => 10000.00,
            'cost_per_unit' => 10.000000,
            'sale_price' => 0,
            'is_active' => true,
        ]);

        $this->actingAs($adminRest)
            ->withSession(['current_business_id' => $restaurant->id])
            ->postJson(route('purchases.store'), [
                'supplier_id' => $supRest->id,
                'supplier_invoice_number' => 'INS-FAC-01',
                'is_credit' => true,
                'initial_payment_mode' => 'none',
                'cost_update_mode' => 'weighted_average',
                'items' => [
                    ['product_id' => $insumo->id, 'quantity' => 1000, 'unit_cost' => 12.0, 'tax_rate' => 0],
                ],
            ])->assertStatus(201);

        $purchaseInsumo = Purchase::withoutGlobalScopes()
            ->where('business_id', $restaurant->id)
            ->firstOrFail();

        $insumo->refresh();
        $this->assertSame(2000.0, (float) $insumo->stock);
        $this->assertSame(11.0, (float) $insumo->cost_per_unit);
        $this->assertSame(11000.00, (float) $insumo->cost_price);

        $this->actingAs($adminRest)
            ->withSession(['current_business_id' => $restaurant->id])
            ->delete(route('purchases.destroy', $purchaseInsumo))
            ->assertRedirect();

        $insumo->refresh();
        $this->assertSame(1000.0, (float) $insumo->stock);
        $this->assertSame(10000.00, (float) $insumo->cost_price);
        $this->assertEqualsWithDelta(10.0, (float) $insumo->cost_per_unit, 0.000001);
    }

    public function test_purchase_print_document_renders_spanish_status_labels_and_never_english_enum_values(): void
    {
        $retail = Business::create(['name' => 'Impresión Español SAS', 'business_type' => 'retail', 'is_active' => true]);
        $admin = User::factory()->create(['email' => 'admin-print-es@test.com']);
        $retail->users()->attach($admin->id, ['role_id' => $this->adminRole->id, 'is_active' => true]);

        $supplier = Supplier::withoutGlobalScopes()->create([
            'business_id' => $retail->id,
            'name' => 'Proveedor Impresión',
            'is_active' => true,
        ]);

        $cases = [
            ['number' => 'COM-202611-0101', 'payment_status' => 'paid', 'status' => 'completed', 'balance' => 0, 'paid_amount' => 100000, 'expected' => 'PAGADA'],
            ['number' => 'COM-202611-0102', 'payment_status' => 'partial', 'status' => 'completed', 'balance' => 50000, 'paid_amount' => 50000, 'expected' => 'ABONO PARCIAL'],
            ['number' => 'COM-202611-0103', 'payment_status' => 'pending', 'status' => 'completed', 'balance' => 100000, 'paid_amount' => 0, 'expected' => 'PENDIENTE'],
            ['number' => 'COM-202611-0104', 'payment_status' => 'pending', 'status' => 'cancelled', 'balance' => 0, 'paid_amount' => 0, 'expected' => 'ANULADA'],
        ];

        foreach ($cases as $idx => $c) {
            $pur = Purchase::withoutGlobalScopes()->create([
                'business_id' => $retail->id,
                'supplier_id' => $supplier->id,
                'user_id' => $admin->id,
                'purchase_number' => $c['number'],
                'supplier_invoice_number' => 'FP-' . ($idx + 1),
                'purchase_date' => Carbon::now('America/Bogota'),
                'due_date' => Carbon::now('America/Bogota')->addDays(15)->toDateString(),
                'is_credit' => $c['payment_status'] !== 'paid',
                'cost_update_mode' => 'weighted_average',
                'subtotal' => 100000,
                'tax_iva' => 0,
                'total' => 100000,
                'paid_amount' => $c['paid_amount'],
                'balance' => $c['balance'],
                'payment_status' => $c['payment_status'],
                'status' => $c['status'],
            ]);

            $resp = $this->actingAs($admin)
                ->withSession(['current_business_id' => $retail->id])
                ->get(route('purchases.print', $pur));

            $resp->assertOk();
            $html = $resp->getContent();
            $this->assertStringContainsString('Estado: <strong>' . $c['expected'] . '</strong>', $html);
            $this->assertStringNotContainsString('Estado: <strong>PAID</strong>', $html);
            $this->assertStringNotContainsString('Estado: <strong>PARTIAL</strong>', $html);
            $this->assertStringNotContainsString('Estado: <strong>PENDING</strong>', $html);
            $this->assertStringNotContainsString('Estado: <strong>CANCELLED</strong>', $html);
        }
    }

    public function test_purchase_create_view_fixes_zero_stock_copy_and_includes_responsive_mobile_item_layout(): void
    {
        $retail = Business::create(['name' => 'UX Responsive Cali', 'business_type' => 'retail', 'is_active' => true]);
        $admin = User::factory()->create(['email' => 'admin-ux-pur@test.com']);
        $retail->users()->attach($admin->id, ['role_id' => $this->adminRole->id, 'is_active' => true]);

        $resp = $this->actingAs($admin)
            ->withSession(['current_business_id' => $retail->id])
            ->get(route('purchases.create'));

        $resp->assertOk();
        $html = $resp->getContent();

        $this->assertStringContainsString('incluye agotados con stock 0', $html);
        $this->assertStringNotContainsString('agotados en $0 stock', $html);
        $this->assertStringContainsString('cost-mode-card', $html);
        $this->assertStringContainsString('@media (max-width: 991.98px)', $html);
        $this->assertStringContainsString('data-label="Costo Unit. Neto"', $html);
        $this->assertStringContainsString('data-label="PVP Venta / Margen"', $html);
        $this->assertStringContainsString('id="quickSupplierModal"', $html);
        $this->assertStringContainsString('Ej. 800.850.473-7 o 1.110.284', $html);
    }
}
