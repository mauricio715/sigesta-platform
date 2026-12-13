<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ventas de un producto en un mes (periodo = día 1 del mes).
 * Alimenta el pronóstico de demanda del servicio de IA.
 */
class VentaHistorica extends Model
{
    public const ORIGEN_IMPORTACION = 'IMPORTACION';
    public const ORIGEN_SEMILLA = 'SEMILLA';

    protected $table = 'ventas_historicas';

    protected $fillable = [
        'producto_id',
        'periodo',
        'cantidad',
        'origen',
    ];

    protected function casts(): array
    {
        return [
            'periodo' => 'date',
            'cantidad' => 'decimal:3',
        ];
    }

    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class);
    }
}
