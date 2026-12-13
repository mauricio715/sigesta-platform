<?php

namespace App\Services;

use App\Models\Producto;
use App\Models\VentaHistorica;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Csv;
use PhpOffice\PhpSpreadsheet\Shared\Date as FechaExcel;
use Throwable;

/**
 * Importa ventas históricas desde CSV o Excel (.xlsx/.xls) y las consolida por
 * producto y mes. Acepta tanto filas mensuales como diarias o por transacción:
 * todas las filas de un mismo producto y mes se suman.
 *
 * Columnas (el orden no importa; se aceptan sinónimos):
 *   - periodo | fecha | mes             AAAA-MM, AAAA-MM-DD, DD/MM/AAAA, MM/AAAA o fecha de Excel
 *   - producto | codigo | sku           código del producto (p. ej. PRD-CHO) o su nombre exacto
 *   - cantidad | ventas | unidades      cantidad vendida (>= 0; admite coma decimal)
 *
 * Solo se importan meses completos (anteriores al mes en curso): un mes a medias
 * sesgaría el modelo hacia abajo.
 */
class ImportadorVentasService
{
    public const MAX_FILAS = 50_000;
    public const MODO_REEMPLAZAR = 'reemplazar';
    public const MODO_SUMAR = 'sumar';

    /** Máximo de errores detallados en la respuesta (el conteo total siempre es exacto) */
    private const MAX_ERRORES_DETALLADOS = 50;

    private const ALIAS = [
        'periodo' => ['periodo', 'fecha', 'mes'],
        'producto' => ['producto', 'codigo', 'codigo_producto', 'cod_producto', 'sku'],
        'cantidad' => ['cantidad', 'ventas', 'unidades', 'venta', 'cantidad_vendida'],
    ];

    /**
     * @return array{
     *     simulacion: bool, modo: string, filas_leidas: int, filas_validas: int, filas_con_error: int,
     *     registros_creados: int, registros_actualizados: int, productos: int,
     *     periodo_desde: ?string, periodo_hasta: ?string, errores: array<int, array{fila:int, mensaje:string}>
     * }
     *
     * @throws InvalidArgumentException Archivo ilegible o sin las columnas obligatorias
     */
    public function importar(string $ruta, string $extension, string $modo = self::MODO_REEMPLAZAR, bool $simular = false): array
    {
        if (! in_array($modo, [self::MODO_REEMPLAZAR, self::MODO_SUMAR], true)) {
            throw new InvalidArgumentException('El modo de importación debe ser "reemplazar" o "sumar".');
        }

        $filas = $this->leerFilas($ruta, strtolower($extension));
        [$columnas, $datos] = $this->separarEncabezado($filas);

        if (count($datos) > self::MAX_FILAS) {
            throw new InvalidArgumentException(sprintf('El archivo tiene más de %s filas; divídalo en partes.', number_format(self::MAX_FILAS, 0, ',', '.')));
        }

        $productos = $this->mapaProductos();
        $mesActual = Carbon::now()->startOfMonth();

        /** @var array<string, array{producto_id:int, periodo:string, cantidad:int}> cantidades en milésimas */
        $acumulado = [];
        $errores = [];
        $totalErrores = 0;
        $leidas = 0;

        foreach ($datos as $indice => $fila) {
            $numeroFila = $indice + 2; // fila 1 = encabezado, como se ve en Excel
            if ($this->filaVacia($fila)) {
                continue;
            }
            $leidas++;

            try {
                $productoId = $this->resolverProducto($fila[$columnas['producto']] ?? null, $productos);
                $periodo = $this->parsearPeriodo($fila[$columnas['periodo']] ?? null);
                $cantidad = $this->parsearCantidad($fila[$columnas['cantidad']] ?? null);

                if ($periodo->gte($mesActual)) {
                    throw new InvalidArgumentException(sprintf(
                        'El mes %s aún no termina: solo se importan meses completos.',
                        $periodo->format('Y-m'),
                    ));
                }
            } catch (InvalidArgumentException $e) {
                $totalErrores++;
                if (count($errores) < self::MAX_ERRORES_DETALLADOS) {
                    $errores[] = ['fila' => $numeroFila, 'mensaje' => $e->getMessage()];
                }
                continue;
            }

            $clave = $productoId . '|' . $periodo->format('Y-m');
            $acumulado[$clave] ??= ['producto_id' => $productoId, 'periodo' => $periodo->toDateString(), 'cantidad' => 0];
            $acumulado[$clave]['cantidad'] += $cantidad;
        }

        $creados = 0;
        $actualizados = 0;

        if ($acumulado !== []) {
            $aplicar = function () use ($acumulado, $modo, $simular, &$creados, &$actualizados) {
                $existentes = VentaHistorica::query()
                    ->whereIn('producto_id', array_unique(array_column($acumulado, 'producto_id')))
                    ->get()
                    ->keyBy(fn (VentaHistorica $v) => $v->producto_id . '|' . $v->periodo->format('Y-m'));

                foreach ($acumulado as $clave => $registro) {
                    $actual = $existentes->get($clave);
                    $cantidadNueva = $registro['cantidad'];

                    if ($actual !== null) {
                        if ($modo === self::MODO_SUMAR) {
                            $cantidadNueva += (int) round(((float) $actual->cantidad) * 1000);
                        }
                        $actualizados++;
                        if (! $simular) {
                            $actual->update([
                                'cantidad' => number_format($cantidadNueva / 1000, 3, '.', ''),
                                'origen' => VentaHistorica::ORIGEN_IMPORTACION,
                            ]);
                        }
                        continue;
                    }

                    $creados++;
                    if (! $simular) {
                        VentaHistorica::create([
                            'producto_id' => $registro['producto_id'],
                            'periodo' => $registro['periodo'],
                            'cantidad' => number_format($cantidadNueva / 1000, 3, '.', ''),
                            'origen' => VentaHistorica::ORIGEN_IMPORTACION,
                        ]);
                    }
                }
            };

            $simular ? $aplicar() : DB::transaction($aplicar);
        }

        $periodos = array_column($acumulado, 'periodo');

        return [
            'simulacion' => $simular,
            'modo' => $modo,
            'filas_leidas' => $leidas,
            'filas_validas' => $leidas - $totalErrores,
            'filas_con_error' => $totalErrores,
            'registros_creados' => $creados,
            'registros_actualizados' => $actualizados,
            'productos' => count(array_unique(array_column($acumulado, 'producto_id'))),
            'periodo_desde' => $periodos === [] ? null : substr(min($periodos), 0, 7),
            'periodo_hasta' => $periodos === [] ? null : substr(max($periodos), 0, 7),
            'errores' => $errores,
        ];
    }

    // ---------- Lectura del archivo ----------

    /** @return array<int, array<int, mixed>> */
    private function leerFilas(string $ruta, string $extension): array
    {
        try {
            if (in_array($extension, ['csv', 'txt'], true)) {
                $lector = new Csv();
                $lector->setDelimiter($this->detectarDelimitador($ruta));
                $lector->setInputEncoding(Csv::GUESS_ENCODING);
            } else {
                $lector = IOFactory::createReaderForFile($ruta);
                $lector->setReadDataOnly(true);
            }

            // formatData = false: las fechas llegan como número de serie de Excel y las cantidades como número
            return $lector->load($ruta)->getActiveSheet()->toArray(null, true, false, false);
        } catch (Throwable $e) {
            throw new InvalidArgumentException('No se pudo leer el archivo. Verifique que sea un CSV o Excel válido.');
        }
    }

    /** Excel en español exporta CSV con ";" como separador; se detecta por la primera línea */
    private function detectarDelimitador(string $ruta): string
    {
        $primera = (string) strtok((string) file_get_contents($ruta, false, null, 0, 4096), "\n");

        return substr_count($primera, ';') > substr_count($primera, ',') ? ';' : ',';
    }

    /**
     * @param  array<int, array<int, mixed>>  $filas
     * @return array{0: array{periodo:int, producto:int, cantidad:int}, 1: array<int, array<int, mixed>>}
     */
    private function separarEncabezado(array $filas): array
    {
        $filas = array_values($filas);
        $inicio = 0;
        while ($inicio < count($filas) && $this->filaVacia($filas[$inicio])) {
            $inicio++;
        }

        if ($inicio >= count($filas)) {
            throw new InvalidArgumentException('El archivo está vacío.');
        }

        $normalizados = array_map(fn ($celda) => $this->normalizarEncabezado($celda), $filas[$inicio]);
        $columnas = [];
        foreach (self::ALIAS as $campo => $sinonimos) {
            foreach ($sinonimos as $sinonimo) {
                $posicion = array_search($sinonimo, $normalizados, true);
                if ($posicion !== false) {
                    $columnas[$campo] = $posicion;
                    break;
                }
            }
        }

        $faltantes = array_diff(array_keys(self::ALIAS), array_keys($columnas));
        if ($faltantes !== []) {
            throw new InvalidArgumentException(
                'Faltan columnas obligatorias: ' . implode(', ', $faltantes)
                . '. El encabezado debe incluir periodo (o fecha), producto (código) y cantidad.'
            );
        }

        return [$columnas, array_slice($filas, $inicio + 1)];
    }

    private function normalizarEncabezado(mixed $celda): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '_', Str::lower(Str::ascii((string) $celda))), '_');
    }

    /** @param  array<int, mixed>  $fila */
    private function filaVacia(array $fila): bool
    {
        foreach ($fila as $celda) {
            if ($celda !== null && trim((string) $celda) !== '') {
                return false;
            }
        }

        return true;
    }

    // ---------- Validación de celdas ----------

    /** @return array<string, int> código o nombre (en minúsculas) => id */
    private function mapaProductos(): array
    {
        $mapa = [];
        foreach (Producto::query()->get(['id', 'codigo', 'nombre']) as $producto) {
            $mapa[Str::lower($producto->codigo)] = $producto->id;
            $mapa[Str::lower($producto->nombre)] ??= $producto->id;
        }

        return $mapa;
    }

    /** @param  array<string, int>  $productos */
    private function resolverProducto(mixed $valor, array $productos): int
    {
        $texto = trim((string) $valor);
        if ($texto === '') {
            throw new InvalidArgumentException('Falta el producto.');
        }

        return $productos[Str::lower($texto)]
            ?? throw new InvalidArgumentException("El producto \"{$texto}\" no existe en el catálogo (use su código o nombre exacto).");
    }

    private function parsearPeriodo(mixed $valor): Carbon
    {
        if ($valor === null || trim((string) $valor) === '') {
            throw new InvalidArgumentException('Falta el periodo.');
        }

        // Número de serie de Excel (p. ej. 45658 = 2025-01-01)
        if (is_numeric($valor) && (float) $valor > 20000) {
            return Carbon::instance(FechaExcel::excelToDateTimeObject((float) $valor))->startOfMonth();
        }

        $texto = trim((string) $valor);
        $anio = $mes = $dia = null;

        if (preg_match('#^(\d{4})[-/](\d{1,2})(?:[-/](\d{1,2}))?(?:[ T].*)?$#', $texto, $m)) {
            [$anio, $mes, $dia] = [(int) $m[1], (int) $m[2], isset($m[3]) && $m[3] !== '' ? (int) $m[3] : 1];
        } elseif (preg_match('#^(\d{1,2})[/-](\d{1,2})[/-](\d{4})$#', $texto, $m)) {
            // Formato local: día/mes/año
            [$dia, $mes, $anio] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('#^(\d{1,2})[/-](\d{4})$#', $texto, $m)) {
            [$mes, $anio, $dia] = [(int) $m[1], (int) $m[2], 1];
        }

        if ($anio === null || ! checkdate($mes, $dia, $anio) || $anio < 2000) {
            throw new InvalidArgumentException("Periodo inválido \"{$texto}\": use AAAA-MM, AAAA-MM-DD o DD/MM/AAAA.");
        }

        return Carbon::create($anio, $mes, 1)->startOfDay();
    }

    /** @return int milésimas */
    private function parsearCantidad(mixed $valor): int
    {
        if ($valor === null || trim((string) $valor) === '') {
            throw new InvalidArgumentException('Falta la cantidad.');
        }

        if (is_int($valor) || is_float($valor)) {
            $numero = (float) $valor;
        } else {
            $texto = str_replace([' ', "\u{00A0}"], '', trim((string) $valor));
            $coma = strrpos($texto, ',');
            $punto = strrpos($texto, '.');

            if ($coma !== false && $punto !== false) {
                // El último separador es el decimal; el otro es de miles
                $texto = $coma > $punto
                    ? str_replace(',', '.', str_replace('.', '', $texto))
                    : str_replace(',', '', $texto);
            } elseif ($coma !== false) {
                $texto = str_replace(',', '.', $texto);
            }

            if (! preg_match('/^\d+(\.\d+)?$/', $texto)) {
                throw new InvalidArgumentException("Cantidad inválida \"{$valor}\": debe ser un número mayor o igual a cero.");
            }
            $numero = (float) $texto;
        }

        if (! is_finite($numero) || $numero < 0) {
            throw new InvalidArgumentException("Cantidad inválida \"{$valor}\": no puede ser negativa.");
        }
        if ($numero > 99_999_999) {
            throw new InvalidArgumentException("Cantidad fuera de rango \"{$valor}\".");
        }

        return (int) round($numero * 1000);
    }
}
