<?php

namespace Tests\Feature\Restaurant;

use App\Models\Business;
use App\Models\Category;
use App\Models\Product;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\RestaurantTable;
use App\Models\Role;
use App\Models\Sale;
use App\Models\User;
use App\Services\Restaurant\RestaurantOrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderSettlementTest extends TestCase
{
    use RefreshDatabase;

    protected Role $adminRole;
    protected Role $employeeRole;
    protected Business $businessA;
    protected Business $businessB;
    protected User $adminA;
    protected User $adminB;
    protected RestaurantTable $tableA;
    protected Product $dishPasta;
    protected Product $dishLomo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adminRole = Role::create([
            'name' => 'Administrador',
            'slug' => Role::ROLE_ADMIN,
        ]);

        $this->employeeRole = Role::create([
            'name' => 'Empleado',
            'slug' => Role::ROLE_EMPLOYEE,
        ]);

        $this->businessA = Business::create([
            'name' => 'Restaurante Cali Sabor A',
            'business_type' => 'restaurant',
            'status' => 'active',
            'is_active' => true,
        ]);

        $this->businessB = Business::create([
            'name' => 'Restaurante Cali Sabor B',
            'business_type' => 'restaurant',
            'status' => 'active',
            'is_active' => true,
        ]);

        $this->adminA = User::factory()->create(['name' => 'Admin Restaurante A']);
        $this->businessA->users()->attach($this->adminA->id, ['role_id' => $this->adminRole->id, 'is_active' => true]);

        $this->adminB = User::factory()->create(['name' => 'Admin Restaurante B']);
        $this->businessB->users()->attach($this->adminB->id, ['role_id' => $this->adminRole->id, 'is_active' => true]);

        $this->tableA = RestaurantTable::create([
            'business_id' => $this->businessA->id,
            'name' => 'Mesa 4',
            'capacity' => 4,
            'status' => 'occupied',
            'is_active' => true,
        ]);

        $categoryA = Category::create([
            'business_id' => $this->businessA->id,
            'name' => 'Platos Principales',
        ]);

        // 2 platos de $25.000 cada uno
        $this->dishPasta = Product::create([
            'business_id' => $this->businessA->id,
            'category_id' => $categoryA->id,
            'name' => 'Pasta Carbonara Gourmet',
            'sku' => 'PLT-PASTA-01',
            'product_type' => 'dish',
            'cost_price' => 10000,
            'sale_price' => 25000,
            'stock' => 15,
            'is_active' => true,
        ]);

        $this->dishLomo = Product::create([
            'business_id' => $this->businessA->id,
            'category_id' => $categoryA->id,
            'name' => 'Lomo al Trapo Tradicional',
            'sku' => 'PLT-LOMO-01',
            'product_type' => 'dish',
            'cost_price' => 12000,
            'sale_price' => 25000,
            'stock' => 15,
            'is_active' => true,
        ]);
    }

    /**
     * Caso 1 (El bug reportado):
     * Comanda con 2 platos de $25.000 ($50.000 total).
     * Se paga 1 plato mediante paySplitItems() ($25.000). Comanda queda open.
     * Se invoca el endpoint de cobro regular (orders.charge / orders.bill) pagando $25.000.
     * Aserción: Petición exitosa, comanda pasa a billed, mesa pasa a available, y ventas acumuladas suman $50.000.
     */
    public function test_case_1_successful_mixed_flow_settlement_after_partial_split_bill(): void
    {
        $order = RestaurantOrder::create([
            'business_id' => $this->businessA->id,
            'user_id' => $this->adminA->id,
            'table_id' => $this->tableA->id,
            'order_number' => 'ORD-0031',
            'order_type' => 'table',
            'status' => 'open',
            'subtotal' => 50000,
            'total' => 50000,
        ]);

        $item1 = RestaurantOrderItem::create([
            'business_id' => $this->businessA->id,
            'order_id' => $order->id,
            'product_id' => $this->dishPasta->id,
            'quantity' => 1,
            'unit_price' => 25000,
            'subtotal' => 25000,
            'status' => 'served',
            'payment_status' => 'pending',
            'batch_number' => 1,
        ]);

        $item2 = RestaurantOrderItem::create([
            'business_id' => $this->businessA->id,
            'order_id' => $order->id,
            'product_id' => $this->dishLomo->id,
            'quantity' => 1,
            'unit_price' => 25000,
            'subtotal' => 25000,
            'status' => 'served',
            'payment_status' => 'pending',
            'batch_number' => 1,
        ]);

        // Verificaciones del estado inicial
        $this->assertEquals(50000.0, $order->totalAmount());
        $this->assertEquals(0.0, $order->paidAmount());
        $this->assertEquals(50000.0, $order->pendingBalance());
        $this->assertFalse($order->hasPartialPayments());

        // Paso 1: Liquidar plato 1 ($25.000) por división de cuenta (Split Bill)
        $orderService = app(RestaurantOrderService::class);
        $splitResult = $orderService->paySplitItems(
            order: $order,
            selectedItemIds: [$item1->id],
            paymentMethod: 'cash',
            amountReceived: 25000,
            reference: null,
            user: $this->adminA
        );

        $this->assertFalse($splitResult['is_fully_paid']);
        $this->assertEquals(25000.0, $splitResult['remaining_balance']);

        $order->refresh();
        $this->assertEquals('open', $order->status);
        $this->assertEquals(50000.0, $order->totalAmount());
        $this->assertEquals(25000.0, $order->paidAmount());
        $this->assertEquals(25000.0, $order->pendingBalance());
        $this->assertTrue($order->hasPartialPayments());

        // Paso 2: Invocar el endpoint de cobro regular (orders.charge) pagando los $25.000 restantes
        $payload = [
            'payments' => [
                [
                    'method' => 'cash',
                    'amount' => 25000,
                    'cash_received' => 25000,
                    'change_given' => 0,
                ],
            ],
            'notes' => 'Cobro de saldo restante de la comanda',
        ];

        $response = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->post(route('restaurant.orders.charge', $order), $payload);

        $response->assertRedirect(route('restaurant.orders.show', $order));
        $response->assertSessionHas('success');

        // Paso 3: Aserciones críticas
        $order->refresh();
        $this->assertEquals('billed', $order->status);
        $this->assertNotNull($order->closed_at);
        $this->assertTrue($order->isFullyPaid());
        $this->assertEquals(0.0, $order->pendingBalance());

        // Mesa liberada a 'available'
        $this->tableA->refresh();
        $this->assertEquals('available', $this->tableA->status);

        // Ítems marcados como 'paid'
        $item1->refresh();
        $item2->refresh();
        $this->assertEquals('paid', $item1->payment_status);
        $this->assertEquals('paid', $item2->payment_status);

        // Ventas acumuladas de la comanda suman $50.000 (exactamente dos ventas de $25.000 cada una)
        $sales = Sale::where('restaurant_order_id', $order->id)->get();
        $this->assertCount(2, $sales);
        $this->assertEquals(50000.0, (float) $sales->sum('total'));
        $this->assertStringContainsString('Comanda cerrada y liquidada en su totalidad', $order->notes);
    }

    /**
     * Caso 2: Rechazo de sobrepago ($50.000) o pago insuficiente ($10.000) cuando el saldo pendiente es $25.000.
     */
    public function test_case_2_rejection_of_overpayment_or_underpayment_against_pending_balance(): void
    {
        $order = RestaurantOrder::create([
            'business_id' => $this->businessA->id,
            'user_id' => $this->adminA->id,
            'table_id' => $this->tableA->id,
            'order_number' => 'ORD-0032',
            'order_type' => 'table',
            'status' => 'open',
            'subtotal' => 50000,
            'total' => 50000,
        ]);

        $item1 = RestaurantOrderItem::create([
            'business_id' => $this->businessA->id,
            'order_id' => $order->id,
            'product_id' => $this->dishPasta->id,
            'quantity' => 1,
            'unit_price' => 25000,
            'subtotal' => 25000,
            'status' => 'served',
            'payment_status' => 'pending',
            'batch_number' => 1,
        ]);

        RestaurantOrderItem::create([
            'business_id' => $this->businessA->id,
            'order_id' => $order->id,
            'product_id' => $this->dishLomo->id,
            'quantity' => 1,
            'unit_price' => 25000,
            'subtotal' => 25000,
            'status' => 'served',
            'payment_status' => 'pending',
            'batch_number' => 1,
        ]);

        // Pagar 1 plato ($25.000) por división de cuenta
        $orderService = app(RestaurantOrderService::class);
        $orderService->paySplitItems(
            order: $order,
            selectedItemIds: [$item1->id],
            paymentMethod: 'cash',
            amountReceived: 25000,
            reference: null,
            user: $this->adminA
        );

        $order->refresh();
        $this->assertEquals(25000.0, $order->pendingBalance());

        // Intento 1: Enviar $50.000 (el total histórico bruto de la orden) -> DEBE RECHAZARSE
        $responseOverpay = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->post(route('restaurant.orders.charge', $order), [
                'payments' => [
                    ['method' => 'cash', 'amount' => 50000, 'cash_received' => 50000],
                ],
            ]);

        $responseOverpay->assertSessionHasErrors(['payments']);

        // Intento 2: Enviar $10.000 (pago insuficiente) -> DEBE RECHAZARSE
        $responseUnderpay = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->post(route('restaurant.orders.charge', $order), [
                'payments' => [
                    ['method' => 'cash', 'amount' => 10000, 'cash_received' => 10000],
                ],
            ]);

        $responseUnderpay->assertSessionHasErrors(['payments']);

        // Confirmar que la orden sigue abierta y no se cerró
        $this->assertEquals('open', $order->fresh()->status);
    }

    /**
     * Caso 3: Protección de ítems pagados:
     * Verificar que no se permita eliminar o reducir un plato que ya tiene payment_status === 'paid',
     * ni anular una comanda que tiene pagos parciales activos.
     */
    public function test_case_3_protection_of_paid_items_and_partially_paid_orders(): void
    {
        $order = RestaurantOrder::create([
            'business_id' => $this->businessA->id,
            'user_id' => $this->adminA->id,
            'table_id' => $this->tableA->id,
            'order_number' => 'ORD-0033',
            'order_type' => 'table',
            'status' => 'open',
            'subtotal' => 50000,
            'total' => 50000,
        ]);

        $item1 = RestaurantOrderItem::create([
            'business_id' => $this->businessA->id,
            'order_id' => $order->id,
            'product_id' => $this->dishPasta->id,
            'quantity' => 1,
            'unit_price' => 25000,
            'subtotal' => 25000,
            'status' => 'served',
            'payment_status' => 'pending',
            'batch_number' => 1,
        ]);

        $item2 = RestaurantOrderItem::create([
            'business_id' => $this->businessA->id,
            'order_id' => $order->id,
            'product_id' => $this->dishLomo->id,
            'quantity' => 1,
            'unit_price' => 25000,
            'subtotal' => 25000,
            'status' => 'served',
            'payment_status' => 'pending',
            'batch_number' => 1,
        ]);

        // Pagar item 1
        $orderService = app(RestaurantOrderService::class);
        $orderService->paySplitItems(
            order: $order,
            selectedItemIds: [$item1->id],
            paymentMethod: 'cash',
            amountReceived: 25000,
            reference: null,
            user: $this->adminA
        );

        $item1->refresh();
        $this->assertTrue($item1->isPaid());

        // Intento 1: Eliminar el ítem 1 que ya está pagado
        $responseDelete = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->delete(route('restaurant.orders.items.destroy', [$order, $item1]), [
                'reason' => 'Cliente pidió devolución',
                'quantity_to_remove' => 1,
            ]);

        $responseDelete->assertSessionHasErrors(['item']);
        $this->assertEquals('served', $item1->fresh()->status);

        // Intento 2: Anular la comanda completa que ya contiene ítems pagados
        $responseCancelOrder = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->post(route('restaurant.orders.cancel', $order), [
                'reason' => 'Anular mesa completa',
            ]);

        $responseCancelOrder->assertSessionHasErrors(['order']);
        $this->assertEquals('open', $order->fresh()->status);
    }

    /**
     * Caso 4: Cobro exitoso utilizando el alias de ruta 'orders.bill'.
     */
    public function test_case_4_order_billing_via_alias_orders_bill(): void
    {
        $order = RestaurantOrder::create([
            'business_id' => $this->businessA->id,
            'user_id' => $this->adminA->id,
            'table_id' => $this->tableA->id,
            'order_number' => 'ORD-0034',
            'order_type' => 'table',
            'status' => 'open',
            'subtotal' => 25000,
            'total' => 25000,
        ]);

        RestaurantOrderItem::create([
            'business_id' => $this->businessA->id,
            'order_id' => $order->id,
            'product_id' => $this->dishPasta->id,
            'quantity' => 1,
            'unit_price' => 25000,
            'subtotal' => 25000,
            'status' => 'served',
            'payment_status' => 'pending',
            'batch_number' => 1,
        ]);

        $response = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->post(route('restaurant.orders.bill', $order), [
                'payments' => [
                    ['method' => 'card', 'amount' => 25000, 'reference' => 'VOUCHER-12345'],
                ],
            ]);

        $response->assertRedirect(route('restaurant.orders.show', $order));
        $this->assertEquals('billed', $order->fresh()->status);
        $this->assertEquals('available', $this->tableA->fresh()->status);
    }

    /**
     * Caso 5: Aislamiento multi-tenant (Usuario de Empresa B no puede cobrar orden de Empresa A).
     */
    public function test_case_5_multi_tenant_isolation_on_order_charging(): void
    {
        $order = RestaurantOrder::create([
            'business_id' => $this->businessA->id,
            'user_id' => $this->adminA->id,
            'table_id' => $this->tableA->id,
            'order_number' => 'ORD-0035',
            'order_type' => 'table',
            'status' => 'open',
            'subtotal' => 25000,
            'total' => 25000,
        ]);

        RestaurantOrderItem::create([
            'business_id' => $this->businessA->id,
            'order_id' => $order->id,
            'product_id' => $this->dishPasta->id,
            'quantity' => 1,
            'unit_price' => 25000,
            'subtotal' => 25000,
            'status' => 'served',
            'payment_status' => 'pending',
            'batch_number' => 1,
        ]);

        // Usuario de Negocio B intenta cobrar comanda de Negocio A
        $response = $this->actingAs($this->adminB)
            ->withSession(['current_business_id' => $this->businessB->id])
            ->post(route('restaurant.orders.charge', $order), [
                'payments' => [
                    ['method' => 'cash', 'amount' => 25000, 'cash_received' => 25000],
                ],
            ]);

        // Debe ser bloqueado por autorización / multi-tenancy (403 o 404)
        $this->assertTrue(in_array($response->status(), [403, 404]));
        $this->assertEquals('open', $order->fresh()->status);
    }

    /**
     * Caso 6: Verificación de métodos y accesores computados en RestaurantOrder.
     */
    public function test_case_6_model_financial_attributes_and_accessors_integrity(): void
    {
        $order = RestaurantOrder::create([
            'business_id' => $this->businessA->id,
            'user_id' => $this->adminA->id,
            'table_id' => $this->tableA->id,
            'order_number' => 'ORD-0036',
            'order_type' => 'table',
            'status' => 'open',
            'subtotal' => 50000,
            'total' => 50000,
        ]);

        RestaurantOrderItem::create([
            'business_id' => $this->businessA->id,
            'order_id' => $order->id,
            'product_id' => $this->dishPasta->id,
            'quantity' => 1,
            'unit_price' => 25000,
            'subtotal' => 25000,
            'status' => 'served',
            'payment_status' => 'paid',
            'batch_number' => 1,
        ]);

        RestaurantOrderItem::create([
            'business_id' => $this->businessA->id,
            'order_id' => $order->id,
            'product_id' => $this->dishLomo->id,
            'quantity' => 1,
            'unit_price' => 25000,
            'subtotal' => 25000,
            'status' => 'served',
            'payment_status' => 'pending',
            'batch_number' => 1,
        ]);

        $order->load('items');

        $this->assertEquals(50000.0, $order->total_amount);
        $this->assertEquals(25000.0, $order->paid_amount);
        $this->assertEquals(25000.0, $order->pending_balance);
        $this->assertTrue($order->has_partial_payments);
        $this->assertFalse($order->isFullyPaid());
        $this->assertCount(1, $order->unpaidItems());
    }

    /**
     * Test 1: Jerarquía de Badges en index: Una comanda facturada/cerrada (status: billed)
     * que tuvo pre-cuenta emitida (precount_printed_at != null) debe mostrarse como
     * "Cerrada / Pagada" (bg-success) y NO como "En Cobro / Pre-cuenta emitida".
     */
    public function test_status_badge_hierarchy_in_orders_index_prioritizes_billed_over_precount(): void
    {
        $order = RestaurantOrder::create([
            'business_id' => $this->businessA->id,
            'user_id' => $this->adminA->id,
            'table_id' => $this->tableA->id,
            'order_number' => 'ORD-0099',
            'order_type' => 'table',
            'status' => 'billed',
            'precount_printed_at' => now()->subMinutes(10),
            'closed_at' => now(),
            'subtotal' => 50000,
            'total' => 50000,
        ]);

        $response = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->get(route('restaurant.orders.index'));

        $response->assertOk();
        $response->assertSee('ORD-0099');
        $response->assertSee('Cerrada / Pagada');
        $response->assertDontSee('En Cobro / Pre-cuenta emitida');
    }

    /**
     * Test 2: Bloqueo Visual en show: Al visitar una comanda liquidada/facturada (status: billed),
     * el formulario inferior y el botón "Confirmar y Enviar a Cocina" NO deben existir en el HTML,
     * y en su lugar debe renderizarse el bloque ergonómico con "Volver al Salón y Mesas".
     */
    public function test_visual_lock_in_show_view_hides_add_items_form_and_renders_return_links_when_order_billed(): void
    {
        $order = RestaurantOrder::create([
            'business_id' => $this->businessA->id,
            'user_id' => $this->adminA->id,
            'table_id' => $this->tableA->id,
            'order_number' => 'ORD-0100',
            'order_type' => 'table',
            'status' => 'billed',
            'precount_printed_at' => now()->subMinutes(15),
            'closed_at' => now(),
            'subtotal' => 50000,
            'total' => 50000,
        ]);

        RestaurantOrderItem::create([
            'business_id' => $this->businessA->id,
            'order_id' => $order->id,
            'product_id' => $this->dishPasta->id,
            'quantity' => 2,
            'unit_price' => 25000,
            'subtotal' => 50000,
            'status' => 'served',
            'payment_status' => 'paid',
            'batch_number' => 1,
        ]);

        $response = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->get(route('restaurant.orders.show', $order));

        $response->assertOk();
        // El botón de enviar más platos a cocina no debe existir
        $response->assertDontSee('Confirmar y Enviar a Cocina');
        // Debe mostrar el panel ergonómico de comanda cerrada con sus botones de navegación
        $response->assertSee('Volver al Salón y Mesas');
        $response->assertSee('Ir a Comandas de Hoy');
        $response->assertSee('Comanda Cerrada y Facturada');
        $response->assertSee('Esta comanda ha sido liquidada en su totalidad');
    }

    /**
     * Test 3: Rechazo Defensivo en Backend: Intentar hacer un POST a agregar ítem
     * en una orden con status = 'billed' debe ser rechazado impidiendo la modificación.
     */
    public function test_backend_rejection_when_attempting_to_add_items_to_billed_order(): void
    {
        $order = RestaurantOrder::create([
            'business_id' => $this->businessA->id,
            'user_id' => $this->adminA->id,
            'table_id' => $this->tableA->id,
            'order_number' => 'ORD-0101',
            'order_type' => 'table',
            'status' => 'billed',
            'closed_at' => now(),
            'subtotal' => 25000,
            'total' => 25000,
        ]);

        $response = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->post(route('restaurant.orders.items.store', $order), [
                'items' => [
                    [
                        'product_id' => $this->dishPasta->id,
                        'quantity' => 1,
                    ],
                ],
            ]);

        $response->assertRedirect(route('restaurant.orders.show', $order));
        $response->assertSessionHas('error', 'No se pueden agregar platos a una comanda que ya ha sido cerrada y facturada.');

        // Verificar que no se creó ningún ítem nuevo
        $this->assertEquals(0, RestaurantOrderItem::where('order_id', $order->id)->count());
    }

    /**
     * Test: Corrección de raíz del doble cobro de domicilio (ORD-0398).
     * 1 plato de $20.000 + delivery_fee de $3.000 = total $23.000.
     * El HTML no debe renderizar $26.000, el subtotal de consumo debe ser $20.000,
     * el flete $3.000 y el total a liquidar $23.000.
     * Al cobrar con $23.000 en efectivo, la orden pasa a 'billed' y la venta almacena total = 23000, subtotal = 20000, delivery_fee = 3000.
     */
    public function test_delivery_order_settlement_avoids_double_charging_delivery_fee(): void
    {
        $order = RestaurantOrder::create([
            'business_id' => $this->businessA->id,
            'user_id' => $this->adminA->id,
            'order_number' => 'ORD-0398',
            'order_type' => 'delivery',
            'status' => 'open',
            'customer_name' => 'Cliente Domicilio',
            'delivery_address' => 'Calle 10 # 5-20, Cali',
            'delivery_phone' => '3123456789',
            'delivery_fee' => 3000.00,
            'subtotal' => 20000.00,
            'total' => 23000.00,
        ]);

        RestaurantOrderItem::create([
            'business_id' => $this->businessA->id,
            'order_id' => $order->id,
            'product_id' => $this->dishPasta->id,
            'quantity' => 1,
            'unit_price' => 20000.00,
            'subtotal' => 20000.00,
            'status' => 'served',
            'payment_status' => 'pending',
            'batch_number' => 1,
        ]);

        $order->load(['items', 'sales']);

        // 1. Verificación en el modelo
        $this->assertEquals(20000.00, $order->itemsSubtotal());
        $this->assertEquals(3000.00, $order->deliveryFeeAmount());
        $this->assertEquals(23000.00, $order->totalAmount());
        $this->assertEquals(20000.00, $order->pendingItemsSubtotal());
        $this->assertEquals(3000.00, $order->pendingDeliveryFee());
        $this->assertEquals(23000.00, $order->pendingBalance());

        // 2. Verificación de la vista show
        $response = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->get(route('restaurant.orders.show', $order));

        $response->assertOk();
        $html = $response->getContent();

        // No debe mostrar $26.000 ni $26,000 en ningún lugar
        $this->assertStringNotContainsString('26.000', $html);
        $this->assertStringNotContainsString('26,000', $html);

        // Subtotal de consumo en $20,000.00, flete en $3,000.00
        $response->assertSee('20,000.00');
        $response->assertSee('3,000.00');

        // 3. POST de cobro/facturación enviando exactamente $23.000
        $chargePayload = [
            'payments' => [
                [
                    'method' => 'cash',
                    'amount' => 23000.00,
                    'cash_received' => 23000.00,
                    'change_given' => 0.00,
                ],
            ],
            'discount_percentage' => 0,
        ];

        $postResponse = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->post(route('restaurant.orders.charge', $order), $chargePayload);

        $postResponse->assertRedirect(route('restaurant.orders.show', $order));
        $postResponse->assertSessionHasNoErrors();

        $order->refresh();
        $this->assertEquals('billed', $order->status);
        $this->assertEquals(0.00, $order->pendingBalance());

        $sale = Sale::where('restaurant_order_id', $order->id)->first();
        $this->assertNotNull($sale);
        $this->assertEquals(20000.00, (float) $sale->subtotal);
        $this->assertEquals(3000.00, (float) $sale->delivery_fee);
        $this->assertEquals(23000.00, (float) $sale->total);
        $this->assertEquals('completed', $sale->status);
    }

    /**
     * Test: Domicilio con descuento e impuesto INC.
     * Platos: $50.000, Flete: $5.000.
     * Descuento: 10% (-$5.000 sobre platos -> netItems = $45.000).
     * INC 8%: (+$3.600 sobre netItems).
     * Domicilio: (+$5.000).
     * Total esperado: $45.000 + $3.600 + $5.000 = $53.600.
     */
    public function test_delivery_order_settlement_with_discount_and_tax_inc(): void
    {
        $order = RestaurantOrder::create([
            'business_id' => $this->businessA->id,
            'user_id' => $this->adminA->id,
            'order_number' => 'ORD-0399',
            'order_type' => 'delivery',
            'status' => 'open',
            'customer_name' => 'Cliente Gourmet',
            'delivery_address' => 'Av Colombia # 12-34',
            'delivery_phone' => '3159998877',
            'delivery_fee' => 5000.00,
            'subtotal' => 50000.00,
            'total' => 55000.00,
        ]);

        RestaurantOrderItem::create([
            'business_id' => $this->businessA->id,
            'order_id' => $order->id,
            'product_id' => $this->dishPasta->id,
            'quantity' => 2,
            'unit_price' => 25000.00,
            'subtotal' => 50000.00,
            'status' => 'served',
            'payment_status' => 'pending',
            'batch_number' => 1,
        ]);

        $order->load(['items', 'sales']);

        // Base items = 50.000, Delivery fee = 5.000
        $this->assertEquals(50000.00, $order->itemsSubtotal());
        $this->assertEquals(5000.00, $order->deliveryFeeAmount());

        $chargePayload = [
            'discount_percentage' => 10,
            'include_tax' => true,
            'payments' => [
                [
                    'method' => 'cash',
                    'amount' => 53600.00,
                    'cash_received' => 53600.00,
                    'change_given' => 0.00,
                ],
            ],
        ];

        $postResponse = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->post(route('restaurant.orders.charge', $order), $chargePayload);

        $postResponse->assertRedirect(route('restaurant.orders.show', $order));
        $postResponse->assertSessionHasNoErrors();

        $order->refresh();
        $this->assertEquals('billed', $order->status);

        $sale = Sale::where('restaurant_order_id', $order->id)->first();
        $this->assertNotNull($sale);
        $this->assertEquals(50000.00, (float) $sale->subtotal);
        $this->assertEquals(5000.00, (float) $sale->discount);
        $this->assertEquals(10.0, (float) $sale->discount_percentage);
        $this->assertEquals(3600.00, (float) $sale->tax_inc);
        $this->assertEquals(5000.00, (float) $sale->delivery_fee);
        $this->assertEquals(53600.00, (float) $sale->total);
    }

    /**
     * Test: La notificación flash de cobro exitoso se renderiza exactamente 1 sola vez en show (sin duplicidad).
     */
    public function test_settlement_success_flash_message_renders_exactly_once_without_duplicates(): void
    {
        $order = RestaurantOrder::create([
            'business_id' => $this->businessA->id,
            'user_id' => $this->adminA->id,
            'table_id' => $this->tableA->id,
            'order_number' => 'ORD-0099',
            'order_type' => 'table',
            'status' => 'open',
            'subtotal' => 25000,
            'total' => 25000,
        ]);

        RestaurantOrderItem::create([
            'business_id' => $this->businessA->id,
            'order_id' => $order->id,
            'product_id' => $this->dishPasta->id,
            'quantity' => 1,
            'unit_price' => 25000,
            'subtotal' => 25000,
            'status' => 'served',
            'payment_status' => 'pending',
            'batch_number' => 1,
        ]);

        $response = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->post(route('restaurant.orders.charge', $order), [
                'payments' => [
                    ['method' => 'cash', 'amount' => 25000, 'cash_received' => 25000, 'change_given' => 0],
                ],
            ]);

        $response->assertRedirect(route('restaurant.orders.show', $order));

        $followResponse = $this->followRedirects($response);
        $followResponse->assertOk();

        $content = $followResponse->getContent();
        $this->assertSame(
            1,
            substr_count($content, 'cobrada y liquidada exitosamente'),
            'El mensaje de éxito de comanda cobrada debe renderizarse exactamente 1 sola vez en el HTML.'
        );
    }

    /**
     * Test: Validación preventiva de stock rechaza productos estándar con stock insuficiente al abrir comanda (sin error 500).
     */
    public function test_preventive_stock_validation_rejects_standard_products_with_insufficient_stock_when_opening_order(): void
    {
        $this->tableA->update(['status' => 'available']);

        $category = Category::create([
            'business_id' => $this->businessA->id,
            'name' => 'Bebidas Embotelladas',
        ]);

        $cocaCola = Product::create([
            'business_id' => $this->businessA->id,
            'category_id' => $category->id,
            'name' => 'Coca Cola 400ml',
            'sku' => 'BEB-CC-01',
            'product_type' => 'standard',
            'cost_price' => 2000,
            'sale_price' => 4500,
            'stock' => 2,
            'is_active' => true,
        ]);

        $response = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->from(route('restaurant.orders.create'))
            ->post(route('restaurant.orders.store'), [
                'table_id' => $this->tableA->id,
                'customer_name' => 'Cliente Mesa Preventiva',
                'items' => [
                    [
                        'product_id' => $cocaCola->id,
                        'quantity' => 5,
                    ],
                ],
            ]);

        // Debe redirigir de vuelta con error limpio en sesión (302, NO 500)
        $response->assertStatus(302);
        $response->assertRedirect(route('restaurant.orders.create'));
        $response->assertSessionHasErrors(['inventory']);
        $response->assertSessionHas('error');

        $errorMessage = session('error');
        $this->assertStringContainsString("Stock insuficiente para 'Coca Cola 400ml'", $errorMessage);
        $this->assertStringContainsString("Existencias disponibles: 2", $errorMessage);
        $this->assertStringContainsString("Cantidad solicitada: 5", $errorMessage);

        // La orden no debe haberse creado
        $this->assertDatabaseMissing('restaurant_orders', [
            'business_id' => $this->businessA->id,
            'customer_name' => 'Cliente Mesa Preventiva',
        ]);
    }

    /**
     * Test: Validación preventiva rechaza agregar productos estándar a una orden existente si supera el stock.
     */
    public function test_preventive_stock_validation_rejects_standard_products_when_adding_items_to_existing_order(): void
    {
        $category = Category::create([
            'business_id' => $this->businessA->id,
            'name' => 'Bebidas Embotelladas',
        ]);

        $jugoHit = Product::create([
            'business_id' => $this->businessA->id,
            'category_id' => $category->id,
            'name' => 'Jugo Hit Mora',
            'sku' => 'BEB-HIT-01',
            'product_type' => 'standard',
            'cost_price' => 1500,
            'sale_price' => 3500,
            'stock' => 1,
            'is_active' => true,
        ]);

        $order = RestaurantOrder::create([
            'business_id' => $this->businessA->id,
            'user_id' => $this->adminA->id,
            'table_id' => $this->tableA->id,
            'order_number' => 'ORD-0105',
            'order_type' => 'table',
            'status' => 'open',
            'subtotal' => 25000,
            'total' => 25000,
        ]);

        RestaurantOrderItem::create([
            'business_id' => $this->businessA->id,
            'order_id' => $order->id,
            'product_id' => $this->dishPasta->id,
            'quantity' => 1,
            'unit_price' => 25000,
            'subtotal' => 25000,
            'status' => 'served',
            'payment_status' => 'pending',
            'batch_number' => 1,
        ]);

        $initialItemCount = RestaurantOrderItem::where('order_id', $order->id)->count();

        $response = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->from(route('restaurant.orders.show', $order))
            ->post(route('restaurant.orders.items.store', $order), [
                'items' => [
                    [
                        'product_id' => $jugoHit->id,
                        'quantity' => 2,
                    ],
                ],
            ]);

        $response->assertStatus(302);
        $response->assertRedirect(route('restaurant.orders.show', $order));
        $response->assertSessionHasErrors(['inventory']);
        $response->assertSessionHas('error');

        $errorMessage = session('error');
        $this->assertStringContainsString("Stock insuficiente para 'Jugo Hit Mora'", $errorMessage);
        $this->assertStringContainsString("Existencias disponibles: 1", $errorMessage);
        $this->assertStringContainsString("Cantidad solicitada: 2", $errorMessage);

        // No debe haberse agregado ningún nuevo ítem
        $this->assertEquals($initialItemCount, RestaurantOrderItem::where('order_id', $order->id)->count());
    }

    /**
     * Test: Los productos de tipo Menú / Cocina (dish / menu) pueden ordenarse y cobrarse libremente con stock 0.
     */
    public function test_dish_and_menu_products_can_be_ordered_and_billed_with_zero_stock(): void
    {
        $this->tableA->update(['status' => 'available']);

        $category = Category::create([
            'business_id' => $this->businessA->id,
            'name' => 'Cocina Caliente',
        ]);

        $dishZeroStock = Product::create([
            'business_id' => $this->businessA->id,
            'category_id' => $category->id,
            'name' => 'Sancocho Especial de Gallina',
            'sku' => 'PLT-SANC-01',
            'product_type' => 'dish',
            'cost_price' => 8000,
            'sale_price' => 28000,
            'stock' => 0,
            'is_active' => true,
        ]);

        $response = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->post(route('restaurant.orders.store'), [
                'table_id' => $this->tableA->id,
                'customer_name' => 'Comensal Sancocho',
                'items' => [
                    [
                        'product_id' => $dishZeroStock->id,
                        'quantity' => 3,
                    ],
                ],
            ]);

        $order = RestaurantOrder::where('business_id', $this->businessA->id)
            ->where('customer_name', 'Comensal Sancocho')
            ->first();

        $this->assertNotNull($order, 'La orden con plato de stock 0 debe crearse exitosamente.');
        $response->assertRedirect(route('restaurant.orders.show', $order));

        // Proceder a cobrar y liquidar la comanda
        $chargeResponse = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->post(route('restaurant.orders.charge', $order), [
                'payments' => [
                    ['method' => 'cash', 'amount' => 84000, 'cash_received' => 84000, 'change_given' => 0],
                ],
            ]);

        $chargeResponse->assertRedirect(route('restaurant.orders.show', $order));

        $order->refresh();
        $this->assertEquals('billed', $order->status);

        $sale = Sale::where('restaurant_order_id', $order->id)->first();
        $this->assertNotNull($sale);
        $this->assertEquals(84000.0, (float) $sale->total);
    }

    /**
     * Test: Trazabilidad de extremo a extremo de las notas generales de la comanda en tirillas y venta final.
     */
    public function test_general_order_notes_traceability_end_to_end_in_tickets_and_fiscal_sale(): void
    {
        $generalNote = 'Prueba general de notas de la orden y despacho prioritario';
        $deliveryNote = 'Timbrar fuerte en el portón verde';
        $itemNote = 'Sin cebolla y término medio';

        $response = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->post(route('restaurant.orders.store-delivery'), [
                'order_type' => 'delivery',
                'customer_name' => 'Andrea García',
                'delivery_phone' => '3123456789',
                'delivery_address' => 'Carrera 100 # 16-20 Apto 402',
                'delivery_notes' => $deliveryNote,
                'notes' => $generalNote,
                'delivery_fee' => 4000,
                'items' => [
                    [
                        'product_id' => $this->dishPasta->id,
                        'quantity' => 1,
                        'notes' => $itemNote,
                    ],
                ],
            ]);

        $order = RestaurantOrder::where('business_id', $this->businessA->id)
            ->where('customer_name', 'Andrea García')
            ->first();

        $this->assertNotNull($order);
        $this->assertStringContainsString($generalNote, $order->notes);
        $this->assertEquals($generalNote, $order->clean_notes);

        // 1. Verificar visualización en Tirilla de Despacho (dispatch-ticket)
        $dispatchTicketResp = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->get(route('restaurant.orders.dispatch-ticket', $order));

        $dispatchTicketResp->assertOk();
        $dispatchHtml = $dispatchTicketResp->getContent();
        $this->assertStringContainsString($generalNote, $dispatchHtml, 'La tirilla de despacho debe mostrar las notas generales.');
        $this->assertStringContainsString($deliveryNote, $dispatchHtml, 'La tirilla de despacho debe mostrar las indicaciones de entrega.');
        $this->assertStringContainsString($itemNote, $dispatchHtml, 'La tirilla de despacho debe mostrar las notas de ítem.');

        // 2. Verificar visualización en Tirilla de Cocina (kitchen-ticket)
        $kitchenTicketResp = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->get(route('restaurant.orders.kitchen-ticket', $order));

        $kitchenTicketResp->assertOk();
        $kitchenHtml = $kitchenTicketResp->getContent();
        $this->assertStringContainsString($generalNote, $kitchenHtml, 'La comanda de cocina debe mostrar las notas generales.');

        // 3. Cobrar comanda y verificar transferencia a Sale y Comprobante Fiscal
        $totalToPay = 25000 + 4000;
        $chargeResponse = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->post(route('restaurant.orders.charge', $order), [
                'payments' => [
                    ['method' => 'cash', 'amount' => $totalToPay, 'cash_received' => 30000, 'change_given' => 1000],
                ],
            ]);

        $chargeResponse->assertRedirect(route('restaurant.orders.show', $order));

        $sale = Sale::where('restaurant_order_id', $order->id)->first();
        $this->assertNotNull($sale, 'Debe generarse una venta al cobrar la comanda.');
        $this->assertStringContainsString($generalNote, $sale->notes, 'La venta fiscal debe preservar las notas generales de la comanda.');

        // 4. Verificar que el comprobante de venta final muestre las notas
        $saleReceiptResp = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->get(route('sales.print.receipt', $sale));

        $saleReceiptResp->assertOk();
        $this->assertStringContainsString($generalNote, $saleReceiptResp->getContent(), 'El comprobante/tirilla fiscal debe mostrar las notas generales.');

        $saleShowResp = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->get(route('sales.show', $sale));

        $saleShowResp->assertOk();
        $this->assertStringContainsString($generalNote, $saleShowResp->getContent(), 'La vista de venta debe mostrar las notas generales.');
    }

    /**
     * Test: el stock disponible mostrado y validado resta las unidades comprometidas en órdenes abiertas.
     */
    public function test_available_stock_in_order_forms_and_validation_subtracts_committed_stock_from_open_orders(): void
    {
        // 1. Crear producto estándar con stock físico = 17
        $drink = Product::create([
            'business_id' => $this->businessA->id,
            'name' => 'Cerveza Club Colombia Dorada',
            'sku' => 'BEV-CERV-01',
            'product_type' => 'standard',
            'cost_price' => 3500,
            'sale_price' => 7000,
            'stock' => 17,
            'is_active' => true,
        ]);

        // 2. Crear una mesa disponible y una orden de salón abierta que comprometa 1 unidad (no cobrada)
        $tableFree = RestaurantTable::create([
            'business_id' => $this->businessA->id,
            'name' => 'Mesa Libre 10',
            'capacity' => 4,
            'status' => 'available',
            'is_active' => true,
        ]);

        $orderService = app(RestaurantOrderService::class);
        $openOrder = $orderService->openTableOrder($this->businessA->id, $this->adminA->id, [
            'table_id' => $tableFree->id,
            'guest_count' => 2,
            'items' => [
                [
                    'product_id' => $drink->id,
                    'quantity' => 1,
                    'notes' => 'Bien fría',
                ],
            ],
        ]);

        $this->assertContains($openOrder->status, ['open', 'in_kitchen']);
        $this->assertNull($openOrder->sale_id);

        // 3. Consultar las vistas de creación de salón y domicilio
        $salonResp = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->get(route('restaurant.orders.create'));
        $salonResp->assertOk();
        $salonHtml = $salonResp->getContent();
        // Debe mostrar 16 disp. y data-stock="16"
        $this->assertStringContainsString('data-stock="16"', $salonHtml);
        $this->assertStringContainsString('16 disp.', $salonHtml);
        $this->assertStringNotContainsString('17 disp.', $salonHtml);

        $deliveryResp = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->get(route('restaurant.orders.create-delivery'));
        $deliveryResp->assertOk();
        $deliveryHtml = $deliveryResp->getContent();
        $this->assertStringContainsString('data-stock="16"', $deliveryHtml);
        $this->assertStringContainsString('16 disp.', $deliveryHtml);
        $this->assertStringNotContainsString('17 disp.', $deliveryHtml);

        // 4. Consultar API de búsqueda de productos
        $searchResp = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->getJson('/api/products/search?q=Cerveza');
        $searchResp->assertOk();
        $searchJson = $searchResp->json();
        $this->assertNotEmpty($searchJson);
        $found = collect($searchJson)->firstWhere('id', $drink->id);
        $this->assertNotNull($found);
        $this->assertEquals(16, $found['stock']);

        // 5. Intentar pedir 17 unidades en una nueva orden -> debe fallar con error de validación
        $postFailResp = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->post(route('restaurant.orders.store-delivery'), [
                'order_type' => 'delivery',
                'customer_name' => 'Cliente Sediento',
                'delivery_phone' => '3001234567',
                'delivery_address' => 'Calle 5 # 10-20',
                'items' => [
                    [
                        'product_id' => $drink->id,
                        'quantity' => 17,
                    ],
                ],
            ]);
        $postFailResp->assertSessionHasErrors(['inventory']);
        $this->assertStringContainsString('Existencias disponibles: 16, Cantidad solicitada: 17', session('errors')->first('inventory'));

        // 6. Pedir exactamente 16 unidades -> debe tener éxito
        $postSuccessResp = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->post(route('restaurant.orders.store-delivery'), [
                'order_type' => 'delivery',
                'customer_name' => 'Cliente Sediento',
                'delivery_phone' => '3001234567',
                'delivery_address' => 'Calle 5 # 10-20',
                'items' => [
                    [
                        'product_id' => $drink->id,
                        'quantity' => 16,
                    ],
                ],
            ]);
        $postSuccessResp->assertSessionHasNoErrors();
    }

    /**
     * Verifica que al abrir y cobrar una comanda de mesa con el usuario 'Pedrito' sin cliente,
     * el cliente sea canónicamente 'Consumidor Final' y el vendedor sea 'Pedrito'.
     */
    public function test_table_order_billing_sets_canonical_consumidor_final_and_retains_waiter_pedrito(): void
    {
        $waiterPedrito = User::factory()->create([
            'name' => 'Pedrito',
            'email' => 'pedrito@restaurantecali.com',
        ]);
        $this->businessA->users()->attach($waiterPedrito->id, ['role_id' => $this->employeeRole->id, 'is_active' => true]);

        // 1. Abrir comanda desde mesas sin especificar cliente
        $order = RestaurantOrder::create([
            'business_id' => $this->businessA->id,
            'user_id' => $waiterPedrito->id,
            'table_id' => $this->tableA->id,
            'order_number' => 'ORD-0019',
            'order_type' => 'table',
            'status' => 'open',
            'customer_name' => null,
            'customer_document' => null,
            'subtotal' => 25000,
            'total' => 25000,
        ]);

        RestaurantOrderItem::create([
            'business_id' => $this->businessA->id,
            'order_id' => $order->id,
            'product_id' => $this->dishPasta->id,
            'quantity' => 1,
            'unit_price' => 25000,
            'subtotal' => 25000,
            'status' => 'served',
        ]);

        // 2. Cobrar la comanda con Pedrito autenticado
        $response = $this->actingAs($waiterPedrito)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->post(route('restaurant.orders.bill', $order), [
                'payments' => [
                    [
                        'method' => 'cash',
                        'amount' => 25000,
                        'cash_received' => 30000,
                    ],
                ],
            ]);

        $response->assertSessionHasNoErrors();
        $response->assertRedirect();

        // 3. Verificar el modelo Sale
        $sale = Sale::where('restaurant_order_id', $order->id)->firstOrFail();
        $this->assertEquals('CONSUMIDOR FINAL', $sale->customer_name);
        $this->assertEquals('222222222222', $sale->customer_document);
        $this->assertEquals('CONSUMIDOR FINAL', $sale->display_customer_name);
        $this->assertEquals($waiterPedrito->id, $sale->user_id);
        $this->assertEquals('Pedrito', $sale->user->name);

        // 4. Verificar sales.show (Comprobante de venta)
        $showResponse = $this->actingAs($waiterPedrito)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->get(route('sales.show', $sale));

        $showResponse->assertStatus(200);
        $showResponse->assertSee('CONSUMIDOR FINAL');
        $showResponse->assertSee('Pedrito');

        // 5. Verificar sales.print-receipt (Ticket de venta / Tirilla)
        $receiptResponse = $this->actingAs($waiterPedrito)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->get(route('sales.print-receipt', $sale));

        $receiptResponse->assertStatus(200);
        $receiptResponse->assertSee('CONSUMIDOR FINAL');
        $receiptResponse->assertSee('Pedrito');
    }

    public function test_can_split_order_bill_in_equal_parts_with_individual_tip_and_mixed_payments(): void
    {
        $category = Category::create([
            'business_id' => $this->businessA->id,
            'name' => 'Bebidas y Postres',
        ]);

        $cocaCola = Product::create([
            'business_id' => $this->businessA->id,
            'category_id' => $category->id,
            'name' => 'Coca Cola 400ml',
            'sku' => 'BEB-EQ-01',
            'product_type' => 'standard',
            'cost_price' => 2000,
            'sale_price' => 10000,
            'stock' => 10,
            'is_active' => true,
        ]);

        $postre = Product::create([
            'business_id' => $this->businessA->id,
            'category_id' => $category->id,
            'name' => 'Postre de Limón',
            'sku' => 'POS-EQ-01',
            'product_type' => 'dish',
            'cost_price' => 3000,
            'sale_price' => 10000,
            'stock' => 10,
            'is_active' => true,
        ]);

        // Comanda de $70.000 (Pasta $25.000 + Lomo $25.000 + CocaCola $10.000 + Postre $10.000)
        $order = RestaurantOrder::create([
            'business_id' => $this->businessA->id,
            'user_id' => $this->adminA->id,
            'table_id' => $this->tableA->id,
            'order_type' => 'table',
            'order_number' => 'ORD-TEST-EQ1',
            'status' => 'open',
            'subtotal' => 70000,
            'total' => 70000,
        ]);

        RestaurantOrderItem::create([
            'business_id' => $this->businessA->id,
            'order_id' => $order->id,
            'product_id' => $this->dishPasta->id,
            'quantity' => 1,
            'unit_price' => 25000,
            'subtotal' => 25000,
            'status' => 'served',
            'payment_status' => 'pending',
        ]);

        RestaurantOrderItem::create([
            'business_id' => $this->businessA->id,
            'order_id' => $order->id,
            'product_id' => $this->dishLomo->id,
            'quantity' => 1,
            'unit_price' => 25000,
            'subtotal' => 25000,
            'status' => 'served',
            'payment_status' => 'pending',
        ]);

        RestaurantOrderItem::create([
            'business_id' => $this->businessA->id,
            'order_id' => $order->id,
            'product_id' => $cocaCola->id,
            'quantity' => 1,
            'unit_price' => 10000,
            'subtotal' => 10000,
            'status' => 'served',
            'payment_status' => 'pending',
        ]);

        RestaurantOrderItem::create([
            'business_id' => $this->businessA->id,
            'order_id' => $order->id,
            'product_id' => $postre->id,
            'quantity' => 1,
            'unit_price' => 10000,
            'subtotal' => 10000,
            'status' => 'served',
            'payment_status' => 'pending',
        ]);

        // Asegurar que la mesa esté marcada como ocupada antes de pagar
        $this->tableA->update(['status' => 'occupied']);

        // Parte 1 de 2: Con 10% de propina ($35.000 base + $3.500 propina = $38.500)
        $response1 = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->post(route('restaurant.orders.split-payment', $order), [
                'split_mode' => 'equal',
                'equal_parts_total' => 2,
                'equal_parts_paying' => 1,
                'include_tip' => true,
                'payments' => [
                    [
                        'method' => 'cash',
                        'amount' => 38500,
                        'cash_received' => 40000,
                    ],
                ],
            ]);

        $response1->assertSessionHasNoErrors();
        $response1->assertRedirect(route('restaurant.orders.show', $order));

        $orderFresh = $order->fresh(['sales', 'items', 'table']);
        $this->assertEquals('open', $orderFresh->status);
        $this->assertEquals(35000.0, (float) $orderFresh->pendingBalance());
        $this->assertEquals('occupied', $this->tableA->fresh()->status);
        // El stock del producto estándar aún no debe descontarse porque la comanda sigue abierta
        $this->assertEquals(10, $cocaCola->fresh()->stock);

        $sale1 = Sale::where('restaurant_order_id', $order->id)->firstOrFail();
        $this->assertEquals(35000.0, (float) $sale1->subtotal);
        $this->assertEquals(3500.0, (float) $sale1->service_fee);
        $this->assertEquals(38500.0, (float) $sale1->total);
        $this->assertCount(4, $sale1->details);

        // Parte 2 de 2: Sin propina, con pago mixto ($20.000 efectivo + $15.000 transferencia = $35.000)
        $response2 = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->post(route('restaurant.orders.split-payment', $order), [
                'split_mode' => 'equal',
                'equal_parts_total' => 2,
                'equal_parts_paying' => 1,
                'include_tip' => false,
                'payments' => [
                    [
                        'method' => 'cash',
                        'amount' => 20000,
                        'cash_received' => 20000,
                    ],
                    [
                        'method' => 'transfer',
                        'amount' => 15000,
                        'reference' => 'Nequi-9988',
                    ],
                ],
            ]);

        $response2->assertSessionHasNoErrors();
        $response2->assertRedirect(route('restaurant.orders.show', $order));

        $orderFinal = $order->fresh(['sales.payments', 'items', 'table']);
        $this->assertEquals('billed', $orderFinal->status);
        $this->assertTrue($orderFinal->isFullyPaid());
        $this->assertEquals(0.0, (float) $orderFinal->pendingBalance());
        $this->assertEquals('available', $this->tableA->fresh()->status);

        // Al completarse el 100% de la comanda, el inventario de CocaCola se debió descontar exactamente una vez (de 10 a 9)
        $this->assertEquals(9, $cocaCola->fresh()->stock);

        $sales = Sale::where('restaurant_order_id', $order->id)->orderBy('id')->get();
        $this->assertCount(2, $sales);

        $sale2 = $sales[1];
        $this->assertEquals(35000.0, (float) $sale2->subtotal);
        $this->assertEquals(0.0, (float) $sale2->service_fee);
        $this->assertEquals(35000.0, (float) $sale2->total);
        $this->assertEquals('mixed', $sale2->payment_method);
        $this->assertCount(2, $sale2->payments);
    }

    public function test_equal_split_among_three_people_handles_rounding_remainder_cleanly_on_final_share(): void
    {
        $order = RestaurantOrder::create([
            'business_id' => $this->businessA->id,
            'user_id' => $this->adminA->id,
            'table_id' => $this->tableA->id,
            'order_type' => 'table',
            'order_number' => 'ORD-TEST-EQ3',
            'status' => 'open',
            'subtotal' => 70000,
            'total' => 70000,
        ]);

        RestaurantOrderItem::create([
            'business_id' => $this->businessA->id,
            'order_id' => $order->id,
            'product_id' => $this->dishPasta->id,
            'quantity' => 1,
            'unit_price' => 35000,
            'subtotal' => 35000,
            'status' => 'served',
            'payment_status' => 'pending',
        ]);

        RestaurantOrderItem::create([
            'business_id' => $this->businessA->id,
            'order_id' => $order->id,
            'product_id' => $this->dishLomo->id,
            'quantity' => 1,
            'unit_price' => 35000,
            'subtotal' => 35000,
            'status' => 'served',
            'payment_status' => 'pending',
        ]);

        $this->tableA->update(['status' => 'occupied']);

        // Persona 1 de 3 (Parte 1)
        $r1 = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->post(route('restaurant.orders.split-payment', $order), [
                'split_mode' => 'equal',
                'equal_parts_total' => 3,
                'equal_parts_paying' => 1,
                'payments' => [
                    [
                        'method' => 'cash',
                        'amount' => 23333.33,
                        'cash_received' => 25000,
                    ],
                ],
            ]);
        $r1->assertSessionHasNoErrors();
        $this->assertEquals('open', $order->fresh()->status);

        // Persona 2 de 3 (Parte 2)
        $r2 = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->post(route('restaurant.orders.split-payment', $order), [
                'split_mode' => 'equal',
                'equal_parts_total' => 3,
                'equal_parts_paying' => 1,
                'payments' => [
                    [
                        'method' => 'cash',
                        'amount' => 23333.33,
                        'cash_received' => 25000,
                    ],
                ],
            ]);
        $r2->assertSessionHasNoErrors();
        $this->assertEquals('open', $order->fresh()->status);

        // Persona 3 de 3 (Parte 3 - Absorbe residuo de centavos/pesos)
        $r3 = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->post(route('restaurant.orders.split-payment', $order), [
                'split_mode' => 'equal',
                'equal_parts_total' => 3,
                'equal_parts_paying' => 1,
                'payments' => [
                    [
                        'method' => 'cash',
                        'amount' => 23333.34,
                        'cash_received' => 30000,
                    ],
                ],
            ]);
        $r3->assertSessionHasNoErrors();

        $orderFinal = $order->fresh(['sales', 'items', 'table']);
        $this->assertEquals('billed', $orderFinal->status);
        $this->assertTrue($orderFinal->isFullyPaid());
        $this->assertEquals(0.0, (float) $orderFinal->pendingBalance());
        $this->assertEquals('available', $this->tableA->fresh()->status);

        $sales = Sale::where('restaurant_order_id', $order->id)->orderBy('id')->get();
        $this->assertCount(3, $sales);

        $totalPaid = round($sales->sum('subtotal'), 2);
        $this->assertEquals(70000.0, $totalPaid);
        $this->assertEquals(23333.34, (float) $sales[2]->subtotal);
    }

    public function test_order_views_render_waiter_badge_clean_bottom_buttons_and_split_bill_title(): void
    {
        // Asegurar que la mesa esté disponible para renderizar el formulario completo de apertura
        $this->tableA->update(['status' => 'available']);

        // 1. Vista create de mesa: Insignia del mesero limpia y botón inferior con d-none e icono limpio
        $responseCreate = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->get(route('restaurant.orders.create', ['table_id' => $this->tableA->id]));

        $responseCreate->assertOk();
        $responseCreate->assertSee('Nombre del Mesero:');
        $responseCreate->assertDontSee('Nombre del Mesero (Opcional)');
        $responseCreate->assertSee('id="btn-add-item-bottom"', false);
        $responseCreate->assertSee('btn-add-item-bottom" class="btn btn-outline-primary rounded-pill px-3 py-2 fw-medium d-none"', false);
        $responseCreate->assertSee('Agregar otro plato', false);
        $responseCreate->assertDontSee('+ Agregar otro plato', false);

        // 2. Vista create-delivery: Botón inferior con d-none e icono limpio
        $responseDelivery = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->get(route('restaurant.orders.create-delivery'));

        $responseDelivery->assertOk();
        $responseDelivery->assertSee('id="btn-add-item-delivery-bottom"', false);
        $responseDelivery->assertSee('btn-add-item-delivery-bottom" class="btn btn-outline-primary rounded-pill px-3 py-2 fw-medium d-none"', false);
        $responseDelivery->assertSee('Agregar otro plato', false);
        $responseDelivery->assertDontSee('+ Agregar otro plato', false);

        // 3. Vista show: Título del modal en español limpio, sin botón Marcar todos, y botón inferior con d-none
        $order = RestaurantOrder::create([
            'business_id' => $this->businessA->id,
            'table_id' => $this->tableA->id,
            'user_id' => $this->adminA->id,
            'order_type' => 'table',
            'order_number' => 'ORD-TEST-0099',
            'status' => 'open',
            'total' => 50000,
        ]);
        RestaurantOrderItem::create([
            'business_id' => $this->businessA->id,
            'order_id' => $order->id,
            'product_id' => $this->dishPasta->id,
            'unit_price' => 50000,
            'quantity' => 1,
            'subtotal' => 50000,
            'payment_status' => 'pending',
            'status' => 'served',
        ]);

        $responseShow = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->get(route('restaurant.orders.show', $order));

        $responseShow->assertOk();
        $responseShow->assertSee('División de Cuenta', false);
        $responseShow->assertDontSee('División de Cuenta (Split Bill)', false);
        $responseShow->assertDontSee('btnSelectAllSplit', false);
        $responseShow->assertDontSee('Marcar todos', false);
        $responseShow->assertSee('id="btn-add-item-bottom"', false);
        $responseShow->assertSee('btn-add-item-bottom" class="btn btn-outline-primary rounded-pill px-3 py-2 fw-medium d-none"', false);
        $responseShow->assertSee('id="btn-add-more-row"', false);
    }

    public function test_sequential_equal_split_payments_maintain_fixed_quota_and_can_settle_remaining_parts(): void
    {
        $order = RestaurantOrder::create([
            'business_id' => $this->businessA->id,
            'table_id' => $this->tableA->id,
            'user_id' => $this->adminA->id,
            'order_type' => 'table',
            'order_number' => 'ORD-SEQ-001',
            'status' => 'open',
            'total' => 96000,
        ]);

        RestaurantOrderItem::create([
            'business_id' => $this->businessA->id,
            'order_id' => $order->id,
            'product_id' => $this->dishPasta->id,
            'unit_price' => 32000,
            'quantity' => 3,
            'subtotal' => 96000,
            'payment_status' => 'pending',
            'status' => 'served',
        ]);

        // Pago Parte 1/3 ($32.000)
        $payload1 = [
            'split_mode' => 'equal',
            'equal_parts_total' => 3,
            'equal_parts_paying' => 1,
            'payments' => [
                [
                    'method' => 'cash',
                    'amount' => 32000,
                    'cash_received' => 32000,
                ],
            ],
        ];

        $res1 = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->post(route('restaurant.orders.split-payment', $order), $payload1);

        $res1->assertRedirect(route('restaurant.orders.show', $order));
        $order->refresh();
        $this->assertEquals('open', $order->status);
        $this->assertEquals('occupied', $this->tableA->fresh()->status);
        $this->assertEquals(64000, (float) $order->pendingBalance());
        $this->assertTrue($order->hasEqualSplitPayments());

        $plan = $order->equalSplitPlan();
        $this->assertNotNull($plan);
        $this->assertEquals(3, $plan['total_parts']);
        $this->assertEquals(1, $plan['paid_parts']);
        $this->assertEquals(2, $plan['remaining_parts']);
        $this->assertEquals(32000, (float) $plan['quota_amount']);

        // Pago Parte 2/3 ($32.000)
        $payload2 = [
            'split_mode' => 'equal',
            'equal_parts_total' => 2,
            'equal_parts_paying' => 1,
            'payments' => [
                [
                    'method' => 'cash',
                    'amount' => 32000,
                    'cash_received' => 32000,
                ],
            ],
        ];

        $res2 = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->post(route('restaurant.orders.split-payment', $order), $payload2);

        $res2->assertRedirect(route('restaurant.orders.show', $order));
        $order->refresh();
        $this->assertEquals('open', $order->status);
        $this->assertEquals('occupied', $this->tableA->fresh()->status);
        $this->assertEquals(32000, (float) $order->pendingBalance());

        $plan2 = $order->equalSplitPlan();
        $this->assertNotNull($plan2);
        $this->assertEquals(3, $plan2['total_parts']);
        $this->assertEquals(2, $plan2['paid_parts']);
        $this->assertEquals(1, $plan2['remaining_parts']);
        $this->assertEquals(32000, (float) $plan2['quota_amount']);

        // Pago Parte 3/3 (Última cuota de $32.000)
        $payload3 = [
            'split_mode' => 'equal',
            'equal_parts_total' => 1,
            'equal_parts_paying' => 1,
            'payments' => [
                [
                    'method' => 'cash',
                    'amount' => 32000,
                    'cash_received' => 32000,
                ],
            ],
        ];

        $res3 = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->post(route('restaurant.orders.split-payment', $order), $payload3);

        $res3->assertRedirect(route('restaurant.orders.show', $order));
        $order->refresh();
        $this->assertEquals('billed', $order->status);
        $this->assertNotNull($order->closed_at);
        $this->assertEquals('available', $this->tableA->fresh()->status);
        $this->assertEquals(0, (float) $order->pendingBalance());
    }

    public function test_cannot_delete_or_cancel_items_when_order_has_equal_split_payments(): void
    {
        $order = RestaurantOrder::create([
            'business_id' => $this->businessA->id,
            'table_id' => $this->tableA->id,
            'user_id' => $this->adminA->id,
            'order_type' => 'table',
            'order_number' => 'ORD-BLOCKED-001',
            'status' => 'open',
            'total' => 50000,
        ]);

        $item = RestaurantOrderItem::create([
            'business_id' => $this->businessA->id,
            'order_id' => $order->id,
            'product_id' => $this->dishPasta->id,
            'unit_price' => 25000,
            'quantity' => 2,
            'subtotal' => 50000,
            'payment_status' => 'pending',
            'status' => 'served',
        ]);

        // Registrar un cobro en partes iguales
        $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->post(route('restaurant.orders.split-payment', $order), [
                'split_mode' => 'equal',
                'equal_parts_total' => 2,
                'equal_parts_paying' => 1,
                'payments' => [
                    [
                        'method' => 'cash',
                        'amount' => 25000,
                        'cash_received' => 25000,
                    ],
                ],
            ]);

        // Intentar eliminar el plato
        $response = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->delete(route('restaurant.orders.items.destroy', [$order, $item]), [
                'reason' => 'Cliente canceló consumo',
                'quantity_to_remove' => 2,
            ]);

        $response->assertSessionHasErrors(['item']);
        $item->refresh();
        $this->assertNotEquals('cancelled', $item->status);
    }

    public function test_auto_closure_and_table_release_when_last_pending_item_is_cancelled_on_partially_paid_order(): void
    {
        $order = RestaurantOrder::create([
            'business_id' => $this->businessA->id,
            'table_id' => $this->tableA->id,
            'user_id' => $this->adminA->id,
            'order_type' => 'table',
            'order_number' => 'ORD-AUTO-CLOSE-001',
            'status' => 'open',
            'total' => 33000,
        ]);

        $item1 = RestaurantOrderItem::create([
            'business_id' => $this->businessA->id,
            'order_id' => $order->id,
            'product_id' => $this->dishPasta->id,
            'unit_price' => 15000,
            'quantity' => 1,
            'subtotal' => 15000,
            'payment_status' => 'pending',
            'status' => 'served',
        ]);

        $item2 = RestaurantOrderItem::create([
            'business_id' => $this->businessA->id,
            'order_id' => $order->id,
            'product_id' => $this->dishLomo->id,
            'unit_price' => 18000,
            'quantity' => 1,
            'subtotal' => 18000,
            'payment_status' => 'pending',
            'status' => 'served',
        ]);

        // Pagar parcialmente solo el ítem 1 mediante división de ítems
        $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->post(route('restaurant.orders.split-payment', $order), [
                'split_mode' => 'items',
                'items' => [$item1->id],
                'payments' => [
                    [
                        'method' => 'cash',
                        'amount' => 15000,
                        'cash_received' => 15000,
                    ],
                ],
            ]);

        $order->refresh();
        $this->assertEquals('open', $order->status);
        $this->assertEquals(18000, (float) $order->pendingBalance());
        $this->assertEquals('occupied', $this->tableA->fresh()->status);

        // Cancelar el ítem 2 (el único ítem pendiente no pagado)
        $delRes = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->delete(route('restaurant.orders.items.destroy', [$order, $item2]), [
                'reason' => 'Cliente canceló el plato pendiente',
                'quantity_to_remove' => 1,
            ]);

        $delRes->assertRedirect(route('restaurant.orders.show', $order));

        $order->refresh();
        $this->assertEquals('billed', $order->status);
        $this->assertNotNull($order->closed_at);
        $this->assertEquals(0, (float) $order->pendingBalance());
        $this->assertEquals('available', $this->tableA->fresh()->status);
        $this->assertStringContainsString('Comanda cerrada y mesa liberada automáticamente tras anularse el último ítem pendiente', $order->notes);
    }

    public function test_finalize_zero_balance_endpoint_closes_order_and_frees_table(): void
    {
        $order = RestaurantOrder::create([
            'business_id' => $this->businessA->id,
            'table_id' => $this->tableA->id,
            'user_id' => $this->adminA->id,
            'order_type' => 'table',
            'order_number' => 'ORD-ZERO-001',
            'status' => 'open',
            'total' => 25000,
        ]);

        // Ítem ya pagado para que el saldo pendiente sea $0
        RestaurantOrderItem::create([
            'business_id' => $this->businessA->id,
            'order_id' => $order->id,
            'product_id' => $this->dishPasta->id,
            'unit_price' => 25000,
            'quantity' => 1,
            'subtotal' => 25000,
            'payment_status' => 'paid',
            'status' => 'served',
        ]);

        $this->assertEquals(0, (float) $order->pendingBalance());
        $this->assertEquals('open', $order->status);

        $res = $this->actingAs($this->adminA)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->post(route('restaurant.orders.finalize-zero-balance', $order));

        $res->assertRedirect(route('restaurant.orders.show', $order));
        $res->assertSessionHas('success');

        $order->refresh();
        $this->assertEquals('billed', $order->status);
        $this->assertNotNull($order->closed_at);
        $this->assertEquals('available', $this->tableA->fresh()->status);
        $this->assertStringContainsString('Comanda finalizada y mesa liberada (saldo pendiente $0)', $order->notes);
    }
}

