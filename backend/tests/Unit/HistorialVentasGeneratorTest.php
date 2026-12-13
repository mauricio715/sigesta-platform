<?php

namespace Tests\Unit;

use Database\Seeders\Support\HistorialVentasGenerator;
use PHPUnit\Framework\TestCase;

/**
 * El generador del historial sintético de Brunette es puro y determinista:
 * las métricas del modelo de pronóstico dependen de que sea reproducible.
 */
class HistorialVentasGeneratorTest extends TestCase
{
    public function test_genera_24_meses_consecutivos_terminando_en_el_mes_indicado(): void
    {
        $serie = HistorialVentasGenerator::serie('PRD-CHO', '2026-10');

        $this->assertCount(24, $serie);
        $this->assertSame('2024-11', $serie[0]['periodo']);
        $this->assertSame('2026-10', $serie[23]['periodo']);
    }

    public function test_es_determinista(): void
    {
        $this->assertSame(
            HistorialVentasGenerator::filas('2026-10'),
            HistorialVentasGenerator::filas('2026-10'),
        );
    }

    public function test_filas_cubre_los_5_productos_con_cantidades_positivas(): void
    {
        $filas = HistorialVentasGenerator::filas('2026-10');

        $this->assertCount(24 * 5, $filas);
        $this->assertSame(
            ['PRD-CHO', 'PRD-KEF', 'PRD-MOR', 'PRD-SAL', 'PRD-YOG'],
            collect($filas)->pluck('producto')->unique()->sort()->values()->all(),
        );
        $this->assertTrue(collect($filas)->every(fn ($f) => $f['cantidad'] > 0));
    }

    public function test_embutidos_tienen_picos_en_junio_y_diciembre(): void
    {
        foreach (['PRD-CHO', 'PRD-SAL'] as $codigo) {
            $porMes = collect(HistorialVentasGenerator::serie($codigo, '2026-10'))
                ->keyBy('periodo')->map(fn ($f) => $f['cantidad']);

            $this->assertGreaterThan($porMes['2026-04'] * 1.2, $porMes['2026-06'], "{$codigo}: San Juan (junio)");
            $this->assertGreaterThan($porMes['2026-09'] * 1.2, $porMes['2025-12'], "{$codigo}: fin de año (diciembre)");
        }
    }

    public function test_la_mortadela_sube_en_diciembre(): void
    {
        $porMes = collect(HistorialVentasGenerator::serie('PRD-MOR', '2026-10'))
            ->keyBy('periodo')->map(fn ($f) => $f['cantidad']);

        $this->assertGreaterThan($porMes['2026-09'] * 1.1, $porMes['2025-12']);
    }

    public function test_el_kefir_vende_mas_en_meses_calidos_que_en_junio_julio(): void
    {
        $porMes = collect(HistorialVentasGenerator::serie('PRD-KEF', '2026-10'))
            ->keyBy('periodo')->map(fn ($f) => $f['cantidad']);

        $this->assertGreaterThan($porMes['2026-07'], $porMes['2025-12']);
        $this->assertGreaterThan($porMes['2026-06'], $porMes['2025-11']);
    }
}
