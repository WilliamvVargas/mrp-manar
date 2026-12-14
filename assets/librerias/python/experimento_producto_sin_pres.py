"""
============================================================================
 EXPERIMENTO — Forecast por PRODUCTO vs reparto del GRUPO, en los grupos SIN presupuesto.
----------------------------------------------------------------------------
 Valida la opción forecast_producto_sin_pres antes de activarla en una empresa.
 Lee los CSV del paso 1 (forecast_export.php) de assets/librerias/python/forecast/
 (grupos, productos, productos_demanda, productos_estado, grupos_presupuesto, meta) y:

   1. Oculta las últimas H semanas reales (por defecto 52) y entrena solo con lo anterior.
   2. Toma los grupos sin presupuesto en el horizonte (mismo criterio que producción).
   3. Para cada producto ACTIVO de venta regular (criterio evaluado al corte) compara:
        A) actual : Prophet del grupo (+ensamble opcional) x participación (52 sem, alfa 0.96)
        B) nuevo  : Prophet del propio producto (+ensamble opcional con su año anterior)
   4. Mide contra la venta real de las semanas ocultas: WAPE semanal, WAPE mensual
      (bloques de 4 semanas) y sesgo del total.

 No escribe en la base de datos. Solo imprime el resultado y deja un CSV con el detalle:
   forecast/experimento_producto_sin_pres.csv

 Uso (con el venv, después del paso 1 de la empresa a evaluar):
   venv/Scripts/python.exe experimento_producto_sin_pres.py [ensamble 0|1] [semanas_ocultas]

 Nota: la venta de productos_demanda.csv ya viene con la imputación de quiebres si la
 empresa la tiene activa; ambos métodos se miden contra la misma serie.
============================================================================
"""

import os
import sys
import logging
import warnings

warnings.filterwarnings('ignore')
logging.getLogger('prophet').setLevel(logging.ERROR)
logging.getLogger('cmdstanpy').setLevel(logging.ERROR)

import pandas as pd
from prophet import Prophet

ENSAMBLE = (len(sys.argv) > 1 and sys.argv[1] == '1')
H        = int(sys.argv[2]) if len(sys.argv) > 2 else 52

ALFA, VENTANA = 0.96, 52          # participación (igual que forecast_cargar.php)
PESO_VENTANA = sum(ALFA ** k for k in range(VENTANA))
MIN_SEMANAS, MIN_SEM_VENTA = 104, 26
CPS = 0.10

DIR = os.path.join(os.path.dirname(os.path.abspath(__file__)), 'forecast')


def leer(nombre, **kw):
    return pd.read_csv(os.path.join(DIR, nombre), **kw)


def nuevo_prophet():
    return Prophet(yearly_seasonality=True, weekly_seasonality=False,
                   daily_seasonality=False, interval_width=0.80, changepoint_prior_scale=CPS)


def continua(df, desde, hasta):
    idx = pd.date_range(desde, hasta, freq='W-MON')
    return df.reindex(idx, fill_value=0.0)


def pronostico(serie, fut):
    """serie: Series indexada por lunes. Prophet (o fallback estacional si es corta/falla)."""
    try:
        if len(serie) < MIN_SEMANAS:
            raise ValueError('corta')
        m = nuevo_prophet()
        m.fit(pd.DataFrame({'ds': serie.index, 'y': serie.values}))
        p = m.predict(pd.DataFrame({'ds': fut}))['yhat'].clip(lower=0).values
        return pd.Series(p, index=fut), True
    except Exception:
        iso = serie.index.isocalendar().week.values
        vals = []
        for ds in fut:
            mismos = serie[iso == ds.isocalendar()[1]]
            v = mismos.tail(3).mean() if len(mismos) else serie.tail(8).mean()
            vals.append(float(v) if pd.notna(v) else 0.0)
        return pd.Series(vals, index=fut), False


def ensamble(fc, serie):
    """50/50 con la misma semana del año anterior (si existe en la serie)."""
    out = fc.copy()
    for ds in fc.index:
        prev = ds - pd.Timedelta(days=364)
        if prev in serie.index:
            out[ds] = 0.5 * fc[ds] + 0.5 * serie[prev]
    return out


def wape(real, pred):
    s = real.abs().sum()
    return (real - pred).abs().sum() / s * 100 if s > 0 else float('nan')


def wape_mensual(real, pred):
    b = pd.Series(range(len(real)), index=real.index) // 4
    return wape(real.groupby(b.values).sum(), pred.groupby(b.values).sum())


# ---- Datos -----------------------------------------------------------------
meta  = leer('meta.csv')
ult   = pd.Timestamp(meta[meta['clave'] == 'ultimo_actual']['valor'].iloc[0])
fsem  = pd.to_datetime(meta[meta['clave'].str.startswith('forecast_')].sort_values('clave')['valor'])
corte = ult - pd.Timedelta(weeks=H)                       # última semana de entrenamiento
ocult = pd.date_range(corte + pd.Timedelta(weeks=1), ult, freq='W-MON')

grupos = leer('grupos.csv').set_index('grupo_id')
pres   = leer('grupos_presupuesto.csv')
pres['ds'] = pd.to_datetime(pres['semana'])
pres_fut = pres[pres['ds'].isin(fsem)].groupby('grupo_id')['presupuesto'].sum()
sin_pres = [g for g in grupos.index if float(pres_fut.get(g, 0.0)) <= 0]

est = leer('productos_estado.csv', dtype={'producto_codigo': str})
inactivos = set(est[est['activo'] == 0]['producto_codigo'])
univ = leer('productos.csv', dtype={'producto_codigo': str})
dem  = leer('productos_demanda.csv', dtype={'producto_codigo': str})
dem['ds'] = pd.to_datetime(dem['semana'])
dem = dem.groupby(['grupo_id', 'producto_codigo', 'ds'], as_index=False)['demanda'].sum()

print('Última semana real: %s | corte: %s | semanas ocultas: %d | ensamble: %s'
      % (ult.date(), corte.date(), len(ocult), 'SI' if ENSAMBLE else 'no'))
print('Grupos sin presupuesto: %d de %d\n' % (len(sin_pres), len(grupos)))

filas = []
for gid in sin_pres:
    fam, sub = grupos.loc[gid, 'familia'], grupos.loc[gid, 'sub_familia']
    dg = dem[dem['grupo_id'] == gid]
    if dg.empty:
        continue
    prods = sorted(set(univ[univ['grupo_id'] == gid]['producto_codigo']) | set(dg['producto_codigo']))
    prods = [p for p in prods if p not in inactivos]

    # Series por producto (solo semanas con fila = como las ve forecast_cargar.php).
    tr = dg[dg['ds'] <= corte]
    if tr.empty:
        continue
    # A) grupo: Prophet sobre la suma, x participación al corte.
    sg = continua(tr.groupby('ds')['demanda'].sum(), tr['ds'].min(), corte)
    fc_g, _ = pronostico(sg, ocult)
    if ENSAMBLE:
        fc_g = ensamble(fc_g, sg)

    # Igual que forecast_cargar.php: las semanas sin venta cuentan como 0, así que se divide
    # por el peso de la ventana COMPLETA (no solo por el de las semanas con venta).
    rates = {}
    for p in prods:
        sp = tr[tr['producto_codigo'] == p]
        k = ((corte - sp['ds']).dt.days // 7)
        sp = sp[(k >= 0) & (k < VENTANA)]
        w = ALFA ** k[sp.index]
        rates[p] = max(0.0, float((w * sp['demanda']).sum() / PESO_VENTANA))
    suma = sum(rates.values())

    n_reg = 0
    for p in prods:
        sp = tr[tr['producto_codigo'] == p].set_index('ds')['demanda']
        if sp.empty:
            continue
        serie = continua(sp, sp.index.min(), corte)
        regular = len(serie) >= MIN_SEMANAS and int((serie.tail(52) > 0).sum()) >= MIN_SEM_VENTA
        if not regular:
            continue
        n_reg += 1
        part = rates[p] / suma if suma > 0 else 0.0
        a = fc_g * part
        b, ok = pronostico(serie, ocult)
        if ENSAMBLE and ok:
            b = ensamble(b, serie)
        real = continua(dg[dg['producto_codigo'] == p].set_index('ds')['demanda'], ocult[0], ult)
        real = real.reindex(ocult, fill_value=0.0)
        filas.append({
            'familia': fam, 'sub_familia': sub, 'producto_codigo': p,
            'real': real.sum(), 'fc_actual': a.sum(), 'fc_nuevo': b.sum(),
            'wape_sem_actual': wape(real, a), 'wape_sem_nuevo': wape(real, b),
            'wape_mes_actual': wape_mensual(real, a), 'wape_mes_nuevo': wape_mensual(real, b),
            'abs_sem_actual': (real - a).abs().sum(), 'abs_sem_nuevo': (real - b).abs().sum(),
            'abs_mes_actual': wape_mensual(real, a) * real.sum() / 100 if real.sum() > 0 else 0,
            'abs_mes_nuevo': wape_mensual(real, b) * real.sum() / 100 if real.sum() > 0 else 0,
        })
    print('  %s / %s: %d productos activos, %d regulares' % (fam, sub, len(prods), n_reg))

if not filas:
    print('\nNo hay productos regulares en grupos sin presupuesto: nada que comparar.')
    sys.exit(0)

r = pd.DataFrame(filas)
r.to_csv(os.path.join(DIR, 'experimento_producto_sin_pres.csv'), index=False)


def resumen(df, titulo):
    real = df['real'].sum()
    if real <= 0:
        return
    print('\n%s (%d productos, venta real %s u)' % (titulo, len(df), format(int(real), ',')))
    print('  %-22s %10s %10s' % ('', 'actual', 'nuevo'))
    print('  %-22s %9.1f%% %9.1f%%' % ('WAPE semanal', df['abs_sem_actual'].sum() / real * 100,
                                      df['abs_sem_nuevo'].sum() / real * 100))
    print('  %-22s %9.1f%% %9.1f%%' % ('WAPE mensual', df['abs_mes_actual'].sum() / real * 100,
                                      df['abs_mes_nuevo'].sum() / real * 100))
    print('  %-22s %+9.1f%% %+9.1f%%' % ('Sesgo del total', (df['fc_actual'].sum() / real - 1) * 100,
                                        (df['fc_nuevo'].sum() / real - 1) * 100))
    mejor = int((df['wape_mes_nuevo'] < df['wape_mes_actual']).sum())
    print('  Productos que mejoran (WAPE mensual): %d de %d' % (mejor, len(df)))


resumen(r, 'TOTAL grupos sin presupuesto')
for (fam, sub), d in r.groupby(['familia', 'sub_familia']):
    resumen(d, '%s / %s' % (fam, sub))
print('\nDetalle por producto: forecast/experimento_producto_sin_pres.csv')
