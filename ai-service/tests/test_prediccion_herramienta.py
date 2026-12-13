"""Herramienta #8 (consultar_prediccion_demanda) del asistente de auditoría, con Groq simulado."""

from __future__ import annotations

import asyncio
import json
from types import SimpleNamespace

import pytest

pytest.importorskip("groq")
pytest.importorskip("httpx")

from services.groq_service import HERRAMIENTAS, AsistenteIA  # noqa: E402
from tests.test_prediccion import LaravelHistorial  # noqa: E402


def respuesta_texto(texto):
    return SimpleNamespace(choices=[SimpleNamespace(message=SimpleNamespace(content=texto, tool_calls=None))])


def respuesta_herramientas(nombre, argumentos):
    llamada = SimpleNamespace(id="call_0", type="function", function=SimpleNamespace(name=nombre, arguments=json.dumps(argumentos)))
    return SimpleNamespace(choices=[SimpleNamespace(message=SimpleNamespace(content=None, tool_calls=[llamada]))])


class GroqGuionado:
    def __init__(self, respuestas):
        self._r = list(respuestas)
        self.llamadas = []
        self.chat = SimpleNamespace(completions=SimpleNamespace(create=self._create))

    async def _create(self, **p):
        self.llamadas.append(p)
        return self._r.pop(0)


def nombres_herramientas() -> list[str]:
    return [h["function"]["name"] for h in HERRAMIENTAS]


def test_la_herramienta_8_esta_registrada_junto_a_las_7_anteriores():
    assert len(HERRAMIENTAS) == 8
    assert nombres_herramientas()[-1] == "consultar_prediccion_demanda"


def test_el_asistente_explica_la_prediccion_con_los_datos_de_la_herramienta():
    groq = GroqGuionado([
        respuesta_herramientas("consultar_prediccion_demanda", {"horizonte_meses": 2}),
        respuesta_texto("Compre cerdo antes de diciembre."),
    ])
    asistente = AsistenteIA(LaravelHistorial(), groq, modelo="m")
    resultado = asyncio.run(asistente.responder("¿Qué debo comprar?"))

    assert resultado.herramientas_usadas[0].nombre == "consultar_prediccion_demanda"
    assert resultado.herramientas_usadas[0].exito
    contenido = [m["content"] for m in groq.llamadas[1]["messages"] if m["role"] == "tool"][0]
    assert "compras_recomendadas" in contenido and "metricas_globales" in contenido


def test_herramienta_con_historial_insuficiente_entrega_el_error_al_modelo():
    class Corto(LaravelHistorial):
        async def get_ventas_historicas(self, producto_id=None):
            return {"data": [], "meta": {}}

    groq = GroqGuionado([respuesta_herramientas("consultar_prediccion_demanda", {}), respuesta_texto("No hay historial.")])
    resultado = asyncio.run(AsistenteIA(Corto(), groq, modelo="m").responder("¿Pronóstico?"))
    contenido = [m["content"] for m in groq.llamadas[1]["messages"] if m["role"] == "tool"][0]
    assert "15 meses" in contenido and '"error"' in contenido


