<?php
/**
 * ============================================================================
 *  PASO 3/3 — Desagrega el forecast del grupo a PRODUCTOS e inserta en la tabla (SEMANAL).
 * ----------------------------------------------------------------------------
 *  Lee de assets/librerias/python/forecast/:
 *    - grupos.csv             (grupo_id -> familia, sub_familia)
 *    - productos_demanda.csv  (demanda real por producto/SEMANA, para la participación)
 *    - grupos_forecast.csv    (pronóstico Prophet por grupo/SEMANA + usa_presupuesto)
 *    - grupos_presupuesto.csv (presupuesto $ semanal por grupo)
 *    - meta.csv               (última semana real)
 *
 *  Participación de cada producto en su grupo = tasa media ponderada de las últimas
 *  52 semanas (peso exponencial alfa^k, más peso a lo reciente), renormalizada entre
 *  los productos activos. Las semanas SIN venta cuentan como 0 (el promedio es sobre las
 *  52 semanas de la ventana, no solo sobre las semanas con venta). TODO producto Activo (U_Sta_Art) entra, tenga o no ventas: sin
 *  ventas recientes (o nunca vendido) su participación es 0 -> forecast 0.
 *
 *    demanda_forecast(producto, semana) = forecast_grupo(semana) * participacion(producto)
 *
 *  usa_presupuesto (por grupo) y venta_presupuestada (participacion × presupuesto de la
 *  semana) viajan a cada producto. Recalcula toda la tabla forecast_x_producto.
 *
 *  Excepción (opción por empresa forecast_producto_sin_pres): en los grupos SIN presupuesto,
 *  los productos de venta regular traen su propio forecast (productos_forecast.csv, paso 2,
 *  metodo 'prophet_prod'/'fallback_prod') y lo usan en vez del reparto. El resto del grupo
 *  sigue con forecast_grupo × participación.
 *
 *  Ejecutar (después de los pasos 1 y 2):  http://localhost/manar/assets/librerias/forecast/forecast_cargar.php
 *  Requiere antes: la tabla forecast_x_producto (parte del esquema en sql/manar.sql)
 * ============================================================================
 */

$ip = $_SERVER['REMOTE_ADDR'] ?? '';
if (PHP_SAPI !== 'cli' && !in_array($ip, ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    exit('Solo disponible localmente.');
}
set_time_limit(0);

require_once __DIR__ . '/../../../config/conexion.php'; // $pdo (MySQL)

const ALFA    = 0.96;   // decaimiento semanal (~equivale al 0.85 mensual: vida media ~4 meses)
const VENTANA = 52;     // semanas hacia atrás para la participación

// Peso total de la ventana completa (Σ alfa^k, k = 0..VENTANA-1): denominador de la tasa.
$PESO_VENTANA = 0.0;
for ($k = 0; $k < VENTANA; $k++) { $PESO_VENTANA += pow(ALFA, $k); }

// Contexto: empresa activa + versión del presupuesto con la que se calcula. Lo pasa el
// controlador de la Explosión. El forecast se guarda ESTAMPADO por empresa/versión, y solo
// se reemplazan las filas de esa empresa (no toda la tabla).
//   CLI:  php forecast_cargar.php <empresa_id> <version>   |   HTTP: ?empresa_id=&version=
if (PHP_SAPI === 'cli') {
    $EMPRESA_ID   = (isset($argv[1]) && $argv[1] !== '') ? $argv[1] : null;
    $VERSION_PRES = (isset($argv[2]) && $argv[2] !== '') ? $argv[2] : null;
} else {
    $EMPRESA_ID   = (isset($_GET['empresa_id']) && $_GET['empresa_id'] !== '') ? $_GET['empresa_id'] : null;
    $VERSION_PRES = (isset($_GET['version']) && $_GET['version'] !== '') ? $_GET['version'] : null;
}

// Índice de semana relativo a un lunes de referencia (DST-safe: usa días de calendario).
function semAIdx($mondayYmd) {
    static $ref = null;
    if ($ref === null) { $ref = new DateTime('2020-01-06'); }   // un lunes cualquiera de referencia
    $dias = (int) $ref->diff(new DateTime($mondayYmd))->days;
    return intdiv($dias, 7);
}

/** Lee un CSV con cabecera y devuelve un arreglo de filas asociativas. */
function leerCsv($ruta) {
    $filas = [];
    if (($fh = fopen($ruta, 'r')) === false) { return $filas; }
    $cab = fgetcsv($fh);
    while (($r = fgetcsv($fh)) !== false) {
        if (count($r) === 1 && $r[0] === null) { continue; }
        $filas[] = array_combine($cab, $r);
    }
    fclose($fh);
    return $filas;
}

header('Content-Type: text/plain; charset=utf-8');
$DIR = __DIR__ . '/../python/forecast';

try {
    // ---- Cargar CSVs -----------------------------------------------------
    $ultimaSem = '';
    foreach (leerCsv("$DIR/meta.csv") as $r) { if ($r['clave'] === 'ultimo_actual') { $ultimaSem = $r['valor']; } }
    if ($ultimaSem === '') { throw new RuntimeException('No se pudo leer meta.csv (¿corriste el paso 1?).'); }
    $ultIdx = semAIdx($ultimaSem);

    $grupos = [];
    foreach (leerCsv("$DIR/grupos.csv") as $r) { $grupos[(int) $r['grupo_id']] = [$r['familia'], $r['sub_familia']]; }

    $prod = []; // [id][cod] => ['nombre'=>, 'semanas'=>[semana=>dem]]
    // Universo de productos por grupo (incluye los activos SIN ventas, que no tienen filas de
    // demanda). Si el CSV no existe (export antiguo), el universo sale solo de la demanda.
    if (is_file("$DIR/productos.csv")) {
        foreach (leerCsv("$DIR/productos.csv") as $r) {
            $prod[(int) $r['grupo_id']][$r['producto_codigo']] = ['nombre' => $r['producto_nombre'], 'semanas' => []];
        }
    }
    foreach (leerCsv("$DIR/productos_demanda.csv") as $r) {
        $id = (int) $r['grupo_id']; $cod = $r['producto_codigo'];
        if (!isset($prod[$id][$cod])) { $prod[$id][$cod] = ['nombre' => $r['producto_nombre'], 'semanas' => []]; }
        $prod[$id][$cod]['semanas'][$r['semana']] = ($prod[$id][$cod]['semanas'][$r['semana']] ?? 0.0) + (float) $r['demanda'];
    }

    $fc = []; $usaPres = []; $tienePres = []; // [id][semana] => yhat/lo/hi/metodo ; [id] => 0/1
    foreach (leerCsv("$DIR/grupos_forecast.csv") as $r) {
        $id = (int) $r['grupo_id'];
        $fc[$id][$r['semana']] = [
            'yhat'   => (float) $r['yhat'],
            'lo'     => (float) $r['yhat_lower'],
            'hi'     => (float) $r['yhat_upper'],
            'metodo' => $r['metodo'],
        ];
        $usaPres[$id] = (int) ($r['usa_presupuesto'] ?? 0);
        // NULL si el CSV es de una versión anterior (sin la columna): la UI lo muestra genérico.
        $tienePres[$id] = (isset($r['tiene_presupuesto']) && $r['tiene_presupuesto'] !== '')
            ? (int) $r['tiene_presupuesto'] : null;
    }

    // Forecast PROPIO por producto (grupos sin presupuesto, productos de venta regular). Lo
    // escribe el paso 2 solo si la empresa lo tiene activo; si no existe o viene vacío, todo
    // se reparte por participación como siempre. [id][cod][semana] => yhat/lo/hi/metodo.
    $fcProd = [];
    if (is_file("$DIR/productos_forecast.csv")) {
        foreach (leerCsv("$DIR/productos_forecast.csv") as $r) {
            $fcProd[(int) $r['grupo_id']][$r['producto_codigo']][$r['semana']] = [
                'yhat'   => (float) $r['yhat'],
                'lo'     => (float) $r['yhat_lower'],
                'hi'     => (float) $r['yhat_upper'],
                'metodo' => $r['metodo'],
            ];
        }
    }
    $nProdPropio = 0;
    foreach ($fcProd as $ps) { $nProdPropio += count($ps); }

    // Estado de actividad: los productos inactivos en SAP se excluyen del forecast.
    $activo = [];
    foreach (leerCsv("$DIR/productos_estado.csv") as $r) { $activo[$r['producto_codigo']] = ((int) $r['activo'] === 1); }

    // Presupuesto $ semanal por grupo (ya prorrateado en el paso 1). [id][semana] => $.
    $presGrupoSem = [];
    foreach (leerCsv("$DIR/grupos_presupuesto.csv") as $r) {
        $presGrupoSem[(int) $r['grupo_id']][$r['semana']] = (float) $r['presupuesto'];
    }

    echo "Grupos: " . count($grupos) . " | con forecast: " . count($fc)
       . " | última semana real: $ultimaSem | estado productos: " . count($activo)
       . " | grupos con presupuesto: " . count($presGrupoSem)
       . " | productos con forecast propio: $nProdPropio\n";

    // ---- Ensamble Prophet + seasonal-naive (50/50) -----------------------
    // Mezcla robusta que reduce varianza (validado por backtest: ~-2 pts WAPE): el yhat de
    // Prophet se promedia con la demanda de la MISMA semana ISO del año anterior (seasonal-naive,
    // desde la historia por grupo). Solo método 'prophet' y si hay dato del año anterior. Se
    // decide POR EMPRESA (columna forecast_ensamble). Se aplica al GRUPO antes de explotar a producto.
    $ENSAMBLE = false;
    try {
        $stE = $pdo->prepare("SELECT forecast_ensamble FROM empresas WHERE id = ?");
        $stE->execute([$EMPRESA_ID]);
        $ENSAMBLE = ((int) $stE->fetchColumn() === 1);
    } catch (Throwable $e) { $ENSAMBLE = false; }

    if ($ENSAMBLE) {
        // Demanda del grupo por semana (suma de productos) = base del seasonal-naive.
        $grpDem = [];
        foreach ($prod as $id => $prods) {
            foreach ($prods as $info) {
                foreach ($info['semanas'] as $sem => $d) { $grpDem[$id][$sem] = ($grpDem[$id][$sem] ?? 0.0) + $d; }
            }
        }
        $mezcladas = 0;
        foreach ($fc as $id => $sems) {
            foreach ($sems as $sem => $f) {
                if ($f['metodo'] !== 'prophet') { continue; }
                $prev = date('Y-m-d', strtotime($sem . ' -364 days'));   // misma semana ISO, año anterior
                if (!isset($grpDem[$id][$prev])) { continue; }           // sin dato -> no mezcla
                $sn    = $grpDem[$id][$prev];
                $nuevo = 0.5 * $f['yhat'] + 0.5 * $sn;
                $delta = $nuevo - $f['yhat'];
                $fc[$id][$sem]['yhat'] = $nuevo;
                $fc[$id][$sem]['lo']   = max(0.0, $f['lo'] + $delta);    // conserva el ancho del intervalo
                $fc[$id][$sem]['hi']   = $f['hi'] + $delta;
                $mezcladas++;
            }
        }
        echo "Ensamble Prophet+snaive (50/50): $mezcladas semanas-grupo mezcladas\n";

        // Mismo ensamble para el forecast propio de cada producto, con SU demanda del año anterior.
        $mezcladasP = 0;
        foreach ($fcProd as $id => $ps) {
            foreach ($ps as $cod => $sems) {
                foreach ($sems as $sem => $f) {
                    if ($f['metodo'] !== 'prophet_prod') { continue; }
                    $prev = date('Y-m-d', strtotime($sem . ' -364 days'));
                    // Sin fila ese lunes = sin venta esa semana (la serie del producto es continua).
                    $sn    = $prod[$id][$cod]['semanas'][$prev] ?? 0.0;
                    $nuevo = 0.5 * $f['yhat'] + 0.5 * $sn;
                    $delta = $nuevo - $f['yhat'];
                    $fcProd[$id][$cod][$sem]['yhat'] = $nuevo;
                    $fcProd[$id][$cod][$sem]['lo']   = max(0.0, $f['lo'] + $delta);
                    $fcProd[$id][$cod][$sem]['hi']   = $f['hi'] + $delta;
                    $mezcladasP++;
                }
            }
        }
        if ($mezcladasP > 0) { echo "Ensamble por producto: $mezcladasP semanas-producto mezcladas\n"; }
    }

    // ---- Insertar --------------------------------------------------------
    // Se reemplaza SOLO el forecast de la empresa activa (no toda la tabla), para no pisar
    // el de otras empresas. <=> es la igualdad null-safe (ejecución suelta sin empresa -> NULL).
    // Columna tiene_presupuesto (¿el grupo tenía presupuesto, aunque no se usara?): se crea si la
    // base aún no la tiene, igual que factor/demanda_forecast_corr en forecast_backtest_cargar.php.
    // (ALTER va antes del DELETE: en MySQL un ALTER confirma la transacción en curso.)
    if (!$pdo->query("SHOW COLUMNS FROM forecast_x_producto LIKE 'tiene_presupuesto'")->fetchAll()) {
        $pdo->exec("ALTER TABLE forecast_x_producto
                    ADD COLUMN tiene_presupuesto tinyint(1) NULL
                        COMMENT 'El grupo tenia presupuesto en el horizonte (aunque no se usara)'
                        AFTER usa_presupuesto");
    }

    $del = $pdo->prepare("DELETE FROM forecast_x_producto WHERE empresa_id <=> ?");
    $del->execute([$EMPRESA_ID]);

    $ins = $pdo->prepare("
        INSERT INTO forecast_x_producto
            (empresa_id, version_presupuesto,
             iso_year, iso_week, semana_inicio, familia, sub_familia, producto_codigo, producto_nombre,
             demanda_forecast, forecast_grupo, forecast_grupo_min, forecast_grupo_max,
             participacion, metodo, presupuesto_grupo, venta_presupuestada, usa_presupuesto,
             tiene_presupuesto, semanas_historia)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
    ");

    $pdo->beginTransaction();
    $filas = 0; $gruposUsados = 0; $inactivosExcluidos = 0;
    foreach ($grupos as $id => $g) {
        if (empty($prod[$id]) || empty($fc[$id])) { continue; }

        // Participación: tasa ponderada (52 semanas hasta la última real) por producto ACTIVO.
        // semanas_historia = nº de semanas con venta real del producto (toda su historia): mide
        // la CANTIDAD de datos que respalda su forecast (insumo de la calidad del registro).
        $rates = []; $nombres = []; $semHist = [];
        foreach ($prod[$id] as $cod => $info) {
            if (isset($activo[$cod]) && !$activo[$cod]) { $inactivosExcluidos++; continue; } // inactivo en SAP -> fuera

            // Solo vienen las semanas CON venta; las que faltan valen 0. Por eso se divide por el
            // peso de la ventana COMPLETA: dividir solo por el peso de las semanas con venta inflaba
            // a los productos esporádicos (pocas semanas, cantidades grandes) y castigaba a los de
            // venta regular (backtest: error por producto 67% -> 51% con el grupo real).
            $np = 0.0;
            foreach ($info['semanas'] as $sem => $dem) {
                $k = $ultIdx - semAIdx($sem);
                if ($k < 0 || $k >= VENTANA) { continue; }
                $np += pow(ALFA, $k) * $dem;
            }
            // Todo producto ACTIVO entra al forecast, tenga o no ventas recientes: sin venta en la
            // ventana (o nunca vendido) su tasa es 0 -> participación 0 (forecast 0, no le quita
            // demanda a sus hermanos), pero queda en la tabla y en el MRP y admite carga manual.
            $rate = max(0.0, $np / $PESO_VENTANA);
            $rates[$cod] = $rate; $nombres[$cod] = $info['nombre'];
            $semHist[$cod] = count($info['semanas']);   // semanas con venta real (historia del producto)
        }
        if (!$rates) { continue; }   // grupo sin productos activos
        $suma = array_sum($rates);   // puede ser 0 si nadie del grupo vendió en la ventana
        $gruposUsados++;
        $flag = $usaPres[$id] ?? 0;
        // La versión de presupuesto solo aplica si el grupo se pronosticó CON presupuesto
        // (flag=1). Si no lo usó, la fila no tiene versión (queda NULL -> en blanco en la UI).
        $versionRow = ($flag === 1) ? $VERSION_PRES : null;

        foreach ($fc[$id] as $sem => $f) {
            $ts   = strtotime($sem);
            $isoY = (int) date('o', $ts);   // año ISO
            $isoW = (int) date('W', $ts);   // semana ISO
            // Presupuesto $ del grupo en esta semana (mismo para todos sus productos). Solo se
            // guarda si el grupo usa presupuesto (flag=1); si no, queda NULL (no aplica).
            $presGrupo = ($flag === 1) ? ($presGrupoSem[$id][$sem] ?? null) : null;

            foreach ($rates as $cod => $rate) {
                $part = ($suma > 0) ? $rate / $suma : 0.0;
                // Producto con forecast propio (grupo sin presupuesto, venta regular): usa su serie.
                // El resto: forecast del grupo × participación. La participación se guarda igual
                // (informativa) y las columnas forecast_grupo* siguen mostrando el del grupo.
                $propio = $fcProd[$id][$cod][$sem] ?? null;
                $demF   = ($propio !== null) ? $propio['yhat'] : $f['yhat'] * $part;
                $metodo = ($propio !== null) ? $propio['metodo'] : $f['metodo'];
                // Venta presupuestada del producto = participacion × presupuesto de la semana ($).
                $ventaPres = ($presGrupo !== null) ? $presGrupo * $part : null;
                $ins->execute([
                    $EMPRESA_ID, $versionRow,
                    $isoY, $isoW, $sem, $g[0], $g[1], $cod, $nombres[$cod],
                    round($demF), // unidades enteras (>= 0.5 sube)
                    round($f['yhat'], 4),
                    round($f['lo'], 4),
                    round($f['hi'], 4),
                    round($part, 8),
                    $metodo,
                    ($presGrupo !== null) ? round($presGrupo, 2) : null,
                    ($ventaPres !== null) ? round($ventaPres, 2) : null,
                    $flag,
                    $tienePres[$id] ?? null,
                    $semHist[$cod] ?? 0,
                ]);
                $filas++;
            }
        }
    }
    $pdo->commit();

    // ---- Resumen y muestra ----------------------------------------------
    echo "Grupos usados: $gruposUsados | Filas insertadas: $filas | Productos inactivos excluidos: $inactivosExcluidos\n\n";

    $tot = $pdo->prepare("SELECT COUNT(*) n, SUM(demanda_forecast) d FROM forecast_x_producto WHERE empresa_id <=> ?");
    $tot->execute([$EMPRESA_ID]);
    $tot = $tot->fetch();
    echo "Empresa: " . ($EMPRESA_ID ?? '(sin empresa)') . " | versión: " . ($VERSION_PRES ?? '(sin versión)') . "\n";
    echo "TOTAL: {$tot['n']} filas | demanda_forecast total: " . number_format((float) $tot['d'], 0) . "\n\n";

    echo "Muestra (primera semana de forecast, top demanda):\n";
    echo str_pad('Semana', 12) . str_pad('Familia', 16) . str_pad('SubFamilia', 16)
       . str_pad('Producto', 13) . str_pad('Dem.Fc', 9) . str_pad('Particip.', 11) . str_pad('Método', 10) . "Pres.\n";
    echo str_repeat('-', 96) . "\n";
    $q = $pdo->prepare("
        SELECT semana_inicio, familia, sub_familia, producto_codigo, demanda_forecast, participacion, metodo, usa_presupuesto
        FROM forecast_x_producto
        WHERE empresa_id <=> ?
          AND semana_inicio = (SELECT MIN(semana_inicio) FROM forecast_x_producto WHERE empresa_id <=> ?)
        ORDER BY demanda_forecast DESC LIMIT 15
    ");
    $q->execute([$EMPRESA_ID, $EMPRESA_ID]);
    foreach ($q->fetchAll() as $m) {
        echo str_pad($m['semana_inicio'], 12)
           . str_pad(mb_substr($m['familia'], 0, 15), 16) . str_pad(mb_substr($m['sub_familia'], 0, 15), 16)
           . str_pad(mb_substr($m['producto_codigo'], 0, 12), 13)
           . str_pad(number_format((float) $m['demanda_forecast'], 0), 9)
           . str_pad(number_format((float) $m['participacion'], 6), 11)
           . str_pad($m['metodo'], 10)
           . ((int) $m['usa_presupuesto'] === 1 ? 'SI' : 'no') . "\n";
    }
    echo "\nListo.\n";

} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) { $pdo->rollBack(); }
    echo "\nERROR: " . $e->getMessage() . "\n";
    echo "(¿Importaste sql/manar.sql y corriste los pasos 1 y 2?)\n";
}
