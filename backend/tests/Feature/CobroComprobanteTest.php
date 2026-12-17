<?php

namespace Tests\Feature;

use App\Models\Pedido;
use App\Models\PedidoDetalle;
use App\Models\Plato;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * El comprobante determina el dato del cliente: ticket pide nombre,
 * boleta exige DNI de 8 dígitos y factura exige RUC de 11 dígitos.
 */
class CobroComprobanteTest extends TestCase
{
    use RefreshDatabase;

    private function usuario(string $rol): Usuario
    {
        return Usuario::factory()->create(['rol' => $rol]);
    }

    private function pedidoConLineaServida(): Pedido
    {
        $pedido = Pedido::factory()->create([
            'usuario_id' => $this->usuario('mozo')->id,
        ]);

        PedidoDetalle::factory()->create([
            'pedido_id' => $pedido->id,
            'plato_id' => Plato::factory()->create()->id,
            'cantidad' => 1,
            'precio' => 50,
            'estado' => 'servido',
            'servido_en' => now(),
        ]);

        return $pedido;
    }

    private function cobrar(Pedido $pedido, array $datos = [])
    {
        return $this->actingAs($this->usuario('cajero'), 'sanctum')
            ->postJson("/api/v1/pos/pedido/{$pedido->id}/cobrar", [
                'metodo_pago' => 'efectivo',
                'monto_recibido' => 50,
                ...$datos,
            ]);
    }

    public function test_la_boleta_exige_dni_de_8_digitos(): void
    {
        $pedido = $this->pedidoConLineaServida();

        $this->cobrar($pedido, ['tipo_comprobante' => 'boleta'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('documento_cliente');

        $this->cobrar($pedido, [
            'tipo_comprobante' => 'boleta',
            'documento_cliente' => '1234567',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('documento_cliente');

        $this->cobrar($pedido, [
            'tipo_comprobante' => 'boleta',
            'documento_cliente' => '12345678',
        ])
            ->assertOk()
            ->assertJsonPath('pedido.tipo_comprobante', 'boleta')
            ->assertJsonPath('pedido.documento_cliente', '12345678');
    }

    public function test_la_factura_exige_ruc_de_11_digitos(): void
    {
        $pedido = $this->pedidoConLineaServida();

        $this->cobrar($pedido, [
            'tipo_comprobante' => 'factura',
            'documento_cliente' => '2012345678',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('documento_cliente');

        $this->cobrar($pedido, [
            'tipo_comprobante' => 'factura',
            'documento_cliente' => '20123456789',
        ])
            ->assertOk()
            ->assertJsonPath('pedido.tipo_comprobante', 'factura')
            ->assertJsonPath('pedido.documento_cliente', '20123456789');
    }

    public function test_el_ticket_registra_el_nombre_sin_documento(): void
    {
        $pedido = $this->pedidoConLineaServida();

        $this->cobrar($pedido, [
            'tipo_comprobante' => 'ticket',
            'nombre_cliente' => 'Juan Pérez',
        ])
            ->assertOk()
            ->assertJsonPath('pedido.tipo_comprobante', 'ticket')
            ->assertJsonPath('pedido.nombre_cliente', 'Juan Pérez')
            ->assertJsonPath('pedido.documento_cliente', null);
    }

    public function test_el_checkout_generico_tambien_exige_documento_para_boleta(): void
    {
        $admin = $this->usuario('administrador');
        $pedido = $this->pedidoConLineaServida();

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/pedidos/{$pedido->id}/checkout", [
                'tipo_comprobante' => 'boleta',
                'metodo_pago' => 'efectivo',
                'monto_recibido' => 59,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('documento_cliente');
    }
}
