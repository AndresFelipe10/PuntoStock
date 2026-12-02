# Base de Datos

## Motor
MySQL 8+, con integridad referencial, índices, constraints, transacciones y normalización apropiada (sin sobre-normalización innecesaria).

## Entidades mínimas
| Tabla | Propósito |
|---|---|
| `users` | Cuentas de usuario (login) |
| `businesses` | Emprendimientos (tenants) |
| `roles` | Catálogo de roles (Administrador, Empleado) |
| `business_user` | Relación N:M usuario–emprendimiento con rol |
| `categories` | Categorías de producto, por `business_id` |
| `products` | Productos, por `business_id` |
| `customers` | Clientes, por `business_id` |
| `suppliers` | Proveedores, por `business_id` |
| `sales` | Cabecera de venta, por `business_id` |
| `sale_details` | Detalle de venta (líneas) |
| `sale_payments` | Métodos de pago y vueltos aplicados a la venta, por `business_id` |
| `expenses` | Registro de facturas de compra y gastos operativos, por `business_id` |
| `inventory_movements` | Historial de movimientos de stock (entradas/salidas/ajustes) |
| `restaurant_tables` | Catálogo y estado de mesas de salón, por `business_id` |
| `restaurant_orders` | Comandas y pedidos de salón/domicilio por tandas, por `business_id` |
| `restaurant_order_items` | Platos y productos por tanda de comanda, por `business_id` |
| `product_recipes` | Recetas y escandallo de platos (BOM) con deducción de insumos, por `business_id` |
| `quotations` | Cotizaciones / proformas comerciales convertibles a venta (`COT-YYYYMM-XXXX`), por `business_id` |
| `quotation_items` | Detalle de productos, precios e IVA cotizados |
| `sale_returns` | Notas crédito por devoluciones y cambios de mercancía (`DEV-YYYYMM-XXXX`), por `business_id` |
| `sale_return_items` | Líneas devueltas referenciando `sale_detail_id` y bandera `restock_inventory` |
| `sale_return_exchange_items` | Productos nuevos entregados al cliente en un cambio de mercancía |
| `sale_return_payments` | Desglose de pagos (simples o mixtos) de excedentes cobrados al cliente en cambios de mercancía, por `business_id` |
| `credit_payment_lines` | Desglose multi-línea de pagos (simples o mixtos) por cada abono de Cartera (`ABN-YYYYMM-XXXX`), por `business_id` |
| `purchases` | Facturas de compra a proveedores (`COM-YYYYMM-XXXX`), modalidad Contado/Crédito (CxP) y trazabilidad de costos, por `business_id` |
| `purchase_items` | Detalle de productos o insumos comprados, IVA, costo unitario y auditoría de actualización de costos/PVP |
| `purchase_payments` | Comprobantes de pago o abono a proveedores (`PAG-YYYYMM-XXXX`), incluyendo modalidad simple o mixta, por `business_id` |
| `purchase_payment_lines` | Desglose multi-línea por método de pago (`cash`, `transfer`, `card`, `other`) de cada egreso `PAG-...`, por `business_id` |

*(Nota: La tabla `product_recipes` fue incorporada en la migración `2026_11_16_000001` conforme a las Decisiones Técnicas 71 y 72, permitiendo escandallo estricto de insumos y materias primas `raw_material` en restaurantes).*

Agregar tablas nuevas solo si son estrictamente necesarias, justificándolo en `docs/DECISIONES_TECNICAS.md`.

## Campos clave por tabla (mínimos)
- **users**: nombre, correo, contraseña, `is_superadmin` (boolean, default false, flag de plataforma), `must_change_password` (boolean, default false, forzado de actualización).
- **businesses**: nombre, nit, teléfono, dirección, `business_type` (enum: `retail`, `restaurant`, default `retail` con CHECK constraint), `tax_enabled` (boolean default `false`), `default_tax_rate` (decimal 5,2 default `19.00` con CHECK `IN (0, 5, 19)`), `tax_included` (boolean default `true`), `status` (varchar 20, default 'active': 'active' / 'inactive'), `subscription_starts_at` (dateTime nullable), `subscription_ends_at` (dateTime nullable, index).
- **business_user**: `user_id`, `business_id`, `role_id`, `is_active`. Restricción `UNIQUE(user_id)` que asegura que un usuario pertenece a un único negocio.
- **products**: nombre, descripción, SKU/código (único por `business_id`, autogenerado opcional `MNU-XXXXXX` en restaurantes), categoría (opcional en restaurantes), precio de compra (opcional en restaurantes), precio de venta (`sale_price`, al detal), `wholesale_price` (decimal 12,2 nullable, precio al por mayor exclusivo Retail `> 0`), `wholesale_min_qty` (decimal 12,3 nullable, cantidad mínima sugerida `>= 2` en POS), `tax_rate` (decimal 5,2 nullable con CHECK `IS NULL OR tax_rate IN (0, 5, 19)`), `product_type` (enum: `standard`, `raw_material`, `dish`, default `standard`, nullable), `base_unit` (enum: `unit`, `gram`, `milliliter`, default `unit`, nullable), `has_variants` (boolean default `false`, exclusivo Retail `standard`), stock actual (`decimal 12,3`, default `0.000`, sincronizado atómicamente como suma de variantes activas cuando `has_variants = true`), stock mínimo (`decimal 12,3`, default `0.000`), estado, `business_id`.
- **product_variants**: `id`, `business_id` (FK restrict), `product_id` (FK cascade), `size_label` (varchar 40), `sku` (varchar 60, índice no único `product_variants_biz_sku_idx` sobre `(business_id, sku)` para permitir SKU compartido entre tallas del mismo producto con unicidad validada en aplicación frente a otros productos), `stock` (`decimal 12,3` default `0.000` con CHECK `>= 0`), `min_stock` (`decimal 12,3` default `0.000` con CHECK `>= 0`), `sort_order` (unsigned int default `0`), `is_active` (boolean default `true`), timestamps (`UNIQUE(product_id, size_label)`, índice `(business_id, product_id, is_active)`).
- **customers**: `business_id`, nombre, `document` (varchar 30 nullable, normalizado sin espacios/puntos, único por tenant cuando no es nulo; cadenas vacías convertidas a `NULL` para permitir múltiples clientes sin documento), `identification_number` (alias retrocompatible), email, teléfono, dirección, `is_active`, `credit_limit` (decimal 12,2 nullable con CHECK `credit_limit IS NULL OR credit_limit >= 0`).
- **sales**: usuario, `business_id`, `customer_id` (nullable, `NULL` para ventas a consumidor final), `customer_name` (varchar 150, snapshot inmutable del comprador), `customer_document` (varchar 30, snapshot inmutable del comprador), `restaurant_order_id` (FK restaurant_orders nullable), `order_type` (enum `retail`, `table`, `delivery`, `takeout` nullable), `delivery_fee` (decimal 12,2 default 0.00 con CHECK `delivery_fee >= 0`), `service_fee` (decimal 12,2 default 0.00 con CHECK `service_fee >= 0`), `tax_inc` (decimal 12,2 default 0.00 con CHECK `tax_inc >= 0`), `tax_base` (decimal 12,2 default 0.00 con CHECK `>= 0`), `tax_iva` (decimal 12,2 default 0.00 con CHECK `>= 0`), `tax_included` (boolean default `true`), fecha, subtotal, descuento (`discount` en pesos, `discount_percentage` en porcentaje 0-100 con CHECK constraint), total, método de pago (`cash`, `card`, `transfer`, `other`, `mixed`, `credit`), `is_credit` (boolean default `false`), `payment_status` (varchar 20 default `'paid'`: `paid`, `partial`, `pending`), `due_date` (date nullable), `paid_amount` (decimal 12,2 default 0.00), `balance` (decimal 12,2 default 0.00), status, notas.
- **sale_details**: venta, producto, `product_variant_id` (FK `product_variants` nullable `nullOnDelete`), `variant_label` (varchar 40 nullable, snapshot inmutable de talla), `product_sku` (varchar 60 nullable, snapshot de SKU vendido), cantidad, precio unitario, `price_type` (varchar 20 default `'retail'`: `'retail'`, `'wholesale'`), `tax_rate` (decimal 5,2 default 0.00), `base_amount` (decimal 12,2 default 0.00), `tax_amount` (decimal 12,2 default 0.00), subtotal.
- **sale_payments**: `business_id` (FK), `sale_id` (FK cascade), `method` (`PaymentMethod`: `cash`, `card`, `transfer`, `other`), `amount` (decimal 12,2 con CHECK `amount > 0`), `reference` (varchar 60 nullable), `cash_received` (decimal 12,2 nullable), `change_given` (decimal 12,2 nullable, CHECK `cash_received IS NULL OR cash_received >= amount`).
- **credit_payments**: `id`, `business_id` (FK restrict), `sale_id` (FK cascade), `customer_id` (FK nullable nullOnDelete), `user_id` (FK restrict), `receipt_number` (varchar 50 `ABN-YYYYMM-XXXX`, `UNIQUE(business_id, receipt_number)`), `method` (`cash`, `card`, `transfer`, `other`, `mixed`), `amount` (decimal 12,2 con CHECK `> 0`), `cash_received` (decimal 12,2 nullable), `change_given` (decimal 12,2 nullable), `reference` (varchar 60 nullable), `payment_date` (dateTime), `status` (varchar 20 default `'completed'` con CHECK `IN ('completed', 'cancelled')`), `notes` (text nullable), timestamps.
- **credit_payment_lines**: `id`, `business_id` (FK restrict), `credit_payment_id` (FK cascade), `method` (`PaymentMethod`: `cash`, `card`, `transfer`, `other`), `amount` (decimal 12,2 con CHECK `amount > 0`), `reference` (varchar 60 nullable), `cash_received` (decimal 12,2 nullable), `change_given` (decimal 12,2 nullable, CHECK `cash_received IS NULL OR cash_received >= amount`), timestamps.
- **purchases**: `id`, `business_id` (FK restrict), `supplier_id` (FK restrict), `user_id` (FK restrict), `purchase_number` (`COM-YYYYMM-XXXX`, `UNIQUE(business_id, purchase_number)`), `supplier_invoice_number` (varchar 60 nullable), `purchase_date` (dateTime), `due_date` (date nullable), `is_credit` (boolean default false), `cost_update_mode` (`weighted_average`, `last_cost`, `keep_current`), `subtotal`, `tax_iva` (`>= 0`), `total` (`> 0`), `paid_amount` (`>= 0`), `balance` (`>= 0`), `payment_status` (`paid`, `partial`, `pending`), `status` (`completed`, `cancelled`), `notes`, timestamps.
- **purchase_items**: `id`, `purchase_id` (FK cascade), `product_id` (FK restrict), `product_variant_id` (FK `product_variants` nullable `nullOnDelete`), `variant_label` (varchar 40 nullable), `product_name`, `product_sku` (`varchar(60)`), `base_unit` (`unit`, `gram`, `milliliter`), `quantity` (`decimal 12,3` con CHECK `> 0`), `unit_cost` (`decimal 14,6` con CHECK `>= 0`), `tax_rate` (CHECK `IN (0, 5, 19)`), `base_amount`, `tax_amount` (`>= 0`), `total_amount`, `previous_cost_price`, `new_cost_price`, `updated_sale_price`, `updated_wholesale_price` (decimal 12,2 nullable), timestamps.
- **purchase_payments**: `id`, `business_id` (FK restrict), `purchase_id` (FK cascade), `supplier_id` (FK restrict), `user_id` (FK restrict), `receipt_number` (`PAG-YYYYMM-XXXX`, `UNIQUE(business_id, receipt_number)`), `is_initial_payment` (boolean default false), `method` (`cash`, `card`, `transfer`, `other`, `mixed`), `amount` (`decimal 12,2` con CHECK `> 0`), `reference` (varchar 60 nullable), `payment_date` (dateTime), `status` (`completed`, `cancelled`), `notes`, timestamps.
- **purchase_payment_lines**: `id`, `business_id` (FK restrict), `purchase_payment_id` (FK cascade), `method` (`PaymentMethod`), `amount` (`decimal 12,2` con CHECK `> 0`), `reference` (varchar 60 nullable), timestamps.
- **expenses**: `business_id` (FK), `supplier_id` (FK nullable), `invoice_number` (varchar 50 nullable), `issue_date` (date), `due_date` (date nullable), `category` (enum: `merchandise`, `utilities`, `rent`, `supplies`, `payroll`, `other`), `description` (varchar 255 nullable), `amount` (decimal 12,2 con CHECK `amount > 0`), `status` (enum: `paid`, `pending` default `pending`), `paid_at` (date nullable), `payment_method` (`PaymentMethod` enum nullable), `attachment_path` (varchar 255 nullable), `attachment_original_name` (varchar 255 nullable), `created_by` (FK users), `deleted_at` (soft deletes) y timestamps.
- **inventory_movements**: producto, `product_variant_id` (FK `product_variants` nullable `nullOnDelete`), tipo (`entry`/`exit`/`adjustment`), cantidad (`decimal 12,3`), previous_stock (`decimal 12,3`), new_stock (`decimal 12,3`), motivo, usuario, fecha, `sale_id` (nullable), `purchase_id` (FK `purchases` nullable `nullOnDelete`).
- **restaurant_tables**: `id`, `business_id` (FK cascade), `name` (varchar 50), `capacity` (int unsigned default 4 con CHECK `capacity > 0`), `status` (enum: `available`, `occupied`, `billed` default `available`), `is_active` (boolean default true), timestamps. UNIQUE(`business_id`, `name`).
- **restaurant_orders**: `id`, `business_id` (FK cascade), `table_id` (FK restaurant_tables nullable), `user_id` (FK users), `sale_id` (FK sales nullable), `order_number` (varchar 30), `order_type` (enum: `table`, `delivery`, `takeout` default `table`), `status` (enum: `open`, `in_kitchen`, `dispatched`, `delivered`, `closed`, `cancelled` default `open`), `customer_id` (FK nullable), `customer_name` (varchar 150 nullable), `delivery_fee` (decimal 12,2 default 0.00 con CHECK `delivery_fee >= 0`), `subtotal` (decimal 12,2), `total` (decimal 12,2), `notes` (varchar 500 nullable), `closed_at` (timestamp nullable), timestamps. UNIQUE(`business_id`, `order_number`).
- **restaurant_order_items**: `id`, `business_id` (FK cascade), `order_id` (FK restaurant_orders cascade), `product_id` (FK products restrict), `quantity` (`decimal 12,3` con CHECK `quantity > 0`), `unit_price` (decimal 12,2), `subtotal` (decimal 12,2), `notes` (varchar 255 nullable), `status` (enum: `pending`, `kitchen`, `served`, `cancelled` default `pending`), `printed_to_kitchen` (boolean default false), `batch_number` (int unsigned default 1), `stock_deducted` (boolean default false), `deducted_stock_payload` (json nullable), timestamps.
- **product_recipes**: `id`, `business_id` (FK cascade), `product_id` (FK products cascade), `ingredient_id` (FK products restrict), `quantity` (`decimal 12,3` con CHECK `quantity > 0`), `unit` (varchar 20 default `'unit'`), timestamps. UNIQUE(`business_id`, `product_id`, `ingredient_id`).
- **quotations**: `id`, `business_id` (FK restrict), `user_id` (FK restrict), `customer_id` (FK nullable nullOnDelete), `customer_name` (varchar 150), `customer_document` (varchar 30 nullable), `customer_phone` (varchar 30 nullable), `quotation_number` (varchar 50 `COT-YYYYMM-XXXX`), `quotation_date` (dateTime), `valid_until` (date), `status` (varchar 20 default `'pending'`: `'pending'`, `'converted'`, `'cancelled'`), `converted_sale_id` (FK sales nullable nullOnDelete), `subtotal`, `discount`, `discount_percentage`, `tax_base`, `tax_iva`, `tax_included`, `total`, `notes`, timestamps.
- **quotation_items**: `id`, `quotation_id` (FK cascade), `product_id` (FK restrict), `product_variant_id` (FK `product_variants` nullable `nullOnDelete`), `variant_label` (varchar 40 nullable), `product_name`, `product_sku` (`varchar(60)`), `quantity` (`decimal 12,3` con CHECK `> 0`), `unit_price`, `price_type` (varchar 20 default `'retail'`: `'retail'`, `'wholesale'`), `subtotal`, `tax_rate`, `base_amount`, `tax_amount` (`>= 0`), timestamps.
- **sale_returns**: `id`, `business_id` (FK restrict), `sale_id` (FK restrict), `customer_id` (FK nullable nullOnDelete), `user_id` (FK restrict), `return_number` (varchar 50 `DEV-YYYYMM-XXXX`), `type` (`'return'`, `'exchange'`), `return_date` (dateTime), `reason` (varchar 255), `notes`, `returned_base`, `returned_tax_iva`, `returned_total`, `exchange_base`, `exchange_tax_iva`, `exchange_total`, `credit_offset_amount`, `refund_amount`, `refund_method`, `additional_payment_amount`, `additional_payment_method` (`'cash'`, `'card'`, `'transfer'`, `'other'`, `'mixed'`), `additional_cash_received`, `additional_change_given`, `status` (`'completed'`), timestamps.
- **sale_return_items**: `id`, `sale_return_id` (FK cascade), `sale_detail_id` (FK sale_details restrict), `product_id` (FK restrict), `product_variant_id` (FK `product_variants` nullable `nullOnDelete`), `variant_label` (varchar 40 nullable), `quantity` (`decimal 12,3` con CHECK `> 0`), `unit_price`, `price_type` (varchar 20 default `'retail'`: `'retail'`, `'wholesale'`), `tax_rate`, `base_amount`, `tax_amount`, `total_amount`, `restock_inventory` (boolean default `true`), timestamps.
- **sale_return_exchange_items**: `id`, `sale_return_id` (FK cascade), `product_id` (FK restrict), `product_variant_id` (FK `product_variants` nullable `nullOnDelete`), `variant_label` (varchar 40 nullable), `quantity` (`decimal 12,3` con CHECK `> 0`), `unit_price`, `price_type` (varchar 20 default `'retail'`: `'retail'`, `'wholesale'`), `subtotal`, `tax_rate`, `base_amount`, `tax_amount`, `total_amount`, timestamps.
- **sale_return_payments**: `id`, `business_id` (FK restrict), `sale_return_id` (FK cascade), `method` (`PaymentMethod`: `cash`, `card`, `transfer`, `other`), `amount` (decimal 12,2 con CHECK `amount > 0`), `reference` (varchar 60 nullable), `cash_received` (decimal 12,2 nullable), `change_given` (decimal 12,2 nullable, CHECK `cash_received IS NULL OR cash_received >= amount`), timestamps.

## Estrategia multi-tenant
Multi-tenancy **lógico** mediante columna `business_id` en toda tabla tenant-aware, sobre una única base compartida.
Componentes de implementación canónicos en el código:
- **Global Scope**: `App\Models\Scopes\TenantScope` (asociado mediante el trait `App\Models\Concerns\BelongsToTenant`).
- **Middleware**: `App\Http\Middleware\SetCurrentTenant` (administra el contexto mediante `App\Services\Tenant\TenantManager`).
- **Policies**: Verificación explícita de `business_id` y rol en `App\Policies\*`.
Reglas de aplicación (Global Scope + Middleware + Policy) → `.agents/rules/02-database.md`.

## Reglas de inventario y consistencia
- Toda modificación de inventario pasa por `inventory_movements` (trazabilidad).
- Operaciones críticas (venta, ajuste de stock) dentro de una transacción DB.
- Prevención de stock negativo salvo regla de negocio explícita.
- **Venta de platos y deducción de recetas (Escandallo)**: Al ingresar platos a una comanda de restaurante (`addItemsToOrder`) o liquidar una venta directa POS, el motor `InventoryService::deductProductOrRecipeStock` evalúa cada producto: si es mercancía (`standard`), descuenta su existencia física directa; si es un plato elaborado (`dish`) con receta en `product_recipes`, descuenta automáticamente y de forma proporcional cada una de sus materias primas (`raw_material`) con bloqueo pesimista `lockForUpdate`. La deducción en comandas es no-bloqueante y persiste `stock_deducted = true` junto con el snapshot `deducted_stock_payload` (JSON) que almacena exactamente los productos e insumos restados. Al facturar (`billOrder`), se previene el doble descuento omitiendo ítems ya deducidos. Al eliminar un plato o cancelar la comanda (`removeItemFromOrder`, `cancelOrder`), el reingreso al Kardex se realiza de manera exacta a partir de `deducted_stock_payload` evitando la creación de existencias ficticias (cero inventario fantasma). Si el plato no tiene receta configurada, se procesa sin alterar inventario. La anulación en `cancelSale` revierte simétricamente todas las deducciones realizadas.
- **Purga de Platos en Inventario**: Los platos de cocina (`dish`) no manejan stock directo y no admiten movimientos manuales en `inventory_movements`. Solo las mercancías (`standard`) y las materias primas (`raw_material`) participan en el módulo de Inventario y en las alertas de reposición de `InventoryIntelligenceService`.
- **Regla contable de gastos**: El registro de gastos operativos de categoría mercancía (`merchandise`) en `expenses` no genera movimientos de inventario ni altera el stock físico; el ingreso de existencias con actualización de costos y Cuentas por Pagar (`COM-`) se gestiona de forma desacoplada en el módulo de **Compras a Proveedores** (`purchases`).

## Índices y constraints mínimos
- FK con `ON DELETE RESTRICT` o `CASCADE` según corresponda (nunca eliminar en cascada datos financieros como `sales` o `expenses`).
- CHECK constraints en `businesses`: `business_type IN ('retail', 'restaurant')` y `default_tax_rate IN (0, 5, 19)`.
- CHECK constraints en `products`: `product_type IN ('standard', 'raw_material', 'dish')`, `base_unit IN ('unit', 'gram', 'milliliter')`, `tax_rate IS NULL OR tax_rate IN (0, 5, 19)`, `wholesale_price IS NULL OR wholesale_price > 0` y `wholesale_min_qty IS NULL OR wholesale_min_qty >= 2`.
- CHECK constraints en `sale_details`, `quotation_items`, `sale_return_items` y `sale_return_exchange_items` para tarifa comercial: `price_type IN ('retail', 'wholesale')`.
- CHECK constraints en `sale_payments`: `amount > 0` y `cash_received IS NULL OR cash_received >= amount`.
- CHECK constraint en `expenses`: `amount > 0`.
- CHECK constraint en `restaurant_tables`: `capacity > 0`.
- CHECK constraint en `restaurant_orders`: `delivery_fee >= 0`.
- CHECK constraint en `restaurant_order_items`: `quantity > 0`.
- CHECK constraints en `sales`: `delivery_fee >= 0`, `tax_base >= 0`, `tax_iva >= 0`, `payment_status IN ('paid', 'partial', 'pending')`, `paid_amount >= 0` y `balance >= 0`.
- CHECK constraint en `customers`: `credit_limit IS NULL OR credit_limit >= 0`.
- CHECK constraints en `credit_payments`: `amount > 0`, `cash_received IS NULL OR (cash_received >= 0 AND (method = 'mixed' OR cash_received >= amount))` y `status IN ('completed', 'cancelled')`.
- Índices en `credit_payments`: `UNIQUE(business_id, receipt_number)`, `(business_id, payment_date)`, `(business_id, customer_id, status)` y `(sale_id, status)`.
- Índices y CHECK constraints en `credit_payment_lines`: `(business_id, method)`, `(credit_payment_id)`, `amount > 0` y `cash_received IS NULL OR cash_received >= amount`.
- Índices y CHECK constraints en `purchases` / `purchase_items` / `purchase_payments` / `purchase_payment_lines`: `UNIQUE(business_id, purchase_number)`, `UNIQUE(business_id, receipt_number)`, `(business_id, supplier_id, supplier_invoice_number)`, `(business_id, status, payment_status, due_date)`, `(business_id, status, payment_date)`, `cost_update_mode IN ('weighted_average', 'last_cost', 'keep_current')`, `total > 0`, `paid_amount >= 0`, `balance >= 0`, `quantity > 0`, `unit_cost >= 0`, `tax_rate IN (0, 5, 19)`, `amount > 0`, más FK `inventory_movements.purchase_id`.
- Índice en `sales` para Cartera: `(business_id, is_credit, status, balance)`.
- ENUM en `restaurant_orders.status`: `('open', 'in_kitchen', 'dispatched', 'delivered', 'billed', 'closed', 'cancelled')`.
- Columnas de Restaurante en `sales`: `restaurant_order_id` (FK nullable), `order_type` (`retail`, `table`, `delivery`, `takeout`), `delivery_fee` (decimal 12,2).
- Índices en `sale_payments`: `(sale_id)`, `(business_id)`, y compuesto `(business_id, method)`.
- Índices en `expenses`: `(business_id, issue_date)`, `(business_id, status)`, `(business_id, supplier_id)`.
- Constraint UNIQUE compuesto en `expenses`: `(business_id, supplier_id, invoice_number)` cuando ambos existan.
- Constraint UNIQUE compuesto en `recipes`: `(business_id, product_id)`.
- Constraint UNIQUE compuesto en `recipe_items`: `(recipe_id, ingredient_id)`.
- Constraint UNIQUE compuesto en `restaurant_tables`: `(business_id, name)`.
- Índices y CHECK constraints en `quotations`: `UNIQUE(business_id, quotation_number)`, `(business_id, status, valid_until)`, `status IN ('pending', 'converted', 'cancelled')`, `discount_percentage IS NULL OR (discount_percentage >= 0 AND discount_percentage <= 100)`, `tax_iva >= 0`.
- Índices y CHECK constraints en `sale_returns`: `UNIQUE(business_id, return_number)`, `(business_id, return_date)`, `(sale_id, status)`, `type IN ('return', 'exchange')`, `returned_total > 0`, `returned_tax_iva >= 0`, `credit_offset_amount >= 0`, `refund_amount >= 0`, `additional_payment_amount >= 0`, `status IN ('completed')`.
- Índices y CHECK constraints en `sale_return_payments`: `(business_id, method)`, `(sale_return_id, method)`, `amount > 0`, `cash_received IS NULL OR cash_received >= amount`.
- CHECK constraints en `quotation_items`, `sale_return_items` y `sale_return_exchange_items`: `quantity > 0` y `tax_amount >= 0` (en ítems cotizados).
- Constraint UNIQUE compuesto en `restaurant_orders`: `(business_id, order_number)`.
- Índices en `restaurant_tables`: `(business_id, status)`.
- Índices en `restaurant_orders`: `(business_id, status)` y `(business_id, order_type)`.
- Índices en `restaurant_order_items`: `(business_id)`, `(order_id)`, `(product_id)`.
- Índices en `recipe_items`: `(business_id)`, `(recipe_id)`, `(ingredient_id)`.
- Índices en `sales`: `(business_id, restaurant_order_id)` y `(business_id, order_type)`.
- Índice compuesto único en (`business_id`, `sku`) para productos.
- Índice compuesto único en (`business_id`, `document`) para clientes.
- Índice en `business_id` en toda tabla tenant-aware, dado que es el filtro más frecuente.
