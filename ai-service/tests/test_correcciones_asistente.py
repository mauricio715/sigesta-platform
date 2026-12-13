"""Pruebas sin red de las correcciones del asistente para gpt-oss.

Totales de trazabilidad, normalización de cantidades, filtros opcionales con null y parámetros
enviados a Groq. Ni Groq ni Laravel se llaman: se usan dobles.
"""

from __future__ import annotations

import asyncio
import json
from types import SimpleNamespace
from typing import Any

from services.groq_service import (
    HERRAMIENTAS,
    AsistenteIA,
    _cantidades_a_numero,
    totales_trazabilidad_adelante,
)

# ======================================================================
#  Totales de trazabilidad hacia adelante
# ======================================================================


def trazabilidad_de_prueba() -> dict[str, Any]:
    """Un lote de insumo usado en pan (unidades) y en chorizo (kg), despachado a dos clientes."""
    return {
        "lote_insumo": {"id": 30, "codigo_lote": "LEC-LV-2609"},
        "producciones": [
            {"producto": {"nombre": "Pan de leche", "unidad_medida": "unidad"},
             "lote_producto": {"codigo_lote": "PRD-PAN-1"}},
            {"producto": {"nombre": "Pan de leche", "unidad_medida": "unidad"},
             "lote_producto": {"codigo_lote": "PRD-PAN-2"}},
            {"producto": {"nombre": "Chorizo", "unidad_medida": "kg"},
             "lote_producto": {"codigo_lote": "PRD-CHO-1"}},
        ],
        "clientes_afectados": [
            {"razon_social": "Cafetería Universitaria", "codigo_cliente": "CLI-003", "entregas": [
                {"codigo_despacho": "DSP-1", "producto": "Pan de leche", "lote_producto": "PRD-PAN-1", "cantidad": "70.000"},
                {"codigo_despacho": "DSP-1", "producto": "Pan de leche", "lote_producto": "PRD-PAN-2", "cantidad": "190.000"},
                {"codigo_despacho": "DSP-2", "producto": "Chorizo", "lote_producto": "PRD-CHO-1", "cantidad": "12.500"},
            ]},
            {"razon_social": "Tienda Doña Rosa", "codigo_cliente": "CLI-002", "entregas": [
                {"codigo_despacho": "DSP-3", "producto": "Pan de leche", "lote_producto": "PRD-PAN-1", "cantidad": "230.000"},
            ]},
        ],
        "resumen": {"clientes_afectados": 2},
    }


def test_totales_por_cliente_suman_sus_despachos_sin_mezclar_unidades():
    t = totales_trazabilidad_adelante(trazabilidad_de_prueba())
    cafeteria, rosa = t["totales_por_cliente"]

    assert cafeteria["cliente"] == "Cafetería Universitaria"
    assert cafeteria["despachos"] == 2  # DSP-1 (dos lotes) y DSP-2
    assert cafeteria["por_producto"] == [
        {"producto": "Pan de leche", "unidad": "unidad", "cantidad": 260},
        {"producto": "Chorizo", "unidad": "kg", "cantidad": 12.5},
    ]
    # Nunca 272,5: kg y unidades se totalizan por separado
    assert cafeteria["total"] == [{"unidad": "unidad", "cantidad": 260}, {"unidad": "kg", "cantidad": 12.5}]
    assert rosa["total"] == [{"unidad": "unidad", "cantidad": 230}]


def test_total_general_suma_todos_los_clientes():
    general = totales_trazabilidad_adelante(trazabilidad_de_prueba())["total_general"]

    assert general["clientes"] == 2
    assert general["por_producto"] == [
        {"producto": "Pan de leche", "unidad": "unidad", "cantidad": 490},
        {"producto": "Chorizo", "unidad": "kg", "cantidad": 12.5},
    ]
    assert general["total"] == [{"unidad": "unidad", "cantidad": 490}, {"unidad": "kg", "cantidad": 12.5}]


def test_totales_van_primero_y_se_conservan_los_datos_originales():
    datos = trazabilidad_de_prueba()
    t = totales_trazabilidad_adelante(datos)

    assert list(t)[:3] == ["totales_por_cliente", "total_general", "nota_totales"]
    for clave, valor in datos.items():
        assert t[clave] == valor


def test_sin_clientes_afectados_no_agrega_totales():
    datos = {"lote_insumo": {"id": 1}, "producciones": [], "clientes_afectados": []}
    assert totales_trazabilidad_adelante(datos) == datos


class LaravelTrazabilidad:
    async def get_trazabilidad_insumo(self, lote_id: int) -> dict[str, Any]:
        return {"status": "success", "data": trazabilidad_de_prueba()}


def test_la_herramienta_entrega_los_totales_al_modelo():
    asistente = AsistenteIA(LaravelTrazabilidad(), groq_client=None, modelo="m")
    llamada = SimpleNamespace(function=SimpleNamespace(
        name="rastrear_insumo_hacia_adelante", arguments=json.dumps({"lote_id": 30})))

    contenido, usada = asyncio.run(asistente._ejecutar(llamada))
    datos = json.loads(contenido)

    assert usada.exito
    assert datos["totales_por_cliente"][0]["total"][0] == {"unidad": "unidad", "cantidad": 260}
    assert datos["total_general"]["total"][0]["cantidad"] == 490


# ======================================================================
#  Cantidades con 3 decimales (Laravel las envía como texto)
# ======================================================================


def test_cantidades_exactas_pasan_a_numero():
    assert _cantidades_a_numero({"a": "300.000", "b": "0.800", "c": "-12.500"}) == {"a": 300, "b": 0.8, "c": -12.5}


def test_cantidades_dentro_de_un_texto_se_reescriben():
    texto = "Lote PRD-PAN-20261001-00036 VENCIDO el 2026-10-06 con 300.000 unidad (mínimo 150.000)."
    assert _cantidades_a_numero(texto) == "Lote PRD-PAN-20261001-00036 VENCIDO el 2026-10-06 con 300 unidad (mínimo 150)."


def test_no_toca_codigos_fechas_ni_numeros_con_coma_decimal():
    intactos = ["LEC-LV-2609", "2026-10-05", "16.760,00 kg", "1.000.000,00 kg", "1.015,5", "v2.010", "35.00", "1.2345"]
    assert [_cantidades_a_numero(t) for t in intactos] == intactos


def test_las_claves_no_se_modifican():
    assert _cantidades_a_numero({"300.000": "x"}) == {"300.000": "x"}


# ======================================================================
#  Esquema de herramientas y parámetros enviados a Groq
# ======================================================================


def test_filtros_opcionales_aceptan_null_y_los_requeridos_no():
    for herramienta in HERRAMIENTAS:
        parametros = herramienta["function"]["parameters"]
        requeridos = set(parametros.get("required", []))
        for nombre, esquema in parametros["properties"].items():
            if nombre in requeridos:
                assert "null" not in (esquema["type"] if isinstance(esquema["type"], list) else [esquema["type"]])
            else:
                assert "null" in esquema["type"], f"{herramienta['function']['name']}.{nombre}"
                if "enum" in esquema:
                    assert None in esquema["enum"]


class GroqQueAnota:
    def __init__(self):
        self.parametros: dict[str, Any] = {}
        self.chat = self.completions = self

    async def create(self, **parametros):
        self.parametros = parametros
        mensaje = SimpleNamespace(content="ok", tool_calls=None)
        return SimpleNamespace(choices=[SimpleNamespace(message=mensaje)])


def test_gpt_oss_usa_razonamiento_bajo_y_2500_tokens_de_salida():
    groq = GroqQueAnota()
    asyncio.run(AsistenteIA(None, groq, modelo="openai/gpt-oss-120b").responder("hola"))

    assert groq.parametros["reasoning_effort"] == "low"
    assert groq.parametros["max_completion_tokens"] == 2500
    assert groq.parametros["temperature"] == 0.2


def test_otros_modelos_no_reciben_reasoning_effort():
    groq = GroqQueAnota()
    asyncio.run(AsistenteIA(None, groq, modelo="qwen/qwen3.8-27b").responder("hola"))

    assert "reasoning_effort" not in groq.parametros


def test_modelo_por_defecto_es_gpt_oss_120b():
    groq = GroqQueAnota()
    asyncio.run(AsistenteIA(None, groq).responder("hola"))

    assert groq.parametros["model"] == "openai/gpt-oss-120b"
    assert groq.parametros["reasoning_effort"] == "low"
