"""Pronóstico de demanda con Regresión Lineal (scikit-learn + pandas) y plan de abastecimiento.

Dos responsabilidades, ambas sin red ni framework (funciones puras y testeables):

1. Pronóstico mensual por producto: regresión lineal con TENDENCIA (índice de mes) y
   ESTACIONALIDAD mensual (variables indicadoras de mes calendario), evaluada contra un
   modelo base ingenuo ("mismo mes del año anterior") con MAE, MAPE y R².
2. Cruce con recetas (BOM) y stock vigente respetando FEFO para calcular los insumos
   exactos a comprar.

Evaluación honesta: se usa validación de origen móvil (walk-forward, ventana creciente).
Para cada mes de prueba el modelo se entrena SOLO con los meses anteriores y predice el
siguiente; así las métricas miden desempeño fuera de muestra, no el ajuste a datos ya vistos.
"""

from __future__ import annotations

import math
from dataclasses import dataclass, field
from typing import Any

import numpy as np
import pandas as pd
from sklearn.linear_model import LinearRegression
from sklearn.metrics import mean_absolute_error, r2_score

#: Meses mínimos para entrenar (1 intercepto + 1 tendencia + 11 meses indicadores = 13 parámetros)
MIN_MESES_ENTRENAMIENTO = 15
#: Un mes se considera de temporada alta si se proyecta ≥ 125 % de su promedio de los últimos 12 meses
UMBRAL_TEMPORADA_ALTA = 1.25
#: z de un intervalo de predicción de ~80 % (distribución normal)
Z_80 = 1.2816
#: Los meses proyectados se consumen secuencialmente desde la fecha de corte, 30 días cada uno
DIAS_POR_MES = 30


class HistorialInsuficiente(ValueError):
    """Hay menos meses de historia de los necesarios para entrenar el modelo."""


# ======================================================================
#  Modelo de regresión lineal (tendencia + estacionalidad mensual)
# ======================================================================


def _periodos(serie: list[dict[str, Any]]) -> pd.PeriodIndex:
    return pd.PeriodIndex([fila["periodo"] for fila in serie], freq="M")


def matriz_caracteristicas(indices_mes: np.ndarray, meses_calendario: np.ndarray) -> np.ndarray:
    """[tendencia, feb, mar, ..., dic]: enero es la categoría de referencia (la absorbe el intercepto)."""
    columnas = [indices_mes.astype(float)]
    for mes in range(2, 13):
        columnas.append((meses_calendario == mes).astype(float))
    return np.column_stack(columnas)


def _preparar(serie: list[dict[str, Any]]) -> tuple[np.ndarray, np.ndarray, np.ndarray, pd.Period]:
    """Devuelve (índice de mes desde el inicio, mes calendario, cantidades, primer periodo).

    El índice sale del periodo real (no de la posición de la fila): si faltan meses en la
    serie, la tendencia conserva el espaciado correcto.
    """
    if not serie:
        raise HistorialInsuficiente("No hay ventas históricas para este producto.")

    ordenada = sorted(serie, key=lambda f: f["periodo"])
    periodos = _periodos(ordenada)
    primero = periodos[0]
    indices = np.array([(p - primero).n for p in periodos])
    meses = np.array([p.month for p in periodos])
    y = np.array([float(f["cantidad"]) for f in ordenada])
    return indices, meses, y, primero


def _metricas(reales: np.ndarray, predichos: np.ndarray) -> dict[str, float | None]:
    mae = float(mean_absolute_error(reales, predichos))
    con_ventas = reales != 0
    mape = float(np.mean(np.abs(reales[con_ventas] - predichos[con_ventas]) / reales[con_ventas]) * 100) if con_ventas.any() else None
    r2 = float(r2_score(reales, predichos)) if len(reales) >= 2 else None
    return {"mae": mae, "mape": mape, "r2": r2}


@dataclass
class EvaluacionProducto:
    meses_evaluados: int
    modelo: dict[str, float | None]
    base: dict[str, float | None]
    mejora_mae_pct: float | None
    sigma: float
    detalle: list[dict[str, Any]] = field(default_factory=list)


def evaluar_producto(serie: list[dict[str, Any]], min_entrenamiento: int = MIN_MESES_ENTRENAMIENTO) -> EvaluacionProducto | None:
    """Validación de origen móvil frente al modelo base ingenuo (mismo mes del año anterior).

    Devuelve None si no hay al menos 2 meses de prueba. Los meses sin dato 12 meses atrás
    (el modelo base no puede predecirlos) se excluyen de ambos modelos para compararlos
    sobre exactamente los mismos puntos.
    """
    indices, meses, y, primero = _preparar(serie)
    n = len(y)
    posicion_por_indice = {int(i): k for k, i in enumerate(indices)}

    reales: list[float] = []
    del_modelo: list[float] = []
    del_base: list[float] = []
    detalle: list[dict[str, Any]] = []

    for k in range(min_entrenamiento, n):
        anterior = posicion_por_indice.get(int(indices[k]) - 12)
        if anterior is None:
            continue

        regresion = LinearRegression().fit(matriz_caracteristicas(indices[:k], meses[:k]), y[:k])
        prediccion = max(0.0, float(regresion.predict(matriz_caracteristicas(indices[k:k + 1], meses[k:k + 1]))[0]))

        reales.append(float(y[k]))
        del_modelo.append(prediccion)
        del_base.append(float(y[anterior]))
        detalle.append({
            "periodo": str(primero + int(indices[k])),
            "real": float(y[k]),
            "modelo": round(prediccion, 1),
            "base": float(y[anterior]),
        })

    if len(reales) < 2:
        return None

    reales_a, modelo_a, base_a = np.array(reales), np.array(del_modelo), np.array(del_base)
    modelo = _metricas(reales_a, modelo_a)
    base = _metricas(reales_a, base_a)
    mejora = (1 - modelo["mae"] / base["mae"]) * 100 if base["mae"] else None
    sigma = float(np.std(reales_a - modelo_a, ddof=1)) if len(reales_a) >= 2 else 0.0

    return EvaluacionProducto(len(reales_a), modelo, base, mejora, sigma, detalle)


def pronosticar_producto(
    serie: list[dict[str, Any]],
    horizonte: int,
    sigma: float = 0.0,
) -> dict[str, Any]:
    """Entrena con todo el historial y proyecta los próximos `horizonte` meses."""
    indices, meses, y, primero = _preparar(serie)
    if len(y) < MIN_MESES_ENTRENAMIENTO:
        raise HistorialInsuficiente(
            f"Se necesitan al menos {MIN_MESES_ENTRENAMIENTO} meses de ventas para pronosticar (hay {len(y)})."
        )

    regresion = LinearRegression().fit(matriz_caracteristicas(indices, meses), y)
    r2_ajuste = float(r2_score(y, regresion.predict(matriz_caracteristicas(indices, meses))))

    ultimo_indice = int(indices.max())
    futuros = np.arange(ultimo_indice + 1, ultimo_indice + 1 + horizonte)
    periodos_futuros = [primero + int(i) for i in futuros]
    meses_futuros = np.array([p.month for p in periodos_futuros])
    predichos = np.maximum(0.0, regresion.predict(matriz_caracteristicas(futuros, meses_futuros)))

    promedio_12 = float(np.mean(y[-12:]))
    proyeccion = []
    for periodo, valor in zip(periodos_futuros, predichos):
        margen = Z_80 * sigma
        proyeccion.append({
            "periodo": str(periodo),
            "cantidad": round(float(valor), 1),
            "minimo": round(max(0.0, float(valor) - margen), 1),
            "maximo": round(float(valor) + margen, 1),
            "temporada_alta": bool(promedio_12 > 0 and valor >= UMBRAL_TEMPORADA_ALTA * promedio_12),
        })

    return {
        "proyeccion": proyeccion,
        "pendiente_mensual": round(float(regresion.coef_[0]), 3),
        "r2_ajuste": round(r2_ajuste, 4),
        "meses_entrenamiento": int(len(y)),
        "ultimo_periodo": str(primero + ultimo_indice),
    }


def analizar_demanda(
    series: dict[int, dict[str, Any]],
    horizonte: int = 3,
) -> dict[str, Any]:
    """Pronóstico + métricas de todos los productos.

    `series`: {producto_id: {"producto": {...}, "serie": [{"periodo","cantidad"}]}}
    Los productos con historia insuficiente se informan en `omitidos` y no detienen el resto.
    """
    if not 1 <= horizonte <= 12:
        raise ValueError("El horizonte debe estar entre 1 y 12 meses.")

    productos: list[dict[str, Any]] = []
    omitidos: list[dict[str, Any]] = []

    for producto_id, datos in series.items():
        producto = datos["producto"]
        try:
            evaluacion = evaluar_producto(datos["serie"])
            sigma = evaluacion.sigma if evaluacion else 0.0
            resultado = pronosticar_producto(datos["serie"], horizonte, sigma)
        except HistorialInsuficiente as error:
            omitidos.append({"producto_id": producto_id, "codigo": producto.get("codigo"), "motivo": str(error)})
            continue

        productos.append({
            "producto_id": producto_id,
            "codigo": producto.get("codigo"),
            "nombre": producto.get("nombre"),
            "unidad_medida": producto.get("unidad_medida"),
            "historial": [{"periodo": f["periodo"], "cantidad": float(f["cantidad"])} for f in sorted(datos["serie"], key=lambda f: f["periodo"])],
            **resultado,
            "evaluacion": None if evaluacion is None else {
                "meses_evaluados": evaluacion.meses_evaluados,
                "modelo": _redondear(evaluacion.modelo),
                "base_ingenuo": _redondear(evaluacion.base),
                "mejora_mae_pct": None if evaluacion.mejora_mae_pct is None else round(evaluacion.mejora_mae_pct, 1),
                "detalle": evaluacion.detalle,
            },
        })

    return {
        "productos": productos,
        "omitidos": omitidos,
        "metricas_globales": _metricas_globales(productos),
        "metodologia": {
            "modelo": "LinearRegression (scikit-learn): tendencia lineal + estacionalidad mensual (11 variables indicadoras)",
            "base": "Ingenuo estacional: ventas del mismo mes del año anterior",
            "validacion": f"Origen móvil (walk-forward) con ventana creciente; entrenamiento mínimo {MIN_MESES_ENTRENAMIENTO} meses; pronóstico a 1 mes",
            "intervalo": "~80 % (±1,28 σ de los errores de validación)",
            "temporada_alta": f"Mes proyectado ≥ {int(UMBRAL_TEMPORADA_ALTA * 100)} % del promedio de los últimos 12 meses",
        },
    }


def _redondear(metricas: dict[str, float | None]) -> dict[str, float | None]:
    return {"mae": _r(metricas["mae"], 2), "mape": _r(metricas["mape"], 2), "r2": _r(metricas["r2"], 4)}


def _r(valor: float | None, decimales: int) -> float | None:
    return None if valor is None else round(valor, decimales)


def _metricas_globales(productos: list[dict[str, Any]]) -> dict[str, Any] | None:
    """Consolida el desempeño: MAE y MAPE sobre todos los puntos (agrupados); R² = promedio por producto."""
    evaluados = [p for p in productos if p["evaluacion"]]
    if not evaluados:
        return None

    reales: list[float] = []
    modelo: list[float] = []
    base: list[float] = []
    for p in evaluados:
        for fila in p["evaluacion"]["detalle"]:
            reales.append(fila["real"])
            modelo.append(fila["modelo"])
            base.append(fila["base"])

    reales_a = np.array(reales)

    def consolidar(predichos: list[float], clave: str) -> dict[str, float | None]:
        grupo = _metricas(reales_a, np.array(predichos))
        r2s = [p["evaluacion"][clave]["r2"] for p in evaluados if p["evaluacion"][clave]["r2"] is not None]
        return {
            "mae": _r(grupo["mae"], 2),
            "mape": _r(grupo["mape"], 2),
            "r2": _r(float(np.mean(r2s)), 4) if r2s else None,
        }

    resumen_modelo = consolidar(modelo, "modelo")
    resumen_base = consolidar(base, "base_ingenuo")
    mejora = None
    if resumen_base["mae"]:
        mejora = round((1 - resumen_modelo["mae"] / resumen_base["mae"]) * 100, 1)

    return {
        "productos_evaluados": len(evaluados),
        "puntos_evaluados": len(reales),
        "modelo": resumen_modelo,
        "base_ingenuo": resumen_base,
        "mejora_mae_pct": mejora,
        "nota": "MAE y MAPE sobre todos los puntos de prueba; R² es el promedio de los R² por producto.",
    }


# ======================================================================
#  Cruce con recetas (BOM) y stock FEFO
# ======================================================================


def necesidades_por_insumo(
    proyecciones: dict[int, list[dict[str, Any]]],
    recetas: list[dict[str, Any]],
    periodos: list[str],
) -> tuple[dict[int, dict[str, Any]], list[int]]:
    """Explosión de materiales: demanda proyectada × (cantidad_requerida / rendimiento_base).

    `proyecciones`: {producto_id: [{"periodo","cantidad", ...}]}
    `recetas`: recetas ACTIVAS con su 'formula' (como las entrega la API).
    Devuelve ({insumo_id: {...necesidad por mes...}}, productos sin receta activa).
    """
    recetas_por_producto = {r["producto_id"]: r for r in recetas if r.get("activa", True)}
    sin_receta = [pid for pid in proyecciones if pid not in recetas_por_producto]

    insumos: dict[int, dict[str, Any]] = {}
    for producto_id, filas in proyecciones.items():
        receta = recetas_por_producto.get(producto_id)
        if receta is None:
            continue

        rendimiento = float(receta["rendimiento_base"])
        if rendimiento <= 0:
            continue

        demanda_por_periodo = {f["periodo"]: float(f["cantidad"]) for f in filas}
        for linea in receta.get("formula", []):
            entrada = insumos.setdefault(linea["insumo_id"], {
                "insumo_id": linea["insumo_id"],
                "codigo": linea.get("codigo"),
                "nombre": linea.get("nombre"),
                "unidad_medida": linea.get("unidad_medida"),
                "por_periodo": {p: 0.0 for p in periodos},
                "productos": {},
            })
            por_lote = float(linea["cantidad_requerida"]) / rendimiento
            for periodo in periodos:
                cantidad = demanda_por_periodo.get(periodo, 0.0) * por_lote
                entrada["por_periodo"][periodo] += cantidad
                if cantidad:
                    entrada["productos"].setdefault(producto_id, {})[periodo] = cantidad

    return insumos, sin_receta


def consumir_fefo(
    lotes: list[dict[str, Any]],
    necesidades_mensuales: list[float],
    dias_por_mes: int = DIAS_POR_MES,
) -> dict[str, Any]:
    """Simula el consumo mensual contra los lotes en orden FEFO (vence primero, sale primero).

    La necesidad de cada mes se consume a ritmo constante durante sus 30 días. Un lote deja de
    ser utilizable cuando llega su fecha de vencimiento: lo que sobre de él es merma prevista.

    `lotes`: [{"codigo_lote", "cantidad_actual", "dias_para_vencer"}] ya ordenados FEFO.
    Devuelve cubierto/faltante por mes, uso por lote y merma prevista.
    """
    restante = [max(0.0, float(l["cantidad_actual"])) for l in lotes]
    limite = [int(l["dias_para_vencer"]) + 1 for l in lotes]  # el lote sirve hasta el fin de su día de vencimiento
    usado = [0.0] * len(lotes)
    cubierto = []
    faltante = []
    epsilon = 1e-9

    for numero, necesidad in enumerate(necesidades_mensuales):
        inicio = numero * dias_por_mes
        fin = inicio + dias_por_mes
        necesidad = max(0.0, float(necesidad))
        ritmo = necesidad / dias_por_mes
        t = float(inicio)
        cubre = 0.0

        if ritmo > 0:
            while t < fin - epsilon:
                # Primer lote FEFO con saldo que no haya vencido todavía
                indice = next((i for i in range(len(lotes)) if restante[i] > epsilon and limite[i] > t + epsilon), None)
                if indice is None:
                    break

                dt = min(restante[indice] / ritmo, limite[indice] - t, fin - t)
                consumo = ritmo * dt
                restante[indice] -= consumo
                usado[indice] += consumo
                cubre += consumo
                t += dt

        cubierto.append(cubre)
        faltante.append(max(0.0, necesidad - cubre))

    horizonte_dias = len(necesidades_mensuales) * dias_por_mes
    por_lote = []
    merma = 0.0
    for i, lote in enumerate(lotes):
        vence_en_horizonte = limite[i] - 1 < horizonte_dias
        merma_lote = restante[i] if vence_en_horizonte and restante[i] > epsilon else 0.0
        merma += merma_lote
        por_lote.append({
            "codigo_lote": lote.get("codigo_lote"),
            "dias_para_vencer": int(lote["dias_para_vencer"]),
            "saldo": round(float(lote["cantidad_actual"]), 3),
            "consumo_previsto": round(usado[i], 3),
            "merma_prevista": round(merma_lote, 3),
        })

    return {"cubierto": cubierto, "faltante": faltante, "por_lote": por_lote, "merma_prevista": merma}


def calcular_abastecimiento(
    necesidades: dict[int, dict[str, Any]],
    stock_insumos: dict[int, dict[str, Any]],
    periodos: list[str],
    alta_por_producto: dict[int, set[str]],
) -> list[dict[str, Any]]:
    """Insumos a comprar: necesidad proyectada − stock utilizable (FEFO). Solo los que tienen faltante.

    Las cantidades a comprar se redondean hacia arriba a la unidad entera (nunca se compra de menos).
    """
    recomendaciones: list[dict[str, Any]] = []

    for insumo_id, datos in necesidades.items():
        stock = stock_insumos.get(insumo_id, {})
        lotes = stock.get("lotes_fefo", [])
        mensuales = [datos["por_periodo"][p] for p in periodos]
        resultado = consumir_fefo(lotes, mensuales)

        compras = [math.ceil(round(f, 6)) for f in resultado["faltante"]]
        total_compra = sum(compras)
        necesidad_total = sum(mensuales)
        stock_utilizable = sum(resultado["cubierto"])

        primer = next((i for i, c in enumerate(compras) if c > 0), None)
        if primer is None:
            continue

        # ¿Algún mes con faltante es de temporada alta para un producto que usa este insumo?
        meses_alta = [
            periodos[i] for i, c in enumerate(compras)
            if c > 0 and any(periodos[i] in alta_por_producto.get(pid, set()) for pid in datos["productos"])
        ]

        recomendaciones.append({
            "insumo_id": insumo_id,
            "codigo": datos["codigo"],
            "nombre": datos["nombre"],
            "unidad_medida": datos["unidad_medida"],
            "necesidad_total": round(necesidad_total, 3),
            "stock_total": round(sum(max(0.0, float(l["cantidad_actual"])) for l in lotes), 3),
            "stock_utilizable_fefo": round(stock_utilizable, 3),
            "merma_prevista": round(resultado["merma_prevista"], 3),
            "a_comprar_primer_mes": compras[primer],
            "a_comprar_total": total_compra,
            "primer_mes_con_faltante": periodos[primer],
            "temporada_alta": bool(meses_alta),
            "meses_temporada_alta": meses_alta,
            "detalle_mensual": [
                {
                    "periodo": periodos[i],
                    "necesidad": round(mensuales[i], 3),
                    "cubierto_con_stock": round(resultado["cubierto"][i], 3),
                    "a_comprar": compras[i],
                }
                for i in range(len(periodos))
            ],
            "lotes_fefo": resultado["por_lote"],
        })

    # Lo más urgente primero: antes el faltante, y dentro de un mismo mes el de mayor cantidad
    recomendaciones.sort(key=lambda r: (r["primer_mes_con_faltante"], -r["a_comprar_total"]))
    return recomendaciones


def periodos_temporada_alta(productos: list[dict[str, Any]]) -> dict[int, set[str]]:
    """{producto_id: periodos proyectados que son de temporada alta}."""
    return {
        p["producto_id"]: {fila["periodo"] for fila in p["proyeccion"] if fila["temporada_alta"]}
        for p in productos
    }


def plan_completo(
    series: dict[int, dict[str, Any]],
    recetas: list[dict[str, Any]],
    stock_insumos: dict[int, dict[str, Any]],
    horizonte: int = 3,
) -> dict[str, Any]:
    """Pronóstico de demanda → explosión por recetas → stock FEFO → compras recomendadas."""
    demanda = analizar_demanda(series, horizonte)
    productos = demanda["productos"]
    if not productos:
        raise HistorialInsuficiente(
            "Ningún producto tiene historial suficiente para pronosticar. "
            f"Se necesitan al menos {MIN_MESES_ENTRENAMIENTO} meses de ventas por producto."
        )

    periodos = [fila["periodo"] for fila in productos[0]["proyeccion"]]
    proyecciones = {p["producto_id"]: p["proyeccion"] for p in productos}
    necesidades, sin_receta = necesidades_por_insumo(proyecciones, recetas, periodos)
    compras = calcular_abastecimiento(
        necesidades,
        stock_insumos,
        periodos,
        periodos_temporada_alta(productos),
    )

    return {
        "horizonte_meses": horizonte,
        "periodos": periodos,
        "demanda": demanda,
        "abastecimiento": {
            "compras_recomendadas": compras,
            "insumos_analizados": len(necesidades),
            "productos_sin_receta_activa": [
                {"producto_id": pid, "nombre": next((p["nombre"] for p in productos if p["producto_id"] == pid), None)}
                for pid in sin_receta
            ],
            "supuestos": (
                "Los meses proyectados se consumen en secuencia desde hoy (30 días por mes), a ritmo constante. "
                "Se usa el stock vigente en orden FEFO; un lote que vence antes de consumirse deja saldo como merma prevista. "
                "Las cantidades a comprar se redondean hacia arriba a la unidad entera."
            ),
        },
    }
