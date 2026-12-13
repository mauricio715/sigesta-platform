<?php

namespace Tests\Feature\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** El pronóstico necesita TODOS los lotes de cada insumo (parámetro max_lotes del resumen). */
class ResumenMaxLotesApiTest extends TestCase
{
    use ApiTestHelpers;
    use RefreshDatabase;

    public function test_max_lotes_limita_los_lotes_fefo_devueltos_por_insumo(): void
    {
        $this->crearEscenarioProduccion(); // leche con 2 lotes vigentes
        $this->autenticarComo();

        $leche = fn (array $json) => collect($json['data']['insumos'])->firstWhere('codigo', 'INS-LEC');

        $uno = $this->getJson('/api/v1/inventario/resumen?tipo=INSUMO&max_lotes=1')->assertOk()->json();
        $todos = $this->getJson('/api/v1/inventario/resumen?tipo=INSUMO&max_lotes=50')->assertOk()->json();

        $this->assertCount(1, $leche($uno)['lotes_fefo']);
        $this->assertCount(2, $leche($todos)['lotes_fefo']);
        $this->assertSame(2, $leche($uno)['lotes_vigentes']);
    }

    public function test_max_lotes_fuera_de_rango_se_rechaza(): void
    {
        $this->autenticarComo();

        $this->getJson('/api/v1/inventario/resumen?max_lotes=0')->assertUnprocessable();
        $this->getJson('/api/v1/inventario/resumen?max_lotes=51')->assertUnprocessable();
    }
}
