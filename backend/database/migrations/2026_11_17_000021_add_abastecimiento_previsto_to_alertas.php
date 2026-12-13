<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Nuevo tipo de alerta del pronóstico de demanda: ABASTECIMIENTO_PREVISTO
     * (qué insumos comprar y cuánto antes de la temporada alta).
     *
     * En MySQL `tipo_alerta` es un ENUM (no un CHECK): el valor nuevo debe
     * agregarse a la definición de la columna. Las alertas existentes no se tocan.
     */
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return; // otros motores (p. ej. SQLite) no aplican la restricción del ENUM de MySQL
        }

        DB::statement("
            ALTER TABLE alertas MODIFY tipo_alerta ENUM(
                'PREVENTIVA_VENCIMIENTO', 'VENCIMIENTO_CRITICO', 'STOCK_MINIMO', 'ABASTECIMIENTO_PREVISTO'
            ) NOT NULL
        ");
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        // Sin esta limpieza el MODIFY fallaría si hay filas con el valor que se quita
        DB::table('alertas')->where('tipo_alerta', 'ABASTECIMIENTO_PREVISTO')->delete();

        DB::statement("
            ALTER TABLE alertas MODIFY tipo_alerta ENUM(
                'PREVENTIVA_VENCIMIENTO', 'VENCIMIENTO_CRITICO', 'STOCK_MINIMO'
            ) NOT NULL
        ");
    }
};
