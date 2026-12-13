<?php

namespace Tests\Feature\Api;

use App\Models\Alerta;
use App\Models\Insumo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AbastecimientoPrevistoApiTest extends TestCase
{
    use ApiTestHelpers;
    use RefreshDatabase;

    private Insumo $cerdo;
    private Insumo $sal;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cerdo = Insumo::create(['codigo' => 'INS-CER', 'nombre' => 'Carne de cerdo', 'unidad_medida' => 'kg']);
        $this->sal = Insumo::create(['codigo' => 'INS-SAL', 'nombre' => 'Sal y curantes', 'unidad_medida' => 'kg']);
    }

    private function item(Insumo $insumo, array $extra = []): array
    {
        return $extra + [
            'insumo_id' => $insumo->id,
            'cantidad_a_comprar' => 250,
            'necesidad_total' => 600,
            'stock_utilizable' => 350,
            'primer_mes' => '2026-12',
            'temporada_alta' => false,
            'meses_temporada_alta' => [],
        ];
    }

    public function test_la_columna_acepta_el_nuevo_tipo_de_alerta(): void
    {
        $alerta = Alerta::create([
            'insumo_id' => $this->cerdo->id,
            'tipo_alerta' => Alerta::ABASTECIMIENTO_PREVISTO,
            'mensaje' => 'Compra prevista',
            'nivel_prioridad' => Alerta::PRIORIDAD_MEDIA,
        ]);

        $this->assertSame('ABASTECIMIENTO_PREVISTO', $alerta->fresh()->tipo_alerta);
    }

    public function test_crea_alertas_con_prioridad_segun_temporada_y_cobertura(): void
    {
        $this->autenticarComo(User::ROLE_OPERADOR);

        $this->postJson('/api/v1/alertas/abastecimiento-previsto', ['items' => [
            $this->item($this->cerdo, ['temporada_alta' => true, 'meses_temporada_alta' => ['2026-12']]),
            $this->item($this->sal, ['necesidad_total' => 100, 'stock_utilizable' => 20, 'cantidad_a_comprar' => 80]), // cobertura < 50 %
        ]])
            ->assertCreated()
            ->assertJsonPath('data.creadas', 2)
            ->assertJsonPath('data.actualizadas', 0);

        $cerdo = Alerta::where('insumo_id', $this->cerdo->id)->sole();
        $this->assertSame(Alerta::ABASTECIMIENTO_PREVISTO, $cerdo->tipo_alerta);
        $this->assertSame(Alerta::PRIORIDAD_ALTA, $cerdo->nivel_prioridad);
        $this->assertStringContainsString('Carne de cerdo', $cerdo->mensaje);
        $this->assertStringContainsString('Temporada alta', $cerdo->mensaje);
        $this->assertSame(Alerta::PRIORIDAD_ALTA, Alerta::where('insumo_id', $this->sal->id)->value('nivel_prioridad'));
    }

    public function test_prioridad_media_si_hay_buena_cobertura_y_no_es_temporada_alta(): void
    {
        $this->autenticarComo();

        $this->postJson('/api/v1/alertas/abastecimiento-previsto', ['items' => [$this->item($this->cerdo)]])->assertCreated();

        $this->assertSame(Alerta::PRIORIDAD_MEDIA, Alerta::sole()->nivel_prioridad);
    }

    public function test_es_idempotente_actualiza_la_alerta_abierta_del_insumo(): void
    {
        $this->autenticarComo();

        $this->postJson('/api/v1/alertas/abastecimiento-previsto', ['items' => [$this->item($this->cerdo)]])->assertCreated();
        $this->postJson('/api/v1/alertas/abastecimiento-previsto', ['items' => [$this->item($this->cerdo, ['cantidad_a_comprar' => 999])]])
            ->assertCreated()
            ->assertJsonPath('data.creadas', 0)
            ->assertJsonPath('data.actualizadas', 1);

        $this->assertSame(1, Alerta::count());
        $this->assertStringContainsString('999', Alerta::sole()->mensaje);
    }

    public function test_resolver_pendientes_cierra_las_alertas_de_insumos_que_ya_no_necesitan_compra(): void
    {
        $this->autenticarComo();
        $this->postJson('/api/v1/alertas/abastecimiento-previsto', ['items' => [$this->item($this->cerdo), $this->item($this->sal)]])->assertCreated();

        $this->postJson('/api/v1/alertas/abastecimiento-previsto', [
            'items' => [$this->item($this->cerdo)],
            'resolver_pendientes' => true,
        ])->assertCreated()->assertJsonPath('data.resueltas', 1);

        $this->assertTrue((bool) Alerta::where('insumo_id', $this->sal->id)->value('leida'));
        $this->assertFalse((bool) Alerta::where('insumo_id', $this->cerdo->id)->value('leida'));
    }

    public function test_valida_los_datos(): void
    {
        $this->autenticarComo();

        $this->postJson('/api/v1/alertas/abastecimiento-previsto', [])->assertUnprocessable();
        $this->postJson('/api/v1/alertas/abastecimiento-previsto', ['items' => [$this->item($this->cerdo, ['cantidad_a_comprar' => 0])]])->assertUnprocessable();
        $this->postJson('/api/v1/alertas/abastecimiento-previsto', ['items' => [$this->item($this->cerdo, ['insumo_id' => 9999])]])->assertUnprocessable();
        $this->postJson('/api/v1/alertas/abastecimiento-previsto', ['items' => [$this->item($this->cerdo, ['primer_mes' => 'diciembre'])]])->assertUnprocessable();
        $this->assertSame(0, Alerta::count());
    }

    public function test_exige_autenticacion_y_el_token_de_ia_de_solo_lectura_no_puede_crear(): void
    {
        $this->postJson('/api/v1/alertas/abastecimiento-previsto', ['items' => [$this->item($this->cerdo)]])->assertUnauthorized();

        $this->artisan('sigesta:token-ia')->assertSuccessful();
        $servicio = User::where('email', config('sigesta.ia_service.email'))->firstOrFail();
        $token = $servicio->createToken('ia-test', ['solo-lectura'])->plainTextToken;

        $this->withToken($token)
            ->postJson('/api/v1/alertas/abastecimiento-previsto', ['items' => [$this->item($this->cerdo)]])
            ->assertForbidden();
        $this->assertSame(0, Alerta::count());
    }

    public function test_el_listado_filtra_por_el_nuevo_tipo(): void
    {
        $this->autenticarComo();
        $this->postJson('/api/v1/alertas/abastecimiento-previsto', ['items' => [$this->item($this->cerdo)]])->assertCreated();
        Alerta::create(['insumo_id' => $this->sal->id, 'tipo_alerta' => Alerta::STOCK_MINIMO, 'mensaje' => 'x', 'nivel_prioridad' => Alerta::PRIORIDAD_MEDIA]);

        $this->getJson('/api/v1/alertas?tipo_alerta=ABASTECIMIENTO_PREVISTO')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.tipo_alerta', 'ABASTECIMIENTO_PREVISTO');
    }
}
