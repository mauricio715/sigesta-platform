"""Pruebas del módulo de pronóstico de demanda (regresión lineal + BOM + FEFO).

Solo usa numpy/pandas/scikit-learn: no necesita red, Groq ni Laravel.
Ejecutar:  pytest -q
"""

from __future__ import annotations

import asyncio

import numpy as np
import pytest

from services.prediccion import (
    HistorialInsuficiente,
    analizar_demanda,
    calcular_abastecimiento,
    consumir_fefo,
    evaluar_producto,
    matriz_caracteristicas,
    necesidades_por_insumo,
    plan_completo,
    pronosticar_producto,
)
from services.prediccion_servicio import PrediccionServicio

# ======================================================================
#  Datos de prueba: serie con tendencia + estacionalidad conocida
# ======================================================================

FACTOR = {1: 1.0, 2: 1.0, 3: 1.0, 4: 1.0, 5: 1.1, 6: 1.6, 7: 1.0, 8: 1.0, 9: 1.0, 10: 1.0, 11: 1.1, 12: 1.8}


def serie_sintetica(meses: int = 24, ultimo: tuple[int, int] = (2026, 10), base: float = 1000.0) -> list[dict]:
    """Serie mensual determinista: base × (1 + 1 %)^i × factor del mes (sin ruido)."""
    anio, mes = ultimo
    periodos = []
    for _ in range(meses):
        periodos.append((anio, mes))
        mes -= 1
        if mes == 0:
            anio, mes = anio - 1, 12
    periodos.reverse()
    return [
        {"periodo": f"{a}-{m:02d}", "cantidad": round(base * 1.01**i * FACTOR[m], 3)}
        for i, (a, m) in enumerate(periodos)
    ]


def series_producto(producto_id: int = 1, **kw) -> dict:
    return {producto_id: {"producto": {"id": producto_id, "codigo": f"P{producto_id}", "nombre": f"Prod {producto_id}", "unidad_medida": "kg"}, "serie": serie_sintetica(**kw)}}


# ======================================================================
#  Modelo
# ======================================================================


def test_matriz_de_caracteristicas_tiene_tendencia_y_11_indicadoras():
    x = matriz_caracteristicas(np.array([0, 1, 2]), np.array([1, 2, 12]))
    assert x.shape == (3, 12)
    assert x[:, 0].tolist() == [0, 1, 2]
    assert x[0, 1:].sum() == 0  # enero = categoría de referencia
    assert x[1, 1] == 1  # febrero
    assert x[2, 11] == 1  # diciembre


def test_con_estacionalidad_exacta_el_modelo_la_recupera_y_supera_al_ingenuo():
    evaluacion = evaluar_producto(serie_sintetica())
    assert evaluacion is not None
    assert evaluacion.meses_evaluados == 9  # 24 meses − 15 de entrenamiento mínimo
    assert evaluacion.modelo["r2"] > 0.95
    assert evaluacion.modelo["mae"] < evaluacion.base["mae"]
    assert evaluacion.mejora_mae_pct > 0


def test_pronostico_proyecta_los_picos_de_junio_y_diciembre():
    serie = serie_sintetica(ultimo=(2026, 10))
    r = pronosticar_producto(serie, 8, sigma=0.0)
    por_mes = {f["periodo"]: f["cantidad"] for f in r["proyeccion"]}
    assert list(por_mes)[0] == "2026-11"
    assert por_mes["2026-12"] > 1.5 * por_mes["2026-11"] / 1.1  # pico de fin de año
    assert por_mes["2027-06"] > 1.4 * por_mes["2027-04"]  # pico de San Juan
    assert all(v >= 0 for v in por_mes.values())


def test_el_intervalo_es_ordenado_y_nunca_negativo():
    r = pronosticar_producto(serie_sintetica(), 3, sigma=50.0)
    for f in r["proyeccion"]:
        assert 0 <= f["minimo"] <= f["cantidad"] <= f["maximo"]


def test_historial_corto_no_se_pronostica():
    with pytest.raises(HistorialInsuficiente):
        pronosticar_producto(serie_sintetica(meses=10), 3)
    assert evaluar_producto(serie_sintetica(meses=15)) is None  # sin puntos de prueba


def test_analizar_demanda_omite_productos_sin_historia_y_valida_el_horizonte():
    series = {**series_producto(1), **series_producto(2, meses=6)}
    r = analizar_demanda(series, 3)
    assert [p["producto_id"] for p in r["productos"]] == [1]
    assert r["omitidos"][0]["producto_id"] == 2
    assert r["metricas_globales"]["modelo"]["r2"] > 0.9
    with pytest.raises(ValueError):
        analizar_demanda(series, 0)
    with pytest.raises(ValueError):
        analizar_demanda(series, 13)


# ======================================================================
#  BOM y FEFO
# ======================================================================

RECETA = {
    "producto_id": 1, "activa": True, "rendimiento_base": 100,
    "formula": [
        {"insumo_id": 10, "codigo": "INS-CER", "nombre": "Cerdo", "unidad_medida": "kg", "cantidad_requerida": 60},
        {"insumo_id": 11, "codigo": "INS-SAL", "nombre": "Sal", "unidad_medida": "kg", "cantidad_requerida": 2},
    ],
}


def test_explosion_de_materiales_escala_por_rendimiento_base():
    proy = {1: [{"periodo": "2026-11", "cantidad": 500}, {"periodo": "2026-12", "cantidad": 1000}], 2: [{"periodo": "2026-11", "cantidad": 5}]}
    insumos, sin_receta = necesidades_por_insumo(proy, [RECETA], ["2026-11", "2026-12"])
    assert insumos[10]["por_periodo"] == {"2026-11": 300.0, "2026-12": 600.0}
    assert insumos[11]["por_periodo"]["2026-12"] == 20.0
    assert sin_receta == [2]


def test_receta_inactiva_se_ignora():
    insumos, sin_receta = necesidades_por_insumo({1: [{"periodo": "2026-11", "cantidad": 1}]}, [{**RECETA, "activa": False}], ["2026-11"])
    assert insumos == {} and sin_receta == [1]


def test_fefo_consume_primero_el_que_vence_antes():
    lotes = [
        {"codigo_lote": "A", "cantidad_actual": 100, "dias_para_vencer": 40},
        {"codigo_lote": "B", "cantidad_actual": 100, "dias_para_vencer": 90},
    ]
    r = consumir_fefo(lotes, [120.0])
    assert r["faltante"] == [0.0] and r["merma_prevista"] == 0
    consumo = {l["codigo_lote"]: l["consumo_previsto"] for l in r["por_lote"]}
    assert consumo["A"] == 100 and consumo["B"] == 20


def test_lote_que_vence_antes_de_consumirse_es_merma_y_genera_faltante():
    lotes = [{"codigo_lote": "A", "cantidad_actual": 100, "dias_para_vencer": 5}]
    r = consumir_fefo(lotes, [90.0])  # ritmo 3/día: en 6 días solo se consumen 18
    assert r["merma_prevista"] > 0
    assert r["faltante"][0] > 0
    assert r["cubierto"][0] + r["faltante"][0] == pytest.approx(90.0)


def test_lote_vencido_no_cubre_nada():
    r = consumir_fefo([{"codigo_lote": "X", "cantidad_actual": 50, "dias_para_vencer": -3}], [30.0])
    assert r["cubierto"] == [0.0] and r["faltante"] == [30.0]


def test_compras_se_redondean_hacia_arriba_y_solo_se_recomienda_lo_que_falta():
    periodos = ["2026-11"]
    proy = {1: [{"periodo": "2026-11", "cantidad": 501}]}
    necesidades, _ = necesidades_por_insumo(proy, [RECETA], periodos)  # cerdo 300,6 · sal 10,02
    stock = {
        10: {"lotes_fefo": [{"codigo_lote": "C", "cantidad_actual": 100, "dias_para_vencer": 60}]},
        11: {"lotes_fefo": [{"codigo_lote": "S", "cantidad_actual": 500, "dias_para_vencer": 60}]},
    }
    r = calcular_abastecimiento(necesidades, stock, periodos, {1: {"2026-11"}})
    assert [x["insumo_id"] for x in r] == [10]  # la sal alcanza
    assert r[0]["a_comprar_total"] == 201  # ceil(300,6 − 100)
    assert r[0]["temporada_alta"] is True
    assert r[0]["primer_mes_con_faltante"] == "2026-11"


# ======================================================================
#  Plan completo y servicio
# ======================================================================


def test_plan_completo_cruza_demanda_receta_y_stock():
    series = series_producto(1)
    stock = {10: {"lotes_fefo": [{"codigo_lote": "C", "cantidad_actual": 100, "dias_para_vencer": 60}]}}
    plan = plan_completo(series, [RECETA], stock, horizonte=3)
    assert plan["horizonte_meses"] == 3 and len(plan["periodos"]) == 3
    compras = {c["insumo_id"]: c for c in plan["abastecimiento"]["compras_recomendadas"]}
    assert set(compras) == {10, 11}  # la sal no tiene stock → se compra completa
    assert compras[10]["necesidad_total"] > compras[10]["stock_utilizable_fefo"]
    assert plan["demanda"]["metricas_globales"]["modelo"]["r2"] > 0.9


def test_plan_completo_sin_historia_suficiente_falla_con_mensaje_claro():
    with pytest.raises(HistorialInsuficiente, match="15 meses"):
        plan_completo(series_producto(1, meses=8), [RECETA], {}, 3)


class LaravelHistorial:
    async def get_ventas_historicas(self, producto_id=None):
        grupos = [{"producto": v["producto"], "serie": v["serie"]} for v in series_producto(1).values()]
        return {"data": grupos, "meta": {"fecha_corte": "2026-11-17 10:00:00"}}

    async def get_recetas_activas(self):
        return [RECETA]

    async def get_stock_insumos(self):
        return [{"id": 10, "lotes_fefo": [{"codigo_lote": "C", "cantidad_actual": 100, "dias_para_vencer": 60}]}]


def test_servicio_une_las_tres_fuentes_de_laravel():
    plan = asyncio.run(PrediccionServicio(LaravelHistorial()).generar(horizonte=2))
    assert plan["fecha_calculo"] == "2026-11-17 10:00:00"
    assert plan["horizonte_meses"] == 2
    assert plan["abastecimiento"]["compras_recomendadas"]
