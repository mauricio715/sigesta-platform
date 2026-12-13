<?php

namespace Tests\Unit;

use App\Exceptions\StockInsuficienteException;
use App\Models\Insumo;
use App\Models\Lote;
use App\Models\User;
use App\Services\LoteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pruebas unitarias del motor FEFO (First Expired, First Out)
 * Unidad bajo prueba: LoteService::descontarStockInsumo()
 */
class ConsumoFefoTest extends TestCase
{
    use RefreshDatabase;

    private LoteService $service;
    private User $operador;
    private Insumo $leche;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(LoteService::class);

        $this->operador = User::create([
            'name' => 'Operador Prueba',
            'email' => 'operador.prueba@sigesta.com',
            'password' => 'password',
            'role' => User::ROLE_OPERADOR,
        ]);

        $this->leche = Insumo::create([
            'codigo' => 'INS-LEC-UT',
            'nombre' => 'Leche entera',
            'unidad_medida' => 'lt',
            'stock_minimo' => 10,
            'stock_actual' => 0,
        ]);
    }

    // =====================================================================
    // PRUEBA 1: Prioridad FEFO
    // =====================================================================
    public function test_consume_primero_el_lote_que_vence_antes(): void
    {
        // ARRANGE: Lote A llega primero (vence en 20 días, 40 lt)
        //          Lote B llega después (vence en 10 días, 30 lt)
        $loteA = $this->crearLote('LEC-A', diasParaVencer: 20, cantidad: 40);
        $loteB = $this->crearLote('LEC-B', diasParaVencer: 10, cantidad: 30);

        // ACT: Se solicitan 35 lt para producción
        $this->service->descontarStockInsumo(
            $this->leche->id,
            35,
            $this->operador->id,
            'Orden de prueba'
        );

        // ASSERT: Se vacía primero B (vence antes) y A cubre los 5 lt restantes
        $loteA->refresh();
        $loteB->refresh();

        $this->assertSame('0.000', $loteB->cantidad_actual);
        $this->assertSame(Lote::ESTADO_AGOTADO, $loteB->estado);

        $this->assertSame('35.000', $loteA->cantidad_actual);
        $this->assertSame(Lote::ESTADO_ACTIVO, $loteA->estado);

        $this->assertSame('35.000', $this->leche->fresh()->stock_actual);
    }

    // =====================================================================
    // PRUEBA 2: Control de stock insuficiente (y atomicidad)
    // =====================================================================
    public function test_falla_si_el_stock_es_insuficiente(): void
    {
        // ARRANGE: Solo existe un lote con 20 lt
        $lote = $this->crearLote('LEC-A', diasParaVencer: 10, cantidad: 20);

        try {
            // ACT: Se intenta consumir 50 lt (más de lo existente)
            $this->service->descontarStockInsumo(
                $this->leche->id,
                50,
                $this->operador->id,
                'Orden de prueba fallida'
            );

            $this->fail('Se esperaba StockInsuficienteException.');
        } catch (StockInsuficienteException $e) {
            // ASSERT: El error informa lo requerido y lo disponible
            $this->assertSame('50.000', $e->cantidadRequerida);
            $this->assertSame('20.000', $e->cantidadDisponible);
        }

        // ASSERT: Atomicidad, no se modificó nada
        $this->assertSame('20.000', $lote->fresh()->cantidad_actual);
        $this->assertDatabaseCount('movimientos_inventario', 0);
    }

    // =====================================================================
    // PRUEBA 3: Inocuidad (ignorar lotes vencidos)
    // =====================================================================
    public function test_ignora_lotes_vencidos(): void
    {
        // ARRANGE: Lote que venció hace 2 días (todavía marcado ACTIVO)
        $this->crearLote('LEC-VENCIDO', diasParaVencer: -2, cantidad: 50);

        // ASSERT: Debe lanzar la excepción porque no hay stock VIGENTE
        $this->expectException(StockInsuficienteException::class);

        // ACT: Se intenta consumir 10 lt del inventario
        $this->service->descontarStockInsumo(
            $this->leche->id,
            10,
            $this->operador->id,
            'Intento de consumo vencido'
        );
    }

    // =====================================================================
    // Helper: crea un lote de leche respetando las restricciones SQL
    // =====================================================================
    private function crearLote(string $codigo, int $diasParaVencer, float $cantidad): Lote
    {
        $fechaVencimiento = now()->addDays($diasParaVencer);

        // Fabricado 30 días antes de vencer: siempre en el pasado
        // y siempre anterior a la fecha de vencimiento
        $fechaFabricacion = $fechaVencimiento->copy()->subDays(30);

        $lote = Lote::create([
            'codigo_lote' => $codigo,
            'tipo_item' => Lote::TIPO_INSUMO,
            'insumo_id' => $this->leche->id,
            'fecha_fabricacion' => $fechaFabricacion->toDateString(),
            'fecha_vencimiento' => $fechaVencimiento->toDateString(),
            'cantidad_inicial' => $cantidad,
            'cantidad_actual' => $cantidad,
            'estado' => Lote::ESTADO_ACTIVO,
        ]);

        $this->service->recalcularStockInsumo($this->leche);

        return $lote;
    }
}