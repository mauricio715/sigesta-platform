<?php

namespace Database\Seeders;

use App\Models\Insumo;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\User;
use App\Models\VentaHistorica;
use App\Services\IngresoInsumoService;
use App\Services\RecetaService;
use Database\Seeders\Support\HistorialVentasGenerator;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Caso de estudio Brunette (Cochabamba): lácteos y embutidos.
 *
 * Carga catálogo, recetas (BOM), 24 meses de ventas históricas calibradas con la
 * estacionalidad local (chorizo/embutidos con picos en junio —San Juan— y
 * diciembre; lácteos con más consumo en meses cálidos) y stock inicial de
 * insumos que cubre solo ~55–70 % de la demanda del mes siguiente, para que el
 * pronóstico genere recomendaciones de compra.
 *
 * Es IDEMPOTENTE (firstOrCreate / updateOrCreate) y no borra nada:
 *   php artisan db:seed --class=BrunetteHistorialSeeder
 *
 * Los datos de ventas son SINTÉTICOS (origen = SEMILLA) hasta que se importe
 * el historial real con POST /api/v1/ventas-historicas/importar.
 */
class BrunetteHistorialSeeder extends Seeder
{
    /** Cobertura inicial del stock respecto a la demanda del mes siguiente */
    private const COBERTURA = [
        'INS-LEC' => 0.60, 'INS-CUL' => 0.65, 'INS-LPO' => 0.70, 'INS-CER' => 0.55, 'INS-RES' => 0.60,
        'INS-GRA' => 0.65, 'INS-SAL' => 0.70, 'INS-CON' => 0.60, 'INS-TRI' => 0.55, 'INS-ALM' => 0.70,
    ];

    public function run(): void
    {
        $admin = User::firstOrCreate(
            ['email' => 'admin@sigesta.com'],
            ['name' => 'Administrador Brunette', 'password' => 'password', 'role' => User::ROLE_ADMIN, 'status' => User::STATUS_ACTIVE],
        );

        $proveedores = $this->proveedores();
        $insumos = $this->insumos();
        $productos = $this->productos();
        $this->recetas($productos, $insumos);
        $ultimoMes = (string) config('sigesta.historial.hasta', '2026-10');
        $this->historial($productos, $ultimoMes);
        $this->stockInicial($insumos, $proveedores, $productos, $ultimoMes, $admin);
    }

    /** @return array<string, Proveedor> */
    private function proveedores(): array
    {
        $r = [];
        foreach ([
            'lacteos' => ['PRV-LAC', 'Lácteos del Valle S.R.L.', '1023456021', 'Cochabamba'],
            'carnes' => ['PRV-CAR', 'Frigorífico Cochabamba S.A.', '1034567022', 'Cochabamba'],
        ] as $k => [$codigo, $razon, $nit, $dir]) {
            $r[$k] = Proveedor::firstOrCreate(['codigo_proveedor' => $codigo], ['razon_social' => $razon, 'nit' => $nit, 'direccion' => $dir]);
        }

        return $r;
    }

    /** @return array<string, Insumo> indexado por código */
    private function insumos(): array
    {
        $r = [];
        foreach ([
            ['INS-LEC', 'Leche entera', 'lt', 500],
            ['INS-CUL', 'Cultivo láctico (kéfir/yogur)', 'kg', 20],
            ['INS-LPO', 'Leche en polvo', 'kg', 30],
            ['INS-CER', 'Carne de cerdo', 'kg', 150],
            ['INS-RES', 'Carne de res', 'kg', 100],
            ['INS-GRA', 'Grasa de cerdo (tocino)', 'kg', 60],
            ['INS-SAL', 'Sal y curantes', 'kg', 20],
            ['INS-CON', 'Condimentos y especias', 'kg', 15],
            ['INS-TRI', 'Tripa natural', 'kg', 25],
            ['INS-ALM', 'Almidón', 'kg', 30],
        ] as [$codigo, $nombre, $unidad, $minimo]) {
            $r[$codigo] = Insumo::firstOrCreate(
                ['codigo' => $codigo],
                ['nombre' => $nombre, 'unidad_medida' => $unidad, 'stock_minimo' => $minimo, 'porcentaje_alerta_preventiva' => 30],
            );
        }

        return $r;
    }

    /** @return array<string, Producto> indexado por código */
    private function productos(): array
    {
        $r = [];
        foreach ([
            ['PRD-KEF', 'Kéfir', 'lt', 15, 200],
            ['PRD-YOG', 'Yogur', 'lt', 21, 150],
            ['PRD-CHO', 'Chorizo', 'kg', 30, 100],
            ['PRD-MOR', 'Mortadela', 'kg', 45, 80],
            ['PRD-SAL', 'Salchicha viena', 'kg', 40, 80],
        ] as [$codigo, $nombre, $unidad, $vida, $minimo]) {
            $r[$codigo] = Producto::firstOrCreate(
                ['codigo' => $codigo],
                ['nombre' => $nombre, 'unidad_medida' => $unidad, 'dias_vida_util' => $vida, 'stock_minimo' => $minimo, 'porcentaje_alerta_preventiva' => 30],
            );
        }

        return $r;
    }

    /** BOM por 100 unidades de producto terminado (kg o lt) */
    private function recetas(array $productos, array $insumos): void
    {
        $servicio = app(RecetaService::class);
        $formulas = [
            'PRD-KEF' => ['Kéfir estándar', ['INS-LEC' => 100, 'INS-CUL' => 2]],
            'PRD-YOG' => ['Yogur natural', ['INS-LEC' => 95, 'INS-LPO' => 4, 'INS-CUL' => 1.5]],
            'PRD-CHO' => ['Chorizo criollo', ['INS-CER' => 60, 'INS-GRA' => 25, 'INS-SAL' => 2, 'INS-CON' => 2.5, 'INS-TRI' => 3.5]],
            'PRD-MOR' => ['Mortadela clásica', ['INS-RES' => 35, 'INS-CER' => 30, 'INS-GRA' => 15, 'INS-ALM' => 6, 'INS-SAL' => 2.2, 'INS-CON' => 1.5]],
            'PRD-SAL' => ['Salchicha viena', ['INS-CER' => 45, 'INS-RES' => 25, 'INS-GRA' => 12, 'INS-ALM' => 4, 'INS-SAL' => 2, 'INS-CON' => 1.2]],
        ];

        foreach ($formulas as $codigoProducto => [$nombre, $lineas]) {
            $producto = $productos[$codigoProducto];
            if ($producto->recetas()->exists()) {
                continue; // idempotente: no se versiona de nuevo
            }
            $servicio->crearVersion([
                'producto_id' => $producto->id,
                'nombre_receta' => $nombre,
                'rendimiento_base' => 100,
                'insumos' => collect($lineas)->map(fn ($cant, $cod) => [
                    'insumo_id' => $insumos[$cod]->id,
                    'cantidad_requerida' => $cant,
                ])->values()->all(),
            ]);
        }
    }

    private function historial(array $productos, string $ultimoMes): void
    {
        foreach (HistorialVentasGenerator::filas($ultimoMes) as $fila) {
            VentaHistorica::updateOrCreate(
                ['producto_id' => $productos[$fila['producto']]->id, 'periodo' => $fila['periodo'] . '-01'],
                ['cantidad' => $fila['cantidad'], 'origen' => VentaHistorica::ORIGEN_SEMILLA],
            );
        }
    }

    /** Stock inicial: ~55–70 % de la demanda esperada del mes siguiente (calculada con la fórmula de la semilla) */
    private function stockInicial(array $insumos, array $proveedores, array $productos, string $ultimoMes, User $admin): void
    {
        // Solo si no hay lotes de estos insumos (idempotencia)
        if (\App\Models\Lote::query()->whereIn('insumo_id', collect($insumos)->pluck('id'))->exists()) {
            return;
        }

        $siguiente = Carbon::createFromFormat('Y-m-d', $ultimoMes . '-01')->addMonth()->format('Y-m');
        $demanda = [];
        foreach ($productos as $codigo => $producto) {
            $serie = HistorialVentasGenerator::serie($codigo, $siguiente, HistorialVentasGenerator::MESES + 1);
            $demanda[$codigo] = end($serie)['cantidad'];
        }

        $necesidad = array_fill_keys(array_keys($insumos), 0.0);
        foreach ($productos as $codigo => $producto) {
            $receta = $producto->recetas()->where('activa', true)->with('insumos')->first();
            foreach ($receta?->insumos ?? [] as $linea) {
                $codIns = collect($insumos)->search(fn ($i) => $i->id === $linea->insumo_id || $i->id === ($linea->pivot->insumo_id ?? null));
                if ($codIns === false) {
                    continue;
                }
                $cant = (float) ($linea->pivot->cantidad_requerida ?? $linea->cantidad_requerida ?? 0);
                $necesidad[$codIns] += $demanda[$codigo] * $cant / (float) $receta->rendimiento_base;
            }
        }

        $servicio = app(IngresoInsumoService::class);
        foreach ($insumos as $codigo => $insumo) {
            $cantidad = round($necesidad[$codigo] * (self::COBERTURA[$codigo] ?? 0.6), 3);
            if ($cantidad <= 0) {
                continue;
            }
            $esLacteo = in_array($codigo, ['INS-LEC', 'INS-CUL', 'INS-LPO'], true);
            $servicio->registrarEntradaInsumo([
                'insumo_id' => $insumo->id,
                'proveedor_id' => $proveedores[$esLacteo ? 'lacteos' : 'carnes']->id,
                'cantidad' => $cantidad,
                'fecha_vencimiento' => now()->addDays($esLacteo ? 20 : 45)->toDateString(),
                'observaciones' => 'Stock inicial (semilla Brunette)',
            ], $admin->id);
        }
    }
}
