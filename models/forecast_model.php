<?php

    /*
     * Modelo de acceso a datos de la tabla `forecast_x_producto`.
     *
     * La vista del mantenedor está AGRUPADA POR PRODUCTO: una fila por
     * producto_codigo, con el total de demanda de las próximas 52 semanas y la
     * demanda de la primera semana de forecast.
     *
     * TODO el forecast está acotado a la EMPRESA activa: la tabla guarda una corrida
     * por empresa (columna empresa_id + version_presupuesto), así que cada consulta
     * filtra por la empresa recibida en el constructor.
     */
    class Forecast
    {
        /** @var PDO */
        private $pdo;

        /** @var string|null Empresa activa: todo el forecast se filtra por ella. */
        private $empresaId;

        public function __construct(PDO $pdo, $empresaId = null)
        {
            $this->pdo       = $pdo;
            $this->empresaId = $empresaId;
        }

        /**
         * Cálculo aplicado al forecast de un producto (lo que muestra la columna "Cálculo Forecast",
         * el Excel y el resumen con IA). Clave => [etiqueta corta, explicación].
         */
        const CALCULOS = [
            'grupo_presupuesto'     => ['Familia con presupuesto', 'Forecast de su familia (familia / sub-familia), que tiene presupuesto, repartido por la participación del producto. El presupuesto se aplicó en el cálculo.'],
            'grupo_pres_no_usado'   => ['Familia con presupuesto', 'Forecast de su familia (familia / sub-familia), que tiene presupuesto, repartido por la participación del producto. El presupuesto no se aplicó en el cálculo porque no mejoraba la precisión.'],
            'grupo_sin_presupuesto' => ['Familia (historia insuficiente)', 'Forecast de su familia repartido por participación. La familia no tiene presupuesto, pero el producto no tiene historia suficiente para un forecast propio (necesita venta en al menos 26 de las últimas 52 semanas y 2 años de historia).'],
            'producto'              => ['Producto (historia propia)', 'Forecast propio con su historia de ventas: su familia no tiene presupuesto y el producto tiene venta regular.'],
            'manual'                => ['Manual', 'Forecast cargado a mano (forecast personalizado).'],
            'grupo'                 => ['Familia', 'Forecast de su familia repartido por participación.'],
        ];

        /** Etiqueta corta del cálculo (clave de CALCULOS). */
        public static function etiquetaCalculo($clave)
        {
            return self::CALCULOS[$clave][0] ?? self::CALCULOS['grupo'][0];
        }

        /**
         * Clave del cálculo a partir de los datos del producto. tiene_presupuesto NULL = forecast
         * cargado antes de existir esa columna -> 'grupo' genérico.
         */
        public static function claveCalculo($origen, $metodo, $usaPresupuesto, $tienePresupuesto)
        {
            if ($origen === 'manual')                                    { return 'manual'; }
            if (in_array($metodo, ['prophet_prod', 'fallback_prod'], true)) { return 'producto'; }
            if ((int) $usaPresupuesto === 1)                             { return 'grupo_presupuesto'; }
            if ($tienePresupuesto === null || $tienePresupuesto === '')  { return 'grupo'; }
            return ((int) $tienePresupuesto === 1) ? 'grupo_pres_no_usado' : 'grupo_sin_presupuesto';
        }

        /** Expresión SQL de forecast_x_producto.tiene_presupuesto (NULL si la base aún no la tiene). */
        private function colTienePresupuesto($alias = 'f')
        {
            static $existe = null;
            if ($existe === null) {
                try {
                    $existe = (bool) $this->pdo->query("SHOW COLUMNS FROM forecast_x_producto LIKE 'tiene_presupuesto'")->fetchAll();
                } catch (Throwable $e) {
                    $existe = false;
                }
            }
            return $existe ? "$alias.tiene_presupuesto" : 'NULL';
        }

        /**
         * Cantidad total de PRODUCTOS distintos con forecast de la empresa activa.
         */
        public function contarTodos()
        {
            $e   = $this->empresaId;
            $sql = "SELECT COUNT(DISTINCT producto_codigo) FROM " . $this->forecastEfectivo() . " f";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([$e, $e, $e, $e]);
            return (int) $stmt->fetchColumn();
        }

        /**
         * Cantidad de PRODUCTOS distintos que coinciden con los filtros (buscador de
         * producto, familia y sub-familia). Si no hay filtro, equivale al total.
         */
        public function contarFiltrados($busqueda, $familia = '', $subFamilia = '', $calidad = '')
        {
            list($where, $params) = $this->construirFiltro($busqueda, $familia, $subFamilia, $calidad);

            $e   = $this->empresaId;
            $sql = "SELECT COUNT(DISTINCT f.producto_codigo) FROM " . $this->forecastEfectivo() . " f $where";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute(array_merge([$e, $e, $e, $e], $params));

            return (int) $stmt->fetchColumn();
        }

        /**
         * Construye el WHERE de los filtros: SIEMPRE acota a la empresa activa, más el buscador
         * de producto (nombre o código, LIKE), familia y sub-familia exactas. Compartido por
         * contarFiltrados y listarPagina; las columnas van calificadas con el alias `f`.
         *
         * @return array [string $where, array $params]
         */
        private function construirFiltro($busqueda, $familia, $subFamilia, $calidad = '')
        {
            // El forecast siempre se acota a la empresa activa.
            $condiciones = ['f.empresa_id = ?'];
            $params      = [$this->empresaId];

            if ($busqueda !== '') {
                $like          = '%' . $busqueda . '%';
                $condiciones[] = "(f.producto_nombre LIKE ? OR f.producto_codigo LIKE ?)";
                $params[]      = $like;
                $params[]      = $like;
            }

            if ($familia !== '') {
                $condiciones[] = "f.familia = ?";
                $params[]      = $familia;
            }

            if ($subFamilia !== '') {
                $condiciones[] = "f.sub_familia = ?";
                $params[]      = $subFamilia;
            }

            if ($calidad !== '') {
                $condiciones[] = "f.calidad = ?";
                $params[]      = $calidad;
            }

            $where = 'WHERE ' . implode(' AND ', $condiciones);

            return [$where, $params];
        }

        /**
         * Lunes ISO de la semana actual (yyyy-mm-dd). Frontera del forecast "vigente".
         */
        private function lunesActual()
        {
            return date('Y-m-d', strtotime('monday this week'));
        }

        /**
         * ¿El producto tiene forecast PERSONALIZADO VIGENTE? (custom con semana_inicio >= lunes de
         * la semana actual). Regla: si lo tiene, ese producto se maneja SOLO por su forecast custom.
         */
        public function tieneCustomVigente($productoCodigo)
        {
            $stmt = $this->pdo->prepare(
                "SELECT 1 FROM forecast_x_producto_custom
                 WHERE empresa_id = ? AND producto_codigo = ? AND semana_inicio >= ? LIMIT 1"
            );
            $stmt->execute([$this->empresaId, $productoCodigo, $this->lunesActual()]);
            return (bool) $stmt->fetchColumn();
        }

        /**
         * Subconsulta (tabla derivada) del forecast EFECTIVO por producto: mezcla en LECTURA de
         * Prophet (forecast_x_producto) + personalizado (forecast_x_producto_custom). Regla POR
         * PRODUCTO: si el producto tiene custom VIGENTE (alguna semana >= lunes actual), usa SOLO
         * su custom; el resto usa Prophet. El origen se deduce aquí (no hay columna que mantener).
         * Devuelve columnas homogéneas a forecast_x_producto (alias `f` al usarla) + 'origen'.
         * Contiene 4 placeholders de empresa_id (en orden).
         */
        private function forecastEfectivo()
        {
            $lunes = $this->lunesActual();   // yyyy-mm-dd (de date(), seguro para incrustar)
            $tp    = $this->colTienePresupuesto('f');
            return "(
                SELECT c.empresa_id, c.producto_codigo, c.producto_nombre,
                       NULL AS familia, NULL AS sub_familia, NULL AS version_presupuesto,
                       c.semana_inicio, YEAR(c.semana_inicio) AS iso_year, WEEK(c.semana_inicio, 3) AS iso_week,
                       c.demanda_forecast, 0 AS usa_presupuesto, NULL AS tiene_presupuesto, NULL AS semanas_historia,
                       'Manual' AS calidad, 'manual' AS metodo, 'manual' AS origen
                FROM forecast_x_producto_custom c
                WHERE c.empresa_id = ?
                  AND c.producto_codigo IN (
                      SELECT producto_codigo FROM forecast_x_producto_custom
                      WHERE empresa_id = ? AND semana_inicio >= '$lunes')
                UNION ALL
                SELECT f.empresa_id, f.producto_codigo, f.producto_nombre,
                       f.familia, f.sub_familia, f.version_presupuesto,
                       f.semana_inicio, f.iso_year, f.iso_week,
                       f.demanda_forecast, f.usa_presupuesto, $tp AS tiene_presupuesto, f.semanas_historia,
                       f.calidad, f.metodo, 'prophet' AS origen
                FROM forecast_x_producto f
                WHERE f.empresa_id = ?
                  AND f.producto_codigo NOT IN (
                      SELECT producto_codigo FROM forecast_x_producto_custom
                      WHERE empresa_id = ? AND semana_inicio >= '$lunes')
            )";
        }

        /**
         * Familias distintas presentes en el forecast de la empresa (alfabético), para el filtro.
         *
         * @return string[]
         */
        public function familiasDisponibles()
        {
            $stmt = $this->pdo->prepare(
                "SELECT DISTINCT familia FROM forecast_x_producto WHERE empresa_id = ? AND familia IS NOT NULL AND familia <> '' ORDER BY familia ASC"
            );
            $stmt->execute([$this->empresaId]);
            return $stmt->fetchAll(PDO::FETCH_COLUMN);
        }

        /**
         * Serie semanal del forecast por producto (de la empresa activa), ordenada
         * cronológicamente. Para el MRP: permite sumar la demanda de las próximas N semanas.
         *
         * @return array Filas ['producto_codigo'=>..., 'semana_inicio'=>'yyyy-mm-dd', 'demanda'=>float]
         */
        public function demandaSemanalPorProducto()
        {
            // Forecast efectivo: para cada producto con carga personalizada vigente manda el
            // forecast manual (custom); el resto usa Prophet. Mismo criterio que el mantenedor.
            $fe = $this->forecastEfectivo();
            $e  = $this->empresaId;
            $stmt = $this->pdo->prepare(
                "SELECT producto_codigo, semana_inicio, SUM(demanda_forecast) AS demanda
                 FROM $fe f
                 GROUP BY producto_codigo, semana_inicio
                 ORDER BY producto_codigo, semana_inicio ASC"
            );
            $stmt->execute([$e, $e, $e, $e]);
            return $stmt->fetchAll();
        }

        /**
         * Serie semanal del forecast de UN producto (de la empresa activa), cronológica. Para
         * el detalle del MRP: desglose semana a semana de la "Demanda (Forecast)".
         *
         * @return array Filas ['semana_inicio'=>'yyyy-mm-dd', 'iso_year'=>int, 'iso_week'=>int, 'demanda'=>float]
         */
        public function serieSemanalProducto($productoCodigo)
        {
            // Si el producto tiene forecast personalizado vigente, su serie sale del custom.
            if ($this->tieneCustomVigente($productoCodigo)) {
                $stmt = $this->pdo->prepare(
                    "SELECT semana_inicio, YEAR(semana_inicio) AS iso_year, WEEK(semana_inicio, 3) AS iso_week,
                            demanda_forecast AS demanda
                     FROM forecast_x_producto_custom
                     WHERE empresa_id = ? AND producto_codigo = ?
                     ORDER BY semana_inicio ASC"
                );
            } else {
                $stmt = $this->pdo->prepare(
                    "SELECT semana_inicio, iso_year, iso_week, demanda_forecast AS demanda
                     FROM forecast_x_producto
                     WHERE empresa_id = ? AND producto_codigo = ?
                     ORDER BY semana_inicio ASC"
                );
            }
            $stmt->execute([$this->empresaId, $productoCodigo]);
            return $stmt->fetchAll();
        }

        /**
         * "Hechos" del forecast de UN producto (empresa activa), resumidos: sirven de insumo
         * para generar una descripción en lenguaje natural con IA. Solo datos derivados de
         * forecast_x_producto (sin inventar nada).
         *
         * @return array|null Null si el producto no tiene forecast.
         */
        public function hechosForecastProducto($productoCodigo)
        {
            if ($this->tieneCustomVigente($productoCodigo)) {
                $stmt = $this->pdo->prepare(
                    "SELECT producto_nombre, NULL AS familia, NULL AS sub_familia, semana_inicio,
                            demanda_forecast, 0 AS usa_presupuesto, 'manual' AS metodo,
                            'Manual' AS calidad, NULL AS semanas_historia
                     FROM forecast_x_producto_custom
                     WHERE empresa_id = ? AND producto_codigo = ?
                     ORDER BY semana_inicio ASC"
                );
            } else {
                $stmt = $this->pdo->prepare(
                    "SELECT producto_nombre, familia, sub_familia, semana_inicio, demanda_forecast,
                            usa_presupuesto, " . $this->colTienePresupuesto('forecast_x_producto') . " AS tiene_presupuesto,
                            metodo, calidad, semanas_historia
                     FROM forecast_x_producto
                     WHERE empresa_id = ? AND producto_codigo = ?
                     ORDER BY semana_inicio ASC"
                );
            }
            $stmt->execute([$this->empresaId, $productoCodigo]);
            $filas = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (!$filas) { return null; }

            $n = count($filas);
            $total = 0.0; $max = null; $maxSem = null; $min = null;
            foreach ($filas as $f) {
                $v = (float) $f['demanda_forecast'];
                $total += $v;
                if ($max === null || $v > $max) { $max = $v; $maxSem = $f['semana_inicio']; }
                if ($min === null || $v < $min) { $min = $v; }
            }

            // Tendencia: promedio de la primera mitad vs. la segunda (umbral ±8%).
            $mitad = intdiv($n, 2);
            $s1 = 0.0; $c1 = 0; $s2 = 0.0; $c2 = 0;
            foreach ($filas as $i => $f) {
                $v = (float) $f['demanda_forecast'];
                if ($i < $mitad) { $s1 += $v; $c1++; } else { $s2 += $v; $c2++; }
            }
            $a1 = $c1 ? $s1 / $c1 : 0.0;
            $a2 = $c2 ? $s2 / $c2 : 0.0;
            $tendencia = 'plana';
            if ($a1 > 0) {
                $chg = ($a2 - $a1) / $a1;
                if ($chg > 0.08)      { $tendencia = 'creciente'; }
                elseif ($chg < -0.08) { $tendencia = 'decreciente'; }
            }

            $primero = $filas[0];
            $ultimo  = $filas[$n - 1];
            return [
                'producto'          => $productoCodigo,
                'nombre'            => $primero['producto_nombre'],
                'familia'           => $primero['familia'],
                'sub_familia'       => $primero['sub_familia'],
                'semanas_forecast'  => $n,
                'desde'             => $primero['semana_inicio'],
                'hasta'             => $ultimo['semana_inicio'],
                'total_unidades'    => (int) round($total),
                'promedio_semanal'  => round($n ? $total / $n : 0, 1),
                'proxima_semana'    => ['fecha' => $primero['semana_inicio'], 'unidades' => (int) round((float) $primero['demanda_forecast'])],
                'semana_pico'       => ['fecha' => $maxSem, 'unidades' => (int) round((float) $max)],
                'minimo_semanal'    => (int) round((float) $min),
                'tendencia'         => $tendencia,
                'usa_presupuesto'   => ((int) $primero['usa_presupuesto'] === 1),
                'metodo'            => $primero['metodo'],
                // Cálculo aplicado, en palabras (para que la IA lo explique sin inventar).
                'calculo'           => self::CALCULOS[self::claveCalculo(
                                           ($primero['metodo'] === 'manual') ? 'manual' : 'prophet',
                                           $primero['metodo'], $primero['usa_presupuesto'],
                                           $primero['tiene_presupuesto'] ?? null)][1],
                'calidad'           => $primero['calidad'],
                'semanas_historia'  => (int) $primero['semanas_historia'],
            ];
        }

        /**
         * Sub-familias distintas presentes en el forecast de la empresa (alfabético), para el filtro.
         *
         * @return string[]
         */
        public function subFamiliasDisponibles()
        {
            $stmt = $this->pdo->prepare(
                "SELECT DISTINCT sub_familia FROM forecast_x_producto WHERE empresa_id = ? AND sub_familia IS NOT NULL AND sub_familia <> '' ORDER BY sub_familia ASC"
            );
            $stmt->execute([$this->empresaId]);
            return $stmt->fetchAll(PDO::FETCH_COLUMN);
        }

        /**
         * Devuelve una página de PRODUCTOS para DataTables (server-side), agrupando
         * forecast_x_producto por producto (de la empresa activa):
         *   - total_forecast      = SUM(demanda_forecast) de todas las semanas (horizonte 52 sem).
         *   - forecast_sig_semana = demanda_forecast de la primera semana de forecast del producto.
         *   - version             = versión de presupuesto con la que se calculó.
         *   - usa_presupuesto     = 1 si el grupo del producto se pronosticó CON presupuesto.
         *
         * @param string $busqueda   Texto a buscar en producto_nombre o producto_codigo.
         * @param string $familia    Familia exacta a filtrar ('' = todas).
         * @param string $subFamilia Sub-familia exacta a filtrar ('' = todas).
         * @param array  $ordenes    Lista de ['col' => nombre lógico, 'dir' => 'asc'|'desc'].
         * @param int    $inicio     Offset (registro inicial).
         * @param int    $longitud   Cantidad de registros (-1 = todos).
         */
        public function listarPagina($busqueda, $familia, $subFamilia, $calidad, array $ordenes, $inicio, $longitud)
        {
            // Lista blanca de columnas ordenables (aliases de la consulta): evita inyección.
            $columnasValidas = [
                'producto_codigo'     => 'producto_codigo',
                'producto_nombre'     => 'producto_nombre',
                'familia'             => 'familia',
                'sub_familia'         => 'sub_familia',
                'total_forecast'      => 'total_forecast',
                'forecast_sig_semana' => 'forecast_sig_semana',
                'version'             => 'version',
            ];

            $piezas = [];
            foreach ($ordenes as $o) {
                $col = $columnasValidas[$o['col'] ?? ''] ?? null;
                if ($col === null) {
                    continue;
                }
                $dir      = (strtolower($o['dir'] ?? 'asc') === 'desc') ? 'DESC' : 'ASC';
                $piezas[] = "$col $dir";
            }
            $orderBy = $piezas ? implode(', ', $piezas) : 'producto_codigo ASC';

            $inicio   = max(0, (int) $inicio);
            $longitud = (int) $longitud;

            list($where, $params) = $this->construirFiltro($busqueda, $familia, $subFamilia, $calidad);

            $limit = ($longitud < 0) ? '' : "LIMIT $inicio, $longitud";

            // Forecast EFECTIVO (Prophet + custom por producto). Se usa en la consulta principal y
            // en pm (primera semana de cada producto), para que los productos nuevos (solo custom)
            // también entren y tomen su "semana siguiente" del custom.
            $fe = $this->forecastEfectivo();
            $e  = $this->empresaId;

            $sql = "SELECT f.producto_codigo,
                           MAX(f.producto_nombre)        AS producto_nombre,
                           MAX(f.familia)                AS familia,
                           MAX(f.sub_familia)            AS sub_familia,
                           MAX(f.version_presupuesto)    AS version,
                           SUM(f.demanda_forecast)       AS total_forecast,
                           SUM(CASE WHEN f.semana_inicio = pm.min_semana
                                    THEN f.demanda_forecast ELSE 0 END) AS forecast_sig_semana,
                           MAX(f.usa_presupuesto)        AS usa_presupuesto,
                           MAX(f.semanas_historia)       AS semanas_historia,
                           MAX(f.calidad)                AS calidad,
                           MAX(f.origen)                 AS origen,
                           MAX(f.metodo)                 AS metodo,
                           MAX(f.tiene_presupuesto)      AS tiene_presupuesto
                    FROM $fe f
                    JOIN (
                        SELECT producto_codigo, MIN(semana_inicio) AS min_semana
                        FROM $fe pmfe
                        GROUP BY producto_codigo
                    ) pm ON pm.producto_codigo = f.producto_codigo
                    $where
                    GROUP BY f.producto_codigo
                    ORDER BY $orderBy
                    $limit";

            // Orden de placeholders (por posición en el texto): main $fe (4x empresa), pm $fe
            // (4x empresa), luego los de $where (que empieza por f.empresa_id).
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute(array_merge([$e, $e, $e, $e, $e, $e, $e, $e], $params));

            // Cálculo aplicado (clave + etiqueta) para la columna "Cálculo Forecast" y el Excel.
            $filas = $stmt->fetchAll();
            foreach ($filas as &$r) {
                $r['calculo'] = self::claveCalculo($r['origen'] ?? '', $r['metodo'] ?? '',
                                                   $r['usa_presupuesto'] ?? 0, $r['tiene_presupuesto'] ?? null);
                $r['calculo_texto'] = self::etiquetaCalculo($r['calculo']);
            }
            unset($r);
            return $filas;
        }

        /**
         * Serie semanal del forecast EFECTIVO (Prophet + custom por producto) de TODOS los productos
         * de la empresa, para exportar. Una fila por producto y semana, ordenada por código y semana.
         * Solo aplica el filtro por empresa (no familia/sub-familia/calidad/búsqueda).
         *
         * @return array Filas ['producto_codigo', 'semana_inicio', 'iso_year', 'iso_week', 'demanda_forecast'].
         */
        public function seriesSemanalesTodos()
        {
            $fe = $this->forecastEfectivo();
            $e  = $this->empresaId;
            $sql = "SELECT f.producto_codigo, f.semana_inicio, f.iso_year, f.iso_week, f.demanda_forecast
                    FROM $fe f
                    ORDER BY f.producto_codigo ASC, f.semana_inicio ASC";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([$e, $e, $e, $e]);
            return $stmt->fetchAll();
        }
    }
