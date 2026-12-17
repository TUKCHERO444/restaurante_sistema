<?php

namespace Tests\Feature;

use App\Models\Mesa;
use App\Models\Pedido;
use App\Models\PedidoDetalle;
use App\Models\Plato;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CocinaKdsTest extends TestCase
{
    use RefreshDatabase;

    private function usuario(string $rol): Usuario
    {
        return Usuario::factory()->create(['rol' => $rol]);
    }

    private function pedido(array $atributos = []): Pedido
    {
        return Pedido::factory()->create([
            'usuario_id' => $this->usuario('mozo')->id,
            ...$atributos,
        ]);
    }

    private function linea(Pedido $pedido, array $atributos = []): PedidoDetalle
    {
        return PedidoDetalle::factory()->create([
            'pedido_id' => $pedido->id,
            'plato_id' => Plato::factory()->create()->id,
            ...$atributos,
        ]);
    }

    public function test_la_cola_muestra_solo_lineas_activas_y_ordena_por_prioridad_y_antiguedad(): void
    {
        $cocina = $this->usuario('cocina');

        $normal = $this->pedido();
        $lineaNormal = $this->linea($normal, [
            'estado' => 'pendiente',
            'enviado_en' => now()->subMinutes(30),
        ]);

        $urgente = $this->pedido();
        $lineaUrgente = $this->linea($urgente, [
            'estado' => 'en_cocina',
            'enviado_en' => now()->subMinutes(5),
            'prioridad' => 1,
        ]);

        $completado = $this->pedido(['estado' => 'completada']);
        $this->linea($completado, ['estado' => 'servido']);

        $servida = $this->pedido();
        $this->linea($servida, ['estado' => 'servido']);

        $response = $this->actingAs($cocina, 'sanctum')
            ->getJson('/api/v1/cocina/cola')
            ->assertOk()
            ->assertJsonPath('pedidos.0.id', $urgente->id)
            ->assertJsonPath('pedidos.0.prioridad', 1)
            ->assertJsonPath('pedidos.1.id', $normal->id)
            ->assertJsonPath('resumen.pendientes', 1)
            ->assertJsonPath('resumen.en_cocina', 1)
            ->assertJsonPath('resumen.preparados', 0);

        $ids = collect($response->json('pedidos'))->pluck('id');
        $this->assertFalse($ids->contains($completado->id));
        $this->assertFalse($ids->contains($servida->id));

        $detalle = $response->json('pedidos.0.detalles.0');
        $this->assertSame($lineaUrgente->id, $detalle['id']);
        $this->assertArrayNotHasKey('precio', $detalle);
        $this->assertArrayNotHasKey('costo', $detalle);

        $this->assertSame($lineaNormal->estado, 'pendiente');
    }

    public function test_la_cola_devuelve_comandas_en_un_batch_paginado(): void
    {
        $cocina = $this->usuario('cocina');

        for ($i = 0; $i < 10; $i++) {
            $pedido = $this->pedido();
            $this->linea($pedido, ['estado' => 'pendiente', 'enviado_en' => now()]);
        }

        $primeraPagina = $this->actingAs($cocina, 'sanctum')
            ->getJson('/api/v1/cocina/cola?page=1&per_page=9')
            ->assertOk();

        $this->assertCount(9, $primeraPagina->json('pedidos'));
        $this->assertSame(1, $primeraPagina->json('meta.current_page'));
        $this->assertSame(2, $primeraPagina->json('meta.last_page'));
        $this->assertSame(10, $primeraPagina->json('meta.total'));

        $this->actingAs($cocina, 'sanctum')
            ->getJson('/api/v1/cocina/cola?page=2&per_page=9')
            ->assertOk()
            ->assertJsonCount(1, 'pedidos');
    }

    public function test_el_contador_usa_la_fecha_de_creacion_si_falta_enviado_en(): void
    {
        $cocina = $this->usuario('cocina');
        $pedido = $this->pedido();
        $linea = $this->linea($pedido);

        // Simula una línea heredada creada antes de existir `enviado_en`.
        $linea->forceFill([
            'enviado_en' => null,
            'creado_en' => now()->subMinutes(25),
        ])->saveQuietly();

        $response = $this->actingAs($cocina, 'sanctum')
            ->getJson('/api/v1/cocina/cola')
            ->assertOk()
            ->assertJsonPath('pedidos.0.id', $pedido->id);

        $this->assertNotNull($response->json('pedidos.0.linea_mas_antigua_en'));
        $this->assertGreaterThanOrEqual(
            1500,
            $response->json('pedidos.0.detalles.0.espera_segundos'),
        );
    }

    public function test_filtra_la_cola_por_origen(): void
    {
        $cocina = $this->usuario('cocina');
        $mesa = Mesa::factory()->create();
        $pedidoMesa = $this->pedido(['mesa_id' => $mesa->id]);
        $this->linea($pedidoMesa);

        $pedidoMostrador = $this->pedido();
        $this->linea($pedidoMostrador);

        $this->actingAs($cocina, 'sanctum')
            ->getJson('/api/v1/cocina/cola?origen=mesa')
            ->assertOk()
            ->assertJsonCount(1, 'pedidos')
            ->assertJsonPath('pedidos.0.id', $pedidoMesa->id);

        $this->getJson('/api/v1/cocina/cola?origen=mostrador')
            ->assertOk()
            ->assertJsonCount(1, 'pedidos')
            ->assertJsonPath('pedidos.0.id', $pedidoMostrador->id);
    }

    public function test_iniciar_y_marcar_preparado_son_idempotentes_y_auditados(): void
    {
        $cocina = $this->usuario('cocina');
        $pedido = $this->pedido();
        $linea = $this->linea($pedido);

        $this->actingAs($cocina, 'sanctum')
            ->postJson("/api/v1/cocina/detalle/{$linea->id}/iniciar")
            ->assertOk()
            ->assertJsonPath('detalle.estado', 'en_cocina')
            ->assertJsonPath('resumen.en_cocina', 1);

        $linea->refresh();
        $this->assertNotNull($linea->inicio_en);
        $this->assertDatabaseHas('pedido_detalle_eventos', [
            'pedido_detalle_id' => $linea->id,
            'estado_anterior' => 'pendiente',
            'estado_nuevo' => 'en_cocina',
            'usuario_id' => $cocina->id,
            'origen' => 'kds',
        ]);

        $this->postJson("/api/v1/cocina/detalle/{$linea->id}/iniciar")->assertOk();
        $this->assertDatabaseCount('pedido_detalle_eventos', 1);

        $this->postJson("/api/v1/cocina/detalle/{$linea->id}/preparado")
            ->assertOk()
            ->assertJsonPath('detalle.estado', 'preparado')
            ->assertJsonPath('resumen.preparados', 1);

        $linea->refresh();
        $this->assertNotNull($linea->preparado_en);
        $this->assertSame($cocina->id, $linea->preparado_por_id);
    }

    public function test_roles_limitan_las_acciones_de_cocina_y_entrega(): void
    {
        $pedido = $this->pedido();
        $linea = $this->linea($pedido, ['estado' => 'preparado', 'preparado_en' => now()]);

        $this->actingAs($this->usuario('mozo'), 'sanctum')
            ->postJson("/api/v1/cocina/detalle/{$linea->id}/iniciar")
            ->assertForbidden();

        $this->actingAs($this->usuario('cocina'), 'sanctum')
            ->postJson("/api/v1/pos/detalle/{$linea->id}/entregar")
            ->assertForbidden();

        $this->actingAs($this->usuario('mozo'), 'sanctum')
            ->postJson("/api/v1/pos/detalle/{$linea->id}/entregar")
            ->assertOk()
            ->assertJsonPath('detalle.estado', 'servido');

        $linea->refresh();
        $this->assertNotNull($linea->servido_en);
    }

    public function test_un_pedido_con_lineas_sin_entregar_no_se_puede_cobrar(): void
    {
        $admin = $this->usuario('administrador');
        $pedido = $this->pedido();
        $this->linea($pedido);
        $this->linea($pedido, ['estado' => 'servido']);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/pos/pedido/{$pedido->id}/cobrar", [
                'tipo_comprobante' => 'ticket',
                'metodo_pago' => 'efectivo',
                'nombre_cliente' => 'Público general',
                'monto_recibido' => 100,
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'No se puede cobrar: quedan 1 platos sin entregar.')
            ->assertJsonCount(1, 'detalles_pendientes')
            ->assertJsonPath('detalles_pendientes.0.estado', 'pendiente');

        $this->assertSame('pendiente', $pedido->fresh()->estado);
    }

    public function test_el_cobro_se_libera_cuando_todas_las_lineas_fueron_servidas(): void
    {
        $admin = $this->usuario('administrador');
        $pedido = $this->pedido();
        $this->linea($pedido, ['estado' => 'servido', 'precio' => 50, 'cantidad' => 1]);
        $this->linea($pedido, ['estado' => 'servido', 'precio' => 30, 'cantidad' => 1]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/pos/pedido/{$pedido->id}/cobrar", [
                'tipo_comprobante' => 'ticket',
                'metodo_pago' => 'efectivo',
                'nombre_cliente' => 'Público general',
                'monto_recibido' => 80,
            ])
            ->assertOk()
            ->assertJsonPath('pedido.estado', 'completada')
            ->assertJsonPath('pedido.monto_recibido', '80.00')
            ->assertJsonPath('pedido.vuelto', '0.00');
    }

    public function test_no_se_editan_lineas_que_ya_estan_en_cocina(): void
    {
        $admin = $this->usuario('administrador');
        $pedido = $this->pedido();
        $linea = $this->linea($pedido, ['estado' => 'en_cocina', 'inicio_en' => now()]);
        $cantidadInicial = $linea->cantidad;

        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/pos/detalle/{$linea->id}/cantidad", ['cantidad' => 3])
            ->assertStatus(422)
            ->assertJsonPath('message', 'La línea ya está en cocina; no se puede modificar.');

        $this->putJson("/api/v1/pos/detalle/{$linea->id}/nota", ['nota' => 'sin sal'])
            ->assertStatus(422);

        $this->deleteJson("/api/v1/pos/detalle/{$linea->id}")
            ->assertStatus(422);

        $this->putJson("/api/v1/pedidos/{$pedido->id}/detalles/{$linea->id}", ['cantidad' => 5])
            ->assertStatus(422);

        $this->assertSame($cantidadInicial, $linea->fresh()->cantidad);
    }

    public function test_el_estado_no_se_puede_escribir_por_el_crud_generico(): void
    {
        $admin = $this->usuario('administrador');
        $pedido = $this->pedido();
        $linea = $this->linea($pedido);

        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/pedido-detalles/{$linea->id}", ['estado' => 'servido'])
            ->assertOk();

        $this->assertSame('pendiente', $linea->fresh()->estado);
    }

    public function test_la_cola_requiere_autenticacion_y_rol_autorizado(): void
    {
        $this->getJson('/api/v1/cocina/cola')->assertUnauthorized();

        $this->actingAs($this->usuario('cajero'), 'sanctum')
            ->getJson('/api/v1/cocina/cola')
            ->assertForbidden();
    }

    public function test_no_se_puede_marcar_preparado_sin_iniciar(): void
    {
        $cocina = $this->usuario('cocina');
        $linea = $this->linea($this->pedido());

        $this->actingAs($cocina, 'sanctum')
            ->postJson("/api/v1/cocina/detalle/{$linea->id}/preparado")
            ->assertStatus(422);

        $this->assertSame('pendiente', $linea->fresh()->estado);
        $this->assertDatabaseCount('pedido_detalle_eventos', 0);
    }

    public function test_la_prioridad_reordena_la_cola_y_la_valida_el_request(): void
    {
        $cocina = $this->usuario('cocina');
        $pedido = $this->pedido();
        $linea = $this->linea($pedido, ['enviado_en' => now()->subMinutes(10)]);

        $this->actingAs($cocina, 'sanctum')
            ->postJson("/api/v1/cocina/detalle/{$linea->id}/prioridad", ['prioridad' => 2])
            ->assertStatus(422);

        $this->postJson("/api/v1/cocina/detalle/{$linea->id}/prioridad", ['prioridad' => 1])
            ->assertOk();

        $this->assertSame(1, $linea->fresh()->prioridad);

        $this->getJson('/api/v1/cocina/cola')
            ->assertOk()
            ->assertJsonPath('pedidos.0.id', $pedido->id)
            ->assertJsonPath('pedidos.0.prioridad', 1);
    }

    public function test_las_acciones_masivas_de_cocina_actualizan_solo_lineas_elegibles(): void
    {
        $cocina = $this->usuario('cocina');
        $pedido = $this->pedido();
        $pendiente = $this->linea($pedido);
        $enCocina = $this->linea($pedido, ['estado' => 'en_cocina', 'inicio_en' => now()]);
        $preparado = $this->linea($pedido, ['estado' => 'preparado', 'preparado_en' => now()]);

        $this->actingAs($cocina, 'sanctum')
            ->postJson("/api/v1/cocina/pedido/{$pedido->id}/iniciar")
            ->assertOk()
            ->assertJsonPath('actualizados', 1)
            ->assertJsonPath('omitidos', 2);

        $this->assertSame('en_cocina', $pendiente->fresh()->estado);

        $this->postJson("/api/v1/cocina/pedido/{$pedido->id}/preparado")
            ->assertOk()
            ->assertJsonPath('actualizados', 2)
            ->assertJsonPath('omitidos', 1)
            ->assertJsonPath('resumen.preparados', 3);

        $this->assertSame('preparado', $pendiente->fresh()->estado);
        $this->assertSame('preparado', $enCocina->fresh()->estado);
        $this->assertSame('preparado', $preparado->fresh()->estado);
    }

    public function test_la_entrega_masiva_omite_lineas_no_preparadas(): void
    {
        $mozo = $this->usuario('mozo');
        $pedido = $this->pedido();
        $preparadoUno = $this->linea($pedido, ['estado' => 'preparado', 'preparado_en' => now()]);
        $preparadoDos = $this->linea($pedido, ['estado' => 'preparado', 'preparado_en' => now()]);
        $enCocina = $this->linea($pedido, ['estado' => 'en_cocina', 'inicio_en' => now()]);

        $this->actingAs($mozo, 'sanctum')
            ->postJson("/api/v1/pos/pedido/{$pedido->id}/entregar")
            ->assertOk()
            ->assertJsonPath('actualizados', 2)
            ->assertJsonPath('omitidos', 1)
            ->assertJsonPath('pedido_listo_para_cobro', false);

        $this->assertSame('servido', $preparadoUno->fresh()->estado);
        $this->assertSame('servido', $preparadoDos->fresh()->estado);
        $this->assertSame('en_cocina', $enCocina->fresh()->estado);
        $this->assertSame($mozo->id, $preparadoUno->fresh()->servido_por_id);
    }

    public function test_el_checkout_tambien_bloquea_si_faltan_lineas_servidas(): void
    {
        $admin = $this->usuario('administrador');
        $pedido = $this->pedido();
        $this->linea($pedido, ['estado' => 'preparado', 'preparado_en' => now()]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/pedidos/{$pedido->id}/checkout", [
                'tipo_comprobante' => 'ticket',
                'metodo_pago' => 'efectivo',
                'monto_recibido' => 100,
            ])
            ->assertStatus(422)
            ->assertJsonCount(1, 'detalles_pendientes')
            ->assertJsonPath('detalles_pendientes.0.estado', 'preparado');

        $this->assertSame('pendiente', $pedido->fresh()->estado);
    }

    public function test_los_borradores_del_pos_no_aparecen_en_la_cola_de_cocina(): void
    {
        $cocina = $this->usuario('cocina');
        $pedido = $this->pedido();
        $this->linea($pedido, ['estado' => 'borrador', 'enviado_en' => null]);

        $this->actingAs($cocina, 'sanctum')
            ->getJson('/api/v1/cocina/cola')
            ->assertOk()
            ->assertJsonCount(0, 'pedidos')
            ->assertJsonPath('resumen.pendientes', 0);
    }

    public function test_enviar_comanda_hace_visible_la_linea_en_cocina(): void
    {
        $cajero = $this->usuario('cajero');
        $cocina = $this->usuario('cocina');
        $mesa = Mesa::factory()->create(['estado' => 'libre']);
        $pedido = $this->pedido(['mesa_id' => $mesa->id]);
        $linea = $this->linea($pedido, [
            'estado' => 'borrador',
            'enviado_en' => null,
        ]);

        $this->actingAs($cajero, 'sanctum')
            ->postJson("/api/v1/pos/pedido/{$pedido->id}/enviar")
            ->assertOk()
            ->assertJsonPath('enviados', 1)
            ->assertJsonPath('pedido.detalles.0.estado', 'pendiente');

        $this->assertSame('pendiente', $linea->fresh()->estado);
        $this->assertNotNull($linea->fresh()->enviado_en);

        $this->actingAs($cocina, 'sanctum')
            ->getJson('/api/v1/cocina/cola')
            ->assertOk()
            ->assertJsonPath('pedidos.0.id', $pedido->id)
            ->assertJsonPath('resumen.pendientes', 1);
    }
}
