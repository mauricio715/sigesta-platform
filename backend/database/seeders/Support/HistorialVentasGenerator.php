<?php

namespace Database\Seeders\Support;

use InvalidArgumentException;

/**
 * Generador determinista de 24 meses de ventas para el rubro lácteo y cárnico
 * de Cochabamba (caso Brunette). PHP puro, sin dependencias de Laravel, para
 * poder reutilizarlo desde el seeder, las pruebas y un script de exportación a CSV.
 *
 * Modelo de cada serie:  ventas(mes) = base × tendencia^(t) × estacionalidad(mes calendario) × ruido
 *   - tendencia: crecimiento compuesto mensual (la empresa crece ~10 % anual)
 *   - estacionalidad: factores por mes calendario (1 = mes "normal")
 *   - ruido: variación aleatoria acotada (±4 %), con semilla fija: mismos datos siempre
 *
 * Picos reales del mercado local que se reflejan:
 *   - Chorizo y embutidos: San Juan (junio, parrilladas y fogatas), Carnaval (febrero)
 *     y, sobre todo, las fiestas de fin de año (diciembre).
 *   - Kéfir y yogur: mayor consumo en los meses cálidos (septiembre a febrero);
 *     caída en el invierno seco (junio-julio).
 */
final class HistorialVentasGenerator
{
    public const MESES = 24;
    public const SEMILLA = 20261117;
    public const RUIDO = 0.04;

    /**
     * Perfil por código de producto.
     * estacionalidad: índices 1..12 (enero..diciembre).
     *
     * @return array<string, array{base:int, crecimiento:float, estacionalidad:array<int,float>}>
     */
    public static function perfiles(): array
    {
        return [
            'PRD-KEF' => [ // Kéfir natural (lt)
                'base' => 1500,
                'crecimiento' => 0.009,
                'estacionalidad' => [1 => 1.10, 2 => 1.08, 3 => 1.00, 4 => 0.92, 5 => 0.84, 6 => 0.76, 7 => 0.76, 8 => 0.88, 9 => 1.05, 10 => 1.18, 11 => 1.24, 12 => 1.22],
            ],
            'PRD-YOG' => [ // Yogur natural (lt)
                'base' => 1100,
                'crecimiento' => 0.007,
                'estacionalidad' => [1 => 1.08, 2 => 1.06, 3 => 1.00, 4 => 0.94, 5 => 0.88, 6 => 0.82, 7 => 0.82, 8 => 0.92, 9 => 1.04, 10 => 1.14, 11 => 1.18, 12 => 1.16],
            ],
            'PRD-CHO' => [ // Chorizo (kg): San Juan, Carnaval y fin de año
                'base' => 900,
                'crecimiento' => 0.008,
                'estacionalidad' => [1 => 0.95, 2 => 1.12, 3 => 0.95, 4 => 0.92, 5 => 1.00, 6 => 1.65, 7 => 1.00, 8 => 0.95, 9 => 1.00, 10 => 1.00, 11 => 1.12, 12 => 1.80],
            ],
            'PRD-MOR' => [ // Mortadela (kg): picadas y sándwiches de fiestas
                'base' => 700,
                'crecimiento' => 0.006,
                'estacionalidad' => [1 => 0.90, 2 => 0.92, 3 => 1.05, 4 => 1.02, 5 => 1.02, 6 => 1.18, 7 => 0.95, 8 => 1.02, 9 => 1.05, 10 => 1.02, 11 => 1.10, 12 => 1.38],
            ],
            'PRD-SAL' => [ // Salchicha tipo viena (kg): parrilla y fogatas
                'base' => 600,
                'crecimiento' => 0.010,
                'estacionalidad' => [1 => 0.98, 2 => 1.10, 3 => 0.95, 4 => 0.92, 5 => 0.98, 6 => 1.45, 7 => 0.98, 8 => 0.95, 9 => 1.00, 10 => 1.02, 11 => 1.10, 12 => 1.55],
            ],
        ];
    }

    /**
     * Ventas mensuales (cantidades enteras) de un producto.
     *
     * @param  string  $ultimoMes  'AAAA-MM' del último mes con datos
     * @return array<int, array{periodo:string, cantidad:int}>  en orden cronológico
     */
    public static function serie(string $codigo, string $ultimoMes, int $meses = self::MESES): array
    {
        $perfiles = self::perfiles();
        if (! isset($perfiles[$codigo])) {
            throw new InvalidArgumentException("No hay perfil de ventas para el producto {$codigo}.");
        }
        $perfil = $perfiles[$codigo];

        [$anio, $mes] = self::partir($ultimoMes);
        // Semilla distinta por producto, estable entre ejecuciones y versiones de PHP
        mt_srand(self::SEMILLA + crc32($codigo) % 100000);

        $filas = [];
        for ($i = 0; $i < $meses; $i++) {
            $indice = $anio * 12 + ($mes - 1) - ($meses - 1 - $i);
            $a = intdiv($indice, 12);
            $m = $indice % 12 + 1;

            $ruido = 1 + ((mt_rand() / mt_getrandmax()) * 2 - 1) * self::RUIDO;
            $valor = $perfil['base']
                * ((1 + $perfil['crecimiento']) ** $i)
                * $perfil['estacionalidad'][$m]
                * $ruido;

            $filas[] = ['periodo' => sprintf('%04d-%02d', $a, $m), 'cantidad' => (int) round($valor)];
        }

        return $filas;
    }

    /**
     * Todas las series como filas planas (periodo, codigo_producto, cantidad).
     *
     * @return array<int, array{periodo:string, producto:string, cantidad:int}>
     */
    public static function filas(string $ultimoMes, int $meses = self::MESES): array
    {
        $filas = [];
        foreach (array_keys(self::perfiles()) as $codigo) {
            foreach (self::serie($codigo, $ultimoMes, $meses) as $f) {
                $filas[] = ['periodo' => $f['periodo'], 'producto' => $codigo, 'cantidad' => $f['cantidad']];
            }
        }

        return $filas;
    }

    /** @return array{0:int,1:int} */
    private static function partir(string $periodo): array
    {
        if (! preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $periodo, $m)) {
            throw new InvalidArgumentException("Periodo inválido \"{$periodo}\": use el formato AAAA-MM.");
        }

        return [(int) $m[1], (int) $m[2]];
    }
}
