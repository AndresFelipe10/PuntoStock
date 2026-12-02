<?php

namespace Tests\Feature\Products;

use App\Models\Business;
use App\Models\Category;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class ProductBulkImportTest extends TestCase
{
    use RefreshDatabase;

    protected Role $adminRole;
    protected Role $employeeRole;
    protected Business $retailBusiness;
    protected Business $restaurantBusiness;
    protected User $retailAdmin;
    protected User $restaurantAdmin;
    protected User $retailEmployee;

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

        $this->retailBusiness = Business::create([
            'name' => 'Retail Cali Fitness',
            'business_type' => 'retail',
            'status' => 'active',
            'is_active' => true,
        ]);

        $this->restaurantBusiness = Business::create([
            'name' => 'Restaurante Cali Criollo',
            'business_type' => 'restaurant',
            'status' => 'active',
            'is_active' => true,
        ]);

        $this->retailAdmin = User::factory()->create(['name' => 'Admin Retail']);
        $this->retailBusiness->users()->attach($this->retailAdmin->id, [
            'role_id' => $this->adminRole->id,
            'is_active' => true,
        ]);

        $this->restaurantAdmin = User::factory()->create(['name' => 'Admin Restaurante']);
        $this->restaurantBusiness->users()->attach($this->restaurantAdmin->id, [
            'role_id' => $this->adminRole->id,
            'is_active' => true,
        ]);

        $this->retailEmployee = User::factory()->create(['name' => 'Empleado Retail']);
        $this->retailBusiness->users()->attach($this->retailEmployee->id, [
            'role_id' => $this->employeeRole->id,
            'is_active' => true,
        ]);
    }

    /**
     * Helper para crear un UploadedFile XLSX real en memoria/disco temporal.
     */
    protected function createExcelFile(string $filename, array $rows, int $headerRow = 4): UploadedFile
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        foreach ($rows as $rowIndex => $rowData) {
            $excelRow = $rowIndex + 1;
            foreach ($rowData as $colIndex => $value) {
                $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIndex + 1);
                $sheet->setCellValue("{$colLetter}{$excelRow}", $value);
            }
        }

        $tempPath = tempnam(sys_get_temp_dir(), 'test_import_') . '.xlsx';
        $writer = new Xlsx($spreadsheet);
        $writer->save($tempPath);

        return new UploadedFile(
            $tempPath,
            $filename,
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true
        );
    }

    /**
     * Helper para crear un UploadedFile CSV real en disco temporal.
     */
    protected function createCsvFile(string $filename, array $rows): UploadedFile
    {
        $tempPath = tempnam(sys_get_temp_dir(), 'test_import_') . '.csv';
        $fp = fopen($tempPath, 'w');

        foreach ($rows as $row) {
            fputcsv($fp, $row);
        }
        fclose($fp);

        return new UploadedFile(
            $tempPath,
            $filename,
            'text/csv',
            null,
            true
        );
    }

    /**
     * Test 1: Descarga de plantilla según giro de negocio (Retail vs Restaurante).
     */
    public function test_template_download_returns_correct_file_for_retail_and_restaurant(): void
    {
        // 1. Retail
        $responseRetail = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('products.template.download'));

        $responseRetail->assertOk();
        $this->assertStringContainsString(
            'Plantilla_Comercio_Retail_PuntoStock.xlsx',
            $responseRetail->headers->get('content-disposition') ?? ''
        );

        // 2. Restaurante
        $responseRestaurant = $this->actingAs($this->restaurantAdmin)
            ->withSession(['current_business_id' => $this->restaurantBusiness->id])
            ->get(route('products.template.download'));

        $responseRestaurant->assertOk();
        $this->assertStringContainsString(
            'Plantilla_Restaurante_PuntoStock.xlsx',
            $responseRestaurant->headers->get('content-disposition') ?? ''
        );

        // 3. Query param explícito ?type=retail o ?type=restaurant
        $responseExplicit = $this->actingAs($this->restaurantAdmin)
            ->withSession(['current_business_id' => $this->restaurantBusiness->id])
            ->get(route('products.template.download', ['type' => 'retail']));

        $responseExplicit->assertOk();
        $this->assertStringContainsString(
            'Plantilla_Comercio_Retail_PuntoStock.xlsx',
            $responseExplicit->headers->get('content-disposition') ?? ''
        );

        // 4. Negocio con tipo predeterminado resuelve a Retail
        $commerceBiz = Business::create([
            'name' => 'Tienda Ropa Express',
            'business_type' => 'retail',
            'status' => 'active',
            'is_active' => true,
        ]);
        $commerceUser = User::create([
            'name' => 'Commerce Admin',
            'email' => 'commerce_admin_' . uniqid() . '@puntostock.co',
            'password' => bcrypt('password123'),
        ]);
        $commerceBiz->users()->attach($commerceUser->id, [
            'role_id' => $this->adminRole->id,
            'is_active' => true,
        ]);

        $responseCommerce = $this->actingAs($commerceUser)
            ->withSession(['current_business_id' => $commerceBiz->id])
            ->get(route('products.template.download'));

        $responseCommerce->assertOk();
        $this->assertStringContainsString(
            'Plantilla_Comercio_Retail_PuntoStock.xlsx',
            $responseCommerce->headers->get('content-disposition') ?? ''
        );

        // 5. Query param explícito ?type=commerce resuelve a Retail
        $responseCommerceType = $this->actingAs($this->restaurantAdmin)
            ->withSession(['current_business_id' => $this->restaurantBusiness->id])
            ->get(route('products.template.download', ['type' => 'commerce']));

        $responseCommerceType->assertOk();
        $this->assertStringContainsString(
            'Plantilla_Comercio_Retail_PuntoStock.xlsx',
            $responseCommerceType->headers->get('content-disposition') ?? ''
        );
    }

    /**
     * Test 2: Importación Exclusiva de Comercio Retail (8 Columnas).
     */
    public function test_retail_bulk_import_creates_category_and_products_with_inventory(): void
    {
        $rows = [
            ['PUNTOSTOCK — COMERCIO RETAIL'],
            ['Instrucciones...'],
            [],
            ['Nombre del Producto *', 'Categoría *', 'Precio de Venta *', 'Precio de Compra / Costo', 'Stock Inicial *', 'Stock Mínimo', 'Código / SKU', 'Descripción / Notas'],
            ['Proteína Whey Gold 2lb', 'Suplementos', '$ 130.000', '$ 85.000', '15', '3', 'SUP-001', 'Sabor Vainilla'],
            ['Creatina Pura 300g', 'Suplementos', '100.000', '60.000', '25', '5', 'SUP-002', 'Micronizada'],
        ];

        $file = $this->createExcelFile('catalogo_retail.xlsx', $rows);

        $response = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('products.import'), [
                'file' => $file,
                'update_existing' => '1',
            ]);

        $response->assertRedirect(route('products.index'));
        $response->assertSessionHas('import_result');
        $response->assertSessionMissing('status');

        $result = session('import_result');
        $this->assertSame(2, $result['created_count']);
        $this->assertSame(0, $result['errors'] ? count($result['errors']) : 0);

        // Validar que se creó la categoría para este negocio
        $category = Category::where('business_id', $this->retailBusiness->id)
            ->where('name', 'Suplementos')
            ->first();
        $this->assertNotNull($category);

        // Validar producto 1
        $p1 = Product::where('business_id', $this->retailBusiness->id)
            ->where('sku', 'SUP-001')
            ->first();
        $this->assertNotNull($p1);
        $this->assertSame('Proteína Whey Gold 2lb', $p1->name);
        $this->assertEquals(130000.00, $p1->sale_price);
        $this->assertEquals(85000.00, $p1->cost_price);
        $this->assertEquals(15.0, $p1->stock);
        $this->assertSame('standard', $p1->product_type);

        // Validar movimiento de inventario inicial
        $movement = InventoryMovement::where('business_id', $this->retailBusiness->id)
            ->where('product_id', $p1->id)
            ->first();
        $this->assertNotNull($movement);
        $this->assertEquals(15.0, $movement->quantity);
    }

    /**
     * Test 3: Importación Exclusiva de Restaurante (9 Columnas con Carta y Mercancía).
     */
    public function test_restaurant_bulk_import_handles_dish_and_merchandise_correctly(): void
    {
        $rows = [
            ['PUNTOSTOCK — RESTAURANTES'],
            ['Instrucciones...'],
            [],
            ['Nombre del Plato o Producto *', 'Modalidad *', 'Categoría *', 'Precio de Venta *', 'Precio de Compra / Costo', 'Stock Inicial', 'Stock Mínimo', 'Código / SKU', 'Descripción / Acompañamientos'],
            ['Pollo Asado Familiar', 'Carta', 'Platos Fuertes', '$ 25.000', '', '', '', 'MNU-100', 'Papas y ensalada'],
            ['Gaseosa 400ml', 'Mercancía', 'Bebidas', '$ 4.500', '$ 2.500', '48', '12', 'BEB-100', 'Botella no retornable'],
        ];

        $file = $this->createExcelFile('menu_restaurante.xlsx', $rows);

        $response = $this->actingAs($this->restaurantAdmin)
            ->withSession(['current_business_id' => $this->restaurantBusiness->id])
            ->post(route('products.import'), [
                'file' => $file,
                'update_existing' => '1',
            ]);

        $response->assertRedirect(route('products.index'));
        $result = session('import_result');
        $this->assertSame(2, $result['created_count']);

        // 1. Pollo Asado debe ser plato de cocina ('dish') con stock 0
        $dish = Product::where('business_id', $this->restaurantBusiness->id)
            ->where('sku', 'MNU-100')
            ->first();
        $this->assertNotNull($dish);
        $this->assertSame('dish', $dish->product_type);
        $this->assertEquals(25000.00, $dish->sale_price);
        $this->assertEquals(0.0, $dish->stock);

        // 2. Gaseosa debe ser 'standard' con stock 48
        $bev = Product::where('business_id', $this->restaurantBusiness->id)
            ->where('sku', 'BEB-100')
            ->first();
        $this->assertNotNull($bev);
        $this->assertSame('standard', $bev->product_type);
        $this->assertEquals(4500.00, $bev->sale_price);
        $this->assertEquals(2500.00, $bev->cost_price);
        $this->assertEquals(48.0, $bev->stock);
    }

    /**
     * Test 4: Aislamiento Estricto Multi-Tenant y Actualización de Existentes (update_existing).
     */
    public function test_multi_tenant_isolation_and_update_existing_behavior(): void
    {
        // 1. Producto preexistente en Retail
        $existing = Product::create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Barra Energética',
            'sku' => 'BAR-001',
            'product_type' => 'standard',
            'sale_price' => 5000,
            'cost_price' => 3000,
            'stock' => 10,
            'is_active' => true,
        ]);

        // 2. Producto con MISMO SKU en Restaurante (otro tenant)
        $otherTenantProd = Product::create([
            'business_id' => $this->restaurantBusiness->id,
            'name' => 'Barra Energética Restaurante',
            'sku' => 'BAR-001',
            'product_type' => 'standard',
            'sale_price' => 7000,
            'cost_price' => 4000,
            'stock' => 5,
            'is_active' => true,
        ]);

        // Importar en Retail con actualización
        $rows = [
            ['Nombre del Producto *', 'Categoría *', 'Precio de Venta *', 'Precio de Compra / Costo', 'Stock Inicial *', 'Stock Mínimo', 'Código / SKU', 'Descripción / Notas'],
            ['Barra Energética', 'Snacks', '$ 6.000', '$ 3.500', '20', '5', 'BAR-001', 'Nueva fórmula'],
        ];
        $file = $this->createExcelFile('update_retail.xlsx', $rows, 1);

        $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('products.import'), [
                'file' => $file,
                'update_existing' => '1',
            ]);

        // Retail debe haberse actualizado
        $existing->refresh();
        $this->assertEquals(6000.00, $existing->sale_price);
        $this->assertEquals(3500.00, $existing->cost_price);
        $this->assertEquals(20.0, $existing->stock);

        // Restaurante NO debe haberse alterado en absoluto
        $otherTenantProd->refresh();
        $this->assertEquals(7000.00, $otherTenantProd->sale_price);
        $this->assertEquals(5.0, $otherTenantProd->stock);

        // Probar update_existing = 0
        $rowsSkip = [
            ['Nombre del Producto *', 'Categoría *', 'Precio de Venta *', 'Precio de Compra / Costo', 'Stock Inicial *', 'Stock Mínimo', 'Código / SKU', 'Descripción / Notas'],
            ['Barra Energética', 'Snacks', '$ 9.999', '$ 5.000', '50', '5', 'BAR-001', 'Omitir'],
        ];
        $fileSkip = $this->createExcelFile('skip_retail.xlsx', $rowsSkip, 1);

        $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('products.import'), [
                'file' => $fileSkip,
                'update_existing' => '0',
            ]);

        $existing->refresh();
        $this->assertEquals(6000.00, $existing->sale_price); // No cambió
    }

    /**
     * Test 5: Tolerancia a Errores de Fila (Importa válidas y reporta fila inválida sin error 500).
     */
    public function test_row_error_tolerance_imports_valid_rows_and_reports_invalid(): void
    {
        $rows = [
            ['Nombre del Producto *', 'Categoría *', 'Precio de Venta *', 'Precio de Compra / Costo', 'Stock Inicial *', 'Stock Mínimo', 'Código / SKU', 'Descripción / Notas'],
            ['Producto Válido 1', 'General', '10000', '5000', '10', '2', 'VAL-01', 'OK'],
            ['', 'General', '10000', '5000', '10', '2', 'INV-01', 'Fila sin nombre'],
            ['Producto Válido 2', 'General', '20000', '10000', '5', '1', 'VAL-02', 'OK'],
        ];

        $file = $this->createCsvFile('tolerancia.csv', $rows);

        $response = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('products.import'), [
                'file' => $file,
                'update_existing' => '1',
            ]);

        $response->assertStatus(302);
        $response->assertRedirect(route('products.index'));

        $result = session('import_result');
        $this->assertSame(2, $result['created_count']);
        $this->assertCount(1, $result['errors']);
        $this->assertStringContainsString('Fila 3: El nombre del producto es obligatorio.', $result['errors'][0]);

        $this->assertDatabaseHas('products', [
            'business_id' => $this->retailBusiness->id,
            'name' => 'Producto Válido 1',
        ]);
        $this->assertDatabaseHas('products', [
            'business_id' => $this->retailBusiness->id,
            'name' => 'Producto Válido 2',
        ]);
    }

    /**
     * Test 6: Empleado no puede importar productos (403 Forbidden).
     */
    public function test_employee_cannot_import_products_receiving_403(): void
    {
        $file = $this->createCsvFile('sample.csv', [
            ['Nombre del Producto *', 'Categoría *', 'Precio de Venta *'],
            ['Item', 'General', '1000'],
        ]);

        $response = $this->actingAs($this->retailEmployee)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('products.import'), [
                'file' => $file,
            ]);

        $response->assertStatus(403);
    }

    /**
     * Test 7: La vista de productos renderiza el botón animado "Importar Excel" con clase semántica y modal target.
     */
    public function test_product_index_renders_animated_import_excel_button(): void
    {
        // 1. Retail Business
        $retailResponse = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('products.index'));

        $retailResponse->assertStatus(200);
        $retailResponse->assertSee('id="btnOpenImportModal"', false);
        $retailResponse->assertSee('btn-import-excel');
        $retailResponse->assertSee('data-bs-target="#importProductsModal"', false);
        $retailResponse->assertSee('Importar Excel');

        // 2. Restaurant Business
        $restaurantResponse = $this->actingAs($this->restaurantAdmin)
            ->withSession(['current_business_id' => $this->restaurantBusiness->id])
            ->get(route('products.index'));

        $restaurantResponse->assertStatus(200);
        $restaurantResponse->assertSee('id="btnOpenImportModal"', false);
        $restaurantResponse->assertSee('btn-import-excel');
        $restaurantResponse->assertSee('data-bs-target="#importProductsModal"', false);
        $restaurantResponse->assertSee('Importar Excel');
    }

    /**
     * Test 8: El resultado de importación renderiza un único banner detallado con estilos oficiales y sin duplicados.
     */
    public function test_import_result_renders_single_detailed_banner_above_page_title(): void
    {
        // 1. Importación 100 % limpia: estilo verde oficial (#E6F4EA) y sin duplicar status genérico
        $cleanResponse = $this->actingAs($this->restaurantAdmin)
            ->withSession([
                'current_business_id' => $this->restaurantBusiness->id,
                'status' => 'Importación finalizada: 12 creados, 0 actualizados.',
                'import_result' => [
                    'created_count' => 12,
                    'updated_count' => 0,
                    'skipped_count' => 0,
                    'errors' => [],
                    'total_rows_processed' => 12,
                ],
            ])
            ->get(route('products.index'));

        $cleanResponse->assertStatus(200);
        $cleanResponse->assertSee('style="background-color: #E6F4EA; border-left: 5px solid #137333 !important;"', false);
        $cleanResponse->assertSee('Importación de Catálogo Finalizada');
        $cleanResponse->assertSee('Se registraron con éxito <strong>12</strong> producto(s) nuevo(s)', false);
        $cleanResponse->assertSee('y se actualizaron <strong>0</strong> existente(s)', false);
        $cleanResponse->assertDontSee('<i class="bi bi-check-circle-fill me-2"></i> Importación finalizada: 12 creados, 0 actualizados.', false);

        // 2. Importación con advertencias: estilo ámbar sobrio y acordeón expandido por defecto sin duplicar status
        $response = $this->actingAs($this->restaurantAdmin)
            ->withSession([
                'current_business_id' => $this->restaurantBusiness->id,
                'status' => 'Importación finalizada: 12 creados, 0 actualizados.',
                'import_result' => [
                    'created_count' => 12,
                    'updated_count' => 0,
                    'skipped_count' => 1,
                    'errors' => ['Fila 5: El precio es requerido.'],
                    'total_rows_processed' => 13,
                ],
            ])
            ->get(route('products.index'));

        $response->assertStatus(200);
        $response->assertSee('style="background-color: #FFF8E1; border-left: 5px solid #D97706 !important;"', false);
        $response->assertSee('Importación de Catálogo Finalizada');
        $response->assertSee('Importación Finalizada con Observaciones (1 fila omitida)');
        $response->assertSee('Se registraron con éxito <strong>12</strong> producto(s) nuevo(s)', false);
        $response->assertSee('y se actualizaron <strong>0</strong> existente(s)', false);
        $response->assertSee('Ver detalles y advertencias (1)');
        $response->assertSee('aria-expanded="true"', false);
        $response->assertSee('class="collapse show mt-2" id="importErrorsCollapse"', false);
        $response->assertSee('Fila 5: El precio es requerido.');
        $response->assertDontSee('<i class="bi bi-check-circle-fill me-2"></i> Importación finalizada: 12 creados, 0 actualizados.', false);
    }

    /**
     * Test 9: La ruta products.import está registrada, resuelve el método POST y la vista renderiza sin RouteNotFoundException.
     */
    public function test_products_import_route_is_registered_and_catalog_renders_without_route_not_found(): void
    {
        $this->assertTrue(\Illuminate\Support\Facades\Route::has('products.import'));
        $this->assertEquals(url('/products/import'), route('products.import'));

        // Admin puede acceder a productos y la vista renderiza la acción del modal
        $adminResponse = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('products.index'));

        $adminResponse->assertStatus(200);
        $adminResponse->assertSee(route('products.import'), false);

        // Empleado también accede al catálogo sin RouteNotFoundException
        $employeeResponse = $this->actingAs($this->retailEmployee)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('products.index'));

        $employeeResponse->assertStatus(200);

        // POST a products.import resuelve hacia ProductController@import y valida archivo requerido
        $postResponse = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('products.import'), []);

        $postResponse->assertStatus(302);
        $postResponse->assertSessionHasErrors('file');
    }

    /**
     * Helper para crear un UploadedFile XLSX multi-hoja en disco temporal.
     *
     * @param array<string, array<int, array<int, mixed>>> $sheetsData [SheetName => [rows]]
     */
    protected function createMultiSheetExcelFile(string $filename, array $sheetsData): UploadedFile
    {
        $spreadsheet = new Spreadsheet();
        $sheetIndex = 0;

        foreach ($sheetsData as $sheetTitle => $rows) {
            $sheet = $sheetIndex === 0 ? $spreadsheet->getActiveSheet() : $spreadsheet->createSheet();
            $sheet->setTitle($sheetTitle);

            foreach ($rows as $rowIndex => $rowData) {
                $excelRow = $rowIndex + 1;
                foreach ($rowData as $colIndex => $value) {
                    $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIndex + 1);
                    $sheet->setCellValue("{$colLetter}{$excelRow}", $value);
                }
            }

            $sheetIndex++;
        }

        $tempPath = tempnam(sys_get_temp_dir(), 'test_import_multi_') . '.xlsx';
        $writer = new Xlsx($spreadsheet);
        $writer->save($tempPath);

        return new UploadedFile(
            $tempPath,
            $filename,
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true
        );
    }

    /**
     * Test 10: La descarga de la plantilla oficial de restaurante contiene 3 hojas estructuradas (Menú, Recetas y Guía).
     */
    public function test_restaurant_template_download_contains_three_sheets_with_raw_materials_and_recipes_structure(): void
    {
        $response = $this->actingAs($this->restaurantAdmin)
            ->withSession(['current_business_id' => $this->restaurantBusiness->id])
            ->get(route('products.template.download'));

        $response->assertOk();
        $this->assertStringContainsString('Plantilla_Restaurante_PuntoStock.xlsx', $response->headers->get('content-disposition') ?? '');

        $tempFile = tempnam(sys_get_temp_dir(), 'test_dl_') . '.xlsx';
        file_put_contents($tempFile, $response->streamedContent());

        $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($tempFile);
        $sheetNames = $spreadsheet->getSheetNames();

        $this->assertCount(3, $sheetNames);
        $this->assertContains('Menu_y_Productos', $sheetNames);
        $this->assertContains('Recetas_Escandallo', $sheetNames);
        $this->assertContains('Instrucciones_Restaurante', $sheetNames);

        // Validar columnas de Menu_y_Productos (v3: Unidad y Presentación en E4 y F4)
        $sheet1 = $spreadsheet->getSheetByName('Menu_y_Productos');
        $this->assertSame('Nombre del Plato, Mercancía o Insumo *', $sheet1->getCell('A4')->getValue());
        $this->assertSame('Modalidad *', $sheet1->getCell('B4')->getValue());
        $this->assertSame('Unidad de Medida Base *', $sheet1->getCell('E4')->getValue());
        $this->assertSame('Presentación del Costo', $sheet1->getCell('F4')->getValue());

        // Validar columnas de Recetas_Escandallo
        $sheet2 = $spreadsheet->getSheetByName('Recetas_Escandallo');
        $this->assertSame('Nombre o SKU del Plato *', $sheet2->getCell('A4')->getValue());
        $this->assertSame('Nombre o SKU del Insumo / Ingrediente *', $sheet2->getCell('B4')->getValue());
        $this->assertSame('Cantidad Utilizada *', $sheet2->getCell('C4')->getValue());
        $this->assertSame('Unidad de Medida (Informativo)', $sheet2->getCell('D4')->getValue());

        @unlink($tempFile);
    }

    /**
     * Test 11: Importación masiva integral de restaurante con Platos, Mercancías, Insumos y Recetas vinculadas.
     */
    public function test_can_bulk_import_restaurant_dishes_merchandise_raw_materials_and_recipes_from_excel(): void
    {
        $sheetsData = [
            'Menu_y_Productos' => [
                ['PUNTOSTOCK — MENÚ Y PRODUCTOS'],
                ['Instrucciones...'],
                [],
                ['Nombre del Plato, Mercancía o Insumo *', 'Modalidad *', 'Categoría', 'Precio de Venta (COP)', 'Precio de Compra / Costo (COP) *', 'Stock Inicial', 'Stock Mínimo', 'Código / SKU', 'Descripción / Notas', 'Unidad de Medida Base *', 'Presentación del Costo'],
                ['Hamburguesa Angus Pro', 'Carta', 'Hamburguesas', '$ 28.000', '', '0', '0', 'HAM-ANGUS', 'Hamburguesa con carne angus', '', ''],
                ['Carne Molida Angus', 'Insumo / Materia Prima', 'Carnes', '', '$ 20.000', '10000', '2000', 'INS-ANGUS', 'Carne angus seleccionada', 'Gramos (g)', 'Por Libra (500g)'],
                ['Pan Brioche Gourmet', 'Insumo / Materia Prima', 'Panadería', '', '2500', '60', '10', 'INS-BRIOCHE', 'Pan artesanal', 'Unidad (und)', 'Por Unidad (1 und)'],
                ['Cerveza Artesanal 330ml', 'Mercancía', 'Bebidas', '$ 12.000', '$ 6.000', '36', '6', 'BEB-ART', 'Botella vidrio', 'Unidad (und)', 'Por Unidad (1 und)'],
            ],
            'Recetas_Escandallo' => [
                ['PUNTOSTOCK — ESCANDALLO'],
                ['Subtítulo...'],
                [],
                ['Nombre o SKU del Plato *', 'Nombre o SKU del Insumo / Ingrediente *', 'Cantidad Utilizada *', 'Unidad', 'Costo Estimado', 'Notas'],
                ['HAM-ANGUS', 'INS-ANGUS', '200', 'g', '8000', '200g de carne angus'],
                ['Hamburguesa Angus Pro', 'INS-BRIOCHE', '1', 'und', '2500', '1 unidad de pan brioche'],
            ],
            'Instrucciones_Restaurante' => [
                ['GUÍA'],
            ],
        ];

        $file = $this->createMultiSheetExcelFile('import_restaurante_completo.xlsx', $sheetsData);

        $response = $this->actingAs($this->restaurantAdmin)
            ->withSession(['current_business_id' => $this->restaurantBusiness->id])
            ->post(route('products.import'), [
                'file' => $file,
                'update_existing' => '1',
            ]);

        $response->assertRedirect(route('products.index'));
        $result = session('import_result');

        $this->assertSame(4, $result['created_count']);
        $this->assertSame(1, $result['dishes_count']);
        $this->assertSame(1, $result['merchandise_count']);
        $this->assertSame(2, $result['raw_materials_count']);
        $this->assertSame(1, $result['recipes_count']);
        $this->assertEmpty($result['errors']);

        // 1. Validar Plato
        $dish = Product::where('business_id', $this->restaurantBusiness->id)
            ->where('sku', 'HAM-ANGUS')
            ->first();
        $this->assertNotNull($dish);
        $this->assertSame('dish', $dish->product_type);
        $this->assertEquals(28000.00, $dish->sale_price);
        $this->assertEquals(0.0, $dish->stock);
        $this->assertTrue($dish->hasRecipe());
        $this->assertCount(2, $dish->recipeItems);

        // 2. Validar Insumo Carne (costo base: 20000 / 500 = $40/g)
        $rawCarne = Product::where('business_id', $this->restaurantBusiness->id)
            ->where('sku', 'INS-ANGUS')
            ->first();
        $this->assertNotNull($rawCarne);
        $this->assertSame('raw_material', $rawCarne->product_type);
        $this->assertSame('gram', $rawCarne->base_unit);
        $this->assertEquals(40.000000, $rawCarne->cost_per_unit);
        $this->assertEquals(500.0, $rawCarne->cost_reference_qty);
        $this->assertEquals(10000.0, $rawCarne->stock);

        // Validar movimiento de inventario de insumo
        $movCarne = InventoryMovement::where('business_id', $this->restaurantBusiness->id)
            ->where('product_id', $rawCarne->id)
            ->first();
        $this->assertNotNull($movCarne);
        $this->assertEquals(10000.0, $movCarne->quantity);

        // 3. Validar Insumo Pan (costo base: 2500 / 1 = $2500/und)
        $rawPan = Product::where('business_id', $this->restaurantBusiness->id)
            ->where('sku', 'INS-BRIOCHE')
            ->first();
        $this->assertNotNull($rawPan);
        $this->assertSame('raw_material', $rawPan->product_type);
        $this->assertSame('unit', $rawPan->base_unit);
        $this->assertEquals(2500.000000, $rawPan->cost_per_unit);
        $this->assertEquals(60.0, $rawPan->stock);

        // 4. Validar Costo Teórico de la Receta: 200g * $40 + 1 * $2500 = $8.000 + $2.500 = $10.500
        $this->assertEquals(10500.00, $dish->calculateRecipeCost());

        // 5. Validar Mercancía
        $bev = Product::where('business_id', $this->restaurantBusiness->id)
            ->where('sku', 'BEB-ART')
            ->first();
        $this->assertNotNull($bev);
        $this->assertSame('standard', $bev->product_type);
        $this->assertEquals(36.0, $bev->stock);
        $this->assertEquals(12000.00, $bev->sale_price);
        $this->assertEquals(6000.00, $bev->cost_price);
    }

    /**
     * Test 12: Importación de recetas referenciando productos existentes por SKU, rechazando plato como ingrediente y acumulando duplicados.
     */
    public function test_can_import_recipes_referencing_existing_products_by_sku_and_rejects_dish_as_ingredient(): void
    {
        // 1. Plato existente
        $dish = Product::create([
            'business_id' => $this->restaurantBusiness->id,
            'name' => 'Pizza Napolitana',
            'sku' => 'PLT-PIZZA',
            'product_type' => 'dish',
            'sale_price' => 35000,
            'stock' => 0,
            'is_active' => true,
        ]);

        // 2. Insumo existente
        $cheese = Product::create([
            'business_id' => $this->restaurantBusiness->id,
            'name' => 'Queso Mozzarella',
            'sku' => 'INS-MOZZ',
            'product_type' => 'raw_material',
            'base_unit' => 'gram',
            'cost_per_unit' => 25.0,
            'cost_reference_qty' => 1000,
            'cost_price' => 25000,
            'stock' => 2000,
            'is_active' => true,
        ]);

        // 3. Otro Plato existente (NO puede ser ingrediente)
        $otherDish = Product::create([
            'business_id' => $this->restaurantBusiness->id,
            'name' => 'Salsa Casera Cocida',
            'sku' => 'PLT-SALSA',
            'product_type' => 'dish',
            'sale_price' => 8000,
            'stock' => 0,
            'is_active' => true,
        ]);

        $sheetsData = [
            'Menu_y_Productos' => [
                ['Nombre del Plato *', 'Modalidad *', 'Precio de Venta *'],
                ['Pizza Napolitana', 'Carta', '35000'],
            ],
            'Recetas_Escandallo' => [
                ['Nombre o SKU del Plato *', 'Nombre o SKU del Insumo / Ingrediente *', 'Cantidad Utilizada *'],
                ['PLT-PIZZA', 'INS-MOZZ', '150'], // Válido
                ['PLT-PIZZA', 'PLT-SALSA', '50'], // Inválido: plato como ingrediente
                ['PLT-PIZZA', 'INS-MOZZ', '50'],  // Válido duplicado: debe acumularse a 200g
            ],
        ];

        $file = $this->createMultiSheetExcelFile('receta_validacion.xlsx', $sheetsData);

        $response = $this->actingAs($this->restaurantAdmin)
            ->withSession(['current_business_id' => $this->restaurantBusiness->id])
            ->post(route('products.import'), [
                'file' => $file,
                'update_existing' => '1',
            ]);

        $response->assertRedirect(route('products.index'));
        $result = session('import_result');

        $this->assertSame(1, $result['recipes_count']);
        $this->assertNotEmpty($result['errors']);
        $this->assertStringContainsString('Solo se admiten insumos o mercancías como ingredientes', $result['errors'][0]);

        // Validar que la receta de la pizza se creó únicamente con el queso y con cantidad acumulada = 200
        $dish->refresh();
        $this->assertTrue($dish->hasRecipe());
        $this->assertCount(1, $dish->recipeItems);

        $item = $dish->recipeItems->first();
        $this->assertSame($cheese->id, $item->ingredient_id);
        $this->assertEquals(200.0, $item->quantity);
    }

    /**
     * Test 13: Plantilla antigua de restaurante de 9 columnas sin hoja de recetas sigue importando con éxito (100% retrocompatible).
     */
    public function test_legacy_restaurant_excel_without_recipes_sheet_still_imports_cleanly(): void
    {
        $rows = [
            ['PUNTOSTOCK — PLANTILLA LEGACY 9 COLUMNAS'],
            ['Instrucciones...'],
            [],
            ['Nombre del Plato o Producto *', 'Modalidad *', 'Categoría *', 'Precio de Venta *', 'Precio de Compra / Costo', 'Stock Inicial', 'Stock Mínimo', 'Código / SKU', 'Descripción / Acompañamientos'],
            ['Limonada Natural Fría', 'Carta', 'Bebidas', '$ 6.000', '', '', '', 'BEB-LIM', 'Limonada recién hecha'],
            ['Agua Cristal 600ml', 'Mercancía', 'Bebidas', '$ 3.000', '$ 1.200', '30', '10', 'AGU-01', 'Sin gas botella pet'],
        ];

        $file = $this->createExcelFile('legacy_restaurant.xlsx', $rows);

        $response = $this->actingAs($this->restaurantAdmin)
            ->withSession(['current_business_id' => $this->restaurantBusiness->id])
            ->post(route('products.import'), [
                'file' => $file,
                'update_existing' => '1',
            ]);

        $response->assertRedirect(route('products.index'));
        $result = session('import_result');

        $this->assertSame(2, $result['created_count']);
        $this->assertSame(0, $result['recipes_count']);
        $this->assertEmpty($result['errors']);

        // Limonada es dish
        $dish = Product::where('business_id', $this->restaurantBusiness->id)
            ->where('sku', 'BEB-LIM')
            ->first();
        $this->assertNotNull($dish);
        $this->assertSame('dish', $dish->product_type);
        $this->assertEquals(6000.00, $dish->sale_price);

        // Agua es standard
        $bev = Product::where('business_id', $this->restaurantBusiness->id)
            ->where('sku', 'AGU-01')
            ->first();
        $this->assertNotNull($bev);
        $this->assertSame('standard', $bev->product_type);
        $this->assertEquals(3000.00, $bev->sale_price);
        $this->assertEquals(1200.00, $bev->cost_price);
        $this->assertEquals(30.0, $bev->stock);
    }

    /**
     * Test 14: Encabezados visibles no truncados, sin colisión de SKUs y resolución de fórmulas de escandallo en plantilla.
     */
    public function test_restaurant_template_headers_are_non_empty_wrapped_and_recipe_formulas_resolve_all_sample_rows(): void
    {
        $response = $this->actingAs($this->restaurantAdmin)
            ->withSession(['current_business_id' => $this->restaurantBusiness->id])
            ->get(route('products.template.download'));

        $response->assertOk();
        $tempFile = tempnam(sys_get_temp_dir(), 'test_tpl_') . '.xlsx';
        file_put_contents($tempFile, $response->streamedContent());

        $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($tempFile);
        \PhpOffice\PhpSpreadsheet\Calculation\Calculation::getInstance($spreadsheet)->disableCalculationCache();
        $sheet1 = $spreadsheet->getSheetByName('Menu_y_Productos');
        $sheet2 = $spreadsheet->getSheetByName('Recetas_Escandallo');

        $this->assertNotNull($sheet1);
        $this->assertNotNull($sheet2);

        // Hoja 1: Encabezados visibles y completos (v3: Unidad y Presentación antes de Costo y Stock)
        $this->assertSame('Precio de Venta (COP) *', $sheet1->getCell('D4')->getValue());
        $this->assertSame('Unidad de Medida Base *', $sheet1->getCell('E4')->getValue());
        $this->assertSame('Presentación del Costo', $sheet1->getCell('F4')->getValue());
        $this->assertSame('Precio de Compra / Costo (COP)', $sheet1->getCell('G4')->getValue());
        $this->assertSame('Stock Inicial', $sheet1->getCell('H4')->getValue());
        $this->assertSame('Stock Mínimo', $sheet1->getCell('I4')->getValue());
        $this->assertSame('Código / SKU', $sheet1->getCell('J4')->getValue());
        $this->assertSame('Descripción / Notas', $sheet1->getCell('K4')->getValue());
        $this->assertTrue($sheet1->getStyle('A4:K4')->getAlignment()->getWrapText());
        $this->assertEquals(36.0, $sheet1->getRowDimension(4)->getRowHeight());

        // Columna J (SKU) en filas de ejemplo 5 a 9 debe ser vacía/null para evitar colisión
        for ($r = 5; $r <= 9; $r++) {
            $skuVal = $sheet1->getCell("J{$r}")->getValue();
            $this->assertTrue($skuVal === null || $skuVal === '');
        }

        // Hoja 2: Altura de encabezado y wrapText
        $this->assertEquals(36.0, $sheet2->getRowDimension(4)->getRowHeight());
        $this->assertTrue($sheet2->getStyle('A4:F4')->getAlignment()->getWrapText());

        // Fórmulas INDEX + MATCH dinámicas y su cálculo real
        $this->assertStringContainsString('INDEX', $sheet2->getCell('D5')->getValue());
        $this->assertStringContainsString('MATCH', $sheet2->getCell('D5')->getValue());

        $this->assertSame('Gramos (g)', $sheet2->getCell('D5')->getCalculatedValue());
        $this->assertEquals(4800, (float) $sheet2->getCell('E5')->getCalculatedValue());

        $this->assertSame('Unidad (und)', $sheet2->getCell('D6')->getCalculatedValue());
        $this->assertEquals(2000, (float) $sheet2->getCell('E6')->getCalculatedValue());

        $this->assertSame('Mililitros (ml)', $sheet2->getCell('D7')->getCalculatedValue());
        $this->assertEquals(240, (float) $sheet2->getCell('E7')->getCalculatedValue());

        // Filas vacías (8, 20, 100) deben evaluar a "" y NO a "Verificar Insumo" ni 0
        foreach ([8, 20, 100] as $emptyRow) {
            $this->assertSame('', $sheet2->getCell("D{$emptyRow}")->getCalculatedValue(), "La celda D{$emptyRow} vacía debe evaluar a cadena vacía");
            $this->assertSame('', $sheet2->getCell("E{$emptyRow}")->getCalculatedValue(), "La celda E{$emptyRow} vacía debe evaluar a cadena vacía");
        }

        // Si se asigna un insumo no existente en B8, D8 debe devolver "Verificar Insumo"
        $sheet2->setCellValue('B8', 'Insumo Fantasma Inexistente');
        $this->assertSame('Verificar Insumo', $sheet2->getCell('D8')->getCalculatedValue());

        @unlink($tempFile);
    }

    /**
     * Test 15: Blindaje anti-sobrescritura por SKU cuando el nombre del producto es diferente en el Excel.
     */
    public function test_bulk_import_does_not_overwrite_existing_product_when_sku_collides_with_different_name(): void
    {
        // 1. Producto existente en BD con SKU INS-003
        $existingPapa = Product::create([
            'business_id' => $this->restaurantBusiness->id,
            'name' => 'Papa amarilla',
            'sku' => 'INS-003',
            'product_type' => 'raw_material',
            'base_unit' => 'gram',
            'cost_price' => 2000,
            'cost_reference_qty' => 500,
            'cost_reference_label' => 'Libra (500 g)',
            'cost_per_unit' => 4.0,
            'stock' => 3000,
            'min_stock' => 500,
            'is_active' => true,
        ]);

        // 2. Archivo Excel donde se intenta importar "Pan Brioche Artesanal" usando el mismo SKU "INS-003"
        $sheetsData = [
            'Menu_y_Productos' => [
                ['PUNTOSTOCK — MENÚ Y PRODUCTOS'],
                ['Instrucciones...'],
                [],
                ['Nombre del Plato, Mercancía o Insumo *', 'Modalidad *', 'Categoría', 'Precio de Venta (COP)', 'Precio de Compra / Costo (COP)', 'Stock Inicial', 'Stock Mínimo', 'Código / SKU', 'Descripción / Notas', 'Unidad de Medida Base *', 'Presentación del Costo'],
                ['Pan Brioche Artesanal', 'Insumo / Materia Prima', 'Panadería', '', '2500', '60', '10', 'INS-003', 'Pan artesanal para hamburguesa', 'Unidad (und)', 'Por Unidad (1 und)'],
            ],
        ];

        $file = $this->createMultiSheetExcelFile('colision_sku.xlsx', $sheetsData);

        $response = $this->actingAs($this->restaurantAdmin)
            ->withSession(['current_business_id' => $this->restaurantBusiness->id])
            ->post(route('products.import'), [
                'file' => $file,
                'update_existing' => '1',
            ]);

        $response->assertRedirect(route('products.index'));
        $result = session('import_result');

        // La fila debe ser rechazada/saltada y reportada con mensaje accionable
        $this->assertSame(0, $result['created_count']);
        $this->assertSame(0, $result['updated_count']);
        $this->assertSame(1, $result['skipped_count']);
        $this->assertNotEmpty($result['errors']);

        $errorMsg = $result['errors'][0];
        $this->assertStringContainsString("El código SKU 'INS-003' ya pertenece al producto existente 'Papa amarilla'", $errorMsg);
        $this->assertStringContainsString("Deje la columna SKU vacía para registrar 'Pan Brioche Artesanal'", $errorMsg);

        // Papa amarilla debe quedar 100% INTACTA
        $existingPapa->refresh();
        $this->assertSame('Papa amarilla', $existingPapa->name);
        $this->assertSame('INS-003', $existingPapa->sku);
        $this->assertEquals(4.0, (float) $existingPapa->cost_per_unit);
        $this->assertEquals(3000.0, (float) $existingPapa->stock);
        $this->assertEquals(2000.0, (float) $existingPapa->cost_price);

        // Pan Brioche no fue creado
        $this->assertDatabaseMissing('products', [
            'business_id' => $this->restaurantBusiness->id,
            'name' => 'Pan Brioche Artesanal',
        ]);
    }

    /**
     * Test 16: El contador de advertencias en el banner de productos incluye los errores de recetas.
     */
    public function test_import_result_warning_counter_includes_recipe_errors(): void
    {
        $sheetsData = [
            'Menu_y_Productos' => [
                ['PUNTOSTOCK — MENÚ Y PRODUCTOS'],
                ['Instrucciones...'],
                [],
                ['Nombre del Plato, Mercancía o Insumo *', 'Modalidad *', 'Categoría', 'Precio de Venta (COP)', 'Precio de Compra / Costo (COP)', 'Stock Inicial', 'Stock Mínimo', 'Código / SKU'],
                ['Salchipapa Sencilla', 'Carta', 'Comidas Rápidas', '15000', '', '0', '0', 'PLT-SALCHI'],
            ],
            'Recetas_Escandallo' => [
                ['PUNTOSTOCK — ESCANDALLO'],
                ['Subtítulo...'],
                [],
                ['Nombre o SKU del Plato *', 'Nombre o SKU del Insumo / Ingrediente *', 'Cantidad Utilizada *'],
                ['Salchipapa Sencilla', 'Insumo Inexistente Fantasma', '100'],
            ],
        ];

        $file = $this->createMultiSheetExcelFile('receta_fallida.xlsx', $sheetsData);

        $response = $this->actingAs($this->restaurantAdmin)
            ->withSession(['current_business_id' => $this->restaurantBusiness->id])
            ->post(route('products.import'), [
                'file' => $file,
                'update_existing' => '1',
            ]);

        $response->assertRedirect(route('products.index'));
        $result = session('import_result');

        $this->assertCount(1, $result['errors']);
        $this->assertSame(0, $result['recipes_count']);
        $this->assertSame(0, $result['skipped_count']);

        // Al consultar la vista index con la sesión flash, debe mostrar "Ver detalles y advertencias (1)" y el badge "0 recetas vinculadas"
        $indexResponse = $this->actingAs($this->restaurantAdmin)
            ->withSession([
                'current_business_id' => $this->restaurantBusiness->id,
                'import_result' => $result,
            ])
            ->get(route('products.index'));

        $indexResponse->assertOk();
        $indexResponse->assertSee('Ver detalles y advertencias (1)', false);
        $indexResponse->assertSee('0 recetas vinculadas', false);
    }

    /**
     * Test 17: Importación masiva con creación de insumos sin SKU y vinculación de recetas en el mismo archivo.
     */
    public function test_bulk_import_creates_new_raw_materials_without_sku_and_links_recipes_in_same_file(): void
    {
        $sheetsData = [
            'Menu_y_Productos' => [
                ['PUNTOSTOCK — MENÚ Y PRODUCTOS'],
                ['Instrucciones...'],
                [],
                ['Nombre del Plato, Mercancía o Insumo *', 'Modalidad *', 'Categoría', 'Precio de Venta (COP)', 'Precio de Compra / Costo (COP)', 'Stock Inicial', 'Stock Mínimo', 'Código / SKU', 'Descripción / Notas', 'Unidad de Medida Base *', 'Presentación del Costo'],
                ['Hamburguesa BBQ Doble', 'Carta', 'Hamburguesas', '32000', '', '0', '0', '', 'Hamburguesa bbq artesanal', '', ''],
                ['Carne Molida Especial', 'Insumo / Materia Prima', 'Carnes', '', '16000', '4000', '1000', '', 'Carne para hamburguesas', 'Gramos (g)', 'Por Libra (500g)'],
                ['Pan Brioche Especial', 'Insumo / Materia Prima', 'Panadería', '', '2200', '50', '10', '', 'Pan brioche fresco', 'Unidad (und)', 'Por Unidad (1 und)'],
            ],
            'Recetas_Escandallo' => [
                ['PUNTOSTOCK — ESCANDALLO'],
                ['Subtítulo...'],
                [],
                ['Nombre o SKU del Plato *', 'Nombre o SKU del Insumo / Ingrediente *', 'Cantidad Utilizada *', 'Unidad', 'Costo Estimado', 'Notas'],
                ['Hamburguesa BBQ Doble', 'Carne Molida Especial', '200', 'g', '6400', 'Doble porción de carne'],
                ['Hamburguesa BBQ Doble', 'Pan Brioche Especial', '1', 'und', '2200', 'Pan artesanal'],
            ],
        ];

        $file = $this->createMultiSheetExcelFile('insumos_sin_sku_con_recetas.xlsx', $sheetsData);

        $response = $this->actingAs($this->restaurantAdmin)
            ->withSession(['current_business_id' => $this->restaurantBusiness->id])
            ->post(route('products.import'), [
                'file' => $file,
                'update_existing' => '1',
            ]);

        $response->assertRedirect(route('products.index'));
        $result = session('import_result');

        $this->assertEmpty($result['errors']);
        $this->assertSame(3, $result['created_count']);
        $this->assertSame(1, $result['dishes_count']);
        $this->assertSame(2, $result['raw_materials_count']);
        $this->assertSame(1, $result['recipes_count']);

        // Verificar que los insumos y el plato se crearon con SKU autogenerado
        $dish = Product::where('business_id', $this->restaurantBusiness->id)
            ->where('name', 'Hamburguesa BBQ Doble')
            ->first();
        $this->assertNotNull($dish);
        $this->assertNotEmpty($dish->sku);
        $this->assertStringStartsWith('MNU-', $dish->sku);

        $carne = Product::where('business_id', $this->restaurantBusiness->id)
            ->where('name', 'Carne Molida Especial')
            ->first();
        $this->assertNotNull($carne);
        $this->assertNotEmpty($carne->sku);
        $this->assertStringStartsWith('INS-', $carne->sku);
        $this->assertEquals(32.0, (float) $carne->cost_per_unit);

        $pan = Product::where('business_id', $this->restaurantBusiness->id)
            ->where('name', 'Pan Brioche Especial')
            ->first();
        $this->assertNotNull($pan);
        $this->assertNotEmpty($pan->sku);
        $this->assertStringStartsWith('INS-', $pan->sku);
        $this->assertEquals(2200.0, (float) $pan->cost_per_unit);

        // Verificar la receta
        $this->assertTrue($dish->hasRecipe());
        $this->assertCount(2, $dish->recipeItems);

        $carneItem = $dish->recipeItems->where('ingredient_id', $carne->id)->first();
        $this->assertNotNull($carneItem);
        $this->assertEquals(200.0, (float) $carneItem->quantity);

        $panItem = $dish->recipeItems->where('ingredient_id', $pan->id)->first();
        $this->assertNotNull($panItem);
        $this->assertEquals(1.0, (float) $panItem->quantity);
    }

    /**
     * Test 18: Procesamiento correcto del formato v3 y retrocompatibilidad con v2 y v1 (legado 9 columnas).
     */
    public function test_bulk_import_processes_v3_template_and_preserves_compatibility_with_v2_and_v1(): void
    {
        // 1. Archivo en formato v3 (Unidad en Col E, Presentación en Col F, Costo en Col G, Stock en Col H, Mín en Col I, SKU en Col J)
        $sheetsDataV3 = [
            'Menu_y_Productos' => [
                ['PUNTOSTOCK — MENÚ Y PRODUCTOS'],
                ['Instrucciones...'],
                [],
                ['Nombre del Plato, Mercancía o Insumo *', 'Modalidad *', 'Categoría', 'Precio de Venta (COP) *', 'Unidad de Medida Base *', 'Presentación del Costo', 'Precio de Compra / Costo (COP)', 'Stock Inicial', 'Stock Mínimo', 'Código / SKU', 'Descripción / Notas'],
                ['Perro Caliente Especial V3', 'Carta', 'Comidas Rápidas', '18000', '', '', '', '0', '0', '', 'Perro caliente v3'],
                ['Salchicha Americana V3', 'Insumo / Materia Prima', 'Embutidos', '', 'Unidad (und)', 'Por Unidad (1 und)', '1500', '100', '20', '', 'Salchicha v3'],
            ],
            'Recetas_Escandallo' => [
                ['PUNTOSTOCK — ESCANDALLO'],
                ['Subtítulo...'],
                [],
                ['Nombre o SKU del Plato *', 'Nombre o SKU del Insumo / Ingrediente *', 'Cantidad Utilizada *', 'Unidad', 'Costo Estimado', 'Notas'],
                ['Perro Caliente Especial V3', 'Salchicha Americana V3', '1', 'und', '1500', '1 salchicha'],
            ],
        ];

        $fileV3 = $this->createMultiSheetExcelFile('plantilla_v3.xlsx', $sheetsDataV3);

        $responseV3 = $this->actingAs($this->restaurantAdmin)
            ->withSession(['current_business_id' => $this->restaurantBusiness->id])
            ->post(route('products.import'), [
                'file' => $fileV3,
                'update_existing' => '1',
            ]);

        $responseV3->assertRedirect(route('products.index'));
        $resultV3 = session('import_result');
        $this->assertEmpty($resultV3['errors']);
        $this->assertSame(2, $resultV3['created_count']);
        $this->assertSame(1, $resultV3['recipes_count']);

        $salchicha = Product::where('business_id', $this->restaurantBusiness->id)
            ->where('name', 'Salchicha Americana V3')
            ->first();
        $this->assertNotNull($salchicha);
        $this->assertSame('raw_material', $salchicha->product_type);
        $this->assertSame('unit', $salchicha->base_unit);
        $this->assertEquals(1500.0, (float) $salchicha->cost_per_unit);
        $this->assertEquals(100.0, (float) $salchicha->stock);

        // 2. Archivo en formato v1 (legado 9 columnas retail/estándar)
        $sheetsDataV1 = [
            'Productos' => [
                ['Nombre del Producto *', 'Categoría', 'Precio de Venta (COP) *', 'Precio de Compra / Costo (COP)', 'Stock Inicial', 'Stock Mínimo', 'Código / SKU', 'Descripción', 'Estado'],
                ['Gaseosa 350ml V1', 'Bebidas', '3500', '1800', '50', '10', 'GAS-V1-01', 'Bebida fría', 'Activo'],
            ],
        ];

        $fileV1 = $this->createMultiSheetExcelFile('plantilla_v1.xlsx', $sheetsDataV1);

        $responseV1 = $this->actingAs($this->restaurantAdmin)
            ->withSession(['current_business_id' => $this->restaurantBusiness->id])
            ->post(route('products.import'), [
                'file' => $fileV1,
                'update_existing' => '1',
            ]);

        $responseV1->assertRedirect(route('products.index'));
        $resultV1 = session('import_result');
        $this->assertEmpty($resultV1['errors']);
        $this->assertSame(1, $resultV1['created_count']);

        $gaseosa = Product::where('business_id', $this->restaurantBusiness->id)
            ->where('name', 'Gaseosa 350ml V1')
            ->first();
        $this->assertNotNull($gaseosa);
        $this->assertSame('standard', $gaseosa->product_type);
        $this->assertSame('unit', $gaseosa->base_unit);
        $this->assertEquals(3500.0, (float) $gaseosa->sale_price);
        $this->assertEquals(1800.0, (float) $gaseosa->cost_price);
        $this->assertEquals(50.0, (float) $gaseosa->stock);
    }

    /**
     * Test 19: Plantilla Retail incluye columna G (Tarifa IVA %) y el importador mantiene retrocompatibilidad con 8 columnas.
     */
    public function test_retail_excel_template_includes_vat_column_and_importer_remains_compatible_with_legacy_8_column_file(): void
    {
        // 1. Verificar descarga de plantilla Retail real (Columna G4 = Tarifa IVA (%))
        $downloadResponse = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('products.template.download'));

        $downloadResponse->assertOk();
        $templatePath = public_path('templates/Plantilla_Comercio_Retail_PuntoStock.xlsx');
        $this->assertFileExists($templatePath);

        $readerSpreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($templatePath);
        $catalogSheet = $readerSpreadsheet->getSheetByName('Inventario_Retail');
        $this->assertNotNull($catalogSheet);
        $this->assertSame('Tarifa IVA (%)', trim((string) $catalogSheet->getCell('H4')->getValue()));
        $this->assertSame(\PhpOffice\PhpSpreadsheet\Cell\DataValidation::TYPE_LIST, $catalogSheet->getDataValidation('H5')->getType());

        // 2. Importar archivo Retail nuevo de 9 columnas (con Tarifa IVA %)
        $sheetsDataVat = [
            'Productos' => [
                ['PUNTOSTOCK — RETAIL'],
                ['Instrucciones'],
                [],
                ['Nombre del Producto *', 'Categoría', 'Precio de Venta (COP) *', 'Precio de Compra / Costo (COP)', 'Stock Inicial', 'Stock Mínimo', 'Código / SKU', 'Descripción', 'Tarifa IVA (%)'],
                ['Camisa Polo', 'Ropa', '80000', '40000', '15', '3', 'POLO-01', 'Algodón', '19'],
                ['Avena En Hojuelas', 'Alimentos', '12000', '7000', '20', '5', 'AVE-01', 'Canasta', '5%'],
                ['Libro Técnico', 'Librería', '55000', '30000', '10', '2', 'LIB-01', 'Exento', 'Exento (0%)'],
                ['Gorra Genérica', 'Accesorios', '25000', '10000', '8', '2', 'GOR-01', 'Sin tarifa', ''],
            ],
        ];

        $fileVat = $this->createMultiSheetExcelFile('plantilla_retail_iva.xlsx', $sheetsDataVat);

        $responseVat = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('products.import'), [
                'file' => $fileVat,
                'update_existing' => '1',
            ]);

        $responseVat->assertRedirect(route('products.index'));
        $resultVat = session('import_result');
        $this->assertEmpty($resultVat['errors']);
        $this->assertSame(4, $resultVat['created_count']);

        $polo = Product::where('business_id', $this->retailBusiness->id)->where('sku', 'POLO-01')->firstOrFail();
        $avena = Product::where('business_id', $this->retailBusiness->id)->where('sku', 'AVE-01')->firstOrFail();
        $libro = Product::where('business_id', $this->retailBusiness->id)->where('sku', 'LIB-01')->firstOrFail();
        $gorra = Product::where('business_id', $this->retailBusiness->id)->where('sku', 'GOR-01')->firstOrFail();

        $this->assertEquals(19.0, (float) $polo->tax_rate);
        $this->assertEquals(5.0, (float) $avena->tax_rate);
        $this->assertNotNull($libro->tax_rate);
        $this->assertSame(0.0, (float) $libro->tax_rate);
        $this->assertNull($gorra->tax_rate);

        // 3. Archivo Retail legado de 8 columnas (sin columna I) mantiene compatibilidad y preserva tax_rate existente
        $sheetsDataLegacy = [
            'Productos' => [
                ['PUNTOSTOCK — RETAIL LEGADO'],
                ['Instrucciones'],
                [],
                ['Nombre del Producto *', 'Categoría', 'Precio de Venta (COP) *', 'Precio de Compra / Costo (COP)', 'Stock Inicial', 'Stock Mínimo', 'Código / SKU', 'Descripción'],
                ['Camisa Polo', 'Ropa', '85000', '42000', '20', '3', 'POLO-01', 'Algodón Pima'],
                ['Termo Deportivo', 'Accesorios', '32000', '16000', '12', '2', 'TER-01', 'Acero'],
            ],
        ];

        $fileLegacy = $this->createMultiSheetExcelFile('plantilla_retail_legado_8col.xlsx', $sheetsDataLegacy);

        $responseLegacy = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('products.import'), [
                'file' => $fileLegacy,
                'update_existing' => '1',
            ]);

        $responseLegacy->assertRedirect(route('products.index'));
        $resultLegacy = session('import_result');
        $this->assertEmpty($resultLegacy['errors']);
        $this->assertSame(1, $resultLegacy['created_count']);
        $this->assertSame(1, $resultLegacy['updated_count']);

        $polo->refresh();
        $termo = Product::where('business_id', $this->retailBusiness->id)->where('sku', 'TER-01')->firstOrFail();

        $this->assertSame('Algodón Pima', $polo->description);
        $this->assertEquals(85000.0, (float) $polo->sale_price);
        $this->assertEquals(19.0, (float) $polo->tax_rate);
        $this->assertNull($termo->tax_rate);
    }

    public function test_retail_template_download_uses_reordered_commercial_columns_a_through_k(): void
    {
        $response = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('products.template.download', ['type' => 'retail']));

        $response->assertOk();
        $this->assertStringContainsString('Plantilla_Comercio_Retail_PuntoStock.xlsx', $response->headers->get('content-disposition') ?? '');
        $cacheControl = strtolower($response->headers->get('cache-control') ?? '');
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('no-cache', $cacheControl);
        $this->assertSame('no-cache', strtolower($response->headers->get('pragma') ?? ''));

        $indexResp = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('products.index'));
        $indexResp->assertOk()
            ->assertSee('products/template/download?type=retail&amp;v=', false);

        $tempFile = tempnam(sys_get_temp_dir(), 'test_dl_retail_') . '.xlsx';
        file_put_contents($tempFile, $response->getFile()->getContent());

        $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($tempFile);
        $sheet1 = $spreadsheet->getSheetByName('Inventario_Retail');
        $this->assertNotNull($sheet1);

        $expectedHeaders = [
            'A4' => 'Nombre del Producto *',
            'B4' => 'Categoría *',
            'C4' => 'Talla / Variante',
            'D4' => 'Precio de Compra / Costo',
            'E4' => 'Precio de Venta (Al Detal) *',
            'F4' => 'Precio al por Mayor',
            'G4' => 'Cant. Mínima Mayorista',
            'H4' => 'Tarifa IVA (%)',
            'I4' => 'Stock Inicial *',
            'J4' => 'Stock Mínimo',
            'K4' => 'Código / SKU',
            'L4' => 'Descripción / Notas',
        ];
        foreach ($expectedHeaders as $cell => $label) {
            $this->assertSame($label, $sheet1->getCell($cell)->getValue());
        }

        // Validación IVA en H5 (no en I5) y formato texto '@' para Talla/Variante (C5:C1000) y SKU (K5:K1000)
        $this->assertSame(\PhpOffice\PhpSpreadsheet\Cell\DataValidation::TYPE_LIST, $sheet1->getDataValidation('H5')->getType());
        $this->assertSame(\PhpOffice\PhpSpreadsheet\Cell\DataValidation::TYPE_NONE, $sheet1->getDataValidation('I5')->getType());
        $this->assertSame(\PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_TEXT, $sheet1->getStyle('C5')->getNumberFormat()->getFormatCode());
        $this->assertSame(\PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_TEXT, $sheet1->getStyle('C500')->getNumberFormat()->getFormatCode());
        $this->assertSame(\PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_TEXT, $sheet1->getStyle('C1000')->getNumberFormat()->getFormatCode());
        $this->assertSame(\PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_TEXT, $sheet1->getStyle('K5')->getNumberFormat()->getFormatCode());
        $this->assertSame(\PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_TEXT, $sheet1->getStyle('K1000')->getNumberFormat()->getFormatCode());

        // Filas ejemplo coherentes: fila 5 simple + fila 6 ropa compacta + fila 7 calzado numérico compacto
        $this->assertStringContainsString('Talla:Cantidad', (string) $sheet1->getCell('A2')->getValue());
        $this->assertNull($sheet1->getCell('C5')->getValue());
        $this->assertSame(85000, $sheet1->getCell('D5')->getValue());
        $this->assertSame(130000, $sheet1->getCell('E5')->getValue());
        $this->assertSame(115000, $sheet1->getCell('F5')->getValue());
        $this->assertSame(6, $sheet1->getCell('G5')->getValue());
        $this->assertSame('19% (General)', $sheet1->getCell('H5')->getValue());
        $this->assertSame(15, $sheet1->getCell('I5')->getValue());
        $this->assertSame(3, $sheet1->getCell('J5')->getValue());
        $this->assertSame('SUP-001', $sheet1->getCell('K5')->getValue());

        $this->assertSame('Camisa Oxford Manga Larga', $sheet1->getCell('A6')->getValue());
        $this->assertSame('M:10, L:8, XL:5', $sheet1->getCell('C6')->getValue());
        $this->assertNull($sheet1->getCell('I6')->getValue());
        $this->assertSame(3, $sheet1->getCell('J6')->getValue());
        $this->assertSame('CAM-OXF-001', $sheet1->getCell('K6')->getValue());

        $this->assertSame('Tenis Urbanos Classic', $sheet1->getCell('A7')->getValue());
        $this->assertSame('38:10, 39:15, 40:12, 41:8', $sheet1->getCell('C7')->getValue());
        $this->assertNull($sheet1->getCell('I7')->getValue());
        $this->assertSame(2, $sheet1->getCell('J7')->getValue());
        $this->assertSame('TEN-URB-001', $sheet1->getCell('K7')->getValue());

        $this->assertNull($sheet1->getCell('A8')->getValue());

        $instructionsSheet = $spreadsheet->getSheetByName('Instrucciones_Retail');
        $this->assertNotNull($instructionsSheet);
        $this->assertStringContainsString('Talla:Cantidad', (string) $instructionsSheet->getCell('A4')->getValue());
        $this->assertStringContainsString('39:20', (string) $instructionsSheet->getCell('A4')->getValue());
        $this->assertStringContainsString('DIAN', (string) $instructionsSheet->getCell('A5')->getValue());
        $this->assertStringContainsString('producto padre', (string) $instructionsSheet->getCell('A6')->getValue());
    }

    public function test_retail_import_summary_banner_never_shows_recipe_badge_even_with_row_warnings(): void
    {
        $sheetsData = [
            'Inventario_Retail' => [
                ['PUNTOSTOCK — RETAIL'],
                ['Instrucciones'],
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
                ['Camisa Oxford Retail', 'Ropa', 35000, 75000, 65000, 4, '19%', 10, 2, 'OXF-001', 'Correcto'],
                ['Fila Incompleta Retail', 'Ropa', 10000, '', '', '', '19%', 5, 1, 'ERR-001', 'Sin PVP'],
            ],
        ];

        $file = $this->createMultiSheetExcelFile('retail_con_advertencia.xlsx', $sheetsData);

        $response = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('products.import'), [
                'file' => $file,
                'update_existing' => '1',
            ]);

        $response->assertRedirect(route('products.index'));
        $result = session('import_result');
        $this->assertSame(1, $result['created_count']);
        $this->assertSame(1, $result['skipped_count']);
        $this->assertArrayHasKey('recipes_count', $result);

        $indexResponse = $this->actingAs($this->retailAdmin)
            ->withSession([
                'current_business_id' => $this->retailBusiness->id,
                'import_result' => $result,
            ])
            ->get(route('products.index'));

        $indexResponse->assertOk()
            ->assertSee('Importación de Catálogo Finalizada')
            ->assertSee('Ver detalles y advertencias (1)', false)
            ->assertDontSee('recetas vinculadas')
            ->assertDontSee('receta(s) vinculada(s)')
            ->assertDontSee('plato(s)')
            ->assertDontSee('insumo(s)');
    }

    public function test_retail_bulk_import_groups_multi_row_variants_and_preserves_11_column_compatibility(): void
    {
        // 1. Archivo A..L con producto simple + producto multi-talla (S, M, L)
        $sheetsData = [
            'Inventario_Retail' => [
                ['PUNTOSTOCK — RETAIL VARIANTES'],
                ['Instrucciones'],
                [],
                [
                    'Nombre del Producto *',
                    'Categoría *',
                    'Talla / Variante',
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
                ['Gorra Clásica', 'Accesorios', '', 15000, 35000, 28000, 4, '19%', 20, 3, 'GOR-CLS', 'Talla única'],
                ['Tenis Urbano Pro', 'Calzado', '38', 90000, 180000, 155000, 3, '19%', 5, 1, 'TEN-38', 'Suela blanca'],
                ['Tenis Urbano Pro', 'Calzado', '39', 90000, 180000, 155000, 3, '19%', 8, 2, 'TEN-39', 'Suela blanca'],
                ['Tenis Urbano Pro', 'Calzado', '40', 90000, 180000, 155000, 3, '19%', 4, 2, '', 'Suela blanca'],
            ],
        ];

        $file = $this->createMultiSheetExcelFile('retail_variantes_12col.xlsx', $sheetsData);

        $response = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('products.import'), [
                'file' => $file,
                'update_existing' => '1',
            ]);

        $response->assertRedirect(route('products.index'));
        $result = session('import_result');
        $this->assertEmpty($result['errors']);
        $this->assertSame(2, $result['created_count']);
        $this->assertSame(0, $result['updated_count']);
        $this->assertSame(3, $result['variants_created_count']);
        $this->assertSame(0, $result['variants_updated_count']);
        $this->assertSame(2, Product::where('business_id', $this->retailBusiness->id)->count());

        $bannerResp = $this->actingAs($this->retailAdmin)
            ->withSession([
                'current_business_id' => $this->retailBusiness->id,
                'import_result' => $result,
            ])
            ->get(route('products.index'));
        $bannerResp->assertOk()
            ->assertSee('Se registraron <strong>2</strong> productos nuevos y <strong>3</strong> tallas/variantes · <strong>0</strong> actualizados.', false)
            ->assertDontSee('4 productos')
            ->assertDontSee('recetas vinculadas');

        $gorra = Product::where('business_id', $this->retailBusiness->id)->where('name', 'Gorra Clásica')->firstOrFail();
        $this->assertFalse((bool) $gorra->has_variants);
        $this->assertEquals(20.0, (float) $gorra->stock);

        $tenis = Product::where('business_id', $this->retailBusiness->id)->where('name', 'Tenis Urbano Pro')->firstOrFail();
        $this->assertTrue((bool) $tenis->has_variants);
        $this->assertSame('TEN-38', $tenis->sku);
        $this->assertEquals(17.0, (float) $tenis->stock); // 5 + 8 + 4
        $this->assertEquals(155000.0, (float) $tenis->wholesale_price);

        $variants = $tenis->variants()->orderBy('sort_order')->get();
        $this->assertCount(3, $variants);
        $this->assertSame('TEN-38', $variants[0]->sku);
        $this->assertSame('TEN-39', $variants[1]->sku);
        $this->assertSame('TEN-38', $variants[2]->sku);

        // 1b. Re-importación agregando 1 talla nueva (41) al producto padre existente (sin actualizar las demás filas)
        $appendSizeSheets = [
            'Inventario_Retail' => [
                ['PUNTOSTOCK — RETAIL AGREGAR TALLA'],
                ['Instrucciones'],
                [],
                [
                    'Nombre del Producto *',
                    'Categoría *',
                    'Talla / Variante',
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
                ['Tenis Urbano Pro', 'Calzado', '41', 90000, 180000, 155000, 3, '19%', 6, 2, 'TEN-41', 'Suela blanca'],
            ],
        ];
        $appendFile = $this->createMultiSheetExcelFile('retail_agregar_talla.xlsx', $appendSizeSheets);
        $appendResp = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('products.import'), [
                'file' => $appendFile,
                'update_existing' => '1',
            ]);
        $appendResp->assertRedirect(route('products.index'));
        $appendResult = session('import_result');
        $this->assertEmpty($appendResult['errors']);
        $this->assertSame(0, $appendResult['created_count']);
        $this->assertSame(1, $appendResult['updated_count']);
        $this->assertSame(1, $appendResult['variants_created_count']);
        $this->assertSame(0, $appendResult['variants_updated_count']);

        $tenis->refresh();
        $this->assertEquals(23.0, (float) $tenis->stock); // 17 + 6
        $this->assertCount(4, $tenis->variants()->get());

        $appendBannerResp = $this->actingAs($this->retailAdmin)
            ->withSession([
                'current_business_id' => $this->retailBusiness->id,
                'import_result' => $appendResult,
            ])
            ->get(route('products.index'));
        $appendBannerResp->assertOk()
            ->assertSee('Nuevos: <strong>1</strong> talla/variante · Actualizados: <strong>1</strong> producto.', false)
            ->assertDontSee('recetas vinculadas');

        // 2. Retrocompatibilidad 11 columnas (sin columna Talla / Variante)
        $legacy11Sheets = [
            'Inventario_Retail' => [
                ['PUNTOSTOCK — RETAIL LEGADO 11 COL'],
                ['Instrucciones'],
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
                ['Morral Impermeable', 'Morrales', 45000, 95000, 80000, 3, '19%', 12, 2, 'MOR-11C', 'Legado 11 cols'],
            ],
        ];

        $file11 = $this->createMultiSheetExcelFile('retail_legado_11col.xlsx', $legacy11Sheets);
        $resp11 = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('products.import'), [
                'file' => $file11,
                'update_existing' => '1',
            ]);

        $resp11->assertRedirect(route('products.index'));
        $res11 = session('import_result');
        $this->assertEmpty($res11['errors']);
        $this->assertSame(1, $res11['created_count']);

        $morral = Product::where('business_id', $this->retailBusiness->id)->where('sku', 'MOR-11C')->firstOrFail();
        $this->assertFalse((bool) $morral->has_variants);
        $this->assertEquals(80000.0, (float) $morral->wholesale_price);
        $this->assertEquals(12.0, (float) $morral->stock);
    }

    public function test_excel_import_with_same_sku_across_multiple_sizes_succeeds_without_500_and_assigns_sku_to_parent_and_all_variants(): void
    {
        $sheetsData = [
            'Inventario_Retail' => [
                ['PUNTOSTOCK — REFERENCIAS DIAN CON SKU COMPARTIDO'],
                ['Instrucciones'],
                [],
                [
                    'Nombre del Producto *',
                    'Categoría *',
                    'Talla / Variante',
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
                ['Suplemento Zinc', 'Salud', '', 20000, 45000, 38000, 3, '0%', 10, 2, 'SUP-001', 'Frasco x60'],
                ['Buzo Algodón Básico', 'Buzos', 'S', 35000, 75000, '', '', '19%', 4, 1, '', 'SKU automático'],
                ['Buzo Algodón Básico', 'Buzos', 'M', 35000, 75000, '', '', '19%', 6, 1, '', 'SKU automático'],
                ['Buzo Algodón Básico', 'Buzos', 'L', 35000, 75000, '', '', '19%', 5, 1, '', 'SKU automático'],
                ['Buzo Algodón Básico', 'Buzos', 'XL', 35000, 75000, '', '', '19%', 2, 1, '', 'SKU automático'],
                ['Camiseta Oversize', 'Camisetas', 'S', 25000, 60000, 50000, 6, '19%', 10, 2, 'CAM-O001', 'Referencia DIAN'],
                ['Camiseta Oversize', 'Camisetas', 'M', 25000, 60000, 50000, 6, '19%', 12, 2, 'CAM-O001', 'Referencia DIAN'],
                ['Camiseta Oversize', 'Camisetas', 'L', 25000, 60000, 50000, 6, '19%', 8, 2, 'CAM-O001', 'Referencia DIAN'],
                ['Camiseta Oversize', 'Camisetas', 'XXL', 25000, 60000, 50000, 6, '19%', 5, 2, 'CAM-O001', 'Referencia DIAN'],
            ],
        ];

        $file = $this->createMultiSheetExcelFile('retail_dian_sku_compartido.xlsx', $sheetsData);

        $response = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('products.import'), [
                'file' => $file,
                'update_existing' => '1',
            ]);

        $response->assertRedirect(route('products.index'));
        $result = session('import_result');
        $this->assertNotNull($result);
        $this->assertEmpty($result['errors']);
        $this->assertSame(3, $result['created_count']);
        $this->assertSame(0, $result['updated_count']);
        $this->assertSame(8, $result['variants_created_count']);
        $this->assertSame(0, $result['variants_updated_count']);

        $oversize = Product::where('business_id', $this->retailBusiness->id)
            ->where('name', 'Camiseta Oversize')
            ->firstOrFail();
        $this->assertSame('CAM-O001', $oversize->sku);
        $this->assertTrue((bool) $oversize->has_variants);
        $this->assertEquals(35.0, (float) $oversize->stock);

        $oversizeVariants = $oversize->variants()->orderBy('sort_order')->get();
        $this->assertCount(4, $oversizeVariants);
        $this->assertSame(['S', 'M', 'L', 'XXL'], $oversizeVariants->pluck('size_label')->all());
        foreach ($oversizeVariants as $variant) {
            $this->assertSame('CAM-O001', $variant->sku);
        }

        $buzo = Product::where('business_id', $this->retailBusiness->id)
            ->where('name', 'Buzo Algodón Básico')
            ->firstOrFail();
        $this->assertNotEmpty($buzo->sku);
        $this->assertStringStartsWith('ART-', $buzo->sku);
        $this->assertEquals(17.0, (float) $buzo->stock);

        $buzoVariants = $buzo->variants()->orderBy('sort_order')->get();
        $this->assertCount(4, $buzoVariants);
        foreach ($buzoVariants as $variant) {
            $this->assertSame($buzo->sku, $variant->sku);
        }

        // Re-importar el mismo archivo actualiza sin colisionar contra su propio SKU ni lanzar 500
        $reimportResp = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('products.import'), [
                'file' => $this->createMultiSheetExcelFile('retail_dian_reimport.xlsx', $sheetsData),
                'update_existing' => '1',
            ]);

        $reimportResp->assertRedirect(route('products.index'));
        $reimportResult = session('import_result');
        $this->assertEmpty($reimportResult['errors']);
        $this->assertSame(0, $reimportResult['created_count']);
        $this->assertSame(3, $reimportResult['updated_count']);
        $this->assertSame(0, $reimportResult['variants_created_count']);
        $this->assertSame(8, $reimportResult['variants_updated_count']);
    }

    public function test_excel_import_rejects_duplicate_sku_belonging_to_a_different_product_gracefully_without_500(): void
    {
        $oversize = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Camiseta Oversize',
            'product_type' => 'standard',
            'sku' => 'CAM-O001',
            'cost_price' => 25000,
            'sale_price' => 60000,
            'stock' => 10,
            'min_stock' => 0,
            'has_variants' => true,
            'is_active' => true,
        ]);

        ProductVariant::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'product_id' => $oversize->id,
            'size_label' => 'S',
            'sku' => 'CAM-O001',
            'stock' => 10,
            'min_stock' => 2,
            'sort_order' => 0,
            'is_active' => true,
        ]);

        $sheetsData = [
            'Inventario_Retail' => [
                ['PUNTOSTOCK — COLISIÓN ENTRE PRODUCTOS DISTINTOS'],
                ['Instrucciones'],
                [],
                [
                    'Nombre del Producto *',
                    'Categoría *',
                    'Talla / Variante',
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
                ['Pantalón Cargo', 'Pantalones', '32', 45000, 95000, '', '', '19%', 8, 2, 'CAM-O001', 'SKU ajeno repetido'],
                ['Cinturón Cuero', 'Accesorios', '', 18000, 42000, '', '', '19%', 15, 2, 'CIN-001', 'Válido'],
            ],
        ];

        $file = $this->createMultiSheetExcelFile('retail_colision_otro_producto.xlsx', $sheetsData);

        $response = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('products.import'), [
                'file' => $file,
                'update_existing' => '1',
            ]);

        $response->assertRedirect(route('products.index'));
        $result = session('import_result');
        $this->assertNotEmpty($result['errors']);
        $this->assertStringContainsString('CAM-O001', $result['errors'][0]);
        $this->assertStringContainsString('Camiseta Oversize', $result['errors'][0]);
        $this->assertSame(1, $result['skipped_count']);
        $this->assertSame(1, $result['created_count']);

        $this->assertDatabaseMissing('products', [
            'business_id' => $this->retailBusiness->id,
            'name' => 'Pantalón Cargo',
        ]);
        $this->assertDatabaseHas('products', [
            'business_id' => $this->retailBusiness->id,
            'name' => 'Cinturón Cuero',
            'sku' => 'CIN-001',
        ]);
        $this->assertSame('CAM-O001', $oversize->fresh()->sku);
    }

    public function test_retail_excel_import_supports_compact_multi_size_syntax_ignoring_initial_stock_and_sharing_sku(): void
    {
        $sheetsData = [
            'Inventario_Retail' => [
                ['PUNTOSTOCK — CARGA COMPACTA RETAIL'],
                ['Instrucciones'],
                [],
                [
                    'Nombre del Producto *',
                    'Categoría *',
                    'Talla / Variante',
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
                // Modo 2 con comas + Stock Inicial distractor (999) que DEBE ignorarse + SKU compartido
                ['Camisa Polo Piqué', 'Camisas', 'S:20, M:20, L:30', 30000, 75000, 62000, 6, '19% (General)', 999, 3, 'POLO-001', 'Algodón peinado'],
                // Modo 2 con punto y coma + Stock Inicial vacío + SKU vacío autogenerado compartido
                ['Jean Slim Fit', 'Pantalones', '28:5; 30:10; 32:12', 45000, 110000, '', '', '19%', '', 2, '', 'Denim stretch'],
                // Modo 1 producto simple clásico en el mismo archivo
                ['Correa Cuero Hebilla', 'Accesorios', '', 20000, 50000, '', '', '19%', 15, 2, 'COR-001', 'Sin tallas'],
            ],
        ];

        $file = $this->createMultiSheetExcelFile('retail_compacto.xlsx', $sheetsData);

        $response = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('products.import'), [
                'file' => $file,
                'update_existing' => '0',
            ]);

        $response->assertRedirect(route('products.index'));
        $result = session('import_result');
        $this->assertSame([], $result['errors']);
        $this->assertSame(3, $result['created_count']);
        $this->assertSame(6, $result['variants_created_count']);
        $this->assertSame(0, $result['skipped_count']);

        $polo = Product::withoutGlobalScopes()
            ->where('business_id', $this->retailBusiness->id)
            ->where('name', 'Camisa Polo Piqué')
            ->firstOrFail();
        $this->assertTrue((bool) $polo->has_variants);
        $this->assertSame('POLO-001', $polo->sku);
        $this->assertSame(70.0, (float) $polo->stock);
        $this->assertSame(70.0, (float) $polo->initial_stock);
        $this->assertSame(62000.0, (float) $polo->wholesale_price);
        $this->assertSame(6.0, (float) $polo->wholesale_min_qty);

        $poloVariants = $polo->variants()->orderBy('sort_order')->get();
        $this->assertCount(3, $poloVariants);
        $this->assertSame(['S' => 20.0, 'M' => 20.0, 'L' => 30.0], $poloVariants->pluck('stock', 'size_label')->map(fn ($v) => (float) $v)->all());
        $this->assertSame(['POLO-001', 'POLO-001', 'POLO-001'], $poloVariants->pluck('sku')->all());
        $this->assertSame([3.0, 3.0, 3.0], $poloVariants->pluck('min_stock')->map(fn ($v) => (float) $v)->all());

        $this->assertSame(
            3,
            InventoryMovement::withoutGlobalScopes()
                ->where('product_id', $polo->id)
                ->where('type', InventoryMovement::TYPE_ENTRY)
                ->count()
        );

        $jean = Product::withoutGlobalScopes()
            ->where('business_id', $this->retailBusiness->id)
            ->where('name', 'Jean Slim Fit')
            ->firstOrFail();
        $this->assertNotEmpty($jean->sku);
        $this->assertSame(27.0, (float) $jean->stock);
        $jeanVariants = $jean->variants()->orderBy('sort_order')->get();
        $this->assertCount(3, $jeanVariants);
        $this->assertSame(
            [$jean->sku, $jean->sku, $jean->sku],
            $jeanVariants->pluck('sku')->all()
        );

        $correa = Product::withoutGlobalScopes()
            ->where('business_id', $this->retailBusiness->id)
            ->where('name', 'Correa Cuero Hebilla')
            ->firstOrFail();
        $this->assertFalse((bool) $correa->has_variants);
        $this->assertSame(15.0, (float) $correa->stock);
        $this->assertCount(0, $correa->variants);

        // Actualización compacta agregando una talla XL y ajustando existencias existentes
        $updateFile = $this->createMultiSheetExcelFile('retail_compacto_update.xlsx', [
            'Inventario_Retail' => [
                ['PUNTOSTOCK — UPDATE'],
                ['Instrucciones'],
                [],
                [
                    'Nombre del Producto *',
                    'Categoría *',
                    'Talla / Variante',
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
                ['Camisa Polo Piqué', 'Camisas', 'S:25, M:15, L:40, XL:5', 30000, 79000, 65000, 6, '19%', 777, 4, 'POLO-001', 'Actualizada'],
            ],
        ]);

        $updateResponse = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('products.import'), [
                'file' => $updateFile,
                'update_existing' => '1',
            ]);

        $updateResponse->assertRedirect(route('products.index'));
        $updateResult = session('import_result');
        $this->assertSame([], $updateResult['errors']);
        $this->assertSame(1, $updateResult['variants_created_count']);
        $this->assertSame(3, $updateResult['variants_updated_count']);
        $polo->refresh();
        $this->assertSame(85.0, (float) $polo->stock);
        $this->assertSame(79000.0, (float) $polo->sale_price);
        $this->assertCount(4, $polo->variants);
    }

    public function test_retail_excel_import_recovers_excel_time_serial_and_supports_mixed_inline_and_classic_rows_for_same_product(): void
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Inventario_Retail');

        $sheet->setCellValue('A1', 'PUNTOSTOCK — RECUPERACIÓN HORA EXCEL Y MIXTO');
        $headers = [
            'Nombre del Producto *',
            'Categoría *',
            'Talla / Variante',
            'Precio de Compra / Costo',
            'Precio de Venta (Al Detal) *',
            'Precio al por Mayor',
            'Cant. Mínima Mayorista',
            'Tarifa IVA (%)',
            'Stock Inicial *',
            'Stock Mínimo',
            'Código / SKU',
            'Descripción / Notas',
        ];
        foreach ($headers as $colIndex => $headerLabel) {
            $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIndex + 1);
            $sheet->setCellValue("{$colLetter}4", $headerLabel);
        }

        // Fila 5: Serial numérico de Excel cuando el usuario escribió "39:20" sin formato texto ([h]:mm:ss)
        $sheet->setCellValue('A5', 'Zapato Running Pro');
        $sheet->setCellValue('B5', 'Calzado');
        $sheet->setCellValue('C5', (39 * 3600 + 20 * 60) / 86400);
        $sheet->getStyle('C5')->getNumberFormat()->setFormatCode('[h]:mm:ss');
        $sheet->setCellValue('D5', 70000);
        $sheet->setCellValue('E5', 140000);
        $sheet->setCellValue('H5', '19%');
        $sheet->setCellValue('I5', 888); // Distractor ignorado porque C5 aporta stock inline (20)
        $sheet->setCellValue('J5', 2);
        $sheet->setCellValue('K5', 'ZAP-RUN-01');

        // Fila 6: Respaldo secundario de texto "12:05:00"
        $sheet->setCellValue('A6', 'Botín Cuero');
        $sheet->setCellValue('B6', 'Calzado');
        $sheet->setCellValue('C6', '12:05:00');
        $sheet->setCellValue('D6', 90000);
        $sheet->setCellValue('E6', 180000);
        $sheet->setCellValue('H6', '19%');
        $sheet->setCellValue('I6', null);
        $sheet->setCellValue('J6', 2);
        $sheet->setCellValue('K6', 'BOT-01');

        // Filas 7 y 8: Mezcla de sintaxis compacta (S:10, M:15) y fila clásica (L + Stock Inicial 12) para el mismo producto
        $sheet->setCellValue('A7', 'Chaqueta Bomber');
        $sheet->setCellValue('B7', 'Chaquetas');
        $sheet->setCellValue('C7', 'S:10, M:15');
        $sheet->setCellValue('D7', 55000);
        $sheet->setCellValue('E7', 120000);
        $sheet->setCellValue('H7', '19%');
        $sheet->setCellValue('I7', null);
        $sheet->setCellValue('J7', 2);
        $sheet->setCellValue('K7', 'CHQ-01');

        $sheet->setCellValue('A8', 'Chaqueta Bomber');
        $sheet->setCellValue('B8', 'Chaquetas');
        $sheet->setCellValue('C8', 'L');
        $sheet->setCellValue('D8', 55000);
        $sheet->setCellValue('E8', 120000);
        $sheet->setCellValue('H8', '19%');
        $sheet->setCellValue('I8', 12);
        $sheet->setCellValue('J8', 2);
        $sheet->setCellValue('K8', 'CHQ-01');

        // Fila 9: Número plano 38 en formato General (NO debe tratarse como fecha/hora)
        $sheet->setCellValue('A9', 'Mocasín Clásico');
        $sheet->setCellValue('B9', 'Calzado');
        $sheet->setCellValue('C9', 38);
        $sheet->setCellValue('D9', 50000);
        $sheet->setCellValue('E9', 105000);
        $sheet->setCellValue('H9', '19%');
        $sheet->setCellValue('I9', 7);
        $sheet->setCellValue('J9', 2);
        $sheet->setCellValue('K9', 'MOC-38');

        $tempPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'test_time_serial_mixed.xlsx';
        $writer = new Xlsx($spreadsheet);
        $writer->save($tempPath);

        $file = new UploadedFile(
            $tempPath,
            'test_time_serial_mixed.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true
        );

        $response = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('products.import'), [
                'file' => $file,
                'update_existing' => '0',
            ]);

        $response->assertRedirect(route('products.index'));
        $result = session('import_result');
        $this->assertSame([], $result['errors']);

        $zapato = Product::withoutGlobalScopes()->where('business_id', $this->retailBusiness->id)->where('name', 'Zapato Running Pro')->firstOrFail();
        $this->assertSame(20.0, (float) $zapato->stock);
        $zapatoVariant = $zapato->variants()->firstOrFail();
        $this->assertSame('39', $zapatoVariant->size_label);
        $this->assertSame(20.0, (float) $zapatoVariant->stock);

        $botin = Product::withoutGlobalScopes()->where('business_id', $this->retailBusiness->id)->where('name', 'Botín Cuero')->firstOrFail();
        $this->assertSame(5.0, (float) $botin->stock);
        $botinVariant = $botin->variants()->firstOrFail();
        $this->assertSame('12', $botinVariant->size_label);
        $this->assertSame(5.0, (float) $botinVariant->stock);

        $chaqueta = Product::withoutGlobalScopes()->where('business_id', $this->retailBusiness->id)->where('name', 'Chaqueta Bomber')->firstOrFail();
        $this->assertSame(37.0, (float) $chaqueta->stock);
        $this->assertSame(
            ['S' => 10.0, 'M' => 15.0, 'L' => 12.0],
            $chaqueta->variants()->orderBy('sort_order')->pluck('stock', 'size_label')->map(fn ($v) => (float) $v)->all()
        );
        $this->assertSame(['CHQ-01', 'CHQ-01', 'CHQ-01'], $chaqueta->variants()->pluck('sku')->all());

        $mocasin = Product::withoutGlobalScopes()->where('business_id', $this->retailBusiness->id)->where('name', 'Mocasín Clásico')->firstOrFail();
        $this->assertSame(7.0, (float) $mocasin->stock);
        $this->assertSame('38', $mocasin->variants()->firstOrFail()->size_label);
    }

    public function test_retail_excel_import_rejects_malformed_compact_sizes_atomically_without_partial_variants(): void
    {
        $sheetsData = [
            'Inventario_Retail' => [
                ['PUNTOSTOCK — VALIDACIÓN ATÓMICA'],
                ['Instrucciones'],
                [],
                [
                    'Nombre del Producto *',
                    'Categoría *',
                    'Talla / Variante',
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
                ['Jean Defecto Coma', 'Pantalones', '41:10, 42:10, 43,15, 44:10', 40000, 90000, '', '', '19%', '', 2, 'ERR-01', 'Falta dos puntos en 43'],
                ['Camisa Duplicada', 'Camisas', 'M:10, m:5', 30000, 70000, '', '', '19%', '', 2, 'ERR-02', 'Talla repetida'],
                ['Short Negativo', 'Shorts', 'M:-5, L:10', 25000, 60000, '', '', '19%', '', 2, 'ERR-03', 'Cantidad negativa'],
                ['Gorra Talla Excesiva', 'Accesorios', 'TALLA-EXAGERADAMENTE-LARGA-MAS-DE-30:5', 15000, 35000, '', '', '19%', '', 2, 'ERR-04', 'Longitud > 30'],
                ['Solo Separadores', 'Accesorios', ',,,', 10000, 25000, '', '', '19%', '', 2, 'ERR-05', 'Vacío'],
                ['Cinturón Sano', 'Accesorios', '', 18000, 42000, '', '', '19%', 9, 2, 'CIN-OK', 'Fila sana'],
            ],
        ];

        $file = $this->createMultiSheetExcelFile('retail_malformed_atomic.xlsx', $sheetsData);

        $response = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('products.import'), [
                'file' => $file,
                'update_existing' => '0',
            ]);

        $response->assertRedirect(route('products.index'));
        $result = session('import_result');
        $this->assertCount(5, $result['errors']);
        $this->assertSame(5, $result['skipped_count']);
        $this->assertSame(1, $result['created_count']);

        foreach (['Jean Defecto Coma', 'Camisa Duplicada', 'Short Negativo', 'Gorra Talla Excesiva', 'Solo Separadores'] as $rejectedName) {
            $this->assertDatabaseMissing('products', [
                'business_id' => $this->retailBusiness->id,
                'name' => $rejectedName,
            ]);
        }

        // Ninguna variante parcial (ej. 41 o 42 de Jean Defecto Coma) pudo haberse guardado
        $this->assertSame(0, ProductVariant::withoutGlobalScopes()->where('business_id', $this->retailBusiness->id)->count());

        $this->assertDatabaseHas('products', [
            'business_id' => $this->retailBusiness->id,
            'name' => 'Cinturón Sano',
            'sku' => 'CIN-OK',
            'stock' => 9,
        ]);
    }

    public function test_retail_official_template_formats_variant_column_as_text_and_imports_cleanly(): void
    {
        $downloadResponse = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->get(route('products.template.download', ['type' => 'retail']));

        $downloadResponse->assertOk();

        $tempPath = tempnam(sys_get_temp_dir(), 'official_retail_tpl_') . '.xlsx';
        file_put_contents($tempPath, $downloadResponse->getFile()->getContent());

        $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($tempPath);
        $sheet1 = $spreadsheet->getSheetByName('Inventario_Retail');
        $this->assertNotNull($sheet1);
        $this->assertSame(\PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_TEXT, $sheet1->getStyle('C5')->getNumberFormat()->getFormatCode());
        $this->assertSame(\PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_TEXT, $sheet1->getStyle('C1000')->getNumberFormat()->getFormatCode());
        $this->assertSame(\PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_TEXT, $sheet1->getStyle('K5')->getNumberFormat()->getFormatCode());
        $this->assertSame(\PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_TEXT, $sheet1->getStyle('K1000')->getNumberFormat()->getFormatCode());

        $upload = new UploadedFile(
            $tempPath,
            'Plantilla_Comercio_Retail_PuntoStock.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true
        );

        $importResponse = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('products.import'), [
                'file' => $upload,
                'update_existing' => '0',
            ]);

        $importResponse->assertRedirect(route('products.index'));
        $result = session('import_result');
        $this->assertSame([], $result['errors']);
        $this->assertSame(3, $result['created_count']);
        $this->assertSame(7, $result['variants_created_count']);

        $camisa = Product::withoutGlobalScopes()->where('business_id', $this->retailBusiness->id)->where('name', 'Camisa Oxford Manga Larga')->firstOrFail();
        $this->assertSame('CAM-OXF-001', $camisa->sku);
        $this->assertSame(23.0, (float) $camisa->stock);
        $this->assertSame(['M' => 10.0, 'L' => 8.0, 'XL' => 5.0], $camisa->variants()->orderBy('sort_order')->pluck('stock', 'size_label')->map(fn ($v) => (float) $v)->all());

        $tenis = Product::withoutGlobalScopes()->where('business_id', $this->retailBusiness->id)->where('name', 'Tenis Urbanos Classic')->firstOrFail();
        $this->assertSame('TEN-URB-001', $tenis->sku);
        $this->assertSame(45.0, (float) $tenis->stock);
        $this->assertSame(['38' => 10.0, '39' => 15.0, '40' => 12.0, '41' => 8.0], $tenis->variants()->orderBy('sort_order')->pluck('stock', 'size_label')->map(fn ($v) => (float) $v)->all());
    }

    public function test_retail_excel_first_row_explicit_sku_propagates_to_subsequent_empty_sku_rows_for_new_product(): void
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Inventario_Retail');

        $headers = [
            'Nombre del Producto *',
            'Categoría *',
            'Talla / Variante',
            'Precio de Compra / Costo',
            'Precio de Venta (Al Detal) *',
            'Precio al por Mayor',
            'Cant. Mínima Mayorista',
            'Tarifa IVA (%)',
            'Stock Inicial *',
            'Stock Mínimo',
            'Código / SKU',
            'Descripción / Notas',
        ];
        foreach ($headers as $colIndex => $headerLabel) {
            $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIndex + 1);
            $sheet->setCellValue("{$colLetter}4", $headerLabel);
        }

        // Fila 5: Tallas compactas con SKU explícito ZAP-A01
        $sheet->setCellValue('A5', 'Zapatilla Adidas');
        $sheet->setCellValue('B5', 'Calzado');
        $sheet->setCellValue('C5', '41:10, 42:10, 43:15, 44:10');
        $sheet->setCellValue('D5', 90000);
        $sheet->setCellValue('E5', 180000);
        $sheet->setCellValue('H5', '19%');
        $sheet->setCellValue('I5', null);
        $sheet->setCellValue('J5', 2);
        $sheet->setCellValue('K5', 'ZAP-A01');

        // Fila 6: Talla 39:20 formateada como hora Excel ([h]:mm:ss) con SKU vacío
        $sheet->setCellValue('A6', 'Zapatilla Adidas');
        $sheet->setCellValue('B6', 'Calzado');
        $sheet->setCellValue('C6', (39 * 3600 + 20 * 60) / 86400);
        $sheet->getStyle('C6')->getNumberFormat()->setFormatCode('[h]:mm:ss');
        $sheet->setCellValue('D6', 90000);
        $sheet->setCellValue('E6', 180000);
        $sheet->setCellValue('H6', '19%');
        $sheet->setCellValue('I6', null);
        $sheet->setCellValue('J6', 2);
        $sheet->setCellValue('K6', null);

        // Fila 7: Talla clásica 38 con Stock Inicial 15 y SKU vacío
        $sheet->setCellValue('A7', 'Zapatilla Adidas');
        $sheet->setCellValue('B7', 'Calzado');
        $sheet->setCellValue('C7', '38');
        $sheet->setCellValue('D7', 90000);
        $sheet->setCellValue('E7', 180000);
        $sheet->setCellValue('H7', '19%');
        $sheet->setCellValue('I7', 15);
        $sheet->setCellValue('J7', 2);
        $sheet->setCellValue('K7', null);

        $tempPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'test_adidas_sku_propagate.xlsx';
        (new Xlsx($spreadsheet))->save($tempPath);

        $file = new UploadedFile(
            $tempPath,
            'test_adidas_sku_propagate.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true
        );

        $response = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('products.import'), [
                'file' => $file,
                'update_existing' => '1',
            ]);

        $response->assertRedirect(route('products.index'));
        $result = session('import_result');
        $this->assertSame([], $result['errors']);
        $this->assertSame(1, $result['created_count']);
        $this->assertSame(6, $result['variants_created_count']);

        $adidas = Product::withoutGlobalScopes()
            ->where('business_id', $this->retailBusiness->id)
            ->where('name', 'Zapatilla Adidas')
            ->firstOrFail();
        $this->assertSame('ZAP-A01', $adidas->sku);
        $this->assertSame(80.0, (float) $adidas->stock);

        $variants = $adidas->variants()->orderBy('sort_order')->get();
        $this->assertCount(6, $variants);
        $this->assertSame(['41', '42', '43', '44', '39', '38'], $variants->pluck('size_label')->all());
        $this->assertSame(
            array_fill(0, 6, 'ZAP-A01'),
            $variants->pluck('sku')->all()
        );
    }

    public function test_retail_excel_reimport_updates_autogenerated_parent_and_variant_skus_to_explicit_sku_without_overwriting_custom_variant_skus(): void
    {
        // Escenario A: Zapatilla Adidas creada tras fallo previo con SKU autogenerado ART-005 en padre y tallas 39/38
        $adidas = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Zapatilla Adidas',
            'product_type' => 'standard',
            'sku' => 'ART-005',
            'cost_price' => 90000,
            'sale_price' => 180000,
            'stock' => 35,
            'min_stock' => 0,
            'has_variants' => true,
            'is_active' => true,
        ]);

        ProductVariant::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'product_id' => $adidas->id,
            'size_label' => '39',
            'sku' => 'ART-005',
            'stock' => 20,
            'min_stock' => 2,
            'sort_order' => 0,
            'is_active' => true,
        ]);

        ProductVariant::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'product_id' => $adidas->id,
            'size_label' => '38',
            'sku' => 'ART-005',
            'stock' => 15,
            'min_stock' => 2,
            'sort_order' => 1,
            'is_active' => true,
        ]);

        // Producto adicional para verificar que variantes con SKU personalizado NO se pisan al actualizar padre ART-010 -> PUM-01
        $puma = Product::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'name' => 'Puma Suede',
            'product_type' => 'standard',
            'sku' => 'ART-010',
            'cost_price' => 80000,
            'sale_price' => 160000,
            'stock' => 14,
            'min_stock' => 0,
            'has_variants' => true,
            'is_active' => true,
        ]);

        ProductVariant::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'product_id' => $puma->id,
            'size_label' => '40',
            'sku' => 'ART-010',
            'stock' => 10,
            'min_stock' => 2,
            'sort_order' => 0,
            'is_active' => true,
        ]);

        ProductVariant::withoutGlobalScopes()->create([
            'business_id' => $this->retailBusiness->id,
            'product_id' => $puma->id,
            'size_label' => '41',
            'sku' => 'PUMA-ESP-41',
            'stock' => 4,
            'min_stock' => 1,
            'sort_order' => 1,
            'is_active' => true,
        ]);

        // Re-importación con filas corregidas para Adidas + escenario B (Zapatilla Nike con SKUs mixtos) + Puma
        $sheetsData = [
            'Inventario_Retail' => [
                ['PUNTOSTOCK — REIMPORTACIÓN SKU INTELIGENTE'],
                ['Instrucciones'],
                [],
                [
                    'Nombre del Producto *',
                    'Categoría *',
                    'Talla / Variante',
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
                // Adidas fila 1 corrigió 43,15 -> 43:15 con ZAP-A01
                ['Zapatilla Adidas', 'Calzado', '41:10, 42:10, 43:15, 44:10', 90000, 180000, '', '', '19%', '', 2, 'ZAP-A01', ''],
                ['Zapatilla Adidas', 'Calzado', '39:20', 90000, 180000, '', '', '19%', '', 2, '', ''],
                ['Zapatilla Adidas', 'Calzado', '38', 90000, 180000, '', '', '19%', 15, 2, '', ''],
                // Escenario B: Zapatilla Nike fijando ZAP-N01 en fila 1 y SKUs personalizados por talla en filas 2 y 3
                ['Zapatilla Nike', 'Calzado', '41:10, 42:10, 43:15, 44:10', 95000, 195000, '', '', '19%', '', 2, 'ZAP-N01', ''],
                ['Zapatilla Nike', 'Calzado', '39:20', 95000, 195000, '', '', '19%', '', 2, 'ZAP-N02', ''],
                ['Zapatilla Nike', 'Calzado', '38', 95000, 195000, '', '', '19%', 15, 2, 'ZAP-N03', ''],
                // Puma: actualiza ART-010 -> PUM-01 respetando PUMA-ESP-41
                ['Puma Suede', 'Calzado', '39:10', 80000, 160000, '', '', '19%', '', 2, 'PUM-01', ''],
            ],
        ];

        $file = $this->createMultiSheetExcelFile('retail_reimport_sync_sku.xlsx', $sheetsData);

        $response = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('products.import'), [
                'file' => $file,
                'update_existing' => '1',
            ]);

        $response->assertRedirect(route('products.index'));
        $result = session('import_result');
        $this->assertSame([], $result['errors']);

        // Verificar Zapatilla Adidas 100 % unificada bajo ZAP-A01
        $adidas->refresh();
        $this->assertSame('ZAP-A01', $adidas->sku);
        $this->assertSame(80.0, (float) $adidas->stock);
        $adidasVariants = $adidas->variants()->get();
        $this->assertCount(6, $adidasVariants);
        foreach ($adidasVariants as $variant) {
            $this->assertSame('ZAP-A01', $variant->sku);
        }

        // Verificar Zapatilla Nike: padre en ZAP-N01, tallas 41..44 en ZAP-N01, 39 en ZAP-N02 y 38 en ZAP-N03
        $nike = Product::withoutGlobalScopes()
            ->where('business_id', $this->retailBusiness->id)
            ->where('name', 'Zapatilla Nike')
            ->firstOrFail();
        $this->assertSame('ZAP-N01', $nike->sku);
        $this->assertSame(80.0, (float) $nike->stock);
        $nikeSkusBySize = $nike->variants()->pluck('sku', 'size_label')->all();
        $this->assertSame([
            '41' => 'ZAP-N01',
            '42' => 'ZAP-N01',
            '43' => 'ZAP-N01',
            '44' => 'ZAP-N01',
            '39' => 'ZAP-N02',
            '38' => 'ZAP-N03',
        ], $nikeSkusBySize);

        // Verificar Puma Suede: padre + talla 40 pasaron a PUM-01, talla 39 creada con PUM-01, talla 41 conserva PUMA-ESP-41
        $puma->refresh();
        $this->assertSame('PUM-01', $puma->sku);
        $pumaSkusBySize = $puma->variants()->pluck('sku', 'size_label')->all();
        $this->assertSame('PUM-01', $pumaSkusBySize['40']);
        $this->assertSame('PUM-01', $pumaSkusBySize['39']);
        $this->assertSame('PUMA-ESP-41', $pumaSkusBySize['41']);
    }

    public function test_import_summary_banner_auto_expands_warnings_and_shows_product_name_when_rows_fail(): void
    {
        $sheetsData = [
            'Inventario_Retail' => [
                ['PUNTOSTOCK — ADVERTENCIA EXPANDIDA'],
                ['Instrucciones'],
                [],
                [
                    'Nombre del Producto *',
                    'Categoría *',
                    'Talla / Variante',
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
                ['Zapatilla Adidas', 'Calzado', '41:10, 42:10, 43,15, 44:10', 90000, 180000, '', '', '19%', '', 2, 'ZAP-A01', 'Error coma'],
                ['Zapatilla Adidas', 'Calzado', '39:20', 90000, 180000, '', '', '19%', '', 2, '', ''],
                ['Zapatilla Adidas', 'Calzado', '38', 90000, 180000, '', '', '19%', 15, 2, '', ''],
            ],
        ];

        $file = $this->createMultiSheetExcelFile('retail_banner_expanded_warnings.xlsx', $sheetsData);

        $importResponse = $this->actingAs($this->retailAdmin)
            ->withSession(['current_business_id' => $this->retailBusiness->id])
            ->post(route('products.import'), [
                'file' => $file,
                'update_existing' => '1',
            ]);

        $importResponse->assertRedirect(route('products.index'));
        $result = session('import_result');
        $this->assertCount(1, $result['errors']);
        $this->assertStringContainsString('Zapatilla Adidas', $result['errors'][0]);
        $this->assertStringContainsString("':'", $result['errors'][0]);

        $indexResponse = $this->actingAs($this->retailAdmin)
            ->withSession([
                'current_business_id' => $this->retailBusiness->id,
                'import_result' => $result,
            ])
            ->get(route('products.index'));

        $indexResponse->assertOk()
            ->assertSee('Importación de Catálogo Finalizada')
            ->assertSee('Importación Finalizada con Observaciones (1 fila omitida)')
            ->assertSee('style="background-color: #FFF8E1; border-left: 5px solid #D97706 !important;"', false)
            ->assertSee('aria-expanded="true"', false)
            ->assertSee('class="collapse show mt-2" id="importErrorsCollapse"', false)
            ->assertSee('Ver detalles y advertencias (1)')
            ->assertSee('Zapatilla Adidas')
            ->assertSee("Parece faltar ':'")
            ->assertDontSee('recetas vinculadas')
            ->assertDontSee('receta(s) vinculada(s)');
    }
}


