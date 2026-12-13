import { useMemo, useRef, useState } from 'react';
import { BellPlus, FileUp, Info, RefreshCw, ShieldCheck, TrendingUp } from 'lucide-react';
import { alertasApi, iaApi, ventasHistoricasApi } from '../api/services';
import { mensajeError } from '../api/client';
import { useCargar } from '../hooks/useCargar';
import { useToast } from '../context/ToastContext';
import { useAuth } from '../context/AuthContext';
import Encabezado from '../components/ui/Encabezado';
import Panel from '../components/ui/Panel';
import Boton from '../components/ui/Boton';
import { AvisoError, Cargando, Vacio } from '../components/ui/Estados';
import { formatoCantidad } from '../utils/format';

const MESES = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];

/** '2026-06' -> 'jun 26' */
function etiquetaMes(periodo) {
  const [anio, mes] = periodo.split('-');
  return `${MESES[Number(mes) - 1]} ${anio.slice(2)}`;
}

const decimal = (valor, digitos = 2) =>
  valor === null || valor === undefined ? '—' : Number(valor).toLocaleString('es-BO', { minimumFractionDigits: digitos, maximumFractionDigits: digitos });

const porcentaje = (valor) => (valor === null || valor === undefined ? '—' : `${decimal(valor, 2)} %`);

// ---------------------------------------------------------------------
//  Gráfico SVG: historial + proyección + banda del ~80 %
// ---------------------------------------------------------------------

function GraficoDemanda({ producto }) {
  const ancho = 760;
  const alto = 280;
  const margen = { izq: 56, der: 16, arr: 16, abajo: 34 };

  const historial = producto.historial;
  const proyeccion = producto.proyeccion;
  const todos = [...historial.map((f) => ({ ...f, tipo: 'real' })), ...proyeccion.map((f) => ({ ...f, tipo: 'proyeccion' }))];

  const maximo = Math.max(...todos.map((f) => f.maximo ?? f.cantidad)) * 1.08;
  const x = (i) => margen.izq + (i * (ancho - margen.izq - margen.der)) / Math.max(todos.length - 1, 1);
  const y = (v) => margen.arr + (1 - v / maximo) * (alto - margen.arr - margen.abajo);

  const trazo = (filas, desde) => filas.map((f, i) => `${i === 0 ? 'M' : 'L'}${x(desde + i).toFixed(1)},${y(f.cantidad).toFixed(1)}`).join(' ');
  // La línea proyectada parte del último dato real para que no quede un hueco
  const lineaProyeccion = `M${x(historial.length - 1).toFixed(1)},${y(historial.at(-1).cantidad).toFixed(1)} ${trazo(proyeccion, historial.length).replace(/^M/, 'L')}`;
  const banda =
    proyeccion.map((f, i) => `${i === 0 ? 'M' : 'L'}${x(historial.length + i).toFixed(1)},${y(f.maximo).toFixed(1)}`).join(' ') +
    ' ' +
    [...proyeccion].reverse().map((f, i) => `L${x(todos.length - 1 - i).toFixed(1)},${y(f.minimo).toFixed(1)}`).join(' ') +
    ' Z';

  const marcasY = [0, 0.25, 0.5, 0.75, 1].map((p) => p * maximo);
  const cadaN = todos.length > 18 ? 3 : 2;

  return (
    <figure>
      <svg viewBox={`0 0 ${ancho} ${alto}`} role="img" className="h-auto w-full" aria-label={`Ventas mensuales de ${producto.nombre}: historial y proyección`}>
        {marcasY.map((v) => (
          <g key={v}>
            <line x1={margen.izq} x2={ancho - margen.der} y1={y(v)} y2={y(v)} stroke="#CBD3DC" strokeWidth="1" />
            <text x={margen.izq - 8} y={y(v) + 4} textAnchor="end" fontSize="11" fill="#5B6B7C">
              {Math.round(v).toLocaleString('es-BO')}
            </text>
          </g>
        ))}
        {todos.map((f, i) =>
          i % cadaN === 0 ? (
            <text key={f.periodo} x={x(i)} y={alto - 12} textAnchor="middle" fontSize="11" fill="#5B6B7C">
              {etiquetaMes(f.periodo)}
            </text>
          ) : null,
        )}
        <line x1={x(historial.length - 0.5)} x2={x(historial.length - 0.5)} y1={margen.arr} y2={alto - margen.abajo} stroke="#5B6B7C" strokeDasharray="4 4" />
        <path d={banda} fill="#0E5A73" fillOpacity="0.14" />
        <path d={trazo(historial, 0)} fill="none" stroke="#1F2A37" strokeWidth="2" />
        <path d={lineaProyeccion} fill="none" stroke="#0E5A73" strokeWidth="2.5" strokeDasharray="6 4" />
        {proyeccion.map((f, i) => (
          <circle key={f.periodo} cx={x(historial.length + i)} cy={y(f.cantidad)} r={f.temporada_alta ? 5 : 3.5} fill={f.temporada_alta ? '#C2362F' : '#0E5A73'}>
            <title>{`${etiquetaMes(f.periodo)}: ${formatoCantidad(f.cantidad, producto.unidad_medida)} (rango ${formatoCantidad(f.minimo)}–${formatoCantidad(f.maximo)})`}</title>
          </circle>
        ))}
      </svg>
      <figcaption className="mt-2 flex flex-wrap gap-x-5 gap-y-1 text-sm text-acero">
        <span className="inline-flex items-center gap-2"><span className="h-0.5 w-6 bg-tinta" aria-hidden /> Ventas reales</span>
        <span className="inline-flex items-center gap-2"><span className="h-0.5 w-6 border-t-2 border-dashed border-petroleo" aria-hidden /> Proyección</span>
        <span className="inline-flex items-center gap-2"><span className="size-3 rounded-sm bg-petroleo/20" aria-hidden /> Rango ~80 %</span>
        <span className="inline-flex items-center gap-2"><span className="size-3 rounded-full bg-vencido" aria-hidden /> Temporada alta</span>
      </figcaption>
    </figure>
  );
}

// ---------------------------------------------------------------------
//  Métricas
// ---------------------------------------------------------------------

function TarjetaMetrica({ titulo, modelo, base, formato, mejorSiMayor = false }) {
  const mejora = modelo !== null && base !== null && (mejorSiMayor ? modelo > base : modelo < base);
  return (
    <div className="rounded-lg bg-white p-4 ring-1 ring-linea">
      <p className="text-sm font-medium text-acero">{titulo}</p>
      <p className={`mt-1 font-cond text-3xl font-semibold ${mejora ? 'text-vigente' : ''}`}>{formato(modelo)}</p>
      <p className="mt-1 text-sm text-acero">
        Base “mismo mes del año pasado”: <span className="font-medium text-tinta">{formato(base)}</span>
      </p>
    </div>
  );
}

function PanelMetricas({ demanda }) {
  const g = demanda.metricas_globales;
  if (!g) {
    return (
      <Panel titulo="Desempeño del modelo">
        <Vacio titulo="Sin datos suficientes para validar">Se necesitan más de 15 meses de historial por producto para medir el error del modelo.</Vacio>
      </Panel>
    );
  }

  return (
    <Panel titulo="Desempeño del modelo (validación fuera de muestra)">
      <div className="grid gap-4 p-4 sm:grid-cols-3">
        <TarjetaMetrica titulo="R² (mayor es mejor)" modelo={g.modelo.r2} base={g.base_ingenuo.r2} formato={(v) => decimal(v, 3)} mejorSiMayor />
        <TarjetaMetrica titulo="MAE (error medio absoluto)" modelo={g.modelo.mae} base={g.base_ingenuo.mae} formato={(v) => decimal(v, 2)} />
        <TarjetaMetrica titulo="MAPE (error porcentual)" modelo={g.modelo.mape} base={g.base_ingenuo.mape} formato={porcentaje} />
      </div>
      <p className="flex items-start gap-2 border-t border-linea px-4 py-3 text-sm text-acero">
        <Info className="mt-0.5 size-4 shrink-0" aria-hidden />
        <span>
          Origen móvil (walk-forward): cada mes se predice solo con los meses anteriores. {g.puntos_evaluados} predicciones evaluadas en {g.productos_evaluados} productos;
          el modelo reduce el MAE en {decimal(g.mejora_mae_pct, 1)} % frente a la base. {g.nota}
        </span>
      </p>
    </Panel>
  );
}

// ---------------------------------------------------------------------
//  Compras recomendadas
// ---------------------------------------------------------------------

function PanelCompras({ plan, alRegistrar, registrando }) {
  const compras = plan.abastecimiento.compras_recomendadas;
  const sinReceta = plan.abastecimiento.productos_sin_receta_activa;

  return (
    <Panel
      titulo="Insumos a comprar (receta × demanda × stock FEFO)"
      acciones={
        compras.length > 0 && (
          <Boton icono={BellPlus} cargando={registrando} onClick={alRegistrar}>
            Generar alertas de abastecimiento
          </Boton>
        )
      }
    >
      {compras.length === 0 ? (
        <Vacio titulo="El stock actual cubre la demanda proyectada">No hace falta comprar insumos para los próximos {plan.horizonte_meses} mes(es).</Vacio>
      ) : (
        <div className="overflow-x-auto">
          <table className="w-full min-w-[46rem] text-left">
            <thead className="bg-concreto text-sm text-acero">
              <tr>
                <th className="px-4 py-2 font-medium">Insumo</th>
                <th className="px-4 py-2 text-right font-medium">Necesidad</th>
                <th className="px-4 py-2 text-right font-medium">Stock utilizable</th>
                <th className="px-4 py-2 text-right font-medium">Merma prevista</th>
                <th className="px-4 py-2 text-right font-medium">A comprar</th>
                <th className="px-4 py-2 font-medium">Desde</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-linea">
              {compras.map((c) => (
                <tr key={c.insumo_id}>
                  <td className="px-4 py-3">
                    <span className="font-medium">{c.nombre}</span>
                    {c.temporada_alta && <span className="ml-2 rounded bg-vencido-fondo px-2 py-0.5 text-xs font-semibold text-vencido">Temporada alta</span>}
                  </td>
                  <td className="px-4 py-3 text-right tabular-nums">{formatoCantidad(c.necesidad_total, c.unidad_medida)}</td>
                  <td className="px-4 py-3 text-right tabular-nums">{formatoCantidad(c.stock_utilizable_fefo, c.unidad_medida)}</td>
                  <td className="px-4 py-3 text-right tabular-nums text-acero">{formatoCantidad(c.merma_prevista, c.unidad_medida)}</td>
                  <td className="px-4 py-3 text-right font-semibold tabular-nums">{formatoCantidad(c.a_comprar_total, c.unidad_medida)}</td>
                  <td className="px-4 py-3">{etiquetaMes(c.primer_mes_con_faltante)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {sinReceta.length > 0 && (
        <p className="border-t border-linea px-4 py-3 text-sm text-proximo">
          Sin receta activa (no se calcularon sus insumos): {sinReceta.map((p) => p.nombre ?? `producto ${p.producto_id}`).join(', ')}.
        </p>
      )}
      <p className="border-t border-linea px-4 py-3 text-sm text-acero">{plan.abastecimiento.supuestos}</p>
    </Panel>
  );
}

// ---------------------------------------------------------------------
//  Importación de ventas (solo administrador)
// ---------------------------------------------------------------------

function PanelImportacion({ alImportar }) {
  const entrada = useRef(null);
  const { notificar } = useToast();
  const [modo, setModo] = useState('reemplazar');
  const [procesando, setProcesando] = useState(false);
  const [resultado, setResultado] = useState(null);
  const [error, setError] = useState(null);

  const enviar = async (simular) => {
    const archivo = entrada.current?.files?.[0];
    if (!archivo) {
      setError('Seleccione un archivo CSV o Excel.');
      return;
    }
    setProcesando(true);
    setError(null);
    try {
      const { data, message } = await ventasHistoricasApi.importar(archivo, { modo, simular });
      setResultado(data);
      notificar(message);
      if (!simular) alImportar();
    } catch (e) {
      setResultado(e?.response?.data?.data ?? null);
      setError(mensajeError(e));
    } finally {
      setProcesando(false);
    }
  };

  return (
    <Panel titulo="Importar ventas históricas (CSV / Excel)">
      <div className="space-y-4 p-4">
        <p className="max-w-[75ch] text-sm text-acero">
          Columnas: <strong>periodo</strong> (o fecha), <strong>producto</strong> (código, ej. PRD-CHO) y <strong>cantidad</strong>. Se suman las filas del mismo producto y mes; solo se aceptan meses completos.
        </p>
        <div className="flex flex-wrap items-end gap-3">
          <label className="text-sm font-medium">
            Archivo
            <input ref={entrada} type="file" accept=".csv,.txt,.xlsx,.xls" className="mt-1.5 block min-h-11 w-full max-w-xs rounded-md bg-white px-3 py-2 ring-1 ring-inset ring-linea" />
          </label>
          <label className="text-sm font-medium">
            Si el mes ya existe
            <select value={modo} onChange={(e) => setModo(e.target.value)} className="mt-1.5 block min-h-11 rounded-md bg-white px-3 ring-1 ring-inset ring-linea">
              <option value="reemplazar">Reemplazar</option>
              <option value="sumar">Sumar</option>
            </select>
          </label>
          <Boton variante="secundario" icono={ShieldCheck} cargando={procesando} onClick={() => enviar(true)}>
            Validar sin guardar
          </Boton>
          <Boton icono={FileUp} cargando={procesando} onClick={() => enviar(false)}>
            Importar
          </Boton>
        </div>

        {error && <AvisoError mensaje={error} />}
        {resultado && (
          <div className="rounded-md bg-concreto p-3 text-sm">
            <p>
              {resultado.simulacion ? 'Validación: ' : 'Resultado: '}
              {resultado.filas_validas} de {resultado.filas_leidas} filas válidas · {resultado.registros_creados} nuevos · {resultado.registros_actualizados} actualizados
              {resultado.periodo_desde && ` · ${resultado.periodo_desde} a ${resultado.periodo_hasta}`}
            </p>
            {resultado.errores?.length > 0 && (
              <ul className="mt-2 list-disc space-y-0.5 pl-5 text-vencido">
                {resultado.errores.map((e) => (
                  <li key={`${e.fila}-${e.mensaje}`}>Fila {e.fila}: {e.mensaje}</li>
                ))}
              </ul>
            )}
          </div>
        )}
      </div>
    </Panel>
  );
}

// ---------------------------------------------------------------------
//  Página
// ---------------------------------------------------------------------

export default function PrediccionPage() {
  const { esAdmin } = useAuth();
  const { notificar } = useToast();
  const [horizonte, setHorizonte] = useState(3);
  const [productoId, setProductoId] = useState(null);
  const [registrando, setRegistrando] = useState(false);

  const { datos, cargando, error, recargar } = useCargar(() => iaApi.prediccion({ horizonte }), [horizonte]);
  const plan = datos?.data;
  const productos = plan?.demanda.productos ?? [];
  const seleccionado = useMemo(() => productos.find((p) => p.producto_id === productoId) ?? productos[0], [productos, productoId]);

  const registrarAlertas = async () => {
    setRegistrando(true);
    try {
      const items = plan.abastecimiento.compras_recomendadas.map((c) => ({
        insumo_id: c.insumo_id,
        cantidad_a_comprar: c.a_comprar_total,
        necesidad_total: c.necesidad_total,
        stock_utilizable: c.stock_utilizable_fefo,
        primer_mes: c.primer_mes_con_faltante,
        temporada_alta: c.temporada_alta,
        meses_temporada_alta: c.meses_temporada_alta,
      }));
      const { message } = await alertasApi.registrarAbastecimiento(items, true);
      notificar(message);
    } catch (e) {
      notificar(mensajeError(e), 'error');
    } finally {
      setRegistrando(false);
    }
  };

  return (
    <>
      <Encabezado
        titulo="Predicción de demanda"
        descripcion="Regresión lineal con tendencia y estacionalidad mensual, cruzada con las recetas (BOM) y el stock en orden FEFO."
        acciones={
          <>
            <label className="sr-only" htmlFor="horizonte">Meses a proyectar</label>
            <select id="horizonte" value={horizonte} onChange={(e) => setHorizonte(Number(e.target.value))} className="min-h-11 rounded-md bg-white px-3 ring-1 ring-inset ring-linea">
              {[1, 2, 3, 6, 12].map((m) => (
                <option key={m} value={m}>Próximos {m} {m === 1 ? 'mes' : 'meses'}</option>
              ))}
            </select>
            <Boton variante="secundario" icono={RefreshCw} onClick={recargar}>Recalcular</Boton>
          </>
        }
      />

      <div className="space-y-6">
        {cargando && !plan && <Cargando texto="Entrenando el modelo y calculando compras…" />}
        {error && <AvisoError mensaje={error} alReintentar={recargar} />}

        {plan && (
          <>
            <PanelMetricas demanda={plan.demanda} />

            <Panel
              titulo="Proyección de ventas"
              acciones={
                <select
                  aria-label="Producto"
                  value={seleccionado?.producto_id ?? ''}
                  onChange={(e) => setProductoId(Number(e.target.value))}
                  className="min-h-11 rounded-md bg-white px-3 ring-1 ring-inset ring-linea"
                >
                  {productos.map((p) => (
                    <option key={p.producto_id} value={p.producto_id}>{p.nombre}</option>
                  ))}
                </select>
              }
            >
              {seleccionado ? (
                <div className="space-y-4 p-4">
                  <GraficoDemanda producto={seleccionado} />
                  <div className="overflow-x-auto">
                    <table className="w-full min-w-[30rem] text-left">
                      <thead className="text-sm text-acero">
                        <tr>
                          <th className="py-2 pr-4 font-medium">Mes</th>
                          <th className="py-2 pr-4 text-right font-medium">Demanda proyectada</th>
                          <th className="py-2 pr-4 text-right font-medium">Rango ~80 %</th>
                          <th className="py-2 font-medium" />
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-linea">
                        {seleccionado.proyeccion.map((f) => (
                          <tr key={f.periodo}>
                            <td className="py-2 pr-4">{etiquetaMes(f.periodo)}</td>
                            <td className="py-2 pr-4 text-right font-semibold tabular-nums">{formatoCantidad(f.cantidad, seleccionado.unidad_medida)}</td>
                            <td className="py-2 pr-4 text-right tabular-nums text-acero">{formatoCantidad(f.minimo)} – {formatoCantidad(f.maximo)}</td>
                            <td className="py-2">{f.temporada_alta && <span className="inline-flex items-center gap-1 text-sm font-medium text-vencido"><TrendingUp className="size-4" aria-hidden /> Temporada alta</span>}</td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                  {seleccionado.evaluacion && (
                    <p className="text-sm text-acero">
                      {seleccionado.nombre}: R² {decimal(seleccionado.evaluacion.modelo.r2, 3)} · MAE {decimal(seleccionado.evaluacion.modelo.mae)} · MAPE {porcentaje(seleccionado.evaluacion.modelo.mape)}
                      {' '}(base: R² {decimal(seleccionado.evaluacion.base_ingenuo.r2, 3)} · MAE {decimal(seleccionado.evaluacion.base_ingenuo.mae)} · MAPE {porcentaje(seleccionado.evaluacion.base_ingenuo.mape)}).
                    </p>
                  )}
                </div>
              ) : (
                <Vacio titulo="Sin productos con historial suficiente">Importe al menos 15 meses de ventas por producto.</Vacio>
              )}
              {plan.demanda.omitidos.length > 0 && (
                <p className="border-t border-linea px-4 py-3 text-sm text-proximo">
                  Omitidos por historial insuficiente: {plan.demanda.omitidos.map((o) => o.codigo ?? o.producto_id).join(', ')}.
                </p>
              )}
            </Panel>

            <PanelCompras plan={plan} alRegistrar={registrarAlertas} registrando={registrando} />
          </>
        )}

        {esAdmin && <PanelImportacion alImportar={recargar} />}
      </div>
    </>
  );
}
