<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Historial de ventas mensuales por producto: insumo de entrada del modelo de
     * pronóstico de demanda (regresión lineal) del servicio de IA.
     * Un registro por producto y mes; el importador (CSV/Excel) lo actualiza.
     */
    public function up(): void
    {
        Schema::create('ventas_historicas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('producto_id')->constrained('productos')->cascadeOnDelete();
            // Siempre el día 1 del mes que resume el registro
            $table->date('periodo');
            $table->decimal('cantidad', 14, 3);
            // IMPORTACION (archivo cargado por la empresa) | SEMILLA (datos de demostración)
            $table->string('origen', 20)->default('IMPORTACION');
            $table->timestamps();

            $table->unique(['producto_id', 'periodo']);
            $table->index('periodo');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE ventas_historicas ADD CONSTRAINT chk_venta_hist_cantidad CHECK (cantidad >= 0)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ventas_historicas');
    }
};
