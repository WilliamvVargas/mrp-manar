<?php
/**
 * ============================================================================
 *  PASO 1/3 — Exporta las series por grupo para el forecast SEMANAL (Solución 1).
 * ----------------------------------------------------------------------------
 *  Genera CSVs en assets/librerias/python/forecast/ que consume Prophet. El grano
 *  temporal es la SEMANA ISO, identificada por la fecha de su LUNES ('yyyy-MM-dd'):
 *    - grupos.csv              : grupo_id, familia, sub_familia
 *    - grupos_demanda.csv      : grupo_id, semana, demanda   (unidades, historia real)
 *    - grupos_presupuesto.csv  : grupo_id, semana, presupuesto ($, historia + 52 semanas
 *                                futuras). El presupuesto vive por MES en MySQL; se prorratea
 *                                a semana por TASA DIARIA (presupuesto_mes / días_del_mes),
 *                                sumando los días de cada semana -> resuelve las semanas que
 *                                cruzan meses. Los meses futuros sin presupuesto se imputan
 *                                con el mismo mes del año anterior.
 *    - productos_demanda.csv   : grupo_id, producto_codigo, producto_nombre, semana, demanda
 *    - productos_estado.csv    : producto_codigo, activo
 *    - meta.csv                : ultimo_actual (lunes de la última semana completa) + las 52
 *                                semanas a pronosticar (lunes de cada una)
 *
 *  Demanda real = Cantidad (facturas - NC) por artículo y DÍA (SAP), agregada a semana ISO,
 *  hasta la última semana COMPLETA (la anterior a la semana en curso).
 *
 *  Ejecutar:  http://localhost/manar/assets/librerias/forecast/forecast_export.php   (o por CLI)
 *  OJO: script de pruebas, sin control de acceso.
 * ============================================================================
 */

$ip = $_SERVER['REMOTE_ADDR'] ?? '';
if (PHP_SAPI !== 'cli' && !in_array($ip, ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    exit('Solo disponible localmente.');
}
set_time_limit(0);

require_once __DIR__ . '/../../../config/conexion.php';                    // $pdo (MySQL)
require_once __DIR__ . '/../../../config/conexion_sqlserver_factory.php';  // conectarSap()
require_once __DIR__ . '/../../../models/consultas_sap_model.php';
require_once __DIR__ . '/imputar_censura.php';                             // imputarCensuraProducto()
require_once __DIR__ . '/capar_outliers.php';                              // caparOutliersGrupo()
require_once __DIR__ . '/presupuesto_familia.php';                         // presupuesto por familia

const HORIZONTE = 52;   // semanas a pronosticar

// Contexto del presupuesto: empresa activa + versión. Lo pasa el controlador de la
// Explosión de Forecast para NO mezclar el presupuesto de todas las empresas/versiones.
//   CLI:  php forecast_export.php <empresa_id> <version>
//   HTTP: ?empresa_id=...&version=...
// Si no se pasan (ejecución suelta de depuración), se usa TODO el presupuesto (legacy).
if (PHP_SAPI === 'cli') {
    $EMPRESA_ID   = (isset($argv[1]) && $argv[1] !== '') ? $argv[1] : null;
    $VERSION_PRES = (isset($argv[2]) && $argv[2] !== '') ? $argv[2] : null;
    $impArg       = (isset($argv[3]) && $argv[3] !== '') ? $argv[3] : null;   // override A/B: '1'/'0'
    $capArg       = (isset($argv[4]) && $argv[4] !== '') ? $argv[4] : null;   // override A/B: '1'/'0'
    $prodArg      = (isset($argv[5]) && $argv[5] !== '') ? $argv[5] : null;   // override A/B: '1'/'0'
} else {
    $EMPRESA_ID   = (isset($_GET['empresa_id']) && $_GET['empresa_id'] !== '') ? $_GET['empresa_id'] : null;
    $VERSION_PRES = (isset($_GET['version']) && $_GET['version'] !== '') ? $_GET['version'] : null;
    $impArg       = (isset($_GET['imputar']) && $_GET['imputar'] !== '') ? $_GET['imputar'] : null;
    $capArg       = (isset($_GET['capar']) && $_GET['capar'] !== '') ? $_GET['capar'] : null;
    $prodArg      = (isset($_GET['producto']) && $_GET['producto'] !== '') ? $_GET['producto'] : null;
}
// Las dos limpiezas de demanda se deciden POR EMPRESA (columnas forecast_imputar_censura /
// forecast_capar_outliers); los overrides explícitos solo se usan para experimentos A/B.
$IMPUTAR = ($impArg !== null) ? ($impArg === '1') : imputarCensuraHabilitado($pdo, $EMPRESA_ID);
$CAPAR   = ($capArg !== null) ? ($capArg === '1') : caparOutliersHabilitado($pdo, $EMPRESA_ID);

// Forecast propio por PRODUCTO en los grupos SIN presupuesto (columna forecast_producto_sin_pres).
// Se decide por empresa y viaja al paso 2 (Prophet) por meta.csv. Si la base aún no tiene la
// columna, queda apagado (comportamiento anterior: todo se pronostica por grupo).
$PROD_SIN_PRES = false;
if ($prodArg !== null) {
    $PROD_SIN_PRES = ($prodArg === '1');
} elseif (!empty($EMPRESA_ID)) {
    try {
        $stPsp = $pdo->prepare("SELECT forecast_producto_sin_pres FROM empresas WHERE id = ?");
        $stPsp->execute([$EMPRESA_ID]);
        $PROD_SIN_PRES = ((int) $stPsp->fetchColumn() === 1);
    } catch (Throwable $e) {
        $PROD_SIN_PRES = false;
    }
}

// Conexión SAP de la EMPRESA (no la por defecto). En CLI no hay sesión, así que la demanda
// real DEBE salir de la SAP de la empresa recibida; si no, el forecast de otra empresa se
// calcularía con los productos de la empresa por defecto (Manar).
try {
    $pdoSqlsrv = conectarSap($pdo, $EMPRESA_ID);
} catch (Throwable $e) {
    error_log('[FORECAST export SAP] ' . $e->getMessage());
    echo 'ERROR: no se pudo conectar a SAP de la empresa. ' . $e->getMessage() . "\n";
    exit(1);
}

function claveGrupo($f, $s) { return mb_strtoupper(trim((string) $f)) . '||' . mb_strtoupper(trim((string) $s)); }

/** Lunes (ISO) de la semana que contiene la fecha 'yyyy-MM-dd'. Devuelve 'yyyy-MM-dd'. */
function lunesDe($fechaYmd) {
    $d      = new DateTime($fechaYmd);
    $offset = (int) $d->format('N') - 1;   // N: 1=lunes .. 7=domingo
    if ($offset > 0) { $d->modify("-$offset days"); }
    return $d->format('Y-m-d');
}

/** Mes 'yyyy-MM' 12 meses antes (para imputar el presupuesto de meses futuros/faltantes). */
function mesMenos12($mesKey) {
    $d = DateTime::createFromFormat('Y-m-d', $mesKey . '-01');
    $d->modify('-12 months');
    return $d->format('Y-m');
}

header('Content-Type: text/plain; charset=utf-8');

$DIR = __DIR__ . '/../python/forecast';
if (!is_dir($DIR)) { mkdir($DIR, 0777, true); }

// ---- Ventana temporal (semanas ISO) ---------------------------------------
$hoy             = new DateTime('today');
$lunesEstaSemana = new DateTime(lunesDe($hoy->format('Y-m-d')));                 // lunes de la semana en curso
$finActual       = (clone $lunesEstaSemana)->modify('-1 day');                   // domingo anterior = fin de la última semana COMPLETA
$finStr          = $finActual->format('Y-m-d');
$ultimaSemana    = lunesDe($finActual->format('Y-m-d'));                         // lunes de la última semana completa

$forecast = [];
$cur = clone $lunesEstaSemana;
for ($i = 0; $i < HORIZONTE; $i++) { $forecast[] = $cur->format('Y-m-d'); $cur->modify('+7 days'); }
$ultForecast      = end($forecast);
$finForecastSunday = (new DateTime($ultForecast))->modify('+6 days')->format('Y-m-d'); // domingo de la última semana de forecast

echo "Última semana real (lunes): $ultimaSemana   |   Forecast: {$forecast[0]} a $ultForecast (" . HORIZONTE . " semanas)\n";

// ---- 1) Demanda real por producto/DÍA (SAP), agregada a semana ISO --------
$sap    = new ConsultaSap($pdoSqlsrv);
$ventas = $sap->demandaDiariaPorArticulo('', $finStr);
echo "Filas demanda diaria: " . count($ventas) . "\n";

$grupos = []; $gruposInfo = []; $grupoDem = []; $prodAgg = []; $next = 1;
// Venta neta $ por grupo (52 semanas y total): base del reparto del presupuesto de familia.
$grupoNeto52 = []; $grupoNetoTot = [];
$desde52 = (new DateTime($ultimaSemana))->modify('-51 weeks')->format('Y-m-d');
foreach ($ventas as $r) {
    $key = claveGrupo($r['Familia'], $r['SubFamilia']);
    if (!isset($grupos[$key])) { $grupos[$key] = $next; $gruposInfo[$next] = [trim((string) $r['Familia']), trim((string) $r['SubFamilia'])]; $next++; }
    $id  = $grupos[$key];
    $sem = lunesDe($r['Fecha']);   // lunes de la semana ISO del día
    $c   = (float) $r['Cantidad'];
    $neto = (float) ($r['Neto'] ?? 0);
    $grupoNetoTot[$id] = ($grupoNetoTot[$id] ?? 0.0) + $neto;
    if ($sem >= $desde52) { $grupoNeto52[$id] = ($grupoNeto52[$id] ?? 0.0) + $neto; }
    $grupoDem[$id][$sem] = ($grupoDem[$id][$sem] ?? 0.0) + $c;
    if (!isset($prodAgg[$id][$r['CodArticulo']])) { $prodAgg[$id][$r['CodArticulo']] = ['nombre' => $r['Articulo'], 'semanas' => []]; }
    $prodAgg[$id][$r['CodArticulo']]['semanas'][$sem] = ($prodAgg[$id][$r['CodArticulo']]['semanas'][$sem] ?? 0.0) + $c;
}
echo "Grupos: " . count($gruposInfo) . "\n";

// ---- 1.1) Productos ACTIVOS sin ventas -------------------------------------------------
// Todo producto Activo (U_Sta_Art) entra al forecast, tenga o no ventas: se agrega a su grupo
// (Familia‖Sub-Familia) con historia vacía. En el paso 3 recibe participación 0 (no le quita
// demanda a sus hermanos), pero queda en la tabla de forecast y en el MRP (y admite carga
// manual). Solo puede entrar si su grupo existe (tiene historia de ventas): sin serie de grupo
// no hay pronóstico que repartir.
$codsConVenta = [];
foreach ($prodAgg as $prods) { foreach ($prods as $c => $_) { $codsConVenta[trim((string) $c)] = true; } }
$nSinVenta = 0; $nSinGrupo = 0;
foreach ($sap->productosActivosConFamilia() as $p) {
    $c = trim((string) $p['ItemCode']);
    if (isset($codsConVenta[$c])) { continue; }
    $key = claveGrupo($p['Familia'], $p['SubFamilia']);
    if (!isset($grupos[$key])) { $nSinGrupo++; continue; }
    $prodAgg[$grupos[$key]][$c] = ['nombre' => $p['ItemName'], 'semanas' => []];
    $nSinVenta++;
}
echo "Activos sin ventas agregados: $nSinVenta | sin grupo con historia (fuera): $nSinGrupo\n";

// ---- 1.5) Imputación de demanda CENSURADA por quiebre (estacional del producto) --------
// El forecast se entrena con VENTA (no demanda real): en semanas de quiebre la venta cae
// y sesga el modelo a la baja. Se reconstruye el stock (OINM) y se sube la venta de esas
// semanas a la mediana estacional del producto; luego se RE-AGREGA la demanda a grupo.
// Toggle con IMPUTAR (3er arg '0' -> off) para poder comparar en el backtest.
if ($IMPUTAR) {
    $prodWeekly = []; $mapCod = [];   // trimCod => semanas ; trimCod => [id, codRaw]
    foreach ($prodAgg as $id => $prods) {
        foreach ($prods as $codRaw => $info) {
            $t = trim((string) $codRaw);
            $prodWeekly[$t] = $info['semanas'];
            $mapCod[$t]     = [$id, $codRaw];
        }
    }
    $res = imputarCensuraProducto($pdoSqlsrv, $prodWeekly, $ultimaSemana, $finStr);
    foreach ($res['corregido'] as $t => $semanas) {
        if (!isset($mapCod[$t])) { continue; }
        [$id, $codRaw] = $mapCod[$t];
        $prodAgg[$id][$codRaw]['semanas'] = $semanas;
    }
    $grupoDem = [];
    foreach ($prodAgg as $id => $prods) {
        foreach ($prods as $info) {
            foreach ($info['semanas'] as $sem => $d) { $grupoDem[$id][$sem] = ($grupoDem[$id][$sem] ?? 0.0) + $d; }
        }
    }
    $s = $res['stats'];
    echo "Imputación censura: {$s['prod']} productos, {$s['semanas']} semanas (estacional {$s['seasonal']} / fallback {$s['fallback']}), +" . number_format($s['uplift']) . " u\n";
} else {
    echo "Imputación censura: DESACTIVADA (baseline)\n";
}

// ---- 1.6) Capado de OUTLIERS (pedidos-lote one-off), a nivel grupo, DESPUÉS de la
// imputación. Complementa la censura: aquella sube los hoyos, esta recorta los picos que
// distorsionan el nivel que aprende Prophet. Se decide por empresa (override ?capar/argv[4]).
if ($CAPAR) {
    $resC     = caparOutliersGrupo($grupoDem);
    $grupoDem = $resC['corregido'];
    $sc       = $resC['stats'];
    echo "Cap outliers: {$sc['grupos']} grupos, {$sc['semanas']} semanas, -" . number_format($sc['recortado']) . " u\n";
} else {
    echo "Cap outliers: DESACTIVADO (baseline)\n";
}

// ---- 2) Presupuesto por grupo/MES (MySQL) ---------------------------------
// Se acota a la empresa + versión recibidas (si vienen). Así el forecast usa SOLO el
// presupuesto de esa empresa/versión, sin mezclar el resto.
// La sub-familia NULL se toma como presupuesto de FAMILIA y se reparte entre los grupos de
// SAP de esa familia que no tienen presupuesto propio (ver presupuesto_familia.php).
echo 'Presupuesto: empresa=' . ($EMPRESA_ID ?? '(todas)') . ' | version=' . ($VERSION_PRES ?? '(todas)') . "\n";
$presGrupoMes = cargarPresupuestoGrupoMes($pdo, $EMPRESA_ID, $VERSION_PRES);
foreach (aplicarPresupuestoFamilia($presGrupoMes, $gruposInfo, $grupoNeto52, $grupoNetoTot) as $l) { echo "$l\n"; }

/**
 * Prorratea el presupuesto MENSUAL de un grupo a SEMANAS por tasa diaria, entre dos fechas.
 * tasa_diaria(mes) = presupuesto_mes / días_del_mes ; presupuesto_semana = Σ tasa_diaria de sus días.
 * Los meses sin presupuesto (futuros/faltantes) se imputan con el mismo mes del año anterior.
 *
 * @return array [ 'yyyy-MM-dd' (lunes) => presupuesto_semana ]
 */
function presupuestoSemanal($key, $iniMonday, $finSunday, $presGrupoMes) {
    $semana = [];
    $d   = new DateTime($iniMonday);
    $fin = new DateTime($finSunday);
    while ($d <= $fin) {
        $mesKey  = $d->format('Y-m');
        $budMes  = $presGrupoMes[$key][$mesKey] ?? ($presGrupoMes[$key][mesMenos12($mesKey)] ?? 0.0);
        $diasMes = (int) $d->format('t');
        $tasaDia = $diasMes > 0 ? $budMes / $diasMes : 0.0;

        $offset = (int) $d->format('N') - 1;
        $lunes  = (clone $d)->modify($offset > 0 ? "-$offset days" : '+0 days')->format('Y-m-d');
        $semana[$lunes] = ($semana[$lunes] ?? 0.0) + $tasaDia;

        $d->modify('+1 day');
    }
    ksort($semana);
    return $semana;
}

// ---- 3) Escribir CSVs ------------------------------------------------------
$fG = fopen("$DIR/grupos.csv", 'w');            fputcsv($fG, ['grupo_id', 'familia', 'sub_familia']);
$fD = fopen("$DIR/grupos_demanda.csv", 'w');    fputcsv($fD, ['grupo_id', 'semana', 'demanda']);
$fP = fopen("$DIR/grupos_presupuesto.csv", 'w');fputcsv($fP, ['grupo_id', 'semana', 'presupuesto']);
$fA = fopen("$DIR/productos_demanda.csv", 'w'); fputcsv($fA, ['grupo_id', 'producto_codigo', 'producto_nombre', 'semana', 'demanda']);
// Lista COMPLETA de productos por grupo (incluye los activos sin ventas, que no tienen filas
// en productos_demanda.csv). El paso 3 la usa como universo de productos.
$fL = fopen("$DIR/productos.csv", 'w');         fputcsv($fL, ['grupo_id', 'producto_codigo', 'producto_nombre']);

foreach ($gruposInfo as $id => $g) {
    fputcsv($fG, [$id, $g[0], $g[1]]);
    $key = claveGrupo($g[0], $g[1]);

    // demanda del grupo por semana (ordenada)
    $semanas = $grupoDem[$id]; ksort($semanas);
    foreach ($semanas as $sem => $d) { fputcsv($fD, [$id, $sem, round($d, 4)]); }

    // presupuesto del grupo por semana: desde la primera semana de demanda hasta la última de forecast.
    $clavesDem = array_keys($grupoDem[$id]); sort($clavesDem);
    $iniMonday = $clavesDem[0];
    $presSem   = presupuestoSemanal($key, $iniMonday, $finForecastSunday, $presGrupoMes);
    foreach ($presSem as $sem => $val) { fputcsv($fP, [$id, $sem, round($val, 2)]); }

    // demanda por producto y semana
    foreach ($prodAgg[$id] as $cod => $info) {
        fputcsv($fL, [$id, $cod, $info['nombre']]);
        foreach ($info['semanas'] as $sem => $d) { fputcsv($fA, [$id, $cod, $info['nombre'], $sem, round($d, 4)]); }
    }
}
fclose($fG); fclose($fD); fclose($fP); fclose($fA); fclose($fL);

// Estado de actividad del NEGOCIO (OITM.U_Sta_Art): activo = 'Activo'. Los 'Descontinuado'
// se excluirán del forecast (paso 3), redistribuyendo su participación a los activos.
// Criterio cambiado el 2026-08-17 desde validFor/frozenFor a U_Sta_Art: los flags estándar
// estaban desactualizados e incluían ~71 descontinuados en el pronóstico.
$estadoAct = [];
foreach ($sap->estadoActividadProductos() as $e) {
    $estadoAct[$e['ItemCode']] = (trim((string) ($e['U_Sta_Art'] ?? '')) === 'Activo') ? 1 : 0;
}
$fE = fopen("$DIR/productos_estado.csv", 'w'); fputcsv($fE, ['producto_codigo', 'activo']);
$nAct = 0; $nInact = 0;
foreach ($prodAgg as $prods) {
    foreach ($prods as $cod => $info) {
        $a = $estadoAct[$cod] ?? 1; // no está en OITM -> se asume activo (no se excluye por dudas)
        fputcsv($fE, [$cod, $a]);
        $a ? $nAct++ : $nInact++;
    }
}
fclose($fE);
echo "Estado productos -> activos: $nAct | inactivos: $nInact\n";

$fM = fopen("$DIR/meta.csv", 'w'); fputcsv($fM, ['clave', 'valor']);
fputcsv($fM, ['ultimo_actual', $ultimaSemana]);
foreach ($forecast as $k => $s) { fputcsv($fM, ["forecast_$k", $s]); }
fputcsv($fM, ['prod_sin_pres', $PROD_SIN_PRES ? 1 : 0]);   // lo lee el paso 2 (no empieza con 'forecast_')
fclose($fM);
echo 'Forecast por producto en grupos sin presupuesto: ' . ($PROD_SIN_PRES ? 'SI' : 'no') . "\n";

echo "CSVs escritos en assets/librerias/python/forecast/\n";
echo "Listo. Siguiente paso: assets/librerias/python/forecast_prophet.py\n";
