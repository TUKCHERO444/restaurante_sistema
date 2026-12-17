<?php

namespace Tests\Feature;

use App\Events\LineaPedidoActualizada;
use App\Events\PedidoActualizado;
use App\Models\Mesa;
use App\Models\Pedido;
use App\Models\PedidoDetalle;
use App\Models\Plato;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Verifica que las acciones del POS/KDS disparen los eventos de broadcasting
 * que alimentan las pantallas en tiempo real. El broadcaster real no se
 * ejecuta: los tests corren con BROADCAST_CONNECTION=null.
 */
class BroadcastEventosTest extends TestCase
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

    public function test_agregar_plato_al_pos_crea_un_borrador_sin_enviarlo_a_cocina(): void
    {
        Event::fake([LineaPedidoActualizada::class, PedidoActualizado::class]);

        $cajero = $this->usuario('cajero');
        $mesa = Mesa::factory()->create(['estado' => 'libre']);
        $plato = Plato::factory()->create();

        $this->actingAs($cajero, 'sanctum')
            ->postJson("/api/v1/pos/pedido/{$mesa->id}/agregar", [
                'plato_id' => $plato->id,
            ])
            ->assertOk()
            ->assertJsonPath('detalles.0.estado', 'borrador');

        Event::assertNotDispatched(LineaPedidoActualizada::class);
        Event::assertDispatched(
            PedidoActualizado::class,
            fn (PedidoActualizado $evento) => $evento->accion === 'borrador',
        );

        $this->assertDatabaseHas('pedido_detalles', [
            'plato_id' => $plato->id,
            'estado' => 'borrador',
            'enviado_en' => null,
        ]);
    }

    public function test_enviar_comanda_emite_evento_y_pasa_los_borradores_a_pendiente(): void
    {
        Event::fake([PedidoActualizado::class]);

        $cajero = $this->usuario('cajero');
        $mesa = Mesa::factory()->create(['estado' => 'libre']);
        $plato = Plato::factory()->create();

        $this->actingAs($cajero, 'sanctum')
            ->postJson("/api/v1/pos/pedido/{$mesa->id}/agregar", [
                'plato_id' => $plato->id,
            ])
            ->assertOk();

        $pedido = Pedido::where('mesa_id', $mesa->id)->firstOrFail();

        $this->actingAs($cajero, 'sanctum')
            ->postJson("/api/v1/pos/pedido/{$pedido->id}/enviar")
            ->assertOk()
            ->assertJsonPath('enviados', 1)
            ->assertJsonPath('pedido.detalles.0.estado', 'pendiente');

        $linea = $pedido->detalles()->firstOrFail();
        $this->assertSame('pendiente', $linea->estado);
        $this->assertNotNull($linea->enviado_en);

        Event::assertDispatched(
            PedidoActualizado::class,
            fn (PedidoActualizado $evento) => $evento->pedidoId === $pedido->id
                && $evento->accion === 'comanda',
        );
    }

    public function test_agregar_detalle_a_pedido_generico_emite_evento_de_linea(): void
    {
        Event::fake([LineaPedidoActualizada::class]);

        $pedido = $this->pedido();
        $plato = Plato::factory()->create();
        $cajero = $this->usuario('cajero');

        $this->actingAs($cajero, 'sanctum')
            ->postJson("/api/v1/pedidos/{$pedido->id}/detalles", [
                'plato_id' => $plato->id,
                'cantidad' => 2,
            ])
            ->assertCreated();

        Event::assertDispatched(
            LineaPedidoActualizada::class,
            fn (LineaPedidoActualizada $evento) => $evento->pedidoId === $pedido->id
                && $evento->accion === 'creada'
                && $evento->estadoNuevo === 'pendiente',
        );
    }

    public function test_las_transiciones_de_cocina_emiten_estado_nuevo(): void
    {
        Event::fake([LineaPedidoActualizada::class]);

        $cocina = $this->usuario('cocina');
        $linea = $this->linea($this->pedido());

        $this->actingAs($cocina, 'sanctum')
            ->postJson("/api/v1/cocina/detalle/{$linea->id}/iniciar")
            ->assertOk();

        Event::assertDispatched(
            LineaPedidoActualizada::class,
            fn (LineaPedidoActualizada $evento) => $evento->detalleId === $linea->id
                && $evento->estadoAnterior === 'pendiente'
                && $evento->estadoNuevo === 'en_cocina'
                && $evento->accion === 'estado',
        );
    }

    public function test_cobrar_emite_evento_de_pedido(): void
    {
        Event::fake([PedidoActualizado::class]);

        $pedido = $this->pedido();
        $linea = $this->linea($pedido, ['estado' => 'servido', 'servido_en' => now()]);
        $total = (float) $linea->precio * $linea->cantidad;

        $cajero = $this->usuario('cajero');

        $this->actingAs($cajero, 'sanctum')
            ->postJson("/api/v1/pos/pedido/{$pedido->id}/cobrar", [
                'tipo_comprobante' => 'ticket',
                'metodo_pago' => 'efectivo',
                'monto_recibido' => $total,
            ])
            ->assertOk();

        Event::assertDispatched(
            PedidoActualizado::class,
            fn (PedidoActualizado $evento) => $evento->pedidoId === $pedido->id
                && $evento->accion === 'cobrado'
                && $evento->mesaId === $pedido->mesa_id,
        );
    }

    public function test_la_autorizacion_de_canales_exige_token(): void
    {
        $this->postJson('/api/v1/broadcasting/auth', [])
            ->assertUnauthorized();
    }
}
