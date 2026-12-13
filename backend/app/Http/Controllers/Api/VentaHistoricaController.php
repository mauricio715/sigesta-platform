<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\ImportarVentasRequest;
use App\Models\Producto;
use App\Models\VentaHistorica;
use App\Services\ImportadorVentasService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class VentaHistoricaController extends ApiController
{
    /**
     * GET /api/v1/ventas-historicas?producto_id=&desde=AAAA-MM&hasta=AAAA-MM
     *
     * Series mensuales de ventas agrupadas por producto, en orden cronológico.
     * Es la entrada del modelo de pronóstico (el servicio de IA la lee con su
     * token de solo lectura).
     */
    public function index(Request $request): JsonResponse
    {
        $filtros = $request->validate([
            'producto_id' => ['nullable', 'integer', 'exists:productos,id'],
            'desde' => ['nullable', 'date_format:Y-m'],
            'hasta' => ['nullable', 'date_format:Y-m'],
        ]);

        $ventas = VentaHistorica::query()
            ->when($filtros['producto_id'] ?? null, fn ($q, $id) => $q->where('producto_id', $id))
            ->when($filtros['desde'] ?? null, fn ($q, $desde) => $q->where('periodo', '>=', $desde . '-01'))
            ->when($filtros['hasta'] ?? null, fn ($q, $hasta) => $q->where('periodo', '<=', $hasta . '-01'))
            ->orderBy('periodo')
            ->get(['producto_id', 'periodo', 'cantidad'])
            ->groupBy('producto_id');

        $productos = Producto::query()
            ->whereIn('id', $ventas->keys())
            ->orderBy('nombre')
            ->get(['id', 'codigo', 'nombre', 'unidad_medida']);

        $data = $productos->map(fn (Producto $p) => [
            'producto' => [
                'id' => $p->id,
                'codigo' => $p->codigo,
                'nombre' => $p->nombre,
                'unidad_medida' => $p->unidad_medida,
            ],
            'serie' => $ventas[$p->id]->map(fn (VentaHistorica $v) => [
                'periodo' => $v->periodo->format('Y-m'),
                'cantidad' => (float) $v->cantidad,
            ])->values()->all(),
        ])->values()->all();

        return response()->json([
            'status' => 'success',
            'message' => 'Ventas históricas mensuales.',
            'data' => $data,
            'meta' => [
                'fecha_corte' => now()->toDateTimeString(),
                'productos' => count($data),
                'registros' => $ventas->sum->count(),
            ],
        ]);
    }

    /**
     * POST /api/v1/ventas-historicas/importar (admin) — multipart: archivo, modo?, simular?
     * Importa ventas desde CSV/Excel. Con simular=1 solo valida y cuenta, sin guardar.
     */
    public function importar(ImportarVentasRequest $request, ImportadorVentasService $importador): JsonResponse
    {
        $archivo = $request->file('archivo');

        try {
            $resultado = $importador->importar(
                $archivo->getRealPath(),
                $archivo->getClientOriginalExtension() ?: 'csv',
                $request->validated('modo') ?? ImportadorVentasService::MODO_REEMPLAZAR,
                $request->boolean('simular'),
            );
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }

        if ($resultado['filas_validas'] === 0) {
            return $this->error(
                'Ninguna fila del archivo es válida; no se importó nada.',
                422,
                ['data' => $resultado],
            );
        }

        $mensaje = $resultado['simulacion']
            ? 'Validación completada: no se guardó ningún dato.'
            : sprintf(
                'Importación completada: %d registro(s) nuevo(s) y %d actualizado(s).',
                $resultado['registros_creados'],
                $resultado['registros_actualizados'],
            );

        return $this->success($resultado, $mensaje);
    }
}
