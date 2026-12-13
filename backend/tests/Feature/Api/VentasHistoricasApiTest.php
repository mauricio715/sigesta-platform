<?php

namespace Tests\Feature\Api;

use App\Models\Producto;
use App\Models\User;
use App\Models\VentaHistorica;
use App\Services\ImportadorVentasService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class VentasHistoricasApiTest extends TestCase
{
    use ApiTestHelpers;
    use RefreshDatabase;

    private Producto $chorizo;
    private Producto $kefir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->chorizo = Producto::create(['codigo' => 'PRD-CHO', 'nombre' => 'Chorizo', 'unidad_medida' => 'kg', 'dias_vida_util' => 30]);
        $this->kefir = Producto::create(['codigo' => 'PRD-KEF', 'nombre' => 'Kéfir', 'unidad_medida' => 'lt', 'dias_vida_util' => 15]);
    }

    private function mes(int $haceMeses): string
    {
        return Carbon::now()->startOfMonth()->subMonths($haceMeses)->format('Y-m');
    }

    private function csv(string $contenido, string $nombre = 'ventas.csv'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($nombre, $contenido);
    }

    // ---------- Lectura ----------

    public function test_index_devuelve_series_ordenadas_por_producto(): void
    {
        $this->autenticarComo();
        VentaHistorica::create(['producto_id' => $this->chorizo->id, 'periodo' => $this->mes(1) . '-01', 'cantidad' => 120.5]);
        VentaHistorica::create(['producto_id' => $this->chorizo->id, 'periodo' => $this->mes(2) . '-01', 'cantidad' => 100]);
        VentaHistorica::create(['producto_id' => $this->kefir->id, 'periodo' => $this->mes(1) . '-01', 'cantidad' => 50]);

        $this->getJson('/api/v1/ventas-historicas')
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.registros', 3)
            ->assertJsonPath('data.0.producto.codigo', 'PRD-CHO')
            ->assertJsonPath('data.0.serie.0.periodo', $this->mes(2))
            ->assertJsonPath('data.0.serie.1.cantidad', 120.5);

        $this->getJson('/api/v1/ventas-historicas?producto_id=' . $this->kefir->id)
            ->assertOk()->assertJsonCount(1, 'data');

        $this->getJson('/api/v1/ventas-historicas?desde=' . $this->mes(1))
            ->assertOk()->assertJsonPath('meta.registros', 2);
    }

    public function test_index_exige_autenticacion_y_valida_filtros(): void
    {
        $this->getJson('/api/v1/ventas-historicas')->assertUnauthorized();

        $this->autenticarComo();
        $this->getJson('/api/v1/ventas-historicas?desde=2026/01')->assertUnprocessable();
        $this->getJson('/api/v1/ventas-historicas?producto_id=9999')->assertUnprocessable();
    }

    public function test_el_token_de_solo_lectura_de_la_ia_puede_leer_el_historial(): void
    {
        $this->artisan('sigesta:token-ia')->assertSuccessful();
        $servicio = User::where('email', config('sigesta.ia_service.email'))->firstOrFail();
        $token = $servicio->createToken('ia-test', ['solo-lectura'])->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/ventas-historicas')->assertOk();
    }

    // ---------- Importación ----------

    public function test_solo_el_administrador_puede_importar(): void
    {
        $archivo = $this->csv("periodo,producto,cantidad\n{$this->mes(1)},PRD-CHO,10\n");

        $this->autenticarComo(User::ROLE_OPERADOR);
        $this->postJson('/api/v1/ventas-historicas/importar', ['archivo' => $archivo])->assertForbidden();
        $this->assertSame(0, VentaHistorica::count());
    }

    public function test_importa_csv_con_coma_por_punto_y_coma_y_agrega_por_mes(): void
    {
        $this->autenticarComo(User::ROLE_ADMIN);
        $m1 = $this->mes(2);
        $m2 = $this->mes(1);
        // Separador ";" y coma decimal (Excel en español); dos filas del mismo mes se suman
        $csv = "Fecha;Codigo;Ventas\n{$m1}-05;PRD-CHO;100,5\n{$m1}-20;PRD-CHO;50\n{$m2};Kéfir;1.234,5\n";

        $this->postJson('/api/v1/ventas-historicas/importar', ['archivo' => $this->csv($csv)])
            ->assertOk()
            ->assertJsonPath('data.registros_creados', 2)
            ->assertJsonPath('data.filas_leidas', 3)
            ->assertJsonPath('data.filas_con_error', 0)
            ->assertJsonPath('data.periodo_desde', $m1)
            ->assertJsonPath('data.periodo_hasta', $m2);

        $this->assertEqualsWithDelta(150.5, (float) VentaHistorica::where('producto_id', $this->chorizo->id)->value('cantidad'), 0.0001);
        $this->assertEqualsWithDelta(1234.5, (float) VentaHistorica::where('producto_id', $this->kefir->id)->value('cantidad'), 0.0001);
        $this->assertSame(VentaHistorica::ORIGEN_IMPORTACION, VentaHistorica::first()->origen);
    }

    public function test_importa_excel_xlsx(): void
    {
        $this->autenticarComo(User::ROLE_ADMIN);
        $hoja = new Spreadsheet();
        $hoja->getActiveSheet()->fromArray([
            ['periodo', 'producto', 'cantidad'],
            [$this->mes(3), 'PRD-CHO', 300],
            [$this->mes(2), 'PRD-CHO', 320.25],
        ]);
        $ruta = tempnam(sys_get_temp_dir(), 'ventas') . '.xlsx';
        (new Xlsx($hoja))->save($ruta);

        $this->postJson('/api/v1/ventas-historicas/importar', ['archivo' => new UploadedFile($ruta, 'ventas.xlsx', null, null, true)])
            ->assertOk()
            ->assertJsonPath('data.registros_creados', 2);

        $this->assertSame(2, VentaHistorica::count());
        @unlink($ruta);
    }

    public function test_reemplazar_sobrescribe_y_sumar_acumula(): void
    {
        $this->autenticarComo(User::ROLE_ADMIN);
        $m = $this->mes(1);
        VentaHistorica::create(['producto_id' => $this->chorizo->id, 'periodo' => $m . '-01', 'cantidad' => 100]);
        $csv = "periodo,producto,cantidad\n{$m},PRD-CHO,40\n";

        $this->postJson('/api/v1/ventas-historicas/importar', ['archivo' => $this->csv($csv), 'modo' => 'sumar'])
            ->assertOk()->assertJsonPath('data.registros_actualizados', 1);
        $this->assertEqualsWithDelta(140.0, (float) VentaHistorica::first()->cantidad, 0.0001);

        $this->postJson('/api/v1/ventas-historicas/importar', ['archivo' => $this->csv($csv), 'modo' => ImportadorVentasService::MODO_REEMPLAZAR])
            ->assertOk();
        $this->assertEqualsWithDelta(40.0, (float) VentaHistorica::first()->cantidad, 0.0001);
        $this->assertSame(1, VentaHistorica::count());
    }

    public function test_simular_valida_sin_guardar(): void
    {
        $this->autenticarComo(User::ROLE_ADMIN);
        $csv = "periodo,producto,cantidad\n{$this->mes(1)},PRD-CHO,40\n";

        $this->postJson('/api/v1/ventas-historicas/importar', ['archivo' => $this->csv($csv), 'simular' => true])
            ->assertOk()
            ->assertJsonPath('data.simulacion', true)
            ->assertJsonPath('data.registros_creados', 1);

        $this->assertSame(0, VentaHistorica::count());
    }

    public function test_informa_errores_por_fila_y_no_guarda_meses_incompletos_ni_futuros(): void
    {
        $this->autenticarComo(User::ROLE_ADMIN);
        $actual = Carbon::now()->format('Y-m');
        $csv = implode("\n", [
            'periodo,producto,cantidad',
            "{$this->mes(1)},PRD-CHO,10",      // válida
            "{$this->mes(1)},PRD-XXX,10",      // producto inexistente
            "{$this->mes(2)},PRD-CHO,-5",      // cantidad negativa
            "{$this->mes(2)},PRD-CHO,abc",     // cantidad no numérica
            'no-es-fecha,PRD-CHO,5',           // periodo inválido
            "{$actual},PRD-CHO,5",             // mes en curso: incompleto
            '',
        ]);

        $respuesta = $this->postJson('/api/v1/ventas-historicas/importar', ['archivo' => $this->csv($csv)])
            ->assertOk()
            ->assertJsonPath('data.filas_validas', 1)
            ->assertJsonPath('data.filas_con_error', 5);

        $this->assertSame([3, 4, 5, 6, 7], collect($respuesta->json('data.errores'))->pluck('fila')->all());
        $this->assertSame(1, VentaHistorica::count());
    }

    public function test_422_si_no_hay_ninguna_fila_valida_o_faltan_columnas(): void
    {
        $this->autenticarComo(User::ROLE_ADMIN);

        $this->postJson('/api/v1/ventas-historicas/importar', ['archivo' => $this->csv("periodo,producto,cantidad\n{$this->mes(1)},NOEXISTE,1\n")])
            ->assertUnprocessable()
            ->assertJsonPath('data.filas_con_error', 1);

        $this->postJson('/api/v1/ventas-historicas/importar', ['archivo' => $this->csv("a,b\n1,2\n")])
            ->assertUnprocessable()
            ->assertJsonPath('status', 'error');

        $this->postJson('/api/v1/ventas-historicas/importar', [])->assertUnprocessable();
        $this->postJson('/api/v1/ventas-historicas/importar', ['archivo' => UploadedFile::fake()->create('ventas.pdf', 10)])->assertUnprocessable();
    }

    public function test_acepta_formatos_de_fecha_latinos(): void
    {
        $this->autenticarComo(User::ROLE_ADMIN);
        $f = Carbon::now()->startOfMonth()->subMonths(2);
        $csv = "mes,sku,unidades\n" . $f->format('m/Y') . ",PRD-CHO,10\n" . $f->copy()->subMonth()->format('d/m/Y') . ",PRD-CHO,20\n";

        $this->postJson('/api/v1/ventas-historicas/importar', ['archivo' => $this->csv($csv)])
            ->assertOk()->assertJsonPath('data.registros_creados', 2);
    }
}
