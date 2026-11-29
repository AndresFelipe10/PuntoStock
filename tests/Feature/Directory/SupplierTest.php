<?php

namespace Tests\Feature\Directory;

use App\Models\Business;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SupplierTest extends TestCase
{
    use RefreshDatabase;

    protected Role $adminRole;
    protected Role $employeeRole;
    protected Business $businessA;
    protected Business $businessB;
    protected User $adminUser;
    protected User $employeeUser;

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

        $this->businessA = Business::create(['name' => 'Negocio Cali A']);
        $this->businessB = Business::create(['name' => 'Negocio Cali B']);

        $this->adminUser = User::factory()->create();
        $this->businessA->users()->attach($this->adminUser->id, ['role_id' => $this->adminRole->id, 'is_active' => true]);

        $this->employeeUser = User::factory()->create();
        $this->businessA->users()->attach($this->employeeUser->id, ['role_id' => $this->employeeRole->id, 'is_active' => true]);
    }

    public function test_admin_and_employee_can_view_suppliers_list_and_details(): void
    {
        $supplier = Supplier::withoutGlobalScopes()->create([
            'business_id' => $this->businessA->id,
            'name' => 'Distribuciones del Valle SAS',
            'identification_number' => '900123987-1',
            'contact_name' => 'Andrés Morales',
            'phone' => '3187654321',
            'email' => 'ventas@valle.com',
            'is_active' => true,
        ]);

        $adminResponse = $this->actingAs($this->adminUser)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->get(route('suppliers.index'));

        $adminResponse->assertStatus(200);
        $adminResponse->assertSee('Distribuciones del Valle SAS');

        $empResponse = $this->actingAs($this->employeeUser)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->get(route('suppliers.show', $supplier));

        $empResponse->assertStatus(200);
        $empResponse->assertSee('Distribuciones del Valle SAS');
    }

    public function test_admin_can_create_supplier(): void
    {
        $response = $this->actingAs($this->adminUser)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->post(route('suppliers.store'), [
                'name' => 'Insumos Industriales Cali',
                'identification_number' => '890123456-5',
                'contact_name' => 'Lucía Restrepo',
                'phone' => '3165554433',
                'email' => 'contacto@insumoscali.com',
                'address' => 'Zona Industrial Acopi, Yumbo',
                'is_active' => '1',
            ]);

        $response->assertRedirect(route('suppliers.index'));
        $this->assertDatabaseHas('suppliers', [
            'business_id' => $this->businessA->id,
            'name' => 'Insumos Industriales Cali',
            'identification_number' => '890123456-5',
        ]);
    }

    public function test_employee_cannot_create_supplier(): void
    {
        $response = $this->actingAs($this->employeeUser)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->post(route('suppliers.store'), [
                'name' => 'Proveedor No Autorizado',
            ]);

        $response->assertStatus(403);
    }

    public function test_admin_can_update_supplier(): void
    {
        $supplier = Supplier::withoutGlobalScopes()->create([
            'business_id' => $this->businessA->id,
            'name' => 'Proveedor Antiguo',
        ]);

        $response = $this->actingAs($this->adminUser)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->put(route('suppliers.update', $supplier), [
                'name' => 'Proveedor Renovado',
                'contact_name' => 'Nuevo Contacto',
                'is_active' => '1',
            ]);

        $response->assertRedirect(route('suppliers.index'));
        $this->assertDatabaseHas('suppliers', [
            'id' => $supplier->id,
            'name' => 'Proveedor Renovado',
            'contact_name' => 'Nuevo Contacto',
        ]);
    }

    public function test_employee_cannot_update_supplier(): void
    {
        $supplier = Supplier::withoutGlobalScopes()->create([
            'business_id' => $this->businessA->id,
            'name' => 'Proveedor Original',
        ]);

        $response = $this->actingAs($this->employeeUser)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->put(route('suppliers.update', $supplier), [
                'name' => 'Hack Attempt',
            ]);

        $response->assertStatus(403);
    }

    public function test_admin_can_delete_supplier(): void
    {
        $supplier = Supplier::withoutGlobalScopes()->create([
            'business_id' => $this->businessA->id,
            'name' => 'Proveedor Para Eliminar',
        ]);

        $response = $this->actingAs($this->adminUser)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->delete(route('suppliers.destroy', $supplier));

        $response->assertRedirect(route('suppliers.index'));
        $this->assertDatabaseMissing('suppliers', [
            'id' => $supplier->id,
        ]);
    }

    public function test_employee_cannot_delete_supplier(): void
    {
        $supplier = Supplier::withoutGlobalScopes()->create([
            'business_id' => $this->businessA->id,
            'name' => 'Proveedor Seguro',
        ]);

        $response = $this->actingAs($this->employeeUser)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->delete(route('suppliers.destroy', $supplier));

        $response->assertStatus(403);
    }

    public function test_suppliers_are_isolated_between_businesses(): void
    {
        Supplier::withoutGlobalScopes()->create([
            'business_id' => $this->businessA->id,
            'name' => 'Proveedor Exclusivo Empresa A',
        ]);

        Supplier::withoutGlobalScopes()->create([
            'business_id' => $this->businessB->id,
            'name' => 'Proveedor Exclusivo Empresa B',
        ]);

        $response = $this->actingAs($this->adminUser)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->get(route('suppliers.index'));

        $response->assertSee('Proveedor Exclusivo Empresa A');
        $response->assertDontSee('Proveedor Exclusivo Empresa B');
    }

    public function test_supplier_request_accepts_dotted_nit_and_rejects_text_in_nit_phone_or_numbers_in_contact_name(): void
    {
        // 1. Acepta NIT con puntos y dígito de verificación vía AJAX JSON y normaliza puntos
        $ajaxResp = $this->actingAs($this->adminUser)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->postJson(route('suppliers.store'), [
                'name' => 'Distribuidora Puntos S.A.S.',
                'identification_number' => '800.850.473-7',
                'phone' => '315 555 0101',
                'contact_name' => 'Carlos Gómez',
                'is_active' => 1,
            ]);

        $ajaxResp->assertStatus(201)
            ->assertJsonPath('supplier.identification_number', '800850473-7');

        $this->assertDatabaseHas('suppliers', [
            'business_id' => $this->businessA->id,
            'name' => 'Distribuidora Puntos S.A.S.',
            'identification_number' => '800850473-7',
        ]);

        // 2. Acepta cédula con puntos en envío estándar web
        $webResp = $this->actingAs($this->adminUser)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->post(route('suppliers.store'), [
                'name' => 'Insumos Persona Natural',
                'identification_number' => '1.110.284',
                'phone' => '3101234567',
                'contact_name' => 'Ing. María Pérez',
                'is_active' => '1',
            ]);

        $webResp->assertRedirect(route('suppliers.index'));
        $this->assertDatabaseHas('suppliers', [
            'business_id' => $this->businessA->id,
            'name' => 'Insumos Persona Natural',
            'identification_number' => '1110284',
        ]);

        // 3. Rechaza texto en NIT, letras en teléfono y números en persona de contacto (422 AJAX)
        $badCreate = $this->actingAs($this->adminUser)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->postJson(route('suppliers.store'), [
                'name' => 'Proveedor Inválido',
                'identification_number' => 'hola',
                'phone' => 'hola',
                'contact_name' => '12345',
                'is_active' => 1,
            ]);

        $badCreate->assertStatus(422)
            ->assertJsonValidationErrors(['identification_number', 'phone', 'contact_name']);

        // 4. Consistencia en actualización (UpdateSupplierRequest)
        $existing = Supplier::withoutGlobalScopes()
            ->where('business_id', $this->businessA->id)
            ->where('name', 'Insumos Persona Natural')
            ->firstOrFail();

        $this->actingAs($this->adminUser)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->putJson(route('suppliers.update', $existing), [
                'name' => 'Insumos Persona Natural',
                'identification_number' => '900.123.456-8',
                'phone' => '3109998877',
                'contact_name' => 'María Pérez',
                'is_active' => 1,
            ])
            ->assertRedirect(route('suppliers.index'));

        $this->assertSame('900123456-8', $existing->fresh()->identification_number);

        $this->actingAs($this->adminUser)
            ->withSession(['current_business_id' => $this->businessA->id])
            ->putJson(route('suppliers.update', $existing), [
                'name' => 'Insumos Persona Natural',
                'identification_number' => 'hola',
                'phone' => 'hola',
                'contact_name' => '12345',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['identification_number', 'phone', 'contact_name']);
    }
}
