<?php

namespace Tests\Feature;

use App\Models\Insumo;
use App\Models\Lote;
use App\Models\Producto;
use App\Models\Receta;
use App\Models\VentaHistorica;
use Database\Seeders\BrunetteHistorialSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BrunetteHistorialSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_carga_catalogo_recetas_24_meses_de_ventas_y_stock_inicial(): void
    {
        $this->seed(BrunetteHistorialSeeder::class);

        $this->assertSame(5, Producto::count());
        $this->assertSame(10, Insumo::count());
        $this->assertSame(5, Receta::where('activa', true)->count());
        $this->assertSame(24 * 5, VentaHistorica::count());
        $this->assertSame(VentaHistorica::ORIGEN_SEMILLA, VentaHistorica::value('origen'));
        $this->assertSame(5, VentaHistorica::distinct('producto_id')->count('producto_id'));
        $this->assertSame(10, Lote::where('tipo_item', 'INSUMO')->count());
        $this->assertSame('2024-11', VentaHistorica::min('periodo') ? substr(VentaHistorica::min('periodo'), 0, 7) : null);
    }

    public function test_es_idempotente(): void
    {
        $this->seed(BrunetteHistorialSeeder::class);
        $this->seed(BrunetteHistorialSeeder::class);

        $this->assertSame(5, Producto::count());
        $this->assertSame(5, Receta::count());
        $this->assertSame(24 * 5, VentaHistorica::count());
        $this->assertSame(10, Lote::count());
    }
}
