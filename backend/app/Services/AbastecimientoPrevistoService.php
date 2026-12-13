<?php

namespace App\Services;

use App\Models\Alerta;
use App\Models\Insumo;
use Illuminate\Support\Facades\DB;

/**
 * Registra las alertas ABASTECIMIENTO_PREVISTO que se derivan del pronóstico de
 * demanda. El cálculo (regresión + BOM + FEFO) lo hace el servicio de IA, que
 * solo tiene token de lectura; Laravel es quien persiste las alertas.
 */
class AbastecimientoPrevistoService
{
    private const MAX_MENSAJE = 500;

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array{creadas:int, actualizadas:int, resueltas:int, alertas:array<int, Alerta>}
     */
    public function registrar(array $items, bool $resolverPendientes = false): array
    {
        return DB::transaction(function () use ($items, $resolverPendientes) {
            $creadas = $actualizadas = 0;
            $alertas = [];
            $idsVigentes = [];

            foreach ($items as $item) {
                $insumo = Insumo::findOrFail($item['insumo_id']);
                $idsVigentes[] = $insumo->id;

                $necesidad = (float) ($item['necesidad_total'] ?? 0);
                $utilizable = (float) ($item['stock_utilizable'] ?? 0);
                $alta = ! empty($item['temporada_alta']) || ($necesidad > 0 && $utilizable < 0.5 * $necesidad);

                $alerta = Alerta::updateOrCreate(
                    [
                        'insumo_id' => $insumo->id,
                        'tipo_alerta' => Alerta::ABASTECIMIENTO_PREVISTO,
                        'leida' => false,
                    ],
                    [
                        'mensaje' => $this->mensaje($insumo, $item, $necesidad, $utilizable),
                        'nivel_prioridad' => $alta ? Alerta::PRIORIDAD_ALTA : Alerta::PRIORIDAD_MEDIA,
                    ],
                );

                $alerta->wasRecentlyCreated ? $creadas++ : $actualizadas++;
                $alertas[] = $alerta;
            }

            $resueltas = 0;
            if ($resolverPendientes) {
                // Alertas abiertas de insumos que ya no necesitan compra: se cierran
                $resueltas = Alerta::query()
                    ->where('tipo_alerta', Alerta::ABASTECIMIENTO_PREVISTO)
                    ->where('leida', false)
                    ->whereNotIn('insumo_id', $idsVigentes)
                    ->update(['leida' => true]);
            }

            return compact('creadas', 'actualizadas', 'resueltas', 'alertas');
        });
    }

    /** @param  array<string, mixed>  $item */
    private function mensaje(Insumo $insumo, array $item, float $necesidad, float $utilizable): string
    {
        $unidad = $insumo->unidad_medida;
        $comprar = (float) $item['cantidad_a_comprar'];
        $texto = sprintf(
            'Compra prevista de %s: %s %s%s. Necesidad proyectada %s %s; stock utilizable (FEFO) %s %s.',
            $insumo->nombre,
            $this->num($comprar),
            $unidad,
            ! empty($item['primer_mes']) ? ' antes de ' . $item['primer_mes'] : '',
            $this->num($necesidad),
            $unidad,
            $this->num($utilizable),
            $unidad,
        );

        if (! empty($item['temporada_alta'])) {
            $meses = ! empty($item['meses_temporada_alta']) && is_array($item['meses_temporada_alta'])
                ? ' (' . implode(', ', array_map('strval', $item['meses_temporada_alta'])) . ')'
                : '';
            $texto .= ' Temporada alta' . $meses . '.';
        }

        return mb_substr($texto, 0, self::MAX_MENSAJE);
    }

    private function num(float $valor): string
    {
        return number_format($valor, 2, ',', '.');
    }
}
