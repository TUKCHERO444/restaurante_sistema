<?php

namespace Tests\Feature;

use App\Models\Pedido;
use App\Models\PedidoDetalle;
use App\Models\Plato;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * El monto recibido al cobrar debe coincidir exactamente con el total:
 * ni menor (pago incompleto) ni mayor (cobro de más).
 */
class CobroMontoTest extends TestCase
{
    use RefreshDatabase;

    private function usuario(string $rol): Usuario
    {
        return Usuario::factory()->create(['rol' => $rol]);
    }

    private function pedidoConLineasServidas(
        int $cantidad = 1,
        float $precio = 50,
    ): Pedido {
        $pedido = Pedido::factory()->create([
            'usuario_id' => $this->usuario('mozo')->id,
        ]);

        PedidoDetalle::factory()->create([
            'pedido_id' => $pedido->id,
            'plato_id' => Plato::factory()->create()->id,
            'cantidad' => $cantidad,
            'precio' => $precio,
            'estado' => 'servido',
            'servido_en' => now(),
        ]);

        return $pedido;
    }

    public function test_el_pos_rechaza_un_monto_menor_al_total(): void
    {
        $cajero = $this->usuario('cajero');
        $pedido = $this->pedidoConLineasServidas(2, 25);

        $this->actingAs($cajero, 'sanctum')
            ->postJson("/api/v1/pos/pedido/{$pedido->id}/cobrar", [
                'tipo_comprobante' => 'ticket',
                'metodo_pago' => 'efectivo',
                'monto_recibido' => 49.99,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('monto_recibido');

        $this->assertSame('pendiente', $pedido->fresh()->estado);
    }

    public function test_el_pos_rechaza_un_monto_mayor_al_total(): void
    {
        $cajero = $this->usuario('cajero');
        $pedido = $this->pedidoConLineasServidas(2, 25);

        $this->actingAs($cajero, 'sanctum')
            ->postJson("/api/v1/pos/pedido/{$pedido->id}/cobrar", [
                'tipo_comprobante' => 'ticket',
                'metodo_pago' => 'efectivo',
                'monto_recibido' => 50.01,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('monto_recibido');

        $this->assertSame('pendiente', $pedido->fresh()->estado);
    }

    public function test_el_pos_acepta_el_monto_exacto_sin_vuelto(): void
    {
        $cajero = $this->usuario('cajero');
        $pedido = $this->pedidoConLineasServidas(2, 25);

        $this->actingAs($cajero, 'sanctum')
            ->postJson("/api/v1/pos/pedido/{$pedido->id}/cobrar", [
                'tipo_comprobante' => 'ticket',
                'metodo_pago' => 'efectivo',
                'monto_recibido' => 50,
            ])
            ->assertOk()
            ->assertJsonPath('pedido.estado', 'completada')
            ->assertJsonPath('pedido.monto_recibido', '50.00')
            ->assertJsonPath('pedido.total', '50.00')
            ->assertJsonPath('pedido.vuelto', '0.00');
    }

    public function test_el_checkout_generico_tambien_exige_el_monto_exacto(): void
    {
        $admin = $this->usuario('administrador');
        $pedido = $this->pedidoConLineasServidas(1, 50);
        $totalConIgv = 59.00;

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/pedidos/{$pedido->id}/checkout", [
                'tipo_comprobante' => 'ticket',
                'metodo_pago' => 'efectivo',
                'monto_recibido' => 58.99,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('monto_recibido');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/pedidos/{$pedido->id}/checkout", [
                'tipo_comprobante' => 'ticket',
                'metodo_pago' => 'efectivo',
                'monto_recibido' => $totalConIgv,
            ])
            ->assertOk()
            ->assertJsonPath('estado', 'completada')
            ->assertJsonPath('vuelto', '0.00');
    }
}
