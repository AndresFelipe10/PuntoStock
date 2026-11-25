# Módulo de Control de Recetas, Escandallo e Insumos (BOM)

## 1. Visión General
El módulo de **Control de Recetas y Escandallo** (*Bill of Materials - BOM*) de PuntoStock POS SaaS permite a restaurantes, cafeterías y negocios gastronómicos costear de forma exacta sus platos de carta y automatizar el descuento proporcional de inventario físico sobre materias primas e insumos cada vez que se factura una comanda o venta.

---

## 2. Taxonomía de Productos

Para garantizar coherencia contable y operativa, el catálogo de productos distingue tres modalidades funcionales bajo el campo `product_type`:

| Tipo de Producto | Clave Técnica | Prefijo SKU | ¿Tiene Stock Físico? | ¿Aparece en POS / Salón? | ¿Acepta Movimientos de Inventario? | Rol en el Sistema |
| :--- | :--- | :--- | :---: | :---: | :---: | :--- |
| **Plato / Carta / Menú** | `'dish'` | `MNU-` | No (Sin stock directo) | **Sí** (Cocina / Venta) | **No** (Purga estricta) | Platos preparados, cócteles o combos. Su costo proviene de la receta y se desagrega en insumos. |
| **Mercancía de Mostrador** | `'standard'` | `ART-` | **Sí** | **Sí** (Reventa directa) | **Sí** (Entradas/Salidas/Ajustes) | Productos terminados de reventa directa (gaseosas, snacks, aguas, postres empacados). Puede actuar como ingrediente de receta si se requiere. |
| **Insumo / Materia Prima** | `'raw_material'` | `INS-` | **Sí** | **No** (Excluido de venta directa) | **Sí** (Entradas/Salidas/Ajustes) | Ingredientes e insumos de cocina (carnes, quesos, salsas, verduras, panadería cruda, empaques). Su precio de venta es $0 y solo se consume mediante escandallos. |

---

## 3. Modelo de Datos y Relaciones

### Tabla `products` (Campos Relevantes para Insumos y Escandallo)
- `initial_stock` (`DECIMAL(12, 3) NULL`): Captura el stock base inicial al registrar el insumo o lote de adquisición. Permite derivar de forma inmutable el costo unitario por porción (`$cost_price / $initial_stock`) sin verse afectado por el consumo progresivo del stock.

### Tabla `product_recipes`
Almacena las fórmulas o listas de materiales (*Bill of Materials*) que componen cada plato elaborado.

| Campo | Tipo | Restricción | Descripción |
| :--- | :--- | :--- | :--- |
| `id` | `BIGINT UNSIGNED` | Primary Key, Auto-increment | Identificador único del componente de receta. |
| `business_id` | `BIGINT UNSIGNED` | Foreign Key `businesses.id`, ON DELETE CASCADE | Aislamiento multi-tenant estricto. |
| `product_id` | `BIGINT UNSIGNED` | Foreign Key `products.id`, ON DELETE CASCADE | Plato padre de carta (`product_type = 'dish'`). |
| `ingredient_id` | `BIGINT UNSIGNED` | Foreign Key `products.id`, ON DELETE RESTRICT | Insumo o mercancía consumida (`product_type IN ('raw_material', 'standard')`). |
| `quantity` | `DECIMAL(12, 3)` | UNSIGNED, NOT NULL | Cantidad requerida por unidad de plato (ej. `150.000` g, `0.050` und). |
| `unit` | `VARCHAR(20)` | NOT NULL, DEFAULT `'unit'` | Unidad de medida (`unit`, `gram`, `milliliter`, `portion`), ligada estrictamente a la `base_unit` del insumo. |
| `created_at` / `updated_at` | `TIMESTAMP` | Timestamps | Tiempos de auditoría. |

### Claves y Restricciones
- `idx_recipes_tenant_product`: `(business_id, product_id)`.
- `idx_recipes_tenant_ingredient`: `(business_id, ingredient_id)`.
- `unique_product_ingredient`: `UNIQUE (business_id, product_id, ingredient_id)` para impedir ingredientes duplicados en la misma receta.

---

## 4. Ocultamiento de Campos Comerciales en Insumos

En los formularios de creación y edición de productos (`products.create` y `products.edit`):
1. **Precio de Venta Oculto:** Al seleccionar la modalidad **Insumo / Materia Prima** (`product_type = 'raw_material'`), el contenedor del precio de venta se oculta automáticamente (`d-none`), expandiendo el campo del nombre a ancho completo (`col-md-12`) y forzando `sale_price = 0.00` en validación (`StoreProductRequest` / `UpdateProductRequest`).
2. **Interruptor de Carta/Menú Oculto:** El interruptor "Disponible en carta / menú" se oculta visualmente (`d-none`), manteniendo internamente `is_active = 1` para que el insumo permanezca 100% activo y operativo en inventario físico y recetas, sin confusión comercial para el comensal o cajero.

---

## 5. Cálculo Proporcional de Costos en Recetas y Unidades Estáticas

### Fórmula de Derivación del Costo Unitario Base
Para materias primas e insumos que se adquieren en bultos o lotes fraccionarios (Gramos `gram` o Mililitros `milliliter`):
$$\text{Costo Unitario Base} = \frac{\text{Costo de Adquisición Registrado}}{\text{Stock Inicial Base}}$$

**Ejemplo Práctico:**
- Un restaurante compra un bulto de `1.000` gramos de carne lomo por `$30.000` COP.
- El costo unitario derivado por gramo es:
  $$\frac{\$30.000}{1.000\text{ g}} = \$30.00/\text{g}$$
- Si la receta de la *Hamburguesa Especial* requiere `250` gramos de carne, el subtotal en escandallo es:
  $$250\text{ g} \times \$30.00 = \$7.500\text{ COP}$$
  (Evitando la multiplicación errónea del lote completo: $250 \times \$30.000 = \$7.500.000$).
- Cuando las ventas consumen inventario y el stock disponible baja a 250g o 0g, el método `Product::getBaseUnitCost()` mantiene la referencia de `$30.00/g` gracias al campo `initial_stock`.

### Unidades de Medida Estáticas (No Editables) en el Escandallo
- En el constructor de recetas (`recipe-builder.blade.php`), la columna **Unidad** no utiliza selectores desplegables mutables.
- Muestra una insignia visual estilizada (`badge bg-light border font-monospace`) junto a un `<input type="hidden">` vinculado inalterablemente a la `base_unit` (`unit`, `gram`, `milliliter`) con la que fue registrado el ingrediente en el inventario.

### Desacoplamiento Estricto del Costo Unitario de Insumos frente al Stock Físico
Para evitar que las compras de abastecimiento (ej. llegada de factura con `+3.000 g` de Papa amarilla) o los consumos por ventas diluyan o distorsionen el costo por gramo/mililitro de los insumos, la arquitectura de PuntoStock POS implementa columnas canónicas en la tabla `products`:
- `cost_per_unit` (`DECIMAL(14, 6)`): Almacena el costo unitario base por unidad de medida (`$ / g`, `$ / ml` o `$ / und`), inmutable frente a variaciones de stock físico.
- `cost_reference_qty` (`DECIMAL(12, 3)` DEFAULT 1): Cantidad de referencia de compra (ej. `500` para Libra, `1000` para Kilo o Litro).
- `cost_reference_label` (`VARCHAR(50)`): Etiqueta descriptiva (ej. `500 g (1 Libra)`, `1.000 ml (1 Litro)`).

$$\text{Costo por Unidad Base} = \frac{\text{Costo de Adquisición}}{\text{Cantidad de Referencia}}$$

**Ejemplo Canónico (`Papa amarilla INS-003`):**
- Costo de compra: `$2.000 COP` por `500 g (1 Libra)`.
- Cantidad de referencia: `500 g`.
- Costo unitario derivado: $\frac{\$2.000}{500\text{ g}} = \$4,00/\text{g}$.
- Si el plato *Salchipapa maicitos* requiere `500 g`, su costo teórico es $500 \times \$4,00 = \$2.000,00$.
- Cuando el negocio registra una entrada de inventario de `+3.000 g`, el stock físico asciende a `3.500 g`, pero el costo unitario **permanece exactamente en $4,00/g** y el plato sigue costeándose en **$2.000,00** (erradicando la anomalía de $286).

---

## 6. Manejo Operativo de Stock Faltante: Alertas Interactivas y Liquidación No Bloqueante

1. **Aviso Interactivo al Tomar Comandas o Ventas (`#modalRecipeStockWarning`):**
   - Cuando un mesero o cajero selecciona un plato elaborado cuyos insumos de receta tienen existencias registradas insuficientes (ej. 0g por demora en registrar una factura de compras en el back-office), el sistema **no bloquea la atención ni rechaza el plato**.
   - Se despliega un modal corporativo de advertencia con lista de insumos faltantes: `[Cancelar]` o `[Sí, registrar plato]`.
   - Si se confirma, el plato se añade a la orden normalmente para que cocina lo prepare.

2. **Liquidación y Cobro No Bloqueante en Caja (`InventoryService::deductProductOrRecipeStock`):**
   - En restaurantes gastronómicos, una comanda nunca debe quedar retenida en caja impidiendo cobrarle a un cliente que ya consumió sus alimentos.
   - Si al momento del cobro un insumo de receta no cuenta con stock suficiente, se descuenta el stock disponible (hasta dejarlo en 0 con nota de auditoría en Kardex) **sin lanzar `InsufficientStockException` ni abortar el cobro**.
   - La venta se emite, la comanda pasa a `billed`, el comprobante de pago se genera y la mesa se libera inmediatamente.

---

## 7. Ciclo de Vida Operativo

```mermaid
flowchart TD
    A["Compra de Materia Prima / Factura Proveedor"] --> B["Inventario -> Registrar Movimiento (+ Entrada)"]
    B --> C["Stock de Insumos Actualizado (INS-xxx)"]
    C --> D["Configuración de Receta en Plato (MNU-xxx)"]
    D --> E["Comanda / Venta POS del Plato"]
    E --> F["Cobro / Liquidación de Comanda"]
    F --> G["InventoryService::deductProductOrRecipeStock()"]
    G --> H["Kardex: Registro Automático de Salida por Receta"]
    H --> I["Stock de Materias Primas Descontado Proporcionalmente"]
```

---

## 8. Cobertura de Pruebas Automatizadas

La integridad del módulo está garantizada al 100% en la base de datos aislada `puntostock_testing`:
- `tests/Feature/Restaurant/RawMaterialProductTest.php`: Verifica creación con SKU `INS-`, tab `tab=ingredients`, bloqueo en POS de venta directa, bloqueo en comandas de venta directa, aparición en constructor de recetas, purga de platos en inventario y erradicación de doble notificación de error.
- `tests/Feature/Restaurant/RecipeBOMStockDeductionTest.php`: Verifica descuento proporcional en facturación total, cobro secuencial de comandas divididas, reversión de stock en anulaciones, aislamiento multi-tenant, cálculo proporcional exacto de insumos por lotes ($30.000 / 1.000g), preservación de costo unitario tras entradas de inventario (+3.000g), liquidación no bloqueante con stock en 0, catálogo sin sub-badges ruidosos de costo unitario y cálculo teórico exacto sin inflado al editar platos.
- `tests/Feature/Restaurant/ProductAndInventoryDesktopLayoutTest.php`: Certifica la maquetación responsiva dual (Mobile-First + Desktop-Grade), grillas balanceadas de insumos y mercancía en `products.create`/`edit`, botón en una sola línea y selector de 260px en `recipe-builder`, tarjeta centrada de 780px y columnas simétricas de movimiento/costo en `inventory.create`.

---

## 9. Estándares Duales de Maquetación Responsiva (Mobile-First + Desktop-Grade)

Para satisfacer tanto la agilidad táctil en terminales POS móviles y tablets de meseros como la ergonomía visual en laptops y monitores de escritorio (`>= 992px` y `1280px–1440px`), las interfaces del módulo aplican los siguientes patrones:

1. **Formularios de Productos (`products.create` / `products.edit`):**
   - **Mercancía (`standard`):** 3 columnas simétricas con clase `align-items-end` y etiquetas concisas en una línea (`Costo de Adquisición *`, `Stock Inicial *`, `Stock Mínimo (Alerta) *`), garantizando alineación horizontal perfecta y sin desniveles de inputs.
   - **Insumos (`raw_material`):** Grilla balanceada de 2 filas en escritorio con `align-items-end`:
     - *Fila 1 (Configuración de Costo - 3 columnas `col-12 col-md-4`):* Unidad de Medida Base, Presentación del Costo (ancho amplio para que opciones como `Por Libra (500 g)` no se recorten) y Costo de Compra.
     - *Fila 2 (Existencias - 2 columnas `col-12 col-md-6`):* Stock Inicial y Stock Mínimo con sufijos dinámicos (`g`, `ml`, `und`) y notas auxiliares sutiles.
     - *Píldora Inferior:* Banner informativo sutil y proporcionado con tipografía tabular para el costo base calculado.

2. **Catálogo de Productos (`products.index`):**
   - En la columna `PRECIO COMPRA` de insumos se retiró el sub-badge redundante (`$X,XX/g`), mostrando una sola línea limpia y comercial con la presentación estandarizada: `$1.900 / Libra (500 g)` o `$18.000 / Libra (500 g)`.

3. **Constructor de Recetas (`recipe-builder.blade.php`):**
   - **Pie de Tarjeta:** Barra horizontal limpia en escritorio y apilada en móvil (`d-flex flex-column flex-md-row justify-content-between align-items-center gap-3 pt-3 border-top`).
   - **Botón `Agregar Insumo`:** Estilizado en una sola línea nítida (`btn-sm px-3 py-2 text-nowrap fw-semibold d-inline-flex align-items-center gap-2`), evitando particiones torpes en dos renglones.
   - **Selector de Insumos:** Ancho mínimo garantizado en escritorio (`min-width: 260px`) para evitar truncamiento del nombre y existencias.
   - **Costo Unitario Desplegado:** La columna `Costo Unit.` concatena dinámicamente el sufijo de unidad (`$36/g`, `$10/g`, `$1.500/und`), permitiendo verificar en vivo el costo exacto antes de guardar.
   - **Carga de Modelos en Backend:** `ProductController::create` y `edit` utilizan `->get()` completo, asegurando que `cost_per_unit`, `cost_reference_qty` e `initial_stock` estén disponibles en Eloquent para erradicar cualquier discrepancia con `cost_price`.

4. **Registro de Movimientos de Inventario (`inventory.create`):**
   - Tarjeta centrada con ancho máximo de `780px` (`style="max-width: 780px;"`).
   - Bloque 1: Buscador reactivo y selector desplegable a ancho completo.
   - Bloque 2: Dos columnas simétricas (`col-12 col-md-6 align-items-start`) para `Tipo de Movimiento` y `Actualizar Costo de Compra (Opcional)`, con placeholder claro `"Opcional: mantener costo actual"`.
   - Bloque 3: Control numérico de cantidad con steppers táctiles de 42px de altura y atajos de gramaje (`+500 g`, `+1.000 g`, `+2.500 g`) organizados en una sola línea horizontal (`d-flex flex-wrap align-items-center gap-2`).
   - Bloque 4 y Acciones: Barra inferior con botones `Cancelar` y `Guardar Movimiento` alineados a la derecha en escritorio y a ancho completo en smartphone.


---

## 10. Plantilla Oficial Excel y Motor de Importación Masiva en Dos Pases

Para permitir la migración ágil de menús extensos y fichas técnicas completas desde hojas de cálculo externas o software gastronómico previo, PuntoStock POS SaaS incorpora una solución integral de importación masiva basada en PhpSpreadsheet:

### 10.1 Estructura de la Plantilla Corporativa (`Plantilla_Restaurante_PuntoStock.xlsx` - Versión 3)
Diseñada bajo los estándares visuales de la marca (`Segoe UI`, azul marino `#002060` y azul corporativo `#1E3A8A`, paneles inmovilizados en fila 4/5 y bordes sutiles `#CBD5E1`):

1. **Hoja 1: `Menu_y_Productos` (Columnas `A` a `K` - Orden Guiado v3):**
   - `A`: `Nombre del Plato, Mercancía o Insumo *` (Ancho 44.0).
   - `B`: `Modalidad *` (Lista desplegable: `Carta`, `Mercancía`, `Insumo / Materia Prima` - Ancho 28.0).
   - `C`: `Categoría *` (Ancho 18.0).
   - `D`: `Precio de Venta (COP) *` (Obligatorio en Carta y Mercancía; opcional/ignorado en Insumos con default $0.00 - Ancho 24.0).
   - `E`: `Unidad de Medida Base *` (Lista desplegable: `Gramos (g)`, `Mililitros (ml)`, `Unidad (und)` - Ancho 28.0).
   - `F`: `Presentación del Costo` (Lista desplegable: `Por Libra (500g)`, `Por Kilo (1.000g)`, `Por Gramo (1g)`, `Por Litro (1.000ml)`, `Por Medio Litro (500ml)`, `Por Mililitro (1ml)`, `Por Unidad (1 und)`, `Por Stock Inicial` - Ancho 30.0).
   - `G`: `Precio de Compra / Costo (COP)` (Ancho 32.0).
   - `H`: `Stock Inicial` (Existencias iniciales para mercancía o insumos; 0 en Carta - Ancho 18.0).
   - `I`: `Stock Mínimo` (Umbral de alerta para reposición - Ancho 18.0).
   - `J`: `Código / SKU` (Opcional; consecutivo autogenerado si se omite, vacío en filas de ejemplo para evitar colisiones - Ancho 18.0).
   - `K`: `Descripción / Notas` (Detalle de acompañamientos o notas técnicas - Ancho 60.0).

2. **Hoja 2: `Recetas_Escandallo` (Columnas `A` a `F`):**
   - Permite relacionar múltiples insumos por cada plato de la carta.
   - `A`: `Nombre o SKU del Plato *` (Coincidente con la Hoja 1).
   - `B`: `Nombre o SKU del Insumo / Ingrediente *` (Coincidente con la Hoja 1).
   - `C`: `Cantidad Utilizada *` (Validación decimal > 0 en rango `C5:C500`).
   - `D`: `Unidad de Medida (Informativo)` (Fórmula reactiva `=IFERROR(INDEX(Menu_y_Productos!$E$5:$E$500, MATCH(TRIM(B{r}), Menu_y_Productos!$A$5:$A$500, 0)), IFERROR(INDEX(Menu_y_Productos!$E$5:$E$500, MATCH(TRIM(B{r}), Menu_y_Productos!$J$5:$J$500, 0)), "Verificar Insumo"))`).
   - `E`: `Costo Estimado Renglón (COP)` (Fórmula reactiva 100% dinámica que lee la Columna F de Presentación y calcula exactamente según el divisor de referencia: 500g, 1000g/ml, stock o 1, precalculada para filas 5 a 100).
   - `F`: `Notas / Merma / Instrucciones` (Notas operativas de preparación).

3. **Hoja 3: `Instrucciones_Restaurante`:**
   - Manual interactivo tabular con 7 reglas operativas sobre modalidades, costeo por presentación, vinculación BOM, transaccionalidad e integridad de columnas E, F, G, H, I y J.

---

## 11. Discriminación de Unidades de Medida y Formateo Canónico en Inventario (Kardex)

Para evitar la visualización engañosa de cantidades fraccionarias o bultos expresados con la unidad genérica fija `unid.` en el Kardex y alertas:
1. **Helper Canónico en `Product` (`unitAbbreviation(): string` y Accessor `unit_abbreviation`):**
   - `gram`, `g`, `gramos` $\rightarrow$ `'g'`
   - `milliliter`, `ml`, `mililitros` $\rightarrow$ `'ml'`
   - Cualquier otra unidad $\rightarrow$ `'und.'`

2. **Helper de Formateo Numérico (`Product::formatQuantityValue(mixed $qty): string`):**
   - Si el valor es entero (ej. `1300.00`, `16.0`), se formatea sin decimales superfluos (`1300`, `16`).
   - Si el valor contiene decimales reales (ej. `12.50`, `1.25`), se preservan con hasta 3 decimales limpios (`12.5`, `1.25`).

3. **Vistas Actualizadas:**
   - `inventory/index.blade.php`: Variaciones de stock (`5000 → 4750 g`, `3000 → 2980 ml`, `16 → 15 und.`) y cantidades (`-250 g`, `-20 ml`, `-1 und.`).
   - `inventory/alerts.blade.php`: Existencias, mínimos y déficit formateados con su unidad respectiva.
   - `products/show.blade.php` y `reports/inventory.blade.php`: Stocks visualizados con su unidad canónica.

### 10.2 Algoritmo de Importación en Dos Pases (`ProductImportService::import`)
Todo el proceso se ejecuta dentro de una única transacción atómica `DB::transaction`:

- **Paso 1 (Catálogo de Productos):**
  - Procesa la hoja de catálogo resolviendo modalidades `dish`, `standard` y `raw_material`.
  - **Blindaje Anti-Sobrescritura por SKU:** Si la fila incluye un SKU que ya existe en el negocio pero con un nombre diferente al del producto en BD, queda terminantemente prohibido sobrescribirlo. La fila se rechaza con advertencia explicativa para proteger los insumos existentes (evitando que `Papa amarilla` sea alterada por `Pan Brioche Artesanal` u otro ítem que reutilice su código).
  - Si el SKU coincide y el nombre normalizado coincide, se actualiza el producto (si `$updateExisting` está activo). Si no se proporciona SKU, se genera automáticamente un correlativo único (`MNU-`, `INS-`, `ART-`).
  - Para `raw_material`, mapea la unidad base (`gram`, `milliliter`, `unit`), deriva la cantidad de referencia (`cost_reference_qty`), la etiqueta descriptiva (`cost_reference_label`) y calcula el costo inmutable:
    $$\text{cost\_per\_unit} = \text{round}\left(\frac{\text{cost\_price}}{\text{cost\_reference_qty}}, 6\right)$$
  - Registra el movimiento inicial de inventario (`InventoryMovement::TYPE_ENTRY`) cuando `stock > 0`.
  - Mantiene los modelos creados/actualizados en cachés indexadas por SKU en mayúsculas y Nombre normalizado dentro del tenant.

- **Paso 2 (Fórmulas de Escandallo):**
  - Si la hoja `Recetas_Escandallo` existe y tiene renglones procesables:
    - Resuelve el plato y el insumo tanto por SKU como por Nombre normalizado (ignorando mayúsculas, espacios repetidos o acentos) en memoria o mediante consulta cruda `whereRaw` en base de datos.
    - Rechaza que un plato (`dish`) actúe como ingrediente de otro plato (evitando ciclos y desajustes de stock).
    - Agrupa los insumos por plato, sumando automáticamente cantidades si un insumo se repite para el mismo plato.
    - Sincroniza la receta mediante `$dish->syncRecipeItems($items)`, heredando la unidad base correspondiente.
    - Si una fila de receta falla (insumo inexistente o inválido), registra un error detallado y accionable en `$errors`.

- **Banner Informativo y Retrocompatibilidad al 100%:**
  - El banner en `products/index.blade.php` cuenta fielmente la totalidad de advertencias acumuladas (`count($result['errors'])`), incluyendo fallos de escandallo. Si no se logran vincular recetas y hay errores, muestra la insignia preventiva `0 recetas vinculadas`.
  - Si el archivo cargado es CSV o un archivo Excel legacy de 9 columnas sin la hoja de recetas, el Paso 1 se ejecuta de forma transparente y el Paso 2 se omite sin error.

---

### 10.3 Consultas Analíticas de Insumos / Recetas en Asistente IA e Inventario

1. **Consultas Analíticas en el Asistente IA (`AiQueryService`):**
   - **Costos de Insumos (`raw_material_costs`):** Responde preguntas como "¿cuál es el insumo más costoso?" o "insumos más baratos" desglosando `NOMBRE`, `CÓDIGO/SKU`, `COSTO COMPRA` (con presentación de referencia si aplica), `COSTO UNITARIO BASE` (`$/g`, `$/ml`, `$/und.`) y `STOCK ACTUAL`. Se evalúa con prioridad antes de márgenes de ganancia para evitar desvíos analíticos erróneos.
   - **Costos de Recetas de Platos (`recipe_costs`):** Calcula dinámicamente mediante `calculateRecipeCost()` el costo teórico de producción de cada plato a partir de sus componentes en `product_recipes`, exponiendo el plato más costoso o más económico de producir, su precio de venta y su margen.
   - **Formateo Entero y Tipos de Producto en Ventas (`top_selling_products`):** Garantiza que las cantidades vendidas de platos y mercancías se redondeen a números enteros limpios (`(int) round($qty)`), previniendo decimales fraccionarios como `34.82` generados por divisiones de cuentas. Admite filtrado estricto por `product_type` (`standard` para mercancía, `dish` para platos) y excluye automáticamente materias primas del ranking de ventas.
   - **Tolerancia a Errores Tipográficos:** Capa de normalización previa (`normalizeQuery`) que corrige typos comunes como `inusmo`/`insumso` a `insumo`, `mercacia`/`mercanica` a `mercancia` y `platos` a `plato`.

2. **Agrupación Semántica y Atajos en Movimientos de Inventario (`inventory.create`):**
   - El selector de productos organiza las opciones en dos grupos semánticos: `<optgroup label="Mercancía de Mostrador">` (`standard`) e `<optgroup label="Insumos / Materias Primas">` (`raw_material`), mostrando el stock formateado con abreviatura de unidad canónica (`g`, `ml`, `und.`).
   - El buscador en vivo filtra reactivamente las opciones y oculta los `<optgroup>` que quedan sin coincidencias, restaurando ambos grupos al limpiar.
   - Se incorporan tres botones de atajo rápido para el campo `Motivo o Justificación` (`Compra a proveedor`, `Producto dañado`, `Conteo mensual`) con resaltado visual y actualización instantánea.

---

### 10.4 Descuento Inmediato de Stock al Comandar y Reintegro Exacto (Cero Inventario Fantasma)

1. **Deducción Inmediata al Comandar (`RestaurantOrderService::addItemsToOrder`):**
   - Al agregar productos a una comanda abierta (salón o domicilio), se ejecuta de inmediato el descuento físico vía `InventoryService::deductProductOrRecipeStock`.
   - **Mercancía de mostrador (`standard`):** Descuenta unidades directas de `products.stock` y registra `InventoryMovement::TYPE_EXIT` con descripción `"Consumo en comanda #..."`.
   - **Platos con receta (`dish`):** Descuenta las materias primas (`raw_material`) asociadas de manera atómica con `lockForUpdate`. La deducción es no-bloqueante: si no hay suficiente insumo, descuenta hasta la existencia disponible (`min($stock, $required)`) sin detener el pedido.
   - **Persistencia en el ítem de comanda:** Se marca `stock_deducted = true` y se persiste en `deducted_stock_payload` (JSON) el arreglo exacto de deducciones efectivas:
     ```json
     [
       {"product_id": 14, "quantity": 250.0},
       {"product_id": 18, "quantity": 50.0}
     ]
     ```
   - Si el plato no posee escandallo formulado, se marca igualmente `stock_deducted = true` con `deducted_stock_payload = []`.

2. **Blindaje de Stock Disponible (`Product::attachAvailableStock` y `Product::getAvailableStockAttribute`):**
   - Para evitar doble deducción en el inventario disponible consultado por el frontend y por el validador de stock, la consulta sobre `RestaurantOrderItem` filtra exclusivamente con `->where('stock_deducted', false)`. De este modo, los platos ya deducidos físicamente no se restan por segunda vez de forma virtual.

3. **Cero Doble Descuento en Facturación (`billOrder`, `finalizeOrderWithZeroBalance`, `paySplitItems`):**
   - Al liquidar o pre-pagar una comanda, el servicio verifica `$item->stock_deducted`. Si ya fue descontado al comandar, se omite cualquier nueva deducción. Solo los ítems legacy (`stock_deducted === false`) son procesados en el momento del pago.

4. **Reintegro Exacto sin Inventario Fantasma (`removeItemFromOrder`, `cancelOrder`):**
   - Cuando se elimina un plato de una comanda o se cancela el pedido por completo, el reingreso al Kardex (`InventoryMovement::TYPE_ENTRY`) lee directamente el contenido de `deducted_stock_payload`.
   - **Cero Inventario Fantasma:** Si al momento de comandar un insumo tenía stock `0.000` y por ende se le descontó `0.000`, al cancelar la orden se le reintegra exactamente `0.000`, impidiendo que cancelaciones de comandas inflen artificialmente el stock de insumos que nunca existieron físicamente.
   - **Fallback Retrocompatible:** Si una comanda antigua o registro de test tiene `deducted_stock_payload === null`, el sistema activa un fallback seguro que restaura la receta teórica íntegra, preservando 100% de compatibilidad con datos históricos.

5. **Prorrateo Proporcional en División de Cuentas (`paySplitItems`):**
   - Al pagar parcialmente una fracción de un ítem con cantidad múltiple (ej. 1 de 2 porciones), el arreglo `deducted_stock_payload` se prorratea matemáticamente entre el ítem pagado y el ítem pendiente remanente, manteniendo `stock_deducted = true` en ambos y conservando la trazabilidad exacta de las materias primas.

---

### 10.5 Exclusión Estricta de Insumos (`raw_material`) en Buscador y Escáner POS (`api.products.search`)

- Tanto el catálogo inicial de **Ventas de Mostrador** (`SaleController::create`) como el endpoint de autocompletado y lector de código de barras (`ProductSearchController` en `/api/products/search`) filtran estrictamente `product_type != 'raw_material'` (admitiendo `NULL` o tipos vendibles `standard` y `dish`), impidiendo la aparición de insumos por búsqueda textual o por SKU (`INS-xxx`).
- En el cliente (`sales/create.blade.php`), se aplica una guarda defensiva en `addToCart()` que ignora cualquier ítem con `product_type === 'raw_material'`, y el badge `Carta` de la columna Stock en el carrito se limita exclusivamente a productos de tipo `dish` / `menu`. La validación autoritativa de backend en `StoreSaleRequest` permanece activa como última barrera de defensa.
