"""Endpoint /api/v1/prediccion (con dobles, sin red)."""

from __future__ import annotations

import asyncio

import pytest

pytest.importorskip("fastapi")
pytest.importorskip("httpx")

from fastapi.testclient import TestClient  # noqa: E402

from main import app, get_laravel, get_prediccion  # noqa: E402
from services.laravel_client import LaravelApiError  # noqa: E402
from services.prediccion_servicio import PrediccionServicio  # noqa: E402
from tests.test_ai_service import LaravelSesion  # noqa: E402
from tests.test_prediccion import LaravelHistorial  # noqa: E402


def cliente(laravel=None) -> TestClient:
    app.dependency_overrides.clear()
    app.dependency_overrides[get_laravel] = lambda: LaravelSesion()
    app.dependency_overrides[get_prediccion] = lambda: PrediccionServicio(laravel or LaravelHistorial())
    return TestClient(app)


def test_endpoint_devuelve_el_plan():
    r = cliente().get("/api/v1/prediccion?horizonte=2", headers={"Authorization": "Bearer t"})
    assert r.status_code == 200
    cuerpo = r.json()
    assert cuerpo["status"] == "success"
    assert cuerpo["data"]["horizonte_meses"] == 2
    assert cuerpo["data"]["demanda"]["metricas_globales"]["modelo"]["r2"] > 0.9


def test_endpoint_exige_token_y_valida_horizonte():
    c = cliente()
    assert c.get("/api/v1/prediccion").status_code == 401
    assert c.get("/api/v1/prediccion?horizonte=13", headers={"Authorization": "Bearer t"}).status_code == 422


def test_endpoint_traduce_errores_de_laravel_y_de_historial():
    class Caido(LaravelHistorial):
        async def get_ventas_historicas(self, producto_id=None):
            raise LaravelApiError(503, "sin conexión")

    assert cliente(Caido()).get("/api/v1/prediccion", headers={"Authorization": "Bearer t"}).status_code in (502, 503)

    class Vacio(LaravelHistorial):
        async def get_ventas_historicas(self, producto_id=None):
            return {"data": [], "meta": {}}

    assert cliente(Vacio()).get("/api/v1/prediccion", headers={"Authorization": "Bearer t"}).status_code == 422
