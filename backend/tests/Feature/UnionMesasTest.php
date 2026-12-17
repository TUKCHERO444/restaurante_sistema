<?php

namespace Tests\Feature;

use App\Models\Area;
use App\Models\Mesa;
use App\Models\Pedido;
use App\Models\PedidoDetalle;
use App\Models\Plato;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UnionMesasTest extends TestCase
{
    use RefreshDatabase;

    private Usuario $usuario;

    private Area $area;

    protected function setUp(): void
    {
        parent::setUp();

        $this->usuario = Usuario::factory()->create(['rol' => 'administrador']);
        $this->area = Area::factory()->create();
        $this->actingAs($this->usuario, 'sanctum');
    }

    private function mesa(array $atributos = []): Mesa
    {
        return Mesa::factory()->create([
            'area_id' => $this->area->id,
            'estado' => 'libre',
            ...$atributos,
        ]);
    }

    public function test_unir_mesas_libres_persiste_el_grupo_y_la_auditoria(): void
    {
        $principal = $this->mesa(['nombre' => 'Mesa 1']);
        $secundaria = $this->mesa(['nombre' => 'Mesa 2']);

        $response = $this->postJson('/api/v1/mesas/unir', [
            'mesa_principal_id' => $principal->id,
            'mesa_ids' => [$secundaria->id],
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('mesa_principal.id', $principal->id)
            ->assertJsonCount(2, 'mesas_grupo');

        $secundaria->refresh();
        $this->assertSame($principal->id, $secundaria->mesa_principal_id);
        $this->assertSame($this->usuario->id, $secundaria->unida_por_id);
        $this->assertNotNull($secundaria->unida_en);
        $this->assertSame('Mesa 1 + Mesa 2', $principal->fresh()->load('unidas')->nombre_grupo);
    }

    public function test_no_permite_unir_dos_mesas_con_pedidos_abiertos(): void
    {
        $principal = $this->mesa();
        $secundaria = $this->mesa();

        Pedido::factory()->create([
            'mesa_id' => $principal->id,
            'usuario_id' => $this->usuario->id,
            'estado' => 'pendiente',
        ]);

        $pedidoSecundario = Pedido::factory()->create([
            'mesa_id' => $secundaria->id,
            'usuario_id' => $this->usuario->id,
            'estado' => 'pendiente',
        ]);

        $this->postJson('/api/v1/mesas/unir', [
            'mesa_principal_id' => $principal->id,
            'mesa_ids' => [$secundaria->id],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('mesa_ids');

        $this->assertNull($secundaria->fresh()->mesa_principal_id);
        $this->assertSame($secundaria->id, $pedidoSecundario->fresh()->mesa_id);
    }

    public function test_agregar_desde_una_secundaria_usa_el_pedido_de_la_principal(): void
    {
        $principal = $this->mesa();
        $secundaria = $this->mesa();

        $this->postJson('/api/v1/mesas/unir', [
            'mesa_principal_id' => $principal->id,
            'mesa_ids' => [$secundaria->id],
        ])->assertOk();

        $plato = Plato::factory()->create(['precio_venta' => 25]);

        $this->postJson("/api/v1/pos/pedido/{$secundaria->id}/agregar", [
            'plato_id' => $plato->id,
            'cantidad' => 2,
        ])->assertOk();

        $this->assertSame(1, Pedido::count());
        $this->assertDatabaseHas('pedidos', [
            'mesa_id' => $principal->id,
            'estado' => 'pendiente',
        ]);

        $this->getJson("/api/v1/pos/mesa/{$secundaria->id}")
            ->assertOk()
            ->assertJsonPath('mesa.id', $secundaria->id)
            ->assertJsonPath('mesa_principal.id', $principal->id)
            ->assertJsonCount(2, 'mesas_grupo')
            ->assertJsonPath('detalles.0.plato_id', $plato->id);
    }

    public function test_separar_mantiene_el_pedido_en_la_principal_y_libera_secundarias(): void
    {
        $principal = $this->mesa(['estado' => 'ocupada']);
        $secundaria = $this->mesa();

        $this->postJson('/api/v1/mesas/unir', [
            'mesa_principal_id' => $principal->id,
            'mesa_ids' => [$secundaria->id],
        ])->assertOk();

        Pedido::factory()->create([
            'mesa_id' => $principal->id,
            'usuario_id' => $this->usuario->id,
            'estado' => 'pendiente',
        ]);

        $this->postJson("/api/v1/mesas/{$secundaria->id}/separar")
            ->assertOk()
            ->assertJsonCount(1, 'mesas_grupo');

        $this->assertNull($secundaria->fresh()->mesa_principal_id);
        $this->assertSame('libre', $secundaria->fresh()->estado);
        $this->assertSame($principal->id, Pedido::first()->mesa_id);
        $this->assertSame('ocupada', $principal->fresh()->estado);
    }

    public function test_no_se_puede_mover_un_pedido_grupal(): void
    {
        $principal = $this->mesa(['estado' => 'ocupada']);
        $secundaria = $this->mesa();
        $destino = $this->mesa();

        $this->postJson('/api/v1/mesas/unir', [
            'mesa_principal_id' => $principal->id,
            'mesa_ids' => [$secundaria->id],
        ])->assertOk();

        $pedido = Pedido::factory()->create([
            'mesa_id' => $principal->id,
            'usuario_id' => $this->usuario->id,
            'estado' => 'pendiente',
        ]);

        $this->postJson("/api/v1/pos/pedido/{$pedido->id}/mover-mesa", [
            'mesa_id' => $destino->id,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('mesa_id');

        $this->assertSame($principal->id, $pedido->fresh()->mesa_id);
        $this->assertSame('libre', $destino->fresh()->estado);
    }

    public function test_no_se_puede_eliminar_una_mesa_con_pedido_pendiente(): void
    {
        $mesa = $this->mesa();

        Pedido::factory()->create([
            'mesa_id' => $mesa->id,
            'usuario_id' => $this->usuario->id,
            'estado' => 'pendiente',
        ]);

        $this->deleteJson("/api/v1/mesas/{$mesa->id}")
            ->assertStatus(422)
            ->assertJsonValidationErrors('mesa');

        $this->assertDatabaseHas('mesas', ['id' => $mesa->id]);
    }

    public function test_cancelar_pedido_grupal_libera_todas_las_mesas(): void
    {
        $principal = $this->mesa(['estado' => 'ocupada']);
        $secundaria = $this->mesa();

        $this->postJson('/api/v1/mesas/unir', [
            'mesa_principal_id' => $principal->id,
            'mesa_ids' => [$secundaria->id],
        ])->assertOk();

        $pedido = Pedido::factory()->create([
            'mesa_id' => $principal->id,
            'usuario_id' => $this->usuario->id,
            'estado' => 'pendiente',
        ]);

        $this->postJson("/api/v1/pedidos/{$pedido->id}/cancelar")->assertOk();

        $this->assertSame('anulada', $pedido->fresh()->estado);
        $this->assertNull($principal->fresh()->mesa_principal_id);
        $this->assertNull($secundaria->fresh()->mesa_principal_id);
        $this->assertSame('libre', $principal->fresh()->estado);
        $this->assertSame('libre', $secundaria->fresh()->estado);
    }

    public function test_el_kds_expone_el_nombre_del_grupo(): void
    {
        $cocina = Usuario::factory()->create(['rol' => 'cocina']);
        $principal = $this->mesa(['nombre' => 'Mesa 1', 'estado' => 'ocupada']);
        $secundaria = $this->mesa(['nombre' => 'Mesa 2']);

        $this->postJson('/api/v1/mesas/unir', [
            'mesa_principal_id' => $principal->id,
            'mesa_ids' => [$secundaria->id],
        ])->assertOk();

        $pedido = Pedido::factory()->create([
            'mesa_id' => $principal->id,
            'usuario_id' => $this->usuario->id,
            'estado' => 'pendiente',
        ]);

        PedidoDetalle::factory()->create([
            'pedido_id' => $pedido->id,
            'plato_id' => Plato::factory()->create()->id,
            'estado' => 'pendiente',
            'enviado_en' => now(),
        ]);

        $this->actingAs($cocina, 'sanctum')
            ->getJson('/api/v1/cocina/cola')
            ->assertOk()
            ->assertJsonPath('pedidos.0.mesa.nombre_grupo', 'Mesa 1 + Mesa 2')
            ->assertJsonCount(2, 'pedidos.0.mesa.mesas');
    }
}
