<?php

namespace Tests\Feature\Restaurant;

use App\Models\Business;
use App\Models\Category;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Tenant\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductAndInventoryDesktopLayoutTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private User $admin;
    private Role $adminRole;
    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adminRole = Role::firstOrCreate(
            ['slug' => Role::ROLE_ADMIN],
            ['name' => 'Administrador']
        );

        $this->business = Business::create([
            'name' => 'Restaurante Gourmet Cali',
            'business_type' => 'restaurant',
            'status' => 'active',
            'is_active' => true,
        ]);

        app(TenantManager::class)->set($this->business);

        $this->admin = User::factory()->create([
            'name' => 'Admin Chef Cali',
        ]);

        $this->business->users()->attach($this->admin->id, [
            'role_id' => $this->adminRole->id,
            'is_active' => true,
        ]);

        $this->category = Category::create([
            'business_id' => $this->business->id,
            'name' => 'Carnes y Platos Fuertes',
            'is_active' => true,
        ]);
    }

    /**
     * Test: Formulario de creación de productos renderiza la grilla balanceada de 2 filas en insumos
     * y 3 columnas alineadas horizontalmente en mercancía.
     */
    public function test_product_create_renders_balanced_desktop_grid_for_standard_and_raw_materials(): void
    {
        $response = $this->actingAs($this->admin)
            ->withSession(['current_business_id' => $this->business->id])
            ->get(route('products.create'));

        $response->assertOk();

        // 1. Mercancía estándar: 3 columnas simétricas con align-items-end y etiquetas concisas en una sola línea
        $response->assertSee('id="standard_inventory_fields"', false);
        $response->assertSee('class="row g-3 align-items-end mb-4 p-3 bg-light rounded-3 border"', false);
        $response->assertSee('Costo de Adquisición <span class="text-danger">*</span>', false);
        $response->assertSee('Stock Inicial <span class="text-danger">*</span>', false);
        $response->assertSee('Stock Mínimo (Alerta) <span class="text-danger">*</span>', false);

        // 2. Insumo / Materia Prima: 2 filas balanceadas en escritorio (3 cols fila 1, 2 cols fila 2)
        $response->assertSee('id="raw_material_inventory_fields"', false);
        $response->assertSee('Unidad de Medida Base <span class="text-danger">*</span>', false);
        $response->assertSee('Presentación del Costo <span class="text-danger">*</span>', false);
        $response->assertSee('Costo de Compra <span class="text-danger">*</span>', false);
        $response->assertSee('Stock Inicial <span class="text-danger">*</span>', false);
        $response->assertSee('Stock Mínimo (Alerta) <span class="text-danger">*</span>', false);

        // Píldora de costo base calculado sutil y proporcionada
        $response->assertSee('id="raw_cost_preview_pill"', false);
        $response->assertSee('Costo base calculado:', false);
    }

    /**
     * Test: Catálogo de productos oculta el sub-badge de costo por gramo y renderiza presentación comercial limpia.
     */
    public function test_products_index_displays_clean_commercial_presentation_without_sub_badge(): void
    {
        Product::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'sku' => 'INS-PAPA-01',
            'name' => 'Papa amarilla pastusa',
            'product_type' => 'raw_material',
            'base_unit' => 'gram',
            'cost_price' => 2000,
            'cost_reference_qty' => 500,
            'cost_reference_label' => 'Por Libra (500 g)',
            'cost_per_unit' => 4.0,
            'stock' => 3000,
            'min_stock' => 500,
            'is_active' => true,
        ]);

        $response = $this->actingAs($this->admin)
            ->withSession(['current_business_id' => $this->business->id])
            ->get(route('products.index', ['tab' => 'ingredients']));

        $response->assertOk();
        $response->assertSee('$2.000');
        $response->assertSee('Libra (500 g)');
        // Nunca debe mostrar el sub-badge con el costo por gramo en la tabla
        $response->assertDontSee('$4,00/g');
        $response->assertDontSee('$4.00/g');
    }

    /**
     * Test: Edición de plato con receta renderiza el botón en una línea, min-width de 260px en selectores
     * y costo unitario proporcional exacto.
     */
    public function test_recipe_builder_renders_desktop_friendly_elements_and_proportional_costs(): void
    {
        $meat = Product::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'sku' => 'INS-MEAT-01',
            'name' => 'Carne hamburguesa',
            'product_type' => 'raw_material',
            'base_unit' => 'gram',
            'cost_price' => 18000,
            'cost_reference_qty' => 500,
            'cost_reference_label' => 'Por Libra (500 g)',
            'cost_per_unit' => 36.0,
            'stock' => 5000,
            'min_stock' => 1000,
            'is_active' => true,
        ]);

        $dish = Product::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'sku' => 'MNU-HAMB-01',
            'name' => 'Hamburguesa Doble Gourmet',
            'product_type' => 'dish',
            'base_unit' => 'unit',
            'cost_price' => 0,
            'sale_price' => 25000,
            'stock' => 0,
            'min_stock' => 0,
            'is_active' => true,
        ]);

        $dish->syncRecipeItems([
            ['ingredient_id' => $meat->id, 'quantity' => 250, 'unit' => 'gram'],
        ]);

        $response = $this->actingAs($this->admin)
            ->withSession(['current_business_id' => $this->business->id])
            ->get(route('products.edit', $dish));

        $response->assertOk();

        // 1. Selector de insumo con min-width cómodo en escritorio
        $response->assertSee('style="min-width: 260px;"', false);

        // 2. Botón 'Agregar Insumo a la Receta' en una sola línea nítida
        $response->assertSee('btn btn-outline-primary btn-sm px-3 py-2 rounded-3 fw-semibold text-nowrap d-inline-flex align-items-center justify-content-center gap-2', false);

        // 3. Opciones de select con data-cost unitario real (36 y no 18000)
        $response->assertSee('data-cost="36"', false);
        $response->assertDontSee('data-cost="18000"', false);
    }

    /**
     * Test: Formulario de registrar movimiento de inventario renderiza tarjeta centrada,
     * dos columnas simétricas para tipo y costo, y control de cantidad limpio.
     */
    public function test_inventory_create_renders_harmonious_saas_layout(): void
    {
        $response = $this->actingAs($this->admin)
            ->withSession(['current_business_id' => $this->business->id])
            ->get(route('inventory.create'));

        $response->assertOk();

        // 1. Tarjeta centrada con max-width 780px
        $response->assertSee('style="max-width: 780px;"', false);

        // 2. Dos columnas simétricas col-12 col-md-6
        $response->assertSee('id="movementTypeContainer"', false);
        $response->assertSee('id="costUpdateContainer"', false);

        // 3. Placeholder de costo claro que nunca se recorta
        $response->assertSee('placeholder="Opcional: mantener costo actual"', false);

        // 4. Control de cantidad y atajos rápidos en una línea limpia
        $response->assertSee('id="quickAddContainer"', false);
        $response->assertSee('d-flex flex-wrap align-items-center gap-2', false);

        // 5. Botones de acción alineados a la derecha en escritorio y ancho completo en móvil
        $response->assertSee('d-flex flex-column flex-sm-row justify-content-end gap-2 pt-3 border-top', false);
    }
}
