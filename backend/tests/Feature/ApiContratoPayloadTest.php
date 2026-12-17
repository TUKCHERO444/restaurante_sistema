<?php

namespace Tests\Feature;

use App\Models\Caja;
use App\Models\Categoria;
use App\Models\Gasto;
use App\Models\Mesa;
use App\Models\Pedido;
use App\Models\Plato;
use App\Models\Producto;
use App\Models\SerieDocumento;
use App\Models\Usuario;
use App\Services\Cloudinary\CloudinaryImageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Mockery;
use Tests\TestCase;

/**
 * Contrato de payloads entre el frontend y la API.
 *
 * Regla: el cliente sólo envía datos que captura el usuario. El servidor
 * deriva identidad, fechas, estados, totales y correlativos. Estos tests
 * fallan si alguna regla vuelve a exigir un campo derivado (causa típica
 * de los 422). Ver docs/CONTRATO_API_FRONTEND.md.
 */
class ApiContratoPayloadTest extends TestCase
{
    use RefreshDatabase;

    private Usuario $usuario;

    protected function setUp(): void
    {
        parent::setUp();

        $this->usuario = Usuario::factory()->create();
        $this->actingAs($this->usuario, 'sanctum');
    }

    public function test_abrir_caja_solo_envia_monto_y_el_servidor_deriva_usuario_y_fecha(): void
    {
        $response = $this->postJson('/api/v1/cajas', [
            'monto_apertura' => 150.00,
        ]);

        $response->assertCreated()
            ->assertJsonPath('usuario_id', $this->usuario->id)
            ->assertJsonPath('estado', 'abierta');

        $caja = Caja::firstOrFail();
        $this->assertSame($this->usuario->id, $caja->usuario_id);
        $this->assertNotNull($caja->apertura_en);
    }

    public function test_no_se_puede_abrir_dos_cajas_del_mismo_usuario(): void
    {
        Caja::create([
            'usuario_id' => $this->usuario->id,
            'apertura_en' => now(),
            'monto_apertura' => 100.00,
            'estado' => 'abierta',
        ]);

        $this->postJson('/api/v1/cajas', ['monto_apertura' => 50.00])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Ya tiene una caja abierta. Ciérrela antes de abrir otra.');
    }

    public function test_listado_de_cajas_muestra_primero_la_mas_reciente(): void
    {
        Caja::create([
            'usuario_id' => $this->usuario->id,
            'apertura_en' => now()->subDays(2),
            'cierre_en' => now()->subDay(),
            'monto_apertura' => 100.00,
            'monto_cierre' => 100.00,
            'estado' => 'cerrada',
        ]);

        $abierta = Caja::create([
            'usuario_id' => $this->usuario->id,
            'apertura_en' => now(),
            'monto_apertura' => 200.00,
            'estado' => 'abierta',
        ]);

        $this->getJson('/api/v1/cajas')
            ->assertOk()
            ->assertJsonPath('data.0.id', $abierta->id)
            ->assertJsonPath('data.0.estado', 'abierta');
    }

    public function test_cerrar_caja_calcula_esperado_y_diferencia(): void
    {
        $caja = Caja::create([
            'usuario_id' => $this->usuario->id,
            'apertura_en' => now(),
            'monto_apertura' => 100.00,
            'estado' => 'abierta',
        ]);

        Pedido::create([
            'usuario_id' => $this->usuario->id,
            'caja_id' => $caja->id,
            'estado' => 'completada',
            'metodo_pago' => 'efectivo',
            'total' => 50.00,
        ]);

        Gasto::create([
            'concepto' => 'Insumos',
            'monto' => 10.00,
            'usuario_id' => $this->usuario->id,
            'caja_id' => $caja->id,
        ]);

        $response = $this->postJson("/api/v1/cajas/{$caja->id}/cerrar", [
            'monto_cierre' => 145.00,
        ]);

        $response->assertOk()->assertJsonPath('estado', 'cerrada');

        $caja->refresh();
        $this->assertEquals(140.00, (float) $caja->monto_esperado); // 100 + 50 - 10
        $this->assertEquals(5.00, (float) $caja->diferencia);        // 145 - 140
        $this->assertNotNull($caja->cierre_en);

        // Cerrar dos veces debe ser un error de negocio, no un 500.
        $this->postJson("/api/v1/cajas/{$caja->id}/cerrar", ['monto_cierre' => 145.00])
            ->assertStatus(422);
    }

    public function test_crear_pedido_no_requiere_usuario_id(): void
    {
        $response = $this->postJson('/api/v1/pedidos', [
            'nombre_cliente' => 'Mesa 1',
            'tipo_comprobante' => 'ticket',
            'metodo_pago' => 'efectivo',
        ]);

        $response->assertCreated()
            ->assertJsonPath('usuario_id', $this->usuario->id);
    }

    public function test_registrar_gasto_usa_la_caja_abierta_del_usuario(): void
    {
        $caja = Caja::create([
            'usuario_id' => $this->usuario->id,
            'apertura_en' => now(),
            'monto_apertura' => 100.00,
            'estado' => 'abierta',
        ]);

        $response = $this->postJson('/api/v1/gastos', [
            'concepto' => 'Insumos',
            'monto' => 25.00,
        ]);

        $response->assertCreated();
        $this->assertDatabaseHas('gastos', [
            'concepto' => 'Insumos',
            'usuario_id' => $this->usuario->id,
            'caja_id' => $caja->id,
        ]);
    }

    public function test_registrar_gasto_sin_caja_abierta_devuelve_422(): void
    {
        $this->postJson('/api/v1/gastos', [
            'concepto' => 'Insumos',
            'monto' => 25.00,
        ])->assertStatus(422)->assertJsonStructure(['message']);
    }

    public function test_movimiento_inventario_deriva_usuario_y_stock(): void
    {
        $producto = Producto::factory()->create([
            'categoria_id' => Categoria::factory(),
            'stock' => 10,
        ]);

        $response = $this->postJson('/api/v1/movimientos-inventario', [
            'producto_id' => $producto->id,
            'tipo' => 'compra',
            'cantidad' => 5,
        ]);

        $response->assertCreated()
            ->assertJsonPath('usuario_id', $this->usuario->id)
            ->assertJsonPath('stock_anterior', 10)
            ->assertJsonPath('stock_nuevo', 15);

        $this->assertSame(15, $producto->fresh()->stock);
    }

    public function test_nota_credito_genera_serie_y_correlativo(): void
    {
        $pedido = Pedido::create([
            'usuario_id' => $this->usuario->id,
            'estado' => 'completada',
            'tipo_comprobante' => 'boleta',
            'serie' => 'B001',
            'correlativo' => 1,
            'subtotal' => 100.00,
            'igv' => 18.00,
            'total' => 118.00,
        ]);

        SerieDocumento::create([
            'codigo_documento' => '07',
            'tipo_documento' => 'nota_credito_boleta',
            'serie' => 'BC01',
            'ultimo_numero' => 0,
            'activo' => true,
        ]);

        $response = $this->postJson('/api/v1/notas-credito', [
            'pedido_id' => $pedido->id,
            'codigo_motivo' => '01',
            'descripcion_motivo' => 'Anulación de la operación',
        ]);

        $response->assertCreated()
            ->assertJsonPath('serie', 'BC01')
            ->assertJsonPath('correlativo', 1)
            ->assertJsonPath('usuario_id', $this->usuario->id);
    }

    public function test_nota_credito_rechaza_pedido_sin_comprobante_electronico(): void
    {
        $pedido = Pedido::create([
            'usuario_id' => $this->usuario->id,
            'estado' => 'completada',
            'tipo_comprobante' => 'ticket',
        ]);

        $this->postJson('/api/v1/notas-credito', [
            'pedido_id' => $pedido->id,
            'codigo_motivo' => '01',
            'descripcion_motivo' => 'Anulación de la operación',
        ])->assertStatus(422);
    }

    public function test_resumen_diario_genera_identificador_y_totales(): void
    {
        Pedido::create([
            'usuario_id' => $this->usuario->id,
            'estado' => 'completada',
            'tipo_comprobante' => 'boleta',
            'total' => 118.00,
        ]);

        $hoy = now()->toDateString();

        $response = $this->postJson('/api/v1/resumenes-diarios', [
            'fecha_referencia' => $hoy,
        ]);

        $response->assertCreated()
            ->assertJsonPath('identificador', 'RC-'.now()->format('Ymd').'-1')
            ->assertJsonPath('total_documentos', 1)
            ->assertJsonPath('usuario_id', $this->usuario->id);

        // Segundo resumen para la misma fecha: error de negocio.
        $this->postJson('/api/v1/resumenes-diarios', ['fecha_referencia' => $hoy])
            ->assertStatus(422);
    }

    public function test_crear_categoria_acepta_imagen_y_activo_como_texto(): void
    {
        $cloudinary = $this->mock(CloudinaryImageService::class);
        $secureUrl = 'https://res.cloudinary.com/drm3cfpnm/image/upload/v1758000000/restaurante_categorias/postres.jpg';

        $cloudinary->shouldReceive('subir')
            ->once()
            ->with(Mockery::any(), 'restaurante_categorias')
            ->andReturn($secureUrl);

        $response = $this->post('/api/v1/categorias', [
            'nombre' => 'Postres',
            'activo' => 'true',
            'imagen' => $this->imagenPng('postres.png'),
        ], ['Accept' => 'application/json']);

        $response->assertCreated()
            ->assertJsonPath('nombre', 'Postres')
            ->assertJsonPath('activo', true)
            ->assertJsonPath('imagen', $secureUrl);

        $cloudinary->shouldHaveReceived('subir')->once();
    }

    public function test_crear_producto_acepta_imagen_y_booleanos_como_texto(): void
    {
        $cloudinary = $this->mock(CloudinaryImageService::class);
        $secureUrl = 'https://res.cloudinary.com/drm3cfpnm/image/upload/v1758000000/restaurante_productos/lomo.jpg';
        $categoria = Categoria::factory()->create();

        $cloudinary->shouldReceive('subir')
            ->once()
            ->with(Mockery::any(), 'restaurante_productos')
            ->andReturn($secureUrl);

        $response = $this->post('/api/v1/productos', [
            'categoria_id' => (string) $categoria->id,
            'nombre' => 'Lomo saltado',
            'codigo' => '',
            'codigo_barras' => '',
            'precio' => '25.90',
            'precio_promocional' => '',
            'costo' => '',
            'stock' => '10',
            'vendible' => 'true',
            'activo' => 'true',
            'recomendado_chef' => 'false',
            'nuevo' => 'false',
            'imagen' => $this->imagenPng('lomo.png'),
        ], ['Accept' => 'application/json']);

        $response->assertCreated()
            ->assertJsonPath('nombre', 'Lomo saltado')
            ->assertJsonPath('activo', true)
            ->assertJsonPath('recomendado_chef', false)
            ->assertJsonPath('imagen', $secureUrl);

        $producto = Producto::where('nombre', 'Lomo saltado')->firstOrFail();
        $this->assertSame($secureUrl, $producto->imagen);

        $cloudinary->shouldHaveReceived('subir')->once();
    }

    public function test_crear_plato_acepta_imagen_y_activo_como_texto(): void
    {
        $cloudinary = $this->mock(CloudinaryImageService::class);
        $secureUrl = 'https://res.cloudinary.com/drm3cfpnm/image/upload/v1758000000/restaurante_platos/ceviche.jpg';
        $categoria = Categoria::factory()->create();

        $cloudinary->shouldReceive('subir')
            ->once()
            ->with(Mockery::any(), 'restaurante_platos')
            ->andReturn($secureUrl);

        $response = $this->post('/api/v1/platos', [
            'categoria_id' => (string) $categoria->id,
            'nombre' => 'Ceviche clasico',
            'precio_venta' => '25.90',
            'activo' => 'true',
            'imagen' => $this->imagenPng('ceviche.png'),
        ], ['Accept' => 'application/json']);

        $response->assertCreated()
            ->assertJsonPath('nombre', 'Ceviche clasico')
            ->assertJsonPath('activo', true)
            ->assertJsonPath('imagen', $secureUrl);

        $plato = Plato::where('nombre', 'Ceviche clasico')->firstOrFail();
        $this->assertSame($secureUrl, $plato->imagen);

        $cloudinary->shouldHaveReceived('subir')->once();
    }

    public function test_actualizar_producto_reemplaza_la_imagen(): void
    {
        $categoria = Categoria::factory()->create();
        $producto = Producto::factory()->create([
            'categoria_id' => $categoria->id,
            'imagen' => 'https://res.cloudinary.com/drm3cfpnm/image/upload/v1/restaurante_productos/lomo.jpg',
        ]);

        $cloudinary = $this->mock(CloudinaryImageService::class);
        $secureUrl = 'https://res.cloudinary.com/drm3cfpnm/image/upload/v1758000000/restaurante_productos/lomo-nueva.jpg';

        $cloudinary->shouldReceive('subir')
            ->once()
            ->with(Mockery::any(), 'restaurante_productos')
            ->andReturn($secureUrl);

        $cloudinary->shouldReceive('eliminar')->once()->with('https://res.cloudinary.com/drm3cfpnm/image/upload/v1/restaurante_productos/lomo.jpg');

        $response = $this->put("/api/v1/productos/{$producto->id}", [
            'categoria_id' => (string) $categoria->id,
            'nombre' => 'Lomo saltado',
            'codigo' => '',
            'codigo_barras' => '',
            'precio' => '25.90',
            'precio_promocional' => '',
            'costo' => '',
            'stock' => '10',
            'vendible' => 'false',
            'activo' => 'true',
            'recomendado_chef' => 'false',
            'nuevo' => 'false',
            'imagen' => $this->imagenPng('lomo-nueva.png'),
        ], ['Accept' => 'application/json']);

        $response->assertOk()
            ->assertJsonPath('imagen', $secureUrl);

        $this->assertSame($secureUrl, $producto->fresh()->imagen);

        $cloudinary->shouldHaveReceived('subir')->once();
        $cloudinary->shouldHaveReceived('eliminar')->once();
    }

    public function test_actualizar_producto_mantiene_la_imagen_cuando_no_se_envia(): void
    {
        $categoria = Categoria::factory()->create();
        $producto = Producto::factory()->create([
            'categoria_id' => $categoria->id,
            'imagen' => 'https://res.cloudinary.com/drm3cfpnm/image/upload/v1/restaurante_productos/lomo.jpg',
        ]);

        $cloudinary = $this->mock(CloudinaryImageService::class);

        $response = $this->put("/api/v1/productos/{$producto->id}", [
            'categoria_id' => (string) $categoria->id,
            'nombre' => 'Lomo saltado',
            'codigo' => '',
            'codigo_barras' => '',
            'precio' => '25.90',
            'precio_promocional' => '',
            'costo' => '',
            'stock' => '10',
            'vendible' => 'false',
            'activo' => 'true',
            'recomendado_chef' => 'false',
            'nuevo' => 'false',
        ], ['Accept' => 'application/json']);

        $response->assertOk()
            ->assertJsonPath('imagen', 'https://res.cloudinary.com/drm3cfpnm/image/upload/v1/restaurante_productos/lomo.jpg');

        $cloudinary->shouldNotHaveReceived('subir');
    }

    public function test_eliminar_producto_elimina_la_imagen_en_cloudinary(): void
    {
        $categoria = Categoria::factory()->create();
        $producto = Producto::factory()->create([
            'categoria_id' => $categoria->id,
            'imagen' => 'https://res.cloudinary.com/drm3cfpnm/image/upload/v1/restaurante_productos/lomo.jpg',
        ]);

        $cloudinary = $this->mock(CloudinaryImageService::class);
        $cloudinary->shouldReceive('eliminar')->once()->with('https://res.cloudinary.com/drm3cfpnm/image/upload/v1/restaurante_productos/lomo.jpg');

        $this->deleteJson("/api/v1/productos/{$producto->id}")
            ->assertNoContent();

        $cloudinary->shouldHaveReceived('eliminar')->once();
    }

    public function test_no_eliminar_categoria_con_productos(): void
    {
        $categoria = Categoria::factory()->create();
        Producto::factory()->create(['categoria_id' => $categoria->id]);

        $this->deleteJson("/api/v1/categorias/{$categoria->id}")
            ->assertStatus(422)
            ->assertJsonPath(
                'message',
                'No se puede eliminar: la categoría tiene productos asociados.',
            );
    }

    public function test_toggle_producto_existe_en_la_api(): void
    {
        $producto = Producto::factory()->create([
            'categoria_id' => Categoria::factory(),
            'activo' => true,
        ]);

        $this->postJson("/api/v1/productos/{$producto->id}/toggle")
            ->assertOk()
            ->assertJsonPath('activo', false);
    }

    public function test_pos_suma_cantidad_si_el_plato_ya_esta_en_la_orden(): void
    {
        $mesa = Mesa::factory()->create(['estado' => 'libre']);
        $plato = Plato::factory()->create(['precio_venta' => 12.50]);

        $this->postJson("/api/v1/pos/pedido/{$mesa->id}/agregar", [
            'plato_id' => $plato->id,
        ])->assertOk();

        $this->postJson("/api/v1/pos/pedido/{$mesa->id}/agregar", [
            'plato_id' => $plato->id,
        ])->assertOk();

        $pedido = Pedido::where('mesa_id', $mesa->id)
            ->where('estado', 'pendiente')
            ->firstOrFail();

        $this->assertSame(1, $pedido->detalles()->count());
        $this->assertSame(2, (int) $pedido->detalles()->first()->cantidad);
        $this->assertSame(25.0, (float) $pedido->total);
    }

    public function test_pos_no_duplica_lineas_con_nota_de_cocina(): void
    {
        $mesa = Mesa::factory()->create(['estado' => 'libre']);
        $plato = Plato::factory()->create(['precio_venta' => 10.00]);

        $this->postJson("/api/v1/pos/pedido/{$mesa->id}/agregar", [
            'plato_id' => $plato->id,
        ])->assertOk();

        $pedido = Pedido::where('mesa_id', $mesa->id)->firstOrFail();
        $pedido->detalles()->update(['nota' => 'Sin cebolla']);

        $this->postJson("/api/v1/pos/pedido/{$mesa->id}/agregar", [
            'plato_id' => $plato->id,
        ])->assertOk();

        $this->assertSame(2, $pedido->detalles()->count());
        $this->assertSame(1, (int) $pedido->detalles()->where('nota', 'Sin cebolla')->first()->cantidad);
    }

    public function test_pos_no_valida_stock_porque_los_platos_no_lo_tienen(): void
    {
        $mesa = Mesa::factory()->create(['estado' => 'libre']);
        $plato = Plato::factory()->create(['precio_venta' => 10.00]);

        $this->postJson("/api/v1/pos/pedido/{$mesa->id}/agregar", [
            'plato_id' => $plato->id,
            'cantidad' => 2,
        ])->assertOk();

        $this->postJson("/api/v1/pos/pedido/{$mesa->id}/agregar", [
            'plato_id' => $plato->id,
            'cantidad' => 2,
        ])->assertOk();

        $pedido = Pedido::where('mesa_id', $mesa->id)->firstOrFail();
        $this->assertSame(1, $pedido->detalles()->count());
        $this->assertSame(4, (int) $pedido->detalles()->first()->cantidad);
    }

    public function test_api_pedidos_tambien_suma_cantidad_del_mismo_plato(): void
    {
        $pedido = Pedido::create([
            'usuario_id' => $this->usuario->id,
            'estado' => 'pendiente',
            'tipo_comprobante' => 'ticket',
        ]);
        $plato = Plato::factory()->create(['precio_venta' => 8.00]);

        $this->postJson("/api/v1/pedidos/{$pedido->id}/detalles", [
            'plato_id' => $plato->id,
            'cantidad' => 1,
        ])->assertCreated();

        $this->postJson("/api/v1/pedidos/{$pedido->id}/detalles", [
            'plato_id' => $plato->id,
            'cantidad' => 2,
        ])->assertOk();

        $this->assertSame(1, $pedido->detalles()->count());
        $this->assertSame(3, (int) $pedido->detalles()->first()->cantidad);
    }

    public function test_pos_expone_mesas_libres_en_un_endpoint_aparte(): void
    {
        $mesa = Mesa::factory()->create(['estado' => 'libre']);
        $libre = Mesa::factory()->create(['estado' => 'libre']);
        $ocupada = Mesa::factory()->create(['estado' => 'ocupada']);

        Pedido::create([
            'mesa_id' => $ocupada->id,
            'usuario_id' => $this->usuario->id,
            'estado' => 'pendiente',
        ]);

        // El detalle de la mesa ya no arrastra todas las mesas libres.
        $this->getJson("/api/v1/pos/mesa/{$mesa->id}")
            ->assertOk()
            ->assertJsonMissingPath('mesasLibres');

        $ids = collect(
            $this->getJson("/api/v1/pos/mesa/{$mesa->id}/mesas-libres")->json(),
        )->pluck('id');

        $this->assertTrue($ids->contains($libre->id));
        $this->assertFalse($ids->contains($mesa->id));
        $this->assertFalse($ids->contains($ocupada->id));
    }

    /** PNG 1x1 válido para probar la regla `image` sin depender de GD. */
    private function imagenPng(string $nombre): UploadedFile
    {
        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=',
        );

        return UploadedFile::fake()->createWithContent($nombre, $png);
    }
}
