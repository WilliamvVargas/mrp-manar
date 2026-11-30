<?php
    /*
     * Controlador del mantenedor MRP.
     *
     * Cruza tres fuentes por producto:
     *   - Forecast (MySQL, forecast_x_producto)              -> demanda proyectada.
     *   - Stock vigente del WMS (SGL WMS)                     -> disponibilidad real.
     *   - Abastecimiento SAP bodega 010 (comprometido / en pedido / en producción).
     * y calcula un "sugerido a reponer".
     *
     * Devuelve todo en una sola respuesta (DataTable client-side): la lista es acotada
     * (productos con forecast) y el cruce entre bases se resuelve mejor en memoria.
     */
    require_once __DIR__ . '/../includes/auth.php';

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');

    $action = $_REQUEST['action'] ?? '';

    require_once __DIR__ . '/../includes/control_acceso_controlador.php';
    exigirAccesoControlador('mrp', $action);

    require_once __DIR__ . '/../config/conexion.php';        // $pdo (MySQL)
    require_once __DIR__ . '/../models/forecast_model.php';  // Forecast
    require_once __DIR__ . '/../models/mrp_compra_model.php'; // MrpCompra (compras registradas)

    /**
     * Exporta el plan MRP (filas por producto y semana) a un .xlsx y lo envía como descarga.
     * Recibe el MISMO $data que construye 'listar' (todas las semanas de todos los productos),
     * así el Excel refleja exactamente el cálculo del mantenedor. No hace exit (lo hace el caller).
     *
     * El libro se parte en DOS hojas según el filtro "Estado Compra" de la pantalla:
     *   - "Comprados"  : productos con una compra registrada pendiente (botón Comprar, aún sin OC).
     *                    Incluye el detalle de la compra (cantidad, fecha, usuario, días sin OC).
     *   - "Sin Comprar": el resto. Mismas columnas, sin el bloque de la compra.
     * La clave 'compra' (igual en todas las filas-semana de un producto) decide la hoja.
     */
    function exportarPlanMrpXlsx(array $data)
    {
        require_once __DIR__ . '/../assets/librerias/escritor_xlsx/escritor_xlsx.php';

        // Separa las filas por producto comprado / no comprado (saltando las sin semana de forecast).
        $comprados = [];
        $sinComprar = [];
        foreach ($data as $r) {
            if (empty($r['semana'])) { continue; }        // productos sin semanas de forecast
            if (!empty($r['compra'])) { $comprados[] = $r; } else { $sinComprar[] = $r; }
        }

        $xlsx = new EscritorXlsx('Comprados');
        escribirHojaMrp($xlsx, $comprados, true);         // hoja activa inicial: "Comprados"
        $xlsx->hoja('Sin Comprar');
        escribirHojaMrp($xlsx, $sinComprar, false);
        $xlsx->hoja('Glosario');
        escribirHojaGlosarioMrp($xlsx);
        $xlsx->descargar('Pronostico_de_Compra_' . date('Ymd'));
    }

    /**
     * Escribe la hoja "Glosario" en la hoja ACTIVA: qué significa cada hoja y cada columna del
     * Pronóstico de Compra. Se mantiene en sincronía con las columnas de escribirHojaMrp().
     *
     * @param EscritorXlsx $xlsx Escritor (ya posicionado en la hoja "Glosario").
     */
    function escribirHojaGlosarioMrp(EscritorXlsx $xlsx)
    {
        $xlsx->encabezados(['Grupo', 'Columna', 'Descripción']);

        // [grupo, columna, descripción]. 'columna' vacío = fila de título de grupo (se resalta).
        $items = [
            ['Hojas', 'Comprados',   'Productos con una compra registrada pendiente (botón "Comprar", aún sin OC emitida en SAP). Incluye el detalle de la compra.'],
            ['Hojas', 'Sin Comprar', 'Resto de los productos (sin compra registrada). Mismas columnas, sin el bloque de la compra.'],

            ['Producto', 'Código Producto', 'Código del producto (SKU).'],
            ['Producto', 'Nombre Producto', 'Descripción del producto.'],
            ['Producto', 'Familia',         'Familia a la que pertenece el producto.'],
            ['Producto', 'Sub-Familia',     'Sub-familia del producto.'],
            ['Producto', 'Proveedor',       'Proveedor habitual del producto (SAP).'],
            ['Producto', 'Lead Time (sem)', 'Semanas entre que se emite la orden de compra y llega la mercadería.'],
            ['Producto', 'Origen Forecast', '"Manual": la demanda viene de una carga personalizada vigente (manda sobre Prophet). "Prophet": pronóstico automático.'],

            ['Compra (solo hoja "Comprados")', 'Cant. Comprada', 'Cantidad registrada con el botón "Comprar". Mientras está pendiente cuenta en el MRP como pedido en camino. El bloque de compra se muestra una vez por producto (en su primera semana).'],
            ['Compra (solo hoja "Comprados")', 'Fecha Compra',   'Fecha y hora en que se registró la compra.'],
            ['Compra (solo hoja "Comprados")', 'Usuario Compra', 'Usuario que registró la compra.'],
            ['Compra (solo hoja "Comprados")', 'Días sin OC',    'Días transcurridos desde la compra sin emitir la OC en SAP (se marca en amarillo desde 7 días).'],

            ['Stock de seguridad', 'Stock Físico',       'Stock disponible actual según el WMS.'],
            ['Stock de seguridad', 'Stock Mín',          'Stock mínimo definido en SAP (bodega 010).'],
            ['Stock de seguridad', 'Stock Máx',          'Stock máximo definido en SAP (bodega 010).'],
            ['Stock de seguridad', 'Stock Seguridad',    'Colchón de la semana para absorber la variabilidad de la demanda. Es el piso de la reposición y el punto de reorden.'],
            ['Stock de seguridad', 'Método SS',          '"Clásico": SS fijo (producto estable). "Estacional": SS por semana que sigue al forecast (sube en temporada alta). "Semanas de cobertura": SS = demanda de las semanas de cobertura siguientes a la llegada del pedido (parámetro de la empresa).'],
            ['Stock de seguridad', 'Sigma Semanal',      'Desviación estándar semanal de la demanda histórica (σ). Base del SS clásico.'],
            ['Stock de seguridad', 'CV',                 'Coeficiente de variación (σ / media) usado en el SS estacional.'],
            ['Stock de seguridad', 'Z',                  'Factor del nivel de servicio objetivo de la empresa (1,65 ≈ 95%).'],
            ['Stock de seguridad', 'Dem. Prom. (LT+X)',  'Demanda promedio de las semanas del período de protección = lead time + semanas de cobertura.'],
            ['Stock de seguridad', 'Semanas Cobertura',  'Semanas adicionales (X) que debe cubrir cada pedido después de su llegada.'],

            ['Plan semanal', 'Semana',             'Semana del plan (lunes de la semana ISO).'],
            ['Plan semanal', 'Demanda Forecast',   'Demanda pronosticada de la semana (Manual o Prophet según el origen).'],
            ['Plan semanal', 'Demanda Efectiva',   'Demanda usada en la proyección = máximo entre el forecast y los pedidos en firme (OV).'],
            ['Plan semanal', 'Recepción (semana)', 'Mercadería en camino que LLEGA esa semana (OC + reservas + producción), según su fecha esperada.'],
            ['Plan semanal', 'Comprometido',       'Salidas comprometidas de la semana (órdenes de venta + consumo de producción).'],
            ['Plan semanal', 'Stock Teórico',      'Stock proyectado al cierre de la semana considerando solo lo ya comprometido.'],
            ['Plan semanal', 'Saldo Proyectado',   'Saldo proyectado al cierre de la semana (stock + recepciones − demanda efectiva).'],
            ['Plan semanal', 'Sugerido a Reponer', 'Cantidad sugerida a comprar o pedir esa semana para no caer bajo el stock de seguridad.'],
            ['Plan semanal', 'Estado',             'Situación de la semana: Ok (verde), Ajustado (amarillo: bajo el stock de seguridad) o Quiebre (rojo: saldo negativo).'],
        ];

        foreach ($items as $it) {
            $xlsx->fila([
                $it[0],
                $it[1],
                $it[2],
            ]);
        }
    }

    /**
     * Escribe el encabezado y las filas del plan MRP en la hoja ACTIVA del escritor.
     *
     * @param EscritorXlsx $xlsx          Escritor (ya posicionado en la hoja destino).
     * @param array        $filas         Filas-semana (subconjunto del $data de 'listar').
     * @param bool         $incluirCompra Agrega el bloque de la compra registrada (hoja "Comprados").
     */
    function escribirHojaMrp(EscritorXlsx $xlsx, array $filas, $incluirCompra)
    {
        // Estado de la semana (igual que el color de la tendencia): la 1ª barra de la tendencia de
        // la fila corresponde a ESA semana. ok -> Ok, ajustado -> Ajustado, quiebre -> Quiebre.
        // La celda se pinta con el mismo color (verde/amarillo/rojo).
        $etiquetaEstado = ['ok' => 'Ok', 'ajustado' => 'Ajustado', 'quiebre' => 'Quiebre'];
        $rellenoEstado  = ['ok' => 'verde', 'ajustado' => 'amarillo', 'quiebre' => 'rojo'];
        $metodoSs       = ['clasico' => 'Clásico', 'estacional' => 'Estacional', 'cobertura' => 'Semanas de cobertura'];

        // Encabezado: Producto · [Compra] · Stock de seguridad (con su detalle) · Plan semanal.
        $enc = ['Código Producto', 'Nombre Producto', 'Familia', 'Sub-Familia', 'Proveedor',
                'Lead Time (sem)', 'Origen Forecast'];
        if ($incluirCompra) {
            array_push($enc, 'Cant. Comprada', 'Fecha Compra', 'Usuario Compra', 'Días sin OC');
        }
        array_push($enc,
            'Stock Físico', 'Stock Mín', 'Stock Máx',
            'Stock Seguridad', 'Método SS', 'Sigma Semanal', 'CV', 'Z', 'Dem. Prom. (LT+X)', 'Semanas Cobertura',
            'Semana', 'Demanda Forecast', 'Demanda Efectiva', 'Recepción (semana)', 'Comprometido',
            'Stock Teórico', 'Saldo Proyectado', 'Sugerido a Reponer', 'Estado'
        );
        $xlsx->encabezados($enc);

        // La compra es UN dato por producto, no por semana: se escribe solo en la primera fila de
        // cada producto (las filas-semana de un producto vienen seguidas) y en blanco en el resto,
        // para no repetir el mismo valor en todas las semanas de forecast.
        $codAnterior = null;

        foreach ($filas as $r) {
            $estSem = $r['tendencia'][0]['e'] ?? '';
            $celdaEstado = isset($etiquetaEstado[$estSem])
                ? ['valor' => $etiquetaEstado[$estSem], 'relleno' => $rellenoEstado[$estSem]]
                : '';

            $fila = [
                $r['producto_codigo'],
                $r['producto_nombre'],
                $r['familia'],
                $r['sub_familia'],
                $r['proveedor'],
                (int) $r['lead_time'],
                (($r['origen'] ?? 'prophet') === 'manual') ? 'Manual' : 'Prophet',
            ];
            if ($incluirCompra) {
                if ($r['producto_codigo'] !== $codAnterior) {
                    $c = $r['compra'];   // no es null en la hoja "Comprados"
                    array_push($fila,
                        (int) $c['cantidad'],
                        $c['fecha'],                               // 'd/m/Y H:i' (texto)
                        $c['usuario'] ?? '',
                        (int) $c['dias']
                    );
                } else {
                    array_push($fila, '', '', '', '');             // mismas celdas, en blanco
                }
            }
            $codAnterior = $r['producto_codigo'];
            array_push($fila,
                (int) $r['stock_wms'],
                (int) $r['stock_min'],
                (int) $r['stock_max'],
                (int) ($r['stock_seguridad_sem'] ?? $r['stock_seguridad_est']),   // SS de la semana
                $metodoSs[$r['ss_metodo'] ?? ''] ?? '',
                $r['sigma_semanal'],
                ($r['cv_seguridad'] === null) ? '' : $r['cv_seguridad'],
                $r['z_seguridad'],
                $r['dem_prom_lt'],
                (int) $r['semanas_cobertura'],
                $r['semana'],
                (int) $r['demanda_forecast'],
                (int) $r['demanda_efectiva'],
                (int) $r['recepcion'],
                (int) $r['comprometido_semana'],
                (int) $r['stock_teorico'],
                (int) $r['saldo_proyectado'],
                (int) $r['sugerido'],
                $celdaEstado
            );
            $xlsx->fila($fila);
        }
    }

    /**
     * Deja una cookie "mrp_descarga" con el token que mandó el cliente (?dl=...), justo antes de
     * enviar un .xlsx. El JS la detecta para saber que la descarga empezó y restaurar el botón: el
     * evento 'load' del <iframe> oculto NO dispara en una descarga adjunta. Debe llamarse antes de
     * cualquier salida (headers del archivo). Si no viene token, no hace nada.
     */
    function marcarDescargaMrp()
    {
        $token = $_GET['dl'] ?? '';
        if (is_string($token) && preg_match('/^[A-Za-z0-9]{1,40}$/', $token)) {
            setcookie('mrp_descarga', $token, ['expires' => time() + 120, 'path' => '/']);
        }
    }

    switch ($action) {

        case 'filtros':

            // Opciones de los filtros Familia / Sub-Familia (presentes en el forecast).
            try {
                $model = new Forecast($pdo, $_SESSION['empresa_id'] ?? null);
                echo json_encode([
                    'familias'     => $model->familiasDisponibles(),
                    'sub_familias' => $model->subFamiliasDisponibles(),
                ]);
            } catch (Throwable $e) {
                error_log('[MRP][filtros] ' . $e->getMessage());
                echo json_encode(['familias' => [], 'sub_familias' => []]);
            }
            exit;

        case 'exportar':   // misma construcción que 'listar'; al final devuelve un .xlsx en vez de JSON
        case 'listar':

            // Lista MRP por producto (cruce forecast + WMS + SAP).
            try {
                require_once __DIR__ . '/../config/conexion_sqlserver.php';   // $pdoSqlsrv (SAP)
                require_once __DIR__ . '/../config/conexion_wms.php';         // $pdoWms (WMS)
                require_once __DIR__ . '/../models/consultas_sap_model.php';  // ConsultaSap
                require_once __DIR__ . '/../models/consultas_wms_model.php';  // ConsultaWms
                require_once __DIR__ . '/../config/config.php';               // FECHA_SIMULADA

                // "Hoy" efectivo. TEMPORAL: FECHA_SIMULADA (config.php) permite trabajar con el
                // snapshot antiguo de la BD tratando esa fecha como hoy. En producción va en ''
                // -> usa la fecha real del servidor.
                $hoy = (defined('FECHA_SIMULADA') && FECHA_SIMULADA !== '') ? FECHA_SIMULADA : date('Y-m-d');

                // 1) Base: todos los productos con forecast (MySQL) de la empresa activa.
                $forecastModel = new Forecast($pdo, $_SESSION['empresa_id'] ?? null);
                $base = $forecastModel->listarPagina('', '', '', '', [], 0, -1);

                // Nivel de servicio (factor Z) de la empresa, para el stock de seguridad ESTADÍSTICO
                // de la ficha (SS = Z × σ × √LT). Default 1,65 (95%) si la empresa no lo tiene fijado.
                $zSeg = 1.65;
                try {
                    $stZ = $pdo->prepare("SELECT mrp_z_seguridad FROM empresas WHERE id = ?");
                    $stZ->execute([$_SESSION['empresa_id'] ?? null]);
                    $zVal = $stZ->fetchColumn();
                    if ($zVal !== false && $zVal !== null) { $zSeg = (float) $zVal; }
                } catch (Throwable $e) { /* se mantiene el default */ }

                // Semanas de COBERTURA del pedido (parámetro de la empresa): cada pedido sugerido
                // cubre la demanda hasta su llegada + estas semanas después. Default 0 si la empresa
                // no lo tiene fijado o la base aún no tiene la columna.
                $semCobertura = 0;
                try {
                    $stC = $pdo->prepare("SELECT mrp_semanas_cobertura FROM empresas WHERE id = ?");
                    $stC->execute([$_SESSION['empresa_id'] ?? null]);
                    $cVal = $stC->fetchColumn();
                    if ($cVal !== false && $cVal !== null) { $semCobertura = max(0, (int) $cVal); }
                } catch (Throwable $e) { /* se mantiene el default */ }

                // Cálculo del stock de seguridad (parámetro de la empresa):
                //  - 'calculado' : fórmula estadística (clásico / estacional con Z). Default.
                //  - 'cobertura' : SS = demanda de las X semanas siguientes a la llegada del pedido.
                // Default 'calculado' si la base aún no tiene la columna.
                $ssCalculo = 'calculado';
                try {
                    $stS = $pdo->prepare("SELECT mrp_ss_calculo FROM empresas WHERE id = ?");
                    $stS->execute([$_SESSION['empresa_id'] ?? null]);
                    if ($stS->fetchColumn() === 'cobertura') { $ssCalculo = 'cobertura'; }
                } catch (Throwable $e) { /* se mantiene el default */ }

                // Compras PENDIENTES registradas con el botón "Comprar" (aún sin OC en SAP), por
                // producto. Sin la tabla (migración pendiente) no hay compras.
                $comprasPend = [];
                try {
                    $comprasPend = (new MrpCompra($pdo))->pendientesPorProducto($_SESSION['empresa_id'] ?? null);
                } catch (Throwable $e) {
                    error_log('[MRP][compras] ' . $e->getMessage());
                }

                // Serie semanal del forecast por producto (ordenada), para sumar el horizonte del
                // lead time. Guarda la semana (lunes ISO) y la demanda de cada punto.
                $serie = [];
                foreach ($forecastModel->demandaSemanalPorProducto() as $r) {
                    $serie[trim($r['producto_codigo'])][] = [
                        'semana'  => $r['semana_inicio'],
                        'demanda' => (float) $r['demanda'],
                    ];
                }

                // 2) Stock vigente del WMS por producto (con visibilidad de vencimiento, umbral 30 días).
                $stockWms = [];
                $controlaVenc = controlaVencimientoEmpresa($pdo);   // null = sin dato (corrección anterior)
                foreach ((new ConsultaWms($pdoWms, codigoEmpresaWms($pdo), $controlaVenc))->stockVencimientoPorProducto(30, $hoy) as $r) {
                    $stockWms[trim($r['CodArticulo'])] = $r;
                }

                // 3) Abastecimiento SAP (lead time / comprometido / en pedido / en producción), bodega 010.
                $abast = [];
                foreach ((new ConsultaSap($pdoSqlsrv))->abastecimientoPorProducto() as $r) {
                    $abast[trim($r['ItemCode'])] = $r;
                }

                // Lead time real por PRODUCTO (mediana OC->recepción, 24 meses) para el plan
                // time-phased. Se exige un mínimo de historia (>=3 recepciones) para confiar.
                $leadProd = [];
                foreach ((new ConsultaSap($pdoSqlsrv))->leadTimePorProducto() as $r) {
                    if ((int) $r['recepciones'] >= 3) {
                        $leadProd[trim($r['item'])] = (float) $r['mediana'];   // en días
                    }
                }

                // Ventana de CÁLCULO fija (semanas): la proyección, el Stock Teórico y el
                // Estado/Urgencia se calculan SIEMPRE sobre este máximo, NO sobre lo que el usuario
                // elige ver. El "horizonte" pasó a ser solo de la VISTA (cuántas semanas se muestran)
                // y lo aplica el cliente filtrando filas — así no recalcula al ampliar/reducir.
                // $barsTend = nº fijo de barras de la mini-tendencia hacia adelante desde cada semana.
                $maxSemanas = 52;
                $barsTend   = 16;

                // El horizonte va desde la semana de "$hoy" hacia adelante: el forecast puede tener
                // semanas ya pasadas, que no deben contar para la reposición.
                $lunesActual = date('Y-m-d', strtotime('monday this week', strtotime($hoy . ' 12:00:00')));

                // Lead time por defecto (semanas) si el producto no tiene historia propia de OC ni
                // U_LeadTime. (El stock de seguridad se calcula en 3.8.)
                $leadDefaultSem = 4;

                // 3.4) DEMANDA REAL semanal por producto (SAP: facturas − NC), últimas 52 semanas
                // COMPLETAS, agregada a semana ISO (lunes). Alimenta el σ del stock de seguridad
                // ESTADÍSTICO de la ficha. Es la MISMA fuente/criterio que entrena el forecast, pero
                // aquí se usa la venta real (no el forecast suave): el SS debe cubrir la variabilidad
                // real de la demanda, que el forecast por definición no tiene.
                $SIGMA_SEMANAS = 52;
                $finSigma   = date('Y-m-d', strtotime($lunesActual . ' -1 day'));                       // domingo: última semana completa
                $desdeSigma = date('Y-m-d', strtotime($lunesActual . ' -' . ($SIGMA_SEMANAS * 7) . ' days'));
                $demRealSem = [];   // [cod][lunesISO] => unidades reales de la semana
                foreach ((new ConsultaSap($pdoSqlsrv))->demandaDiariaPorArticulo($desdeSigma, $finSigma) as $r) {
                    $cod = trim($r['CodArticulo']);
                    $lun = date('Y-m-d', strtotime('monday this week', strtotime($r['Fecha'] . ' 12:00:00')));
                    $demRealSem[$cod][$lun] = ($demRealSem[$cod][$lun] ?? 0.0) + (float) $r['Cantidad'];
                }

                // 3.5) Entradas EN CAMINO por producto y SEMANA de llegada (lunes ISO): OC +
                // facturas de reserva + producción, con su fecha esperada. Habilita el time-phase:
                // cada recepción suma al saldo en la semana en que realmente llega. Para OC y
                // facturas de reserva la llegada es la Fecha Ingreso Bodega (U_FIngBodega), con la
                // Fecha Comprometida (DocDueDate) como respaldo si viene vacía.
                // REGLA (vencidas): las OC/recepciones que DEBIERON llegar semanas atrás pero siguen
                // ABIERTAS (fecha de llegada anterior a la semana actual) se acumulan en la PRIMERA
                // semana ($lunesActual), sumándose a lo que llega esa semana. La mercadería atrasada
                // sigue esperándose, así que cuenta desde ya para el saldo proyectado en vez de perderse
                // en una semana pasada fuera del horizonte.
                $entradas = [];
                foreach ((new ConsultaSap($pdoSqlsrv))->entradasEnCaminoPorSemana() as $r) {
                    if (empty($r['Fecha'])) { continue; }
                    $cod = trim($r['ItemCode']);
                    $lun = date('Y-m-d', strtotime('monday this week', strtotime($r['Fecha'] . ' 12:00:00')));
                    if ($lun < $lunesActual) { $lun = $lunesActual; }   // vencida y abierta -> a la 1ª semana
                    $entradas[$cod][$lun] = ($entradas[$cod][$lun] ?? 0) + (float) $r['Cantidad'];
                }

                // 3.6) Comprometido de VENTAS (OV abiertas) por producto y SEMANA de entrega (lunes
                // ISO). Habilita el consumo de forecast: por semana, demanda = max(forecast, OV). Las
                // OV sin fecha de entrega se tratan como backorder (descuento inmediato al saldo).
                // REGLA (vencidas): igual que En Pedido, las OV con entrega ya pasada pero aún ABIERTAS
                // (backorder no despachado) se acumulan en la PRIMERA semana ($lunesActual): siguen
                // pendientes de entregar, así que cuentan desde ya en vez de perderse en una semana
                // pasada fuera del horizonte.
                $ovSemana   = [];   // [cod][lunesISO] => cantidad OV con entrega esa semana
                $ovSinFecha = [];   // [cod] => cantidad OV sin DocDueDate (backorder)
                foreach ((new ConsultaSap($pdoSqlsrv))->comprometidoVentasPorSemana() as $r) {
                    $cod = trim($r['ItemCode']);
                    $qty = (float) $r['Cantidad'];
                    if (empty($r['Fecha'])) {
                        $ovSinFecha[$cod] = ($ovSinFecha[$cod] ?? 0) + $qty;
                    } else {
                        $lun = date('Y-m-d', strtotime('monday this week', strtotime($r['Fecha'] . ' 12:00:00')));
                        if ($lun < $lunesActual) { $lun = $lunesActual; }   // OV vencida y abierta -> a la 1ª semana
                        $ovSemana[$cod][$lun] = ($ovSemana[$cod][$lun] ?? 0) + $qty;
                    }
                }

                // 3.7) Comprometido de PRODUCCIÓN (consumo de componentes por OP liberada) por
                // producto y SEMANA (lunes ISO). Es consumo adicional (no venta): se SUMA al
                // comprometido de la semana y se resta del saldo, pero NO entra al max con el forecast.
                $prodSemana   = [];   // [cod][lunesISO] => consumo de producción esa semana
                $prodSinFecha = [];   // [cod] => consumo de producción sin fecha (backorder)
                foreach ((new ConsultaSap($pdoSqlsrv))->comprometidoProduccionPorSemana() as $r) {
                    $cod = trim($r['ItemCode']);
                    $qty = (float) $r['Cantidad'];
                    if (empty($r['Fecha'])) {
                        $prodSinFecha[$cod] = ($prodSinFecha[$cod] ?? 0) + $qty;
                    } else {
                        $lun = date('Y-m-d', strtotime('monday this week', strtotime($r['Fecha'] . ' 12:00:00')));
                        if ($lun < $lunesActual) { $lun = $lunesActual; }   // consumo vencido y abierto -> a la 1ª semana
                        $prodSemana[$cod][$lun] = ($prodSemana[$cod][$lun] ?? 0) + $qty;
                    }
                }

                // 3.8) VARIABILIDAD de la demanda real semanal (últimas 52 sem completas, desde la 1ª
                // venta del producto, con 0 en las semanas sin venta) para el stock de seguridad.
                // Dos fórmulas según la HISTORIA del producto (semanas desde su 1ª venta):
                //  - SS ESTACIONAL (ver más abajo): sigue al forecast. CV = σ / media, con σ estimada
                //    por RANGO MÓVIL (promedio de |semana − semana anterior| / 1,128): mide el ruido de
                //    una semana a otra y NO la ola estacional, que el SS estacional ya toma del forecast
                //    (si no, la contaría dos veces). Se usa en:
                //      · < $MIN_SEM_CV sem (incluye los que nunca vendieron): su σ no es confiable (ej. 3
                //        semanas con un pedido grande disparan el SS) -> CV de su GRUPO (mediana de los
                //        productos con historia del grupo Familia‖Sub-Familia; si no hay, la de la empresa).
                //      · $MIN_SEM_CV..$SEM_CICLO−1 sem: su historia no cubre un año, así que no se puede
                //        saber si es estacional; la curva la da el forecast del grupo -> su propio CV.
                //      · >= $SEM_CICLO sem y ESTACIONAL (σ clásica > $RATIO_ESTACIONAL × media): un σ
                //        clásico mediría la temporada, no el error, e inflaría el SS -> su propio CV.
                //  - SS CLÁSICO fijo = Z × σ × √LT (σ = desviación estándar muestral de su demanda real):
                //    solo productos con un año completo de historia que demuestran ser estables.
                $MIN_SEM_CV       = 26;    // ~6 meses: mínimo para que el CV propio sea confiable
                $SEM_CICLO        = 52;    // un ciclo anual completo (la ventana de historia es de 52 sem)
                $RATIO_ESTACIONAL = 1.5;   // σ clásica / media sobre esto = producto estacional
                $mediana = function (array $v) {
                    sort($v); $n = count($v);
                    if (!$n) { return null; }
                    return ($n % 2) ? $v[intdiv($n, 2)] : ($v[$n / 2 - 1] + $v[$n / 2]) / 2;
                };
                $varProd = [];   // [cod] => ['n'=>semanas, 'sigma'=>σ clásica, 'cv'=>CV (rango móvil)|null, 'g'=>grupo, 'media'=>media]
                $cvGrupo = [];   // [grupo] => [CV de sus productos con historia]
                foreach ($base as $b) {
                    $cod = trim($b['producto_codigo']);
                    $g   = $b['familia'] . '||' . $b['sub_familia'];
                    $n = 0; $media = 0.0; $sigmaMr = 0.0; $sigma = 0.0;
                    $serieReal = $demRealSem[$cod] ?? [];
                    if ($serieReal) {
                        ksort($serieReal);
                        $primera = array_key_first($serieReal);   // lunes de la 1ª semana con venta
                        // Semanas calendario desde la 1ª venta hasta el fin de ventana (inclusive).
                        $n = max(count($serieReal), (int) floor((strtotime($finSigma) - strtotime($primera)) / (7 * 86400)) + 1);
                        $media = array_sum($serieReal) / $n;
                        $prev = null; $sumMr = 0.0; $sumSq = 0.0;
                        for ($k = 0; $k < $n; $k++) {
                            $v = (float) ($serieReal[date('Y-m-d', strtotime($primera . " +$k week"))] ?? 0);
                            $sumSq += ($v - $media) * ($v - $media);
                            if ($prev !== null) { $sumMr += abs($v - $prev); }
                            $prev = $v;
                        }
                        $sigma   = ($n > 1) ? sqrt($sumSq / ($n - 1)) : 0.0;          // σ clásica (muestral)
                        $sigmaMr = ($n > 1) ? ($sumMr / ($n - 1)) / 1.128 : 0.0;       // σ por rango móvil
                    }
                    $cvPropio = ($n >= $MIN_SEM_CV && $media > 0) ? $sigmaMr / $media : null;
                    $varProd[$cod] = ['n' => $n, 'sigma' => $sigma, 'cv' => $cvPropio, 'g' => $g, 'media' => $media];
                    if ($cvPropio !== null) { $cvGrupo[$g][] = $cvPropio; }
                }
                $cvEmpresa = $mediana(array_merge([], ...array_values($cvGrupo))) ?? 0.0;
                $cvGrupoMed = [];
                foreach ($cvGrupo as $g => $v) { $cvGrupoMed[$g] = $mediana($v); }

                // 4) Merge + sugerido a reponer.
                $data = [];
                foreach ($base as $b) {
                    $cod          = trim($b['producto_codigo']);
                    $stock        = (float) ($stockWms[$cod]['Cantidad'] ?? 0);
                    $porVencer    = (float) ($stockWms[$cod]['PorVencer'] ?? 0);
                    // Días al lote más próximo a vencer (null si no hay stock, o si la empresa no
                    // controla vencimiento: ver controlaVencimientoEmpresa()).
                    $diasProxVenc = (isset($stockWms[$cod]) && $stockWms[$cod]['DiasProxVencer'] !== null)
                                  ? (int) $stockWms[$cod]['DiasProxVencer'] : null;
                    $comprometido = (float) ($abast[$cod]['Comprometido'] ?? 0);
                    $enPedido     = (float) ($abast[$cod]['EnPedido'] ?? 0);
                    $enProduccion = (float) ($abast[$cod]['EnProduccion'] ?? 0);

                    // Lead time del producto EN SEMANAS: propio (mediana OC/7, redondeo hacia arriba,
                    // conservador) -> U_LeadTime de SAP -> default.
                    $uLead = (int) ($abast[$cod]['LeadTime'] ?? 0);
                    if (isset($leadProd[$cod])) {
                        $leadSem = (int) ceil($leadProd[$cod] / 7);
                    } elseif ($uLead > 0) {
                        $leadSem = $uLead;
                    } else {
                        $leadSem = $leadDefaultSem;
                    }

                    // Fórmula del stock de seguridad según la historia del producto (ver 3.8):
                    //  - año completo y estable   -> 'clasico'   : SS fijo = Z × σ × √(LT + X).
                    // El período de protección es LT + X (X = semanas de cobertura de la empresa): el
                    // pedido debe durar hasta su llegada y X semanas más sin que se emita otro.
                    //  - con historia (>= 26 sem) -> 'estacional': SS por semana con su propio CV.
                    //  - sin historia             -> 'estacional': SS por semana con el CV de su grupo (o empresa).
                    $vp = $varProd[$cod];
                    $cvSeg = null; $cvOrigen = null;
                    $ratioEst = ($vp['media'] > 0) ? $vp['sigma'] / $vp['media'] : 0.0;   // σ / media
                    if ($vp['cv'] !== null && $vp['n'] >= $SEM_CICLO && $ratioEst <= $RATIO_ESTACIONAL) {
                        $ssMetodo = 'clasico';
                        $ssFijo   = (int) round($zSeg * $vp['sigma'] * sqrt(max(1, $leadSem) + $semCobertura));
                    } elseif ($vp['cv'] !== null) {
                        $ssMetodo = 'estacional';
                        $cvSeg = $vp['cv'];   $cvOrigen = ($vp['n'] < $SEM_CICLO) ? 'propio_corto' : 'propio';
                    } else {
                        $ssMetodo = 'estacional';
                        if (isset($cvGrupoMed[$vp['g']])) {
                            $cvSeg = $cvGrupoMed[$vp['g']];   $cvOrigen = 'grupo';
                        } else {
                            $cvSeg = $cvEmpresa;              $cvOrigen = 'empresa';
                        }
                    }

                    // Ventana futura del forecast (desde la semana actual), acotada al MÁXIMO de
                    // cálculo (fijo), no al horizonte de la vista.
                    $serieFutura = array_values(array_filter(
                        $serie[$cod] ?? [],
                        function ($w) use ($lunesActual) { return $w['semana'] >= $lunesActual; }
                    ));
                    $ventana = array_slice($serieFutura, 0, $maxSemanas);

                    $nSem = count($ventana);

                    // Entradas en camino de este producto por semana de llegada.
                    $entradasProd = $entradas[$cod] ?? [];

                    // Comprometido de este producto por semana: VENTAS (OV) y PRODUCCIÓN (consumo de
                    // componentes de OP), cada uno con su fecha; más los "sin fecha" (backorder up-front).
                    $ovProd   = $ovSemana[$cod] ?? [];
                    $ovSF     = $ovSinFecha[$cod] ?? 0;
                    $prodProd = $prodSemana[$cod] ?? [];
                    $prodSF   = $prodSinFecha[$cod] ?? 0;

                    // Demanda EFECTIVA por semana (max(forecast, OV) + consumo de producción), sobre
                    // toda la serie futura. Es la MISMA demanda que consume la proyección.
                    $demEfect = [];
                    foreach ($serieFutura as $k => $w) {
                        $sem = $w['semana'];
                        $demEfect[$k] = max((float) $w['demanda'], (float) ($ovProd[$sem] ?? 0))
                                      + (float) ($prodProd[$sem] ?? 0);
                    }
                    // Stock de seguridad ROLLING (móvil) por semana: para la semana i, la demanda
                    // efectiva de las próximas leadSem semanas contadas DESDE i (ventana hacia
                    // adelante). Cubre la reposición desde ESA semana: en tramos de baja/nula venta
                    // baja solo, en temporada alta sube. Reemplaza al valor único congelado desde hoy.
                    $L     = max(1, $leadSem);
                    $totSF = count($serieFutura);
                    $stockSegSem = [];
                    foreach ($serieFutura as $k => $w) {
                        $s = 0.0;
                        for ($j = $k; $j < $k + $L && $j < $totSF; $j++) { $s += $demEfect[$j]; }
                        $stockSegSem[$k] = $s;
                    }

                    // Stock de seguridad POR SEMANA (punto de reorden y piso de la reposición de la
                    // proyección, más abajo). Período de protección P = LT + X (X = semanas de cobertura):
                    //  - 'clasico'   : el mismo valor fijo todas las semanas (Z × σ × √P).
                    //  - 'estacional': SS(t) = Z × CV × (demanda efectiva promedio de las P semanas
                    //    desde t) × √P. Es el SS clásico con σ(t) = CV × demanda esperada en t: sigue al
                    //    forecast, así que sube al entrar a temporada alta y baja (hasta ~0) al salir.
                    // $stockSegSem (demanda de las LT semanas) sigue siendo la del punto de pedido; el
                    // SS usa su propia ventana de P semanas ($demProtSem).
                    $P = $L + $semCobertura;
                    $demProtSem = [];
                    $ssSem = [];
                    foreach ($stockSegSem as $k => $s) {
                        $sP = 0.0;
                        for ($j = $k; $j < $k + $P && $j < $totSF; $j++) { $sP += $demEfect[$j]; }
                        $nP = min($P, $totSF - $k);   // al final de la serie la ventana se acorta
                        $demProtSem[$k] = ($nP > 0) ? $sP / $nP : 0.0;
                        if ($ssMetodo === 'clasico') {
                            $ssSem[$k] = $ssFijo;
                        } else {
                            $ssSem[$k] = (int) round($zSeg * $cvSeg * $demProtSem[$k] * sqrt($P));
                        }
                    }
                    // Modo "Por semanas de cobertura" (parámetro de la empresa): reemplaza la fórmula
                    // estadística. SS(t) = demanda efectiva de las X semanas SIGUIENTES a la llegada de
                    // un pedido emitido en t (llega en t + LT): semanas t+LT+1 .. t+LT+X. Sigue al
                    // forecast. En este modo X se usa solo como SS (la cantidad no vuelve a sumarlo).
                    if ($ssCalculo === 'cobertura') {
                        $ssMetodo = 'cobertura';
                        foreach ($ssSem as $k => $v) {
                            $sX = 0.0;
                            for ($j = $k + $L + 1; $j <= $k + $L + $semCobertura && $j < $totSF; $j++) { $sX += $demEfect[$j]; }
                            $ssSem[$k] = (int) ceil($sX);
                        }
                    }
                    $ssHoy = $ssSem[0] ?? ($ssMetodo === 'clasico' ? $ssFijo : 0);   // SS de la semana actual (ficha)

                    // Stock Teórico POR SEMANA (columna): balance acumulado considerando solo los
                    // documentos comprometidos (sin forecast ni reposición sugerida). La 1ª semana
                    // parte del stock físico; cada semana siguiente ARRASTRA el teórico de la semana
                    // anterior y le suma lo que entra (En Pedido) y le resta lo comprometido
                    // (OV + consumo de producción) de esa semana.
                    $teoricoSem = [];
                    $teorico    = (float) $stock;
                    foreach ($ventana as $i => $w) {
                        $sem = $w['semana'];
                        $teorico += (float) ($entradasProd[$sem] ?? 0)
                                  - (float) ($ovProd[$sem] ?? 0)
                                  - (float) ($prodProd[$sem] ?? 0);
                        $teoricoSem[$i] = $teorico;
                    }

                    // Arranque de la proyección = Stock Físico, ajustado solo por OV / producción
                    // SIN fecha (compromisos sin semana asignada). Los documentos VENCIDOS y abiertos
                    // (tanto OV/producción comprometida como OC/recepciones en camino) NO se ignoran:
                    // se acumulan en la primera semana (ver bloques 3.5–3.7), así que entran al saldo
                    // en esa semana. El saldo parte del stock real y solo se mueve con lo que tiene
                    // fecha DENTRO del horizonte (time-phase), con los vencidos arrastrados a la 1ª semana.
                    $saldoInicial = $stock - $ovSF - $prodSF;

                    // PUNTO DE PEDIDO (clásico), UN pedido sugerido a la vez, con COBERTURA de X
                    // semanas. Cada semana t de la proyección, al inicio de la semana:
                    //  1) Solo se puede pedir si NO hay un pedido SUGERIDO en camino: el siguiente se
                    //     emite recién cuando llega el anterior, y ahí empieza su lead time. Las OC ya
                    //     emitidas en SAP no bloquean (las decidió el comprador y pueden no alcanzar),
                    //     pero SÍ se descuentan: Posición(t) = saldo + OC de SAP en camino.
                    //  2) Se pide si la posición no alcanza para el PUNTO DE PEDIDO:
                    //       Punto de pedido(t) = demanda efectiva desde t hasta la llegada (t + LT) + SS(t)
                    //  3) Cantidad: cubre la demanda hasta la llegada más X semanas después, más el SS de
                    //     la semana en que se EMITE el pedido (el SS vigente hoy es el que debe quedar
                    //     cuando el pedido llegue):
                    //       Pedido = demanda(t .. t+LT+X) + SS(t) − Posición(t)
                    //     con X = $semCobertura (parámetro de la empresa). Con X = 0 el pedido llega
                    //     dejando el saldo en el SS; mientras viene el pedido siguiente (otro LT) se
                    //     consume ese stock de seguridad.
                    // Las ventas siguen aunque no haya stock: el saldo negativo se ARRASTRA (pedido
                    // pendiente del cliente) y lo cubre la compra, que ya incluye esa demanda.
                    // Se proyecta sobre TODA la serie futura: la tabla usa las primeras $nSem semanas
                    // y la mini-tendencia, todas.
                    $entIdx   = [];   // OC / reservas / producción que llegan, por índice de semana
                    $enCamino   = 0.0;   // OC de SAP en camino aún no recibidas (se descuentan del pedido)
                    $planCamino = 0.0;   // pedido sugerido en camino aún no recibido (bloquea uno nuevo)
                    // Semanas que cubre el pedido tras su llegada. En modo "Por semanas de cobertura"
                    // esas semanas ya son el SS, así que no se vuelven a sumar a la cantidad.
                    $xCob       = ($ssCalculo === 'cobertura') ? 0 : $semCobertura;
                    foreach ($serieFutura as $k => $w) {
                        $entIdx[$k] = (float) ($entradasProd[$w['semana']] ?? 0);
                        $enCamino  += $entIdx[$k];
                    }
                    // OC con llegada posterior al horizonte del forecast: igual están en camino.
                    $ultSemSF = $totSF ? $serieFutura[$totSF - 1]['semana'] : '';
                    foreach ($entradasProd as $semE => $qE) {
                        if ($semE > $ultSemSF) { $enCamino += (float) $qE; }
                    }
                    $saldo     = $saldoInicial;
                    $llegaPlan = [];   // recepción de los pedidos sugeridos, por índice de semana
                    $ordenar   = array_fill(0, max(1, $totSF), 0);   // sugerido a comprar en cada semana
                    $saldoAll  = [];   // saldo proyectado al cierre de cada semana (toda la serie)
                    // Compra REGISTRADA pendiente (botón "Comprar", sin OC aún): es un pedido ya
                    // decidido. Cuenta como pedido sugerido en camino que llega en hoy + LT (el lead
                    // time empieza recién con la OC, así que la llegada se corre mientras no se
                    // emita): se descuenta del sugerido y bloquea uno nuevo hasta que llegue.
                    $compraPend = $comprasPend[$cod] ?? null;
                    if ($compraPend) {
                        $llegaPlan[$L] = (float) $compraPend['cantidad'];
                        $planCamino    = (float) $compraPend['cantidad'];
                    }
                    for ($i = 0; $i < $totSF; $i++) {
                        $saldo      += $entIdx[$i] + ($llegaPlan[$i] ?? 0);
                        $enCamino   -= $entIdx[$i];
                        $planCamino -= ($llegaPlan[$i] ?? 0);
                        if ($planCamino < 0.5) {   // sin pedido sugerido en camino: se puede emitir uno
                            $posicion = $saldo + $enCamino;
                            // Demanda desde t hasta la semana de LLEGADA (t + LT) inclusive.
                            $puntoPedido = ($stockSegSem[$i] ?? 0) + ($demEfect[$i + $L] ?? 0) + $ssSem[$i];
                            if ($posicion < $puntoPedido) {
                                $cubre = 0.0;   // demanda desde t hasta la llegada + X semanas
                                for ($j = $i; $j <= $i + $L + $xCob && $j < $totSF; $j++) { $cubre += $demEfect[$j]; }
                                $q = max(0, (int) ceil($cubre + $ssSem[$i] - $posicion));
                                if ($q > 0) {
                                    $ordenar[$i] = $q;
                                    $llegaPlan[$i + $L] = ($llegaPlan[$i + $L] ?? 0) + $q;
                                    $planCamino += $q;
                                }
                            }
                        }
                        // Consumo: demanda efectiva = max(forecast, OV) + consumo de producción.
                        $saldo -= $demEfect[$i];
                        $saldoAll[$i] = $saldo;
                    }
                    $saldoSem = array_slice($saldoAll, 0, max(1, $nSem));

                    // Estado sobre la VENTANA DEL LEAD TIME (no la vista): ¿quiebra o baja del stock
                    // de seguridad ANTES de poder reponer? Es la ventana donde la situación ya es
                    // inevitable (una orden nueva recién llega en la semana leadSem). No depende del
                    // horizonte que el usuario elija ver.
                    $saldoLead = array_slice($saldoSem, 0, max(1, $leadSem), true);
                    $estado = 'ok';
                    $estadoSem = 0;
                    foreach ($saldoLead as $i => $s) {
                        // estadoSem = semanas DESDE HOY hasta el quiebre (0 = esta semana, 1 = la
                        // próxima, ...). El índice ya es 0-based, así que se usa tal cual.
                        if ($s < 0) { $estado = 'quiebre'; $estadoSem = $i; break; }
                    }
                    if ($estado === 'ok') {
                        foreach ($saldoLead as $i => $s) {
                            if ($s < ($ssSem[$i] ?? 0)) { $estado = 'ajustado'; break; }   // bajo el SS de esa semana
                        }
                    }

                    // Tendencia (para las barras): por semana, demanda (altura) + estado de esa
                    // semana (color, igual que los badges): quiebre / ajustado / ok.
                    // Usa el saldo de la proyección sobre TODA la serie futura (no solo el horizonte),
                    // para que cada fila pueda mostrar una ventana de N semanas HACIA ADELANTE
                    // desde su posición, con el mismo número de barras en todas las filas.
                    $tendencia = [];
                    foreach ($serieFutura as $i => $w) {
                        $sT = $saldoAll[$i];
                        $e  = ($sT < 0) ? 'quiebre' : (($sT < $ssSem[$i]) ? 'ajustado' : 'ok');
                        $tendencia[$i] = ['d' => round((float) $w['demanda'], 1), 'e' => $e];
                    }

                    // Campos de producto (se repiten en cada fila-semana).
                    $filaBase = [
                        'producto_codigo'  => $b['producto_codigo'],
                        'producto_nombre'  => $b['producto_nombre'],
                        // Origen del forecast: 'manual' (carga personalizada vigente, manda sobre
                        // Prophet) o 'prophet'. Para el badge "Manual" en la ficha del producto.
                        'origen'           => $b['origen'] ?? 'prophet',
                        // Compra registrada pendiente (null si no hay): la ficha la muestra con sus
                        // acciones "OC emitida" / "Anular" en vez del botón "Comprar".
                        'compra'           => $compraPend ? [
                            'id'          => (int) $compraPend['id'],
                            'cantidad'    => (int) $compraPend['cantidad'],
                            'sugerida'    => ($compraPend['cantidad_sugerida'] === null) ? null : (int) $compraPend['cantidad_sugerida'],
                            'observacion' => $compraPend['observacion'],
                            'fecha'       => $compraPend['fecha'],
                            'dias'        => (int) $compraPend['dias'],
                            'usuario'     => $compraPend['usuario'],
                            'llegada'     => date('d/m/Y', strtotime($hoy . ' +' . $L . ' week')),
                        ] : null,
                        'familia'          => $b['familia'],
                        'sub_familia'      => $b['sub_familia'],
                        'proveedor'        => $abast[$cod]['Proveedor'] ?? null,
                        // Stock mín/máx de SAP (OITW bodega 010). Hoy 0 si no están cargados.
                        'stock_min'        => (float) ($abast[$cod]['StockMin'] ?? 0),
                        'stock_max'        => (float) ($abast[$cod]['StockMax'] ?? 0),
                        'lead_time'        => $leadSem,               // lead time usado (semanas)
                        // Stock de seguridad de la SEMANA ACTUAL (ficha) y los datos de su tooltip:
                        //  'clasico'    -> Z × σ × √LT (σ, Z, LT).
                        //  'estacional' -> Z × CV × demanda promedio LT × √LT (CV y su origen, demanda LT,
                        //                  σ/media que lo marca como estacional).
                        'stock_seguridad_est' => $ssHoy,
                        'ss_metodo'        => $ssMetodo,          // 'clasico' | 'estacional' | 'cobertura'
                        'ss_calculo'       => $ssCalculo,         // parámetro de la empresa: 'calculado' | 'cobertura'
                        'sigma_semanal'    => round($vp['sigma'], 1),
                        'cv_seguridad'     => ($cvSeg !== null) ? round($cvSeg, 3) : null,
                        'cv_origen'        => $cvOrigen,          // 'propio' | 'propio_corto' | 'grupo' | 'empresa' | null
                        'ratio_estacional' => round($ratioEst, 2),  // σ clásica / media (> 1,5 = estacional)
                        'cv_semanas_hist'  => $vp['n'],           // semanas de historia del producto
                        'dem_prom_lt'      => round($demProtSem[0] ?? 0, 1),   // demanda promedio de las LT + X semanas (SS estacional)
                        'z_seguridad'      => $zSeg,
                        'semanas_cobertura' => $semCobertura,   // X: semanas que cubre cada pedido tras su llegada
                        'stock_wms'        => round($stock),
                        'stock_por_vencer' => round($porVencer),
                        'dias_prox_venc'   => $diasProxVenc,
                        // false = empresa de productos no perecibles: la ficha muestra "Sin vencimiento".
                        'controla_vencimiento' => ($controlaVenc !== false),
                        'comprometido'     => round($comprometido),
                        'en_pedido'        => round($enPedido),
                        'en_produccion'    => round($enProduccion),
                        // Estado de abastecimiento del producto (para la columna Estado).
                        'estado'           => $estado,
                        'estado_sem'       => $estadoSem,
                        // Urgencia del producto = total a ORDENAR dentro de la ventana del lead time
                        // (decisiones inminentes), no sobre toda la vista. Ordena la tabla por
                        // producto sin depender del horizonte mostrado ni dispersar sus semanas.
                        'sugerido_total'   => (int) $ordenar[0],   // compra sugerida de la semana actual
                    ];

                    // Una fila por semana: demanda, saldo proyectado, y sugerido a ORDENAR esa semana.
                    if ($ventana) {
                        foreach ($ventana as $i => $w) {
                            $ovSem   = (float) ($ovProd[$w['semana']] ?? 0);
                            $prodSem = (float) ($prodProd[$w['semana']] ?? 0);
                            $data[] = $filaBase + [
                                'semana'           => $w['semana'],
                                // Índice de la semana dentro del producto (0-based): la vista filtra
                                // por él para mostrar solo las primeras N (N = horizonte elegido).
                                'sem_idx'          => $i,
                                'demanda_forecast' => round($w['demanda']),
                                // Demanda efectiva usada por la proyección = max(forecast, OV firme).
                                // 'ov_semana' permite a la vista marcar cuándo mandó la OV (indicador azul).
                                'ov_semana'        => round($ovSem),
                                // Comprometido de la semana = OV + consumo de producción (columna).
                                'comprometido_semana' => round($ovSem + $prodSem),
                                // Stock Teórico acumulado al cierre de esta semana (solo comprometidos).
                                'stock_teorico'    => round($teoricoSem[$i]),
                                'demanda_efectiva' => round(max((float) $w['demanda'], $ovSem)),
                                // Recepción = lo EN CAMINO (OC + reserva + producción) que llega en
                                // ESTA semana según su fecha esperada. Time-phased: 0 en las semanas
                                // en que no llega nada (a diferencia del total foto "En Pedido").
                                'recepcion'        => round($entradasProd[$w['semana']] ?? 0),
                                // Tendencia = ventana FIJA de $barsTend semanas HACIA ADELANTE desde
                                // ESTA semana (mismo nº de barras en todas las filas; independiente
                                // del horizonte de la vista; al final de la serie puede acortarse).
                                'tendencia'        => array_slice($tendencia, $i, $barsTend),
                                'saldo_proyectado' => round($saldoSem[$i]),
                                // Stock de seguridad estacional de ESTA semana (sigue al forecast).
                                'stock_seguridad_sem' => $ssSem[$i] ?? 0,
                                'sugerido'         => (int) $ordenar[$i],
                            ];
                        }
                    } else {
                        $data[] = $filaBase + [
                            'semana' => '', 'sem_idx' => 0, 'demanda_forecast' => 0, 'ov_semana' => 0,
                            'comprometido_semana' => 0, 'stock_teorico' => round($stock),
                            'demanda_efectiva' => 0, 'recepcion' => 0,
                            'tendencia' => [], 'saldo_proyectado' => round($saldoInicial), 'sugerido' => 0,
                        ];
                    }
                }

                // Exportación: mismo $data, pero como .xlsx descargable (todas las semanas de todos
                // los productos; los filtros de pantalla son del cliente y aquí no aplican).
                if ($action === 'exportar') {
                    marcarDescargaMrp();   // señal para que el cliente restaure el botón
                    exportarPlanMrpXlsx($data);
                    exit;
                }

                echo json_encode(['status' => 'success', 'data' => $data]);
            } catch (Throwable $e) {
                error_log('[MRP][' . $action . '] ' . $e->getMessage());
                if ($action === 'exportar') {
                    http_response_code(500);
                    echo json_encode(['status' => 'error', 'message' => 'No se pudo generar el Excel.']);
                    exit;
                }
                echo json_encode(['status' => 'error', 'message' => 'Ocurrió un error al construir el MRP.']);
            }
            exit;

        case 'exportar_comprados':

            // Lista SIMPLE de las compras registradas pendientes (botón "Exportar Comprados"): una
            // fila por compra, ordenada por proveedor, producto y cantidad. Es la lista que se le
            // pasa al comprador (qué pedir a cada proveedor). NO recalcula el MRP: sale directo de
            // la tabla mrp_compras, así que es rápida y no depende de SAP/WMS.
            require_once __DIR__ . '/../assets/librerias/escritor_xlsx/escritor_xlsx.php';
            try {
                $filas = (new MrpCompra($pdo))->listarPendientes($_SESSION['empresa_id'] ?? null);

                marcarDescargaMrp();   // señal para que el cliente restaure el botón
                $xlsx = new EscritorXlsx('Comprados');
                $xlsx->encabezados(['Proveedor', 'Código Producto', 'Producto', 'Cantidad a Comprar']);
                foreach ($filas as $f) {
                    $xlsx->fila([
                        ($f['proveedor'] === null || $f['proveedor'] === '') ? 'Sin proveedor' : $f['proveedor'],
                        $f['producto_codigo'],
                        $f['producto_nombre'] ?? '',
                        (int) $f['cantidad'],
                    ]);
                }
                $xlsx->descargar('Comprados_' . date('Ymd'));
            } catch (Throwable $e) {
                error_log('[MRP][exportar_comprados] ' . $e->getMessage());
                http_response_code(500);
                echo json_encode(['status' => 'error', 'message' => 'No se pudo generar el Excel de comprados.']);
            }
            exit;

        case 'comprar':

            // Registra la compra del producto en la semana actual (botón "Comprar"). Queda
            // pendiente hasta que se marque "OC emitida" o se anule.
            require_once __DIR__ . '/../includes/funciones_validacion.php';
            $empresaId   = $_SESSION['empresa_id'] ?? null;
            $codigo      = trim($_POST['producto_codigo'] ?? '');
            $cantidadRaw = trim($_POST['cantidad'] ?? '');
            $observacion = trim($_POST['observacion'] ?? '');
            $sugeridaRaw = trim($_POST['cantidad_sugerida'] ?? '');
            $leadRaw     = trim($_POST['lead_time'] ?? '');

            $errores = [];
            if (!preg_match('/^\d{1,9}$/', $cantidadRaw) || (int) $cantidadRaw < 1) {
                $errores['cantidad'] = 'Ingrese una <b>cantidad</b> entera mayor a <b>0</b>.';
            }
            if (mb_strlen($observacion) > 255) {
                $errores['observacion'] = 'La <b>observación</b> admite hasta <b>255</b> caracteres.';
            }
            if ($codigo === '' || mb_strlen($codigo) > 50 || !$empresaId) {
                echo json_encode(['status' => 'error', 'message' => 'No se indicó el producto o la empresa.']);
                exit;
            }
            enviarErrorCamposFormulario($errores);

            try {
                $compraModel = new MrpCompra($pdo);
                if ($compraModel->tienePendiente($empresaId, $codigo)) {
                    echo json_encode(['status' => 'error', 'message' => 'El producto ya tiene una compra pendiente. Márquela como <b>OC emitida</b> o anúlela antes de registrar otra.']);
                    exit;
                }
                $compraModel->crear(
                    $empresaId, $codigo,
                    mb_substr(trim($_POST['producto_nombre'] ?? ''), 0, 200) ?: null,
                    mb_substr(trim($_POST['proveedor'] ?? ''), 0, 200) ?: null,
                    (int) $cantidadRaw,
                    preg_match('/^\d{1,9}$/', $sugeridaRaw) ? (int) $sugeridaRaw : null,
                    preg_match('/^\d{1,3}$/', $leadRaw) ? (int) $leadRaw : null,
                    $observacion,
                    $_SESSION['usuario_id'] ?? null
                );
                echo json_encode(['status' => 'success', 'message' => 'Compra registrada.']);
            } catch (Throwable $e) {
                error_log('[MRP][comprar] ' . $e->getMessage());
                echo json_encode(['status' => 'error', 'message' => 'Ocurrió un error al registrar la compra.']);
            }
            exit;

        case 'compra_oc_emitida':
        case 'compra_anular':

            // Cierre MANUAL de una compra pendiente: "OC emitida" (N° de OC opcional) o "Anular".
            $empresaId = $_SESSION['empresa_id'] ?? null;
            $id        = trim($_POST['id'] ?? '');
            $numeroOc  = trim($_POST['numero_oc'] ?? '');
            if (!ctype_digit($id) || !$empresaId) {
                echo json_encode(['status' => 'error', 'message' => 'No se indicó la compra.']);
                exit;
            }
            if ($action === 'compra_oc_emitida' && $numeroOc !== '' && !preg_match('/^[A-Za-z0-9\-\/]{1,30}$/', $numeroOc)) {
                echo json_encode(['status' => 'error', 'type' => 'fields', 'message' => 'El formulario tiene un campo con error.',
                                  'errors' => ['numero_oc' => 'El <b>N° de OC</b> admite hasta 30 letras, números, "-" o "/".']]);
                exit;
            }
            try {
                $ok = (new MrpCompra($pdo))->cerrar(
                    $id, $empresaId,
                    ($action === 'compra_oc_emitida') ? 'oc_emitida' : 'anulada',
                    ($action === 'compra_oc_emitida') ? $numeroOc : '',
                    $_SESSION['usuario_id'] ?? null
                );
                echo json_encode($ok
                    ? ['status' => 'success', 'message' => ($action === 'compra_oc_emitida') ? 'Compra marcada como OC emitida.' : 'Compra anulada.']
                    : ['status' => 'error', 'message' => 'La compra no existe o ya estaba cerrada.']);
            } catch (Throwable $e) {
                error_log('[MRP][' . $action . '] ' . $e->getMessage());
                echo json_encode(['status' => 'error', 'message' => 'Ocurrió un error al actualizar la compra.']);
            }
            exit;

        case 'detalle_stock':

            // Detalle de stock del WMS de un producto (pestaña "Stock" del detalle MRP).
            try {
                require_once __DIR__ . '/../config/conexion_wms.php';        // $pdoWms
                require_once __DIR__ . '/../models/consultas_wms_model.php'; // ConsultaWms

                $itemCode = trim($_GET['itemcode'] ?? '');
                if ($itemCode === '') {
                    echo json_encode(['status' => 'error', 'message' => 'No se indicó el producto.']);
                    exit;
                }

                $datos = (new ConsultaWms($pdoWms, codigoEmpresaWms($pdo), controlaVencimientoEmpresa($pdo)))->stockDetallePorProducto($itemCode);
                echo json_encode(['status' => 'success', 'data' => $datos]);
            } catch (Throwable $e) {
                error_log('[MRP][detalle_stock] ' . $e->getMessage());
                echo json_encode(['status' => 'error', 'message' => 'Ocurrió un error al cargar el detalle de stock.']);
            }
            exit;

        case 'detalle_comprometido':

            // Detalle del "Comprometido": líneas de ODV abiertas del producto (SAP, bodega 010),
            // desde la SAP de la empresa activa.
            try {
                require_once __DIR__ . '/../config/conexion_sqlserver.php';   // $pdoSqlsrv (SAP)
                require_once __DIR__ . '/../models/consultas_sap_model.php';  // ConsultaSap

                $itemCode = trim($_GET['itemcode'] ?? '');
                if ($itemCode === '') {
                    echo json_encode(['status' => 'error', 'message' => 'No se indicó el producto.']);
                    exit;
                }

                $datos = (new ConsultaSap($pdoSqlsrv))->comprometidoVentasPorProducto($itemCode);
                echo json_encode(['status' => 'success', 'data' => $datos]);
            } catch (Throwable $e) {
                error_log('[MRP][detalle_comprometido] ' . $e->getMessage());
                echo json_encode(['status' => 'error', 'message' => 'Ocurrió un error al cargar el comprometido de ventas.']);
            }
            exit;

        case 'detalle_en_pedido':

            // Detalle de "En Pedido": líneas de OC abiertas del producto (SAP, bodega 010),
            // desde la SAP de la empresa activa.
            try {
                require_once __DIR__ . '/../config/conexion_sqlserver.php';   // $pdoSqlsrv (SAP)
                require_once __DIR__ . '/../models/consultas_sap_model.php';  // ConsultaSap

                $itemCode = trim($_GET['itemcode'] ?? '');
                if ($itemCode === '') {
                    echo json_encode(['status' => 'error', 'message' => 'No se indicó el producto.']);
                    exit;
                }

                $datos = (new ConsultaSap($pdoSqlsrv))->enPedidoComprasPorProducto($itemCode);
                echo json_encode(['status' => 'success', 'data' => $datos]);
            } catch (Throwable $e) {
                error_log('[MRP][detalle_en_pedido] ' . $e->getMessage());
                echo json_encode(['status' => 'error', 'message' => 'Ocurrió un error al cargar las órdenes de compra.']);
            }
            exit;

        case 'detalle_forecast':

            // Detalle del forecast SEMANAL del producto (de la empresa activa, MySQL).
            try {
                $itemCode = trim($_GET['itemcode'] ?? '');
                if ($itemCode === '') {
                    echo json_encode(['status' => 'error', 'message' => 'No se indicó el producto.']);
                    exit;
                }

                $model = new Forecast($pdo, $_SESSION['empresa_id'] ?? null);
                $datos = $model->serieSemanalProducto($itemCode);
                echo json_encode(['status' => 'success', 'data' => $datos]);
            } catch (Throwable $e) {
                error_log('[MRP][detalle_forecast] ' . $e->getMessage());
                echo json_encode(['status' => 'error', 'message' => 'Ocurrió un error al cargar el forecast del producto.']);
            }
            exit;

        case 'detalle_en_produccion':

            // Detalle de "En Producción": órdenes de producción liberadas del producto (SAP),
            // desde la SAP de la empresa activa.
            try {
                require_once __DIR__ . '/../config/conexion_sqlserver.php';   // $pdoSqlsrv (SAP)
                require_once __DIR__ . '/../models/consultas_sap_model.php';  // ConsultaSap

                $itemCode = trim($_GET['itemcode'] ?? '');
                if ($itemCode === '') {
                    echo json_encode(['status' => 'error', 'message' => 'No se indicó el producto.']);
                    exit;
                }

                $datos = (new ConsultaSap($pdoSqlsrv))->enProduccionPorProducto($itemCode);
                echo json_encode(['status' => 'success', 'data' => $datos]);
            } catch (Throwable $e) {
                error_log('[MRP][detalle_en_produccion] ' . $e->getMessage());
                echo json_encode(['status' => 'error', 'message' => 'Ocurrió un error al cargar las órdenes de producción.']);
            }
            exit;

        default:
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'Acción no válida.']);
    }
?>
