# Manual de Usuario

> Guía básica de uso de **PuntoStock**, sistema de gestión de ventas e inventario para pequeños emprendimientos.

## Registrar una venta

1. En el sidebar, haz clic en **Ventas** y luego en **Nueva Venta**.
2. Busca productos por nombre o SKU en la barra de búsqueda — haz clic para agregarlos al carrito.
3. **Precios al Detal, al por Mayor y Tallas / Variantes (solo comercios Retail)**:
   - Al crear o editar productos en el catálogo (o mediante la **plantilla Excel Retail**, ordenada comercialmente de la columna `A` a la `L`: `A` Nombre, `B` Categoría, `C` Talla / Variante, `D` Precio de Compra / Costo, `E` Precio de Venta (Al Detal), `F` Precio al por Mayor, `G` Cant. Mínima Mayorista, `H` Tarifa IVA, `I` Stock Inicial, `J` Stock Mínimo, `K` Código / SKU y `L` Descripción / Notas), puedes activar **"Este producto maneja tallas o variantes"**, usar generadores rápidos (**Ropa XS–XXL**, **Calzado Dama/Hombre**, **Jeans**) o agregar tallas personalizadas con stock, mínimo y SKU. Por defecto todas las tallas comparten exactamente el **mismo código SKU del producto padre** (ideal para control de referencias y DIAN), o puedes asignar un SKU diferente a una talla puntual si lo deseas; si dejas los SKU vacíos, el sistema genera un único código compartido automáticamente. En la plantilla Excel Retail cuentas con **dos modos totalmente compatibles** (incluso combinables en el mismo archivo):
     - **Modo rápido (1 sola fila):** Escribe en la columna `C` (`Talla / Variante`) pares `Talla:Cantidad` separados por coma o punto y coma (por ejemplo `M:10, L:8, XL:5` o `38:10, 39:15, 40:12`) y deja vacía la columna `I` (`Stock Inicial *`). La columna `C` de la plantilla oficial ya está protegida en formato Texto (`@`) para que Excel no interprete tallas numéricas como hora (p. ej. `39:20`), y si usas una hoja antigua sin formato texto PuntoStock recupera automáticamente el formato hora de Excel.
     - **Modo fila individual (clásico):** Repite el mismo Nombre y Categoría del producto en filas consecutivas variando la columna `C` (`Talla / Variante`) y diligenciando su cantidad en la columna `I` (`Stock Inicial *`), manteniendo el mismo Código / SKU en columna `K` (o vacío). En ambos modos, el Precio al Detal, Precio al por Mayor y Cant. Mínima Mayorista aplican al producto padre para todas sus tallas.
   - En **Nueva Venta**, **Nueva Cotización**, **Cambios** y **Compras a Proveedores**, al escanear un código exclusivo de una talla específica se agrega directamente al carrito/documento en 1 toque; cuando todas las tallas comparten el SKU del producto padre (o buscas por nombre), se abrirá automáticamente el selector táctil de tallas disponibles para elegir cuál deseas cargar.
   - Igualmente puedes definir un **Precio al por Mayor** y una **Cant. Mínima Sugerida** (mínimo `2`) por producto: en **Nueva Venta** y **Nueva Cotización** usa el selector global **Al Detal / Al por Mayor** o alterna **`Detal` / `Mayor`** en cualquier línea.
4. Ajusta la cantidad de cada producto según la venta real.
4. **Selección del cliente**:
   - Por defecto está seleccionado el chip **"Consumidor Final — 222222222222"** (conforme a los estándares de la DIAN).
   - Para asociar un cliente registrado, **haz clic o toca el buscador** para desplegar automáticamente la lista de clientes activos del negocio, o escribe 1 o más caracteres de su nombre, cédula/NIT o teléfono para filtrar en vivo (navegable con flechas/Enter/Esc o pulsación táctil).
   - Si el cliente no existe aún, haz clic en el botón **"+"** (o en **+ Crear cliente rápido** desde el desplegable) para abrir el modal de creación rápida, completa los datos y se vinculará automáticamente.
   - Para volver a Consumidor Final, haz clic en el botón **"X"** del chip del cliente.
5. Si aplica un descuento, ingresa el **porcentaje (%)** en el campo "Descuento" — el sistema calcula automáticamente el monto en pesos y lo muestra debajo del campo.
6. **Métodos de pago y cálculo de vuelto**:
   - **Pago simple en efectivo (1 clic)**: Por defecto, el sistema asigna el total completo a la línea de Efectivo.
   - **Cálculo de vuelto / cambio**: En la línea de efectivo, ingresa el monto entregado por el cliente en el campo "Paga con / Recibido" o utiliza los botones de atajo rápido (**Exacto**, **$10.000**, **$20.000**, **$50.000**, **$100.000**). El sistema mostrará un indicador dinámico en verde con el vuelto a entregar o en rojo si el dinero es insuficiente.
   - **Pagos mixtos (múltiples formas de pago)**: Haz clic en **"+ Agregar método de pago"** para registrar combinaciones (por ejemplo, $30.000 por Transferencia/Nequi con su respectivo código de comprobante y $15.000 en Efectivo). Puedes registrar hasta 5 líneas de pago distintas.
   - El sistema valida en tiempo real que la suma de todos los montos cubra el 100% exacto del total de la venta; el botón **Registrar Venta** se habilitará únicamente cuando el monto esté totalmente cubierto.
7. Haz clic en **Registrar Venta**. El sistema descuenta automáticamente el stock, guarda una copia histórica inalterable de los datos del cliente y genera los registros de pago correspondientes.

## Imprimir comprobante de venta

Después de registrar una venta (o desde el detalle de cualquier venta completada), puedes imprimir un comprobante en **dos formatos** (ambos desglosan los métodos de pago aplicados, efectivo recibido y vueltos, e incluyen la leyenda legal obligatoria: *"Comprobante interno de venta. No reemplaza la factura electrónica de venta ante la DIAN."*):

### 🖨️ Comprobante de venta (tamaño carta / A4)
- Haz clic en el botón **"Imprimir comprobante (carta)"** (ícono de impresora).
- Se abre en una nueva pestaña con el formato formal: encabezado del negocio (nombre, NIT, dirección), datos del comprador, tabla de productos con columnas amplias, totales destacados y pie con la leyenda legal.
- El navegador abrirá automáticamente el diálogo de impresión. Selecciona tu impresora o "Guardar como PDF".
- **Úsala cuando**: el cliente solicita un documento formal, para archivo contable, o para entregar una copia al cliente con membrete del negocio.

### 🧾 Comprobante de venta (ticket térmico 80mm)
- Haz clic en el botón **"Imprimir comprobante (ticket)"** (ícono de recibo).
- Se abre en una nueva pestaña con formato compacto: ancho de 80mm, tipografía monoespaciada, layout vertical de una columna — optimizado para impresoras POS térmicas.
- El navegador abrirá automáticamente el diálogo de impresión. Selecciona tu impresora térmica.
- **Úsalo cuando**: estés en el punto de venta del día a día y necesites un recibo rápido para el cliente.

> **Nota**: Si no tienes impresora térmica, puedes verificar el formato del ticket usando la opción "Guardar como PDF" y configurando un tamaño de papel personalizado de 80mm de ancho en el diálogo de impresión de Chrome/Edge.

## Consultar ventas anteriores

1. En el sidebar, haz clic en **Ventas** para ver el historial completo.
2. Usa los filtros (fecha, método de pago, estado, búsqueda) para encontrar ventas específicas.
3. Haz clic en **"Ver"** para acceder al detalle y los botones de impresión.

## Ventas a Crédito y Cartera (solo comercios Retail)

1. En **Nueva Venta**, selecciona un cliente registrado (obligatorio para crédito; no se permite fiar a Consumidor Final) y cambia la modalidad a **Crédito / Fiado**.
2. Define la **Fecha de Vencimiento** (puedes usar los atajos `+8 días`, `+15 días` o `+30 días`) y opcionalmente registra un **Abono Inicial** parcial o déjalo en `$0`.
3. Desde el menú **Cartera** en el sidebar puedes filtrar facturas pendientes, vencidas o por vencer, consultar el estado de cuenta de cada cliente, **Registrar Abonos** con **uno o varios medios de pago combinados (Pago Mixto)** (p. ej. Efectivo con cálculo automático de vuelto + Nequi/Transferencia con referencia, imprimiendo su recibo térmico 80 mm `ABN-...`), enviar **recordatorios de cobro por WhatsApp**, y (como administrador) definir un **Cupo Máximo de Crédito** en la ficha del cliente o anular un abono erróneo.

## Cotizaciones, Devoluciones/Cambios y Etiquetas SKU (solo comercios Retail)

1. **Cotizaciones (`COT-YYYYMM-XXXX`)**: En el sidebar haz clic en **Cotizaciones** → **Nueva Cotización**. Arma el pedido sin descontar inventario, imprime la proforma en Carta/A4 o compártela por **WhatsApp**, y cuando el cliente confirme, usa **Convertir a Venta** en 1 clic eligiendo **Contado** (con uno o varios medios de pago mixto, vuelto en efectivo y referencia digital) o **Crédito / Fiado** (con atajos de vencimiento `+8/+15/+30 días` y abono inicial `$0` o parcial simple/mixto).
2. **Devoluciones y Cambios (`DEV-YYYYMM-XXXX`)**: Como administrador, abre cualquier factura completada desde **Ventas** → **Ver** y pulsa **Devolución / Cambio**. Elige si es devolución pura o cambio por otro producto, selecciona un atajo rápido de motivo (o escríbelo manualmente), marca las cantidades y si reingresan al inventario; si el cambio genera un excedente a favor del comercio, puedes cobrarlo con **un método único o pago mixto** (hasta 5 líneas, p. ej. Efectivo con cálculo de vuelto + Nequi/Transferencia con referencia). El sistema prorratea descuentos e IVA automáticamente, cruza saldo pendiente en Cartera antes de devolver efectivo, concilia cada método en el **Cuadre de Caja** e imprime Nota Crédito en **80 mm** o **Carta**.
3. **Etiquetas de Código de Barras SKU (Code 128)**: En **Productos**, selecciona uno o varios artículos (incluyendo productos con tallas múltiples para cargar todo su lote de SKUs por talla) y haz clic en **Imprimir Etiquetas** —o usa **Imprimir Etiqueta SKU** desde el detalle del producto o talla puntual— eligiendo formato térmico `50x25 mm`, `80 mm` o `Carta (3 columnas)`.

## Mi Negocio (solo administradores)

1. En el sidebar, haz clic en **Mi negocio**.
2. Puedes consultar y actualizar el **nombre comercial**, el **NIT** y el **teléfono de contacto** de tu emprendimiento.
3. **Configuración Tributaria — IVA (solo comercios Retail)**: Si tu comercio es **Responsable de IVA**, activa el interruptor correspondiente, define la **tarifa predeterminada** (`19%`, `5%` o `0% Exento`) e indica si los **precios de venta ya incluyen IVA** (`Base + IVA` vs `IVA incluido`). Desde el catálogo o la plantilla Excel de Retail (`Tarifa IVA (%)`) también puedes asignar una tarifa específica a cada producto.
4. El estado de la cuenta es gestionado por la plataforma; si requieres cambios adicionales o soporte, contacta a la administración.

## Equipo de Trabajo

1. En el sidebar, haz clic en **Equipo**.
2. Como administrador puedes crear cuentas para tus vendedores/empleados.
3. Cada usuario debe tener un correo electrónico único que no esté en uso.
4. Puedes activar o desactivar el acceso de tus empleados cuando sea necesario.

## Compras a Proveedores y Cuentas por Pagar (solo administradores)

1. En el menú lateral izquierdo, haz clic en **Compras** (entre *Proveedores* y *Gastos*).
2. **Registrar Nueva Compra (`COM-YYYYMM-XXXX`)**:
   - Selecciona el proveedor (o créalo al instante sin perder los ítems cargados con el botón **"+ Nuevo"**; el campo NIT / Cédula admite puntos y guion con dígito de verificación, p. ej. `800.850.473-7`).
   - Opcionalmente ingresa el **N.º de Factura del Proveedor** y elige la **Política de Actualización de Costos** (*Promedio Ponderado*, *Último Costo* o *Mantener Costo Actual*).
   - Busca mercancía o insumos (`raw_material` en restaurantes) por nombre o SKU — incluso productos agotados con stock `0` — ajusta cantidad, costo neto unitario, IVA (`0%`, `5%`, `19%`) y opcionalmente el nuevo PVP al detal (y nuevo precio al por mayor en comercios Retail) revisando el margen proyectado.
   - Elige modalidad **Contado** (1 a 5 medios de pago) o **Crédito (CxP)** con fecha de vencimiento rápida (`+8`, `+15`, `+30 días`) y abono inicial `$0` o parcial mixto.
3. **Gestión de Pagos y Abonos (`PAG-YYYYMM-XXXX`)**:
   - Desde **Compras** o **Proveedores**, abre la factura pendiente y presiona **"Registrar Pago / Abono"** para liquidar saldo total o abonos parciales en efectivo, transferencia/Nequi, tarjeta o pago mixto.
   - Puedes imprimir el **Comprobante de Ingreso (Carta)** y cada **Recibo de Egreso a Proveedor (80 mm)**.
4. **Anulación Segura**: Para anular una factura de compra primero debes anular cualquier comprobante de pago activo desde el historial de la factura; si el stock disponible alcanza para reversar la entrada, el sistema generará automáticamente la salida compensatoria en Kardex y revertirá el costo actualizado por esa compra.

## Gastos y Facturas de Compra (solo administradores)

1. En el sidebar, haz clic en **Gastos** (ubicado inmediatamente después de Proveedores).
2. Haz clic en **"Registrar Gasto"** para abrir el formulario de captura.
3. Completa los datos requeridos:
   - **Fecha de emisión**: Día en que se generó la compra o cobro del servicio.
   - **Fecha de vencimiento (opcional)**: Para facturas a crédito o servicios por pagar.
   - **Categoría**: Mercancía, Servicios públicos, Arriendo, Insumos / Papelería, Nómina u Otros.
     > **Nota contable**: El registro de un gasto de categoría *Mercancía* asienta el egreso financiero en caja/cuentas por pagar, pero **NO altera el inventario físico ni el stock de los productos**. La recepción y conteo físico de existencias se administra exclusivamente en el módulo de **Inventario**.
   - **Proveedor (opcional)**: Selecciona un proveedor registrado si aplica.
   - **Número de factura (opcional)**: Para trazabilidad contable.
   - **Monto ($)**: Valor total del gasto (debe ser mayor a $0).
   - **Estado**: *Pendiente* (cuenta por pagar) o *Pagada*. Si seleccionas *Pagada*, debes indicar la fecha y el método de pago utilizado.
   - **Comprobante / Factura adjunta (opcional)**: Puedes adjuntar un archivo digital en formato PDF, PNG o JPG (máximo 3 MB). El archivo se almacena en almacenamiento privado seguro y solo puede ser descargado por administradores autorizados.
4. **Acción rápida "Marcar como pagada"**: Desde el listado principal o la vista de detalle, puedes hacer clic en el botón de pago verde para registrar la fecha y método de pago en un solo paso.
5. **Cuentas vencidas**: Si una factura pendiente supera su fecha de vencimiento, el sistema la identificará automáticamente con el distintivo rojo **"Vencida"**.
6. **Gastos por Proveedor**: Al consultar el detalle de un proveedor en el menú **Proveedores**, los administradores encontrarán una pestaña especial con todas las facturas asociadas y el acumulado total **"Por pagar"**.

## Dashboard Gerencial y Financiero

1. Al iniciar sesión o hacer clic en **Dashboard**, los usuarios acceden al panel de control adaptado a su rol:
   - **Administradores**: Visualizan tarjetas financieras clave del mes actual (en horario de Colombia):
     - **Ventas del Mes**: Total acumulado de ventas completadas.
     - **Gastos / Compras del Mes**: Egresos totales del mes con el desglose secundario de montos pendientes por pagar.
     - **Utilidad neta estimada**: Margen operativo resultante (`Ventas - Gastos`), resaltado en rojo si es negativo.
     - **Stock Crítico y Catálogo**: Alertas de reposición inmediata y total de clientes.
   - **Vendedores / Empleados**: Visualizan un panel 100% operativo (número de ventas realizadas hoy, ventas del mes en transacciones y productos con existencias críticas), manteniendo en reserva confidencial todos los valores monetarios, ingresos y márgenes del negocio.

## Módulo de Restaurante y Gastronomía (solo comercios tipo Restaurante)

Si tu negocio tiene habilitado el perfil de **Restaurante**, dispondrás de módulos y herramientas especializadas:

### 1. Salón y Gestión de Mesas
1. En el menú lateral, accede a **Salón**.
2. Podrás visualizar en tiempo real el mapa de mesas con su estado operativo:
   - **LIBRE (Verde)**: Mesa desocupada lista para clientes. Haz clic en **"Abrir Mesa"** para tomar la primera comanda.
   - **OCUPADA (Azul)**: Mesa con consumo activo. Puedes consultar los platos ordenados y agregar nuevas tandas de cocina.
   - **EN COBRO (Amarillo)**: Mesa que ha solicitado la pre-cuenta informativa.
3. **Comandas por Tandas**: Cada adición de platos se agrupa cronológicamente en tandas (Tanda #1, Tanda #2, etc.), permitiendo enviar únicamente los ítems pendientes a cocina con el botón **"Enviar a Cocina (80 mm)"**.

### 2. Emisión de Pre-cuenta Informativa (80 mm)
1. Cuando el cliente en mesa solicita la cuenta antes de pagar, haz clic en **"Pre-cuenta (80 mm)"**.
2. El sistema cambia automáticamente el estado de la mesa y la comanda a **"En Cobro" (`billed`)** y abre la tirilla térmica en formato 80 mm.
3. **Aviso Legal**: La pre-cuenta incluye la leyenda obligatoria: *"ESTADO DE CONSUMO / PRE-CUENTA — DOCUMENTO INTERNO NO VÁLIDO COMO FACTURA O COMPROBANTE DE VENTA"*. No posee numeración consecutiva fiscal ni validez tributaria.

### 3. Domicilios y Pedidos Para Llevar
1. En el menú lateral, accede a **Domicilios**.
2. **Nuevo Pedido**: Haz clic en **"Nuevo Domicilio / Llevar"**; puedes hacer clic o enfocar el buscador de clientes para ver la lista desplegable al instante (o filtrar desde 1 carácter / usar el selector complementario), e ingresar cliente, teléfono, dirección de entrega, observaciones y el valor pactado del **Flete de Domicilio ($)**.
3. **Tablero Kanban de Despacho**: Gestiona las órdenes activas en tres columnas operativas:
   - **En Cocina / Preparación**
   - **En Despacho / Con Repartidor**
   - **Entregado (Pendiente de Liquidar)**
4. **Tirilla de Despacho (80 mm)**: Genera el ticket térmico con recuadro destacado de entrega y monto total contraentrega para el domiciliario.

### 4. Liquidación, Cobro y Cierre de Mesa
1. Al momento de cobrar una comanda de salón o domicilio, haz clic en **"Cobrar / Facturar"**.
2. Se desplegará la pasarela integrada de cobro:
   - **Cliente**: Asigna un cliente registrado o déjalo por defecto como **Consumidor Final DIAN (`222222222222`)**.
   - **Descuentos**: Ingresa el porcentaje de descuento si aplica.
   - **Flete de Domicilio**: Se adiciona automáticamente al total en órdenes de tipo delivery.
   - **Pasarela de Pagos Mixtos**: Puedes dividir la cuenta entre 1 y 5 líneas de pago (Efectivo, Nequi/Transferencia, Tarjeta o Datafono). Para el efectivo dispones de atajos rápidos ($20.000, $50.000, $100.000, Exacto) y cálculo automático del cambio/vuelto.
3. Al hacer clic en **"Confirmar Pago y Generar Factura"**:
   - Se crea la factura legal consecutiva inmutable (`VTA-YYYYMM-XXXX`).
   - Se descuentan automáticamente los insumos e ingredientes del inventario de acuerdo con las recetas de cada plato.
   - La comanda se cierra (`closed`) y la mesa se libera automáticamente a **LIBRE (`available`)**.

### 5. Cuadre de Caja Diario Adaptativo para Restaurantes
1. En el menú **Cuadre de Caja**, los restaurantes disfrutan de un desglose especializado:
   - **Discriminación por Canal de Venta**: Total vendido en *Ventas Salón (Mesas)*, *Ventas Domicilios* y *Ventas Para Llevar*.
   - **Recaudo de Domicilios / Fletes**: Fila dedicada con la suma exacta de los fletes cobrados en el día/turno, facilitando la rendición de cuentas con los mensajeros.
   - **Conciliación de Arqueo**: Total en *Efectivo Físico en Gaveta* (restando vueltos) frente a *Dinero Digital* (Nequi, Daviplata, Tarjetas).

## Soporte y Recuperación de Clave

- Si olvidaste tu contraseña o requieres soporte para tu negocio, utiliza el enlace directo de **WhatsApp** en la pantalla de inicio de sesión o comunícate con la línea oficial de soporte.
