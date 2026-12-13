"""Orquesta el módulo de predicción: lee historial, recetas y stock de Laravel (solo lectura) y aplica el modelo."""

from __future__ import annotations

import asyncio
from typing import Any

from services.laravel_client import LaravelClient
from services.prediccion import plan_completo


class PrediccionServicio:
    def __init__(self, laravel: LaravelClient):
        self._laravel = laravel

    async def generar(self, horizonte: int = 3, producto_id: int | None = None) -> dict[str, Any]:
        """Pronóstico de demanda + compras recomendadas.

        Con `producto_id` solo se pronostica ese producto (las compras recomendadas
        consideran únicamente los insumos de su receta).

        Lanza LaravelApiError si la API no responde y HistorialInsuficiente / ValueError
        si los datos no alcanzan o el horizonte es inválido.
        """
        ventas, recetas, insumos = await asyncio.gather(
            self._laravel.get_ventas_historicas(producto_id),
            self._laravel.get_recetas_activas(),
            self._laravel.get_stock_insumos(),
        )

        series = {
            grupo["producto"]["id"]: {"producto": grupo["producto"], "serie": grupo.get("serie", [])}
            for grupo in ventas.get("data", [])
        }
        stock = {insumo["id"]: insumo for insumo in insumos}

        plan = plan_completo(series, recetas, stock, horizonte)
        plan["fecha_calculo"] = (ventas.get("meta") or {}).get("fecha_corte")
        return plan
