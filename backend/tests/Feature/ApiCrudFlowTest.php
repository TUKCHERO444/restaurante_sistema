<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\Usuario;
use App\Models\Categoria;
use App\Models\Plato;
use App\Models\Cliente;
use App\Models\Area;
use App\Models\Mesa;
use App\Models\Pedido;
use App\Models\Configuracion;
use App\Models\SerieDocumento;
use Illuminate\Foundation\Testing\RefreshDatabase;

class ApiCrudFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->usuario = Usuario::factory()->create([
            'correo' => 'test@restaurante.com',
            'contrasena' => bcrypt('password123'),
            'rol' => 'administrador',
        ]);
        $this->actingAs($this->usuario, 'sanctum');
    }

    // =========================================================================
    // API: Configuraciones CRUD
    // =========================================================================
    public function test_api_configuraciones_crud_flow()
    {
        // CREATE
        $response = $this->postJson('/api/v1/configuraciones', [
            'clave' => 'empresa_nombre',
            'valor' => 'Mi Restaurante S.A.C.',
        ]);
        $response->assertStatus(201);
        $this->assertDatabaseHas('configuraciones', ['clave' => 'empresa_nombre']);

        $config = Configuracion::where('clave', 'empresa_nombre')->first();

        // READ
        $response = $this->getJson("/api/v1/configuraciones/{$config->id}");
        $response->assertStatus(200)->assertJson(['clave' => 'empresa_nombre']);

        // UPDATE
        $response = $this->putJson("/api/v1/configuraciones/{$config->id}", [
            'clave' => 'empresa_nombre',
            'valor' => 'Nuevo Nombre S.A.C.',
        ]);
        $response->assertStatus(200);
        $this->assertDatabaseHas('configuraciones', ['valor' => 'Nuevo Nombre S.A.C.']);

        // DELETE
        $response = $this->deleteJson("/api/v1/configuraciones/{$config->id}");
        $response->assertStatus(204);
        $this->assertDatabaseMissing('configuraciones', ['id' => $config->id]);
    }

    // =========================================================================
    // API: Categorías CRUD
    // =========================================================================
    public function test_api_categorias_crud_flow()
    {
        // CREATE
        $response = $this->postJson('/api/v1/categorias', [
            'nombre' => 'Bebidas',
            'activo' => true,
        ]);
        $response->assertStatus(201);
        $this->assertDatabaseHas('categorias', ['nombre' => 'Bebidas']);

        $categoria = Categoria::where('nombre', 'Bebidas')->first();

        // UPDATE
        $response = $this->putJson("/api/v1/categorias/{$categoria->id}", [
            'nombre' => 'Bebidas Frías',
            'activo' => true,
        ]);
        $response->assertStatus(200);
        $this->assertDatabaseHas('categorias', ['nombre' => 'Bebidas Frías']);

        // DELETE
        $response = $this->deleteJson("/api/v1/categorias/{$categoria->id}");
        $response->assertStatus(204);
        $this->assertDatabaseMissing('categorias', ['id' => $categoria->id]);
    }

    // =========================================================================
    // API: Validaciones de formularios
    // =========================================================================
    public function test_api_validaciones_configuracion()
    {
        Configuracion::create(['clave' => 'test_key', 'valor' => 'valor1']);

        // Clave duplicada
        $response = $this->postJson('/api/v1/configuraciones', [
            'clave' => 'test_key',
            'valor' => 'valor2',
        ]);
        $response->assertStatus(422)->assertJsonValidationErrors('clave');
    }

    public function test_api_validaciones_producto()
    {
        // Categoría inexistente + precio negativo
        $response = $this->postJson('/api/v1/productos', [
            'categoria_id' => 999,
            'nombre' => 'Producto Test',
            'precio' => -10,
        ]);
        $response->assertStatus(422)->assertJsonValidationErrors(['categoria_id', 'precio']);
    }

    public function test_api_validaciones_cliente()
    {
        Cliente::create([
            'nombre' => 'Cliente Existente',
            'tipo_documento' => 'DNI',
            'numero_documento' => '87654321',
        ]);

        // Número de documento duplicado
        $response = $this->postJson('/api/v1/clientes', [
            'nombre' => 'Cliente Duplicado',
            'tipo_documento' => 'DNI',
            'numero_documento' => '87654321',
        ]);
        $response->assertStatus(422)->assertJsonValidationErrors('numero_documento');
    }

    public function test_api_valida_formato_documento_segun_tipo()
    {
        $casos = [
            ['DNI', '1234567', 422],
            ['DNI', '123456789', 422],
            ['DNI', '1234567a', 422],
            ['RUC', '2012345678', 422],
            ['RUC', '20123456789', 201],
            ['CE', '12345678901', 201],
            ['PASAPORTE', '12345678902', 201],
        ];

        foreach ($casos as $i => [$tipo, $documento, $estado]) {
            $response = $this->postJson('/api/v1/clientes', [
                'nombre' => 'Cliente Prueba',
                'tipo_documento' => $tipo,
                'numero_documento' => $documento,
                'correo' => "cliente{$i}@example.com",
                'telefono' => '999888777',
            ]);

            $response->assertStatus($estado, "Caso {$tipo} {$documento}");
            if ($estado === 422) {
                $response->assertJsonValidationErrors('numero_documento');
            }
        }
    }

    public function test_api_valida_nombre_correo_y_telefono()
    {
        $response = $this->postJson('/api/v1/clientes', [
            'nombre' => 'Cliente 123',
            'tipo_documento' => 'DNI',
            'numero_documento' => '12345678',
            'correo' => 'correo-invalido',
            'telefono' => '12345',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['nombre', 'correo', 'telefono']);

        $response = $this->postJson('/api/v1/clientes', [
            'nombre' => 'Cliente Válido',
            'tipo_documento' => 'DNI',
            'numero_documento' => '12345679',
            'correo' => 'cliente2@example.com',
            'telefono' => '899888777',
        ]);

        $response->assertStatus(422)->assertJsonValidationErrors('telefono');

        $response = $this->postJson('/api/v1/clientes', [
            'nombre' => 'Cliente Válido',
            'tipo_documento' => 'DNI',
            'numero_documento' => '12345678',
            'correo' => 'cliente@example.com',
            'telefono' => '999888777',
        ]);

        $response->assertStatus(201);
    }

    // =========================================================================
    // API: Flujo completo de Pedido con checkout
    // =========================================================================
    public function test_api_pedido_checkout_flujo()
    {
        $categoria = Categoria::create(['nombre' => 'Platos', 'activo' => true]);
        $plato = Plato::create([
            'categoria_id' => $categoria->id,
            'nombre' => 'Pollo a la Brasa',
            'precio_venta' => 45.00,
        ]);

        // Crear caja abierta
        $caja = \App\Models\Caja::create([
            'usuario_id' => $this->usuario->id,
            'apertura_en' => now(),
            'monto_apertura' => 100.00,
            'estado' => 'abierta',
        ]);

        // Crear pedido
        $pedido = Pedido::create([
            'usuario_id' => $this->usuario->id,
            'caja_id' => $caja->id,
            'nombre_cliente' => 'Público General',
            'estado' => 'pendiente',
        ]);

        // Agregar detalle
        $response = $this->postJson("/api/v1/pedidos/{$pedido->id}/detalles", [
            'plato_id' => $plato->id,
            'cantidad' => 2,
        ]);
        $response->assertStatus(201);

        // KDS: el cobro sólo se permite cuando las líneas fueron entregadas.
        $pedido->detalles()->update(['estado' => 'servido']);

        // Checkout
        $response = $this->postJson("/api/v1/pedidos/{$pedido->id}/checkout", [
            'tipo_comprobante' => 'ticket',
            'metodo_pago' => 'efectivo',
            'monto_recibido' => 106.20,
        ]);
        $response->assertStatus(200);

        // Los platos no manejan stock: la venta no descuenta insumos.
        $this->assertDatabaseHas('pedido_detalles', [
            'pedido_id' => $pedido->id,
            'plato_id' => $plato->id,
            'cantidad' => 2,
        ]);

        // Verificar pedido completado
        $pedido->refresh();
        $this->assertEquals('completada', $pedido->estado);
    }

    // =========================================================================
    // API: Listado y paginación
    // =========================================================================
    public function test_api_paginacion()
    {
        Categoria::factory()->count(20)->create();

        $response = $this->getJson('/api/v1/categorias');
        $response->assertStatus(200);
        $response->assertJsonStructure([
            'data' => [],
            'links' => [],
            'current_page' => [],
            'per_page' => [],
            'total' => [],
        ]);
    }
}
