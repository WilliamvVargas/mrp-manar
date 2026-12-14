<?php

    /*
     * Modelo de acceso a datos de las Consultas SAP.
     *
     * Lee de la base de datos de SAP Business One (SQL Server) en modo SOLO LECTURA.
     * Se instancia con la conexión PDO a SQL Server ($pdoSqlsrv de config/conexion_sqlserver.php).
     *
     * Cada método corresponde a una consulta del mantenedor (ODV, OC, Stock, ...).
     */
    class ConsultaSap
    {
        /** @var PDO */
        private $pdo;

        /** @var array|null Cache de columnas de OITM (para tolerar UDFs ausentes entre empresas). */
        private $oitmCols = null;

        public function __construct(PDO $pdo)
        {
            $this->pdo = $pdo;
        }

        /**
         * ¿Existe la columna $col en la tabla OITM de la SAP conectada? Distintas empresas
         * comparten casi el mismo esquema B1, pero alguna UDF puede faltar (p. ej. U_Campana
         * no existe en todas). Se cachea la lista de columnas. Si no se puede inspeccionar,
         * asume que existe (mantiene el comportamiento previo).
         */
        private function oitmTieneColumna($col)
        {
            if ($this->oitmCols === null) {
                try {
                    $this->oitmCols = [];
                    foreach ($this->pdo->query("SELECT name FROM sys.columns WHERE object_id = OBJECT_ID('OITM')")->fetchAll(PDO::FETCH_COLUMN) as $c) {
                        $this->oitmCols[$c] = true;
                    }
                } catch (Throwable $e) {
                    $this->oitmCols = null;
                    return true;
                }
            }
            return isset($this->oitmCols[$col]);
        }

        /**
         * Column list de Parámetros MRP tolerante a UDFs ausentes: si la empresa no tiene
         * `U_Campana`, la sustituye por NULL para que la consulta no falle (Invalid column name).
         * Si más adelante otra empresa carece de otra UDF, se añade aquí la misma sustitución.
         */
        private function columnasMrpSeguras()
        {
            $cols = self::COLUMNAS_PARAMETROS_MRP;
            if (!$this->oitmTieneColumna('U_Campana')) {
                $cols = str_replace('T0.U_Campana', 'NULL', $cols);
            }
            return $cols;
        }

        /**
         * Expresión SQL de la Fecha Ingreso Bodega (UDF U_FIngBodega) de una tabla de cabecera
         * de compras (OPOR / OPCH), tolerante a su ausencia: si la base SAP conectada no tiene
         * la UDF, devuelve NULL para que la consulta no falle (Invalid column name). Si no se
         * puede inspeccionar, asume que existe (igual que oitmTieneColumna).
         *
         * @param string      $tabla 'OPOR' u 'OPCH' (nombre fijo, no viene del usuario).
         * @param string|null $alias Alias de la tabla en la consulta (por defecto, su nombre).
         */
        private function exprFechaIngresoBodega($tabla, $alias = null)
        {
            try {
                $existe = $this->pdo->query("SELECT COL_LENGTH('$tabla', 'U_FIngBodega')")->fetchColumn();
            } catch (Throwable $e) {
                $existe = 1;
            }
            return ($existe !== null && $existe !== false) ? ($alias ?: $tabla) . '.U_FIngBodega' : 'CAST(NULL AS datetime)';
        }

        /**
         * Columnas de la consulta de Parámetros para MRP, compartidas por
         * parametrosMrpProducto() (un producto) y parametrosMrp() (todos). Incluye:
         *  - Parámetros estándar SAP: maestro (OITM) y stock por bodega (OITW).
         *  - En Pedido (compras, OC pendiente) y En Producción (órdenes de producción liberadas)
         *    se calculan por subconsulta a bodega 010; antes iban juntos en OITW.OnOrder.
         *  - Comprometido Ventas (OV abiertas) y Comprometido Producción (componentes que
         *    consumirán las órdenes de producción) también por subconsulta a bodega 010;
         *    antes iban juntos en OITW.IsCommited.
         *  - Campos de negocio (UDF de OITM). Los codificados (Origen/Marca Propia/E-Commerce)
         *    se resuelven a su descripción vía UFD1. El proveedor del negocio (U_NX_Proveedor)
         *    guarda un código que se resuelve a su nombre en la tabla de usuario @PROVEEDORES
         *    (alias PV). El lead time del negocio (U_LeadTime, "Negocio") es el que se usa; el
         *    estándar OITM.LeadTime NO se incluye (está vacío para todos los productos).
         * Depende de los alias de tabla T0=OITM, T1=OITW y los joins UF/US/UO/UMP/UEC/PV.
         */
        const COLUMNAS_PARAMETROS_MRP = "
                    T0.ItemCode,
                    T0.ItemName,
                    UF.Descr AS Familia,
                    US.Descr AS SubFamilia,
                    T0.MinOrdrQty,
                    T0.OrdrMulti,
                    T1.MinStock,
                    T1.MaxStock,
                    T1.MinOrder,
                    T1.OnHand,

                    -- Comprometido Ventas = pendiente de despacho de órdenes de venta abiertas, bodega 010.
                    ISNULL((
                        SELECT SUM(r.OpenQty)
                        FROM RDR1 r INNER JOIN ORDR o ON o.DocEntry = r.DocEntry
                        WHERE o.CANCELED = 'N' AND o.DocStatus = 'O' AND r.LineStatus = 'O' AND r.OpenQty > 0
                          AND r.WhsCode = '010' AND r.ItemCode = T0.ItemCode
                    ), 0) AS CompVentas,

                    -- Comprometido Producción = componentes pendientes de consumir por órdenes de producción liberadas, bodega 010.
                    ISNULL((
                        SELECT SUM(c.PlannedQty - c.IssuedQty)
                        FROM WOR1 c INNER JOIN OWOR w ON w.DocEntry = c.DocEntry
                        WHERE w.Status = 'R' AND (c.PlannedQty - c.IssuedQty) > 0
                          AND c.Warehouse = '010' AND c.ItemCode = T0.ItemCode
                    ), 0) AS CompProduccion,

                    -- En Pedido = pendiente de recepción de OC (compras) + Facturas de Reserva de
                    -- proveedor (OPCH.isIns='Y'), en bodegas 010 e IMP01 (importaciones en tránsito).
                    -- Alineado con el cálculo del MRP (abastecimientoPorProducto).
                    (ISNULL((
                        SELECT SUM(p.OpenQty)
                        FROM POR1 p INNER JOIN OPOR o ON o.DocEntry = p.DocEntry
                        WHERE o.CANCELED = 'N' AND o.DocStatus = 'O' AND p.LineStatus = 'O' AND p.OpenQty > 0
                          AND p.WhsCode IN ('010', 'IMP01') AND p.ItemCode = T0.ItemCode
                    ), 0)
                    + ISNULL((
                        SELECT SUM(pi.OpenQty)
                        FROM PCH1 pi INNER JOIN OPCH oi ON oi.DocEntry = pi.DocEntry
                        WHERE oi.isIns = 'Y' AND oi.CANCELED = 'N' AND oi.DocStatus = 'O' AND pi.OpenQty > 0
                          AND pi.WhsCode IN ('010', 'IMP01') AND pi.ItemCode = T0.ItemCode
                    ), 0)) AS EnPedido,

                    -- En Producción = pendiente de órdenes de producción LIBERADAS (Status 'R') a bodega 010.
                    ISNULL((
                        SELECT SUM(w.PlannedQty - w.CmpltQty)
                        FROM OWOR w
                        WHERE w.Status = 'R' AND (w.PlannedQty - w.CmpltQty) > 0
                          AND w.Warehouse = '010' AND w.ItemCode = T0.ItemCode
                    ), 0) AS EnProduccion,

                    T0.U_Sta_Art      AS StatusArticulo,
                    UO.Descr          AS Origen,
                    UMP.Descr         AS MarcaPropia,
                    T0.U_Art_Nuevo    AS ArticuloNuevo,
                    UEC.Descr         AS ECommerce,
                    T0.U_Campana      AS Campana,
                    T0.U_NX_Gramaje   AS Gramaje,
                    T0.U_NX_UnidCaja  AS UnidCaja,
                    T0.U_UnidEmbProv  AS UnidEmbProv,
                    T0.U_Kilos        AS Kilos,
                    T0.U_Currency     AS Moneda,
                    T0.U_NX_Proveedor AS ProveedorNegocio,
                    PV.Name           AS ProveedorNombre,
                    T0.U_LeadTime     AS LeadTimeNegocio
        ";

        /**
         * Órdenes de Venta (ODV) con líneas abiertas y su entrega relacionada (si existe).
         * Solo documentos no anulados, líneas abiertas y con cantidad pendiente de despacho.
         *
         * @return array Lista de filas (arreglos asociativos).
         */
        public function ordenesVenta()
        {
            $sql = "
                SELECT
                    ORDR.DocNum        AS OrdenVenta,
                    ORDR.DocDate       AS FechaOV,
                    ORDR.DocDueDate    AS FechaEntregaOV,
                    ORDR.CardCode      AS CodCliente,
                    ORDR.CardName      AS Cliente,

                    RDR1.LineNum       AS LineaOV,
                    RDR1.ItemCode      AS CodArticulo,
                    RDR1.Dscription    AS Articulo,
                    RDR1.WhsCode       AS Almacen,

                    RDR1.Quantity      AS CantidadOrdenada,
                    RDR1.OpenQty       AS CantidadPendienteDespacho,

                    ODLN.DocNum        AS EntregaRelacionada,
                    DLN1.Quantity      AS CantidadDespachadaRelacionada,

                    RDR1.DocEntry      AS OV_DocEntry,
                    RDR1.LineNum       AS OV_LineNum,
                    DLN1.DocEntry      AS Entrega_DocEntry,
                    DLN1.LineNum       AS Entrega_LineNum

                FROM ORDR
                INNER JOIN RDR1
                    ON ORDR.DocEntry = RDR1.DocEntry

                LEFT JOIN DLN1
                    ON DLN1.BaseType  = 17
                   AND DLN1.BaseEntry = RDR1.DocEntry
                   AND DLN1.BaseLine  = RDR1.LineNum

                LEFT JOIN ODLN
                    ON ODLN.DocEntry = DLN1.DocEntry

                WHERE
                    ORDR.CANCELED = 'N'
                    AND ORDR.DocStatus = 'O'   -- cabecera abierta: si la OV está cerrada, sus líneas no se consideran
                    AND RDR1.LineStatus = 'O'
                    AND RDR1.OpenQty > 0

                ORDER BY
                    ORDR.DocNum,
                    RDR1.LineNum
            ";

            return $this->pdo->query($sql)->fetchAll();
        }

        /**
         * Comprometido de ventas de UN producto (bodega 010): líneas de órdenes de venta
         * ABIERTAS con cantidad pendiente de despacho. Es el detalle de la columna
         * "Comprometido" del MRP (misma base: ORDR/RDR1, no anuladas, LineStatus 'O',
         * OpenQty > 0, WhsCode '010'). Solo tablas estándar -> sirve para cualquier empresa.
         *
         * @param string $itemCode Código de artículo.
         * @return array Filas ['OrdenVenta','Fecha','FechaEntrega','CodCliente','Cliente','Cantidad','Pendiente'].
         */
        public function comprometidoVentasPorProducto($itemCode)
        {
            $sql = "
                SELECT
                    ORDR.DocNum                             AS OrdenVenta,
                    CONVERT(char(10), ORDR.DocDate, 126)    AS Fecha,
                    CONVERT(char(10), ORDR.DocDueDate, 126) AS FechaEntrega,
                    LTRIM(RTRIM(ORDR.CardCode))             AS CodCliente,
                    LTRIM(RTRIM(ORDR.CardName))             AS Cliente,
                    RDR1.Quantity                           AS Cantidad,
                    RDR1.OpenQty                            AS Pendiente
                FROM ORDR
                INNER JOIN RDR1 ON ORDR.DocEntry = RDR1.DocEntry
                WHERE
                    ORDR.CANCELED       = 'N'
                    AND ORDR.DocStatus  = 'O'   -- cabecera abierta: si la OV está cerrada, sus líneas no se consideran
                    AND RDR1.LineStatus = 'O'
                    AND RDR1.OpenQty    > 0
                    AND RDR1.WhsCode    = '010'
                    AND RDR1.ItemCode   = ?
                ORDER BY ORDR.DocDueDate ASC, ORDR.DocNum
            ";

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([trim($itemCode)]);

            return $stmt->fetchAll();
        }

        /**
         * "En Pedido" de UN producto: líneas de órdenes de COMPRA abiertas con cantidad
         * pendiente de recepción. Es el detalle de la columna "En Pedido" del MRP (misma base:
         * OPOR/POR1, no anuladas, LineStatus 'O', OpenQty > 0, WhsCode IN ('010','IMP01') —
         * incluye la bodega de importaciones en tránsito). Solo tablas estándar -> cualquier empresa.
         *
         * @param string $itemCode Código de artículo.
         * @return array Filas ['OrdenCompra','Fecha','FechaEntrega','FechaIngresoBodega','Almacen','CodProveedor','Proveedor','Pais','PaisCod','Cantidad','Pendiente'].
         */
        public function enPedidoComprasPorProducto($itemCode)
        {
            // Fecha Ingreso Bodega: NULL si la SAP conectada no tiene la UDF.
            $fIngOpor = $this->exprFechaIngresoBodega('OPOR');
            $fIngOpch = $this->exprFechaIngresoBodega('OPCH');

            $sql = "
                SELECT
                    X.TipoDoc, X.OrdenCompra, X.Fecha, X.FechaEntrega, X.FechaIngresoBodega,
                    X.Almacen, X.CodProveedor, X.Proveedor, X.Pais, X.PaisCod, X.Cantidad, X.Pendiente
                FROM (

                    -- Órdenes de Compra pendientes de recepción.
                    SELECT
                        1                  AS OrdenTipo,
                        'Orden de Compra'  AS TipoDoc,
                        OPOR.DocNum                             AS OrdenCompra,
                        CONVERT(char(10), OPOR.DocDate, 126)    AS Fecha,
                        CONVERT(char(10), OPOR.DocDueDate, 126) AS FechaEntrega,
                        CONVERT(char(10), {$fIngOpor}, 126) AS FechaIngresoBodega,
                        LTRIM(RTRIM(POR1.WhsCode))              AS Almacen,
                        LTRIM(RTRIM(OPOR.CardCode))             AS CodProveedor,
                        LTRIM(RTRIM(OPOR.CardName))             AS Proveedor,
                        -- País de origen del proveedor real del documento (OCRD.Country -> OCRY).
                        LTRIM(RTRIM(ISNULL(CY1.Name, OC1.Country))) AS Pais,
                        LTRIM(RTRIM(ISNULL(OC1.Country, '')))       AS PaisCod,
                        POR1.Quantity                           AS Cantidad,
                        POR1.OpenQty                            AS Pendiente
                    FROM OPOR
                    INNER JOIN POR1 ON OPOR.DocEntry = POR1.DocEntry
                    LEFT  JOIN OCRD OC1 ON LTRIM(RTRIM(OC1.CardCode)) = LTRIM(RTRIM(OPOR.CardCode))
                    LEFT  JOIN OCRY CY1 ON CY1.Code = OC1.Country
                    WHERE
                        OPOR.CANCELED       = 'N'
                        AND OPOR.DocStatus  = 'O'
                        AND POR1.LineStatus = 'O'
                        AND POR1.OpenQty    > 0
                        AND POR1.WhsCode    IN ('010', 'IMP01')
                        AND POR1.ItemCode   = ?

                    UNION ALL

                    -- Facturas de Reserva de proveedor (OPCH.isIns='Y') pendientes de recepción.
                    SELECT
                        2                     AS OrdenTipo,
                        'Factura de Reserva'  AS TipoDoc,
                        OPCH.DocNum                             AS OrdenCompra,
                        CONVERT(char(10), OPCH.DocDate, 126)    AS Fecha,
                        CONVERT(char(10), OPCH.DocDueDate, 126) AS FechaEntrega,
                        CONVERT(char(10), {$fIngOpch}, 126) AS FechaIngresoBodega,
                        LTRIM(RTRIM(PCH1.WhsCode))              AS Almacen,
                        LTRIM(RTRIM(OPCH.CardCode))             AS CodProveedor,
                        LTRIM(RTRIM(OPCH.CardName))             AS Proveedor,
                        -- País de origen del proveedor real del documento (OCRD.Country -> OCRY).
                        LTRIM(RTRIM(ISNULL(CY2.Name, OC2.Country))) AS Pais,
                        LTRIM(RTRIM(ISNULL(OC2.Country, '')))       AS PaisCod,
                        PCH1.Quantity                           AS Cantidad,
                        PCH1.OpenQty                            AS Pendiente
                    FROM OPCH
                    INNER JOIN PCH1 ON OPCH.DocEntry = PCH1.DocEntry
                    LEFT  JOIN OCRD OC2 ON LTRIM(RTRIM(OC2.CardCode)) = LTRIM(RTRIM(OPCH.CardCode))
                    LEFT  JOIN OCRY CY2 ON CY2.Code = OC2.Country
                    WHERE
                        OPCH.isIns          = 'Y'
                        AND OPCH.CANCELED   = 'N'
                        AND OPCH.DocStatus  = 'O'
                        AND PCH1.OpenQty    > 0
                        AND PCH1.WhsCode    IN ('010', 'IMP01')
                        AND PCH1.ItemCode   = ?

                ) X
                -- Por la fecha que usa el MRP: Ingreso Bodega, o la Comprometida si falta.
                ORDER BY X.OrdenTipo, COALESCE(X.FechaIngresoBodega, X.FechaEntrega) ASC, X.OrdenCompra
            ";

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([trim($itemCode), trim($itemCode)]);

            return $stmt->fetchAll();
        }

        /**
         * "En Producción" de UN producto (bodega 010): órdenes de producción LIBERADAS
         * (OWOR, Status 'R') con cantidad pendiente de fabricar (PlannedQty - CmpltQty > 0).
         * Es el detalle de la columna "En Producción" del MRP. Solo tabla estándar OWOR ->
         * sirve para cualquier empresa.
         *
         * @param string $itemCode Código de artículo (producto terminado de la OP).
         * @return array Filas ['OrdenProduccion','Fecha','FechaEntrega','Planificada','Completada','Pendiente'].
         */
        public function enProduccionPorProducto($itemCode)
        {
            $sql = "
                SELECT
                    OWOR.DocNum                            AS OrdenProduccion,
                    CONVERT(char(10), OWOR.PostDate, 126)  AS Fecha,
                    CONVERT(char(10), OWOR.DueDate, 126)   AS FechaEntrega,
                    OWOR.PlannedQty                        AS Planificada,
                    OWOR.CmpltQty                          AS Completada,
                    (OWOR.PlannedQty - OWOR.CmpltQty)      AS Pendiente
                FROM OWOR
                WHERE
                    OWOR.Status = 'R'
                    AND (OWOR.PlannedQty - OWOR.CmpltQty) > 0
                    AND OWOR.Warehouse = '010'
                    AND OWOR.ItemCode  = ?
                ORDER BY OWOR.DueDate ASC, OWOR.DocNum
            ";

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([trim($itemCode)]);

            return $stmt->fetchAll();
        }

        /**
         * Órdenes de Compra (OC) y Facturas de Reserva de proveedor (OPCH.isIns='Y'),
         * ambas con líneas abiertas y su entrada de mercancía relacionada (si existe).
         * Solo documentos no anulados, cabecera abierta, líneas con cantidad pendiente
         * de recepción. La columna TipoDoc distingue el origen de cada línea.
         *
         * La Factura de Reserva de proveedor es una factura de compra emitida ANTES de
         * recibir la mercadería: representa stock comprado que aún viene en camino, igual
         * que una OC pendiente (por eso se lista junto a las OC).
         *
         * @return array Lista de filas (arreglos asociativos).
         */
        public function ordenesCompra()
        {
            // Fecha Ingreso Bodega: NULL si la SAP conectada no tiene la UDF.
            $fIngOpor = $this->exprFechaIngresoBodega('OPOR');
            $fIngOpch = $this->exprFechaIngresoBodega('OPCH');

            $sql = "
                SELECT
                    X.TipoDoc, X.OrdenCompra, X.FechaOC, X.FechaComprometida, X.FechaIngresoBodega,
                    X.CodProveedor, X.Proveedor, X.LineaOC, X.CodArticulo, X.Articulo,
                    X.Almacen, X.CantidadOrdenada, X.CantidadPendienteRecepcion,
                    X.EntradaMercanciaRelacionada, X.CantidadRecibidaRelacionada,
                    X.OC_DocEntry, X.OC_LineNum, X.Entrada_DocEntry, X.Entrada_LineNum
                FROM (

                    -- Órdenes de Compra (OPOR/POR1), entrada de mercancía por BaseType 22.
                    SELECT
                        1                  AS OrdenTipo,
                        'Orden de Compra'  AS TipoDoc,
                        OPOR.DocNum        AS OrdenCompra,
                        OPOR.DocDate       AS FechaOC,
                        OPOR.DocDueDate    AS FechaComprometida,
                        {$fIngOpor} AS FechaIngresoBodega,
                        OPOR.CardCode      AS CodProveedor,
                        OPOR.CardName      AS Proveedor,
                        POR1.LineNum       AS LineaOC,
                        POR1.ItemCode      AS CodArticulo,
                        POR1.Dscription    AS Articulo,
                        POR1.WhsCode       AS Almacen,
                        POR1.Quantity      AS CantidadOrdenada,
                        POR1.OpenQty       AS CantidadPendienteRecepcion,
                        OPDN.DocNum        AS EntradaMercanciaRelacionada,
                        PDN1.Quantity      AS CantidadRecibidaRelacionada,
                        POR1.DocEntry      AS OC_DocEntry,
                        POR1.LineNum       AS OC_LineNum,
                        PDN1.DocEntry      AS Entrada_DocEntry,
                        PDN1.LineNum       AS Entrada_LineNum
                    FROM OPOR
                    INNER JOIN POR1
                        ON OPOR.DocEntry = POR1.DocEntry
                    LEFT JOIN PDN1
                        ON PDN1.BaseType  = 22
                       AND PDN1.BaseEntry = POR1.DocEntry
                       AND PDN1.BaseLine  = POR1.LineNum
                    LEFT JOIN OPDN
                        ON OPDN.DocEntry = PDN1.DocEntry
                    WHERE
                        OPOR.CANCELED = 'N'
                        AND OPOR.DocStatus = 'O'
                        AND POR1.LineStatus = 'O'
                        AND POR1.OpenQty > 0

                    UNION ALL

                    -- Facturas de Reserva de proveedor (OPCH/PCH1, isIns='Y'), entrada por BaseType 18.
                    SELECT
                        2                     AS OrdenTipo,
                        'Factura de Reserva'  AS TipoDoc,
                        OPCH.DocNum        AS OrdenCompra,
                        OPCH.DocDate       AS FechaOC,
                        OPCH.DocDueDate    AS FechaComprometida,
                        {$fIngOpch} AS FechaIngresoBodega,
                        OPCH.CardCode      AS CodProveedor,
                        OPCH.CardName      AS Proveedor,
                        PCH1.LineNum       AS LineaOC,
                        PCH1.ItemCode      AS CodArticulo,
                        PCH1.Dscription    AS Articulo,
                        PCH1.WhsCode       AS Almacen,
                        PCH1.Quantity      AS CantidadOrdenada,
                        PCH1.OpenQty       AS CantidadPendienteRecepcion,
                        OPDN.DocNum        AS EntradaMercanciaRelacionada,
                        PDN1.Quantity      AS CantidadRecibidaRelacionada,
                        PCH1.DocEntry      AS OC_DocEntry,
                        PCH1.LineNum       AS OC_LineNum,
                        PDN1.DocEntry      AS Entrada_DocEntry,
                        PDN1.LineNum       AS Entrada_LineNum
                    FROM OPCH
                    INNER JOIN PCH1
                        ON OPCH.DocEntry = PCH1.DocEntry
                    LEFT JOIN PDN1
                        ON PDN1.BaseType  = 18
                       AND PDN1.BaseEntry = PCH1.DocEntry
                       AND PDN1.BaseLine  = PCH1.LineNum
                    LEFT JOIN OPDN
                        ON OPDN.DocEntry = PDN1.DocEntry
                    WHERE
                        OPCH.isIns = 'Y'
                        AND OPCH.CANCELED = 'N'
                        AND OPCH.DocStatus = 'O'
                        AND PCH1.OpenQty > 0

                ) X
                ORDER BY X.OrdenTipo, X.OrdenCompra, X.LineaOC
            ";

            return $this->pdo->query($sql)->fetchAll();
        }

        /**
         * Facturas de venta (OINV) y Notas de Crédito de cliente (ORIN) resumidas a
         * nivel de cabecera. Las notas de crédito quedan en negativo (Neto/Impuesto/Total)
         * para que un SUM entregue directamente la venta neta. Solo documentos no anulados.
         *
         * Filtro opcional por fecha del documento (DocDate). Se acepta solo formato
         * 'YYYY-MM-DD'; cualquier otro valor se ignora (equivale a sin filtro).
         *
         * @param  string $desde Fecha documento desde (inclusive), '' = sin límite inferior.
         * @param  string $hasta Fecha documento hasta (inclusive), '' = sin límite superior.
         * @return array Lista de filas (arreglos asociativos).
         */
        public function facturasNotasCredito($desde = '', $hasta = '')
        {
            // Solo se aceptan fechas 'YYYY-MM-DD'; el resto se descarta.
            $desde = preg_match('/^\d{4}-\d{2}-\d{2}$/', $desde) ? $desde : '';
            $hasta = preg_match('/^\d{4}-\d{2}-\d{2}$/', $hasta) ? $hasta : '';

            // El filtro se arma una vez y se aplica a ambos SELECT del UNION (mismos alias T0).
            $filtroFecha = '';
            $params      = [];

            if ($desde !== '') {
                $filtroFecha .= " AND T0.DocDate >= ?";
                $params[]     = $desde;
            }
            if ($hasta !== '') {
                $filtroFecha .= " AND T0.DocDate <= ?";
                $params[]     = $hasta;
            }

            $sql = "
                SELECT
                    T0.DocEntry                AS DocEntry,
                    'Factura'                  AS TipoDoc,
                    T0.DocNum                  AS NumDoc,
                    T0.DocDate                 AS FechaDocumento,
                    T0.CardCode                AS CodCliente,
                    T0.CardName                AS Cliente,
                    (T0.DocTotal - T0.VatSum)  AS Neto,
                    T0.VatSum                  AS Impuesto,
                    T0.DocTotal                AS Total,
                    CASE T0.DocStatus
                        WHEN 'O' THEN 'Abierta'
                        WHEN 'C' THEN 'Cerrada'
                        ELSE T0.DocStatus
                    END                        AS Estado
                FROM OINV T0
                WHERE T0.CANCELED = 'N' $filtroFecha

                UNION ALL

                SELECT
                    T0.DocEntry,
                    'Nota de Crédito',
                    T0.DocNum,
                    T0.DocDate,
                    T0.CardCode,
                    T0.CardName,
                    -(T0.DocTotal - T0.VatSum),
                    -T0.VatSum,
                    -T0.DocTotal,
                    CASE T0.DocStatus
                        WHEN 'O' THEN 'Abierta'
                        WHEN 'C' THEN 'Cerrada'
                        ELSE T0.DocStatus
                    END
                FROM ORIN T0
                WHERE T0.CANCELED = 'N' $filtroFecha

                ORDER BY FechaDocumento, TipoDoc, NumDoc
            ";

            // El UNION repite el filtro, así que los parámetros van dos veces (uno por SELECT).
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute(array_merge($params, $params));

            return $stmt->fetchAll();
        }

        /**
         * Líneas de una factura de venta (INV1) o nota de crédito de cliente (RIN1),
         * identificadas por su DocEntry. El tipo determina la tabla mediante whitelist.
         *
         * @param  string $tipo     'Nota de Crédito' usa RIN1; cualquier otro valor usa INV1.
         * @param  int    $docEntry DocEntry (clave interna) del documento de cabecera.
         * @return array Lista de filas (arreglos asociativos).
         */
        public function lineasDocumento($tipo, $docEntry)
        {
            // La tabla se elige por whitelist (no se interpola texto libre del cliente).
            $tabla    = ($tipo === 'Nota de Crédito') ? 'RIN1' : 'INV1';
            $docEntry = (int) $docEntry;

            $sql = "
                SELECT
                    T1.LineNum      AS Linea,
                    T1.ItemCode     AS CodArticulo,
                    T1.Dscription   AS Articulo,
                    T1.unitMsr      AS Unidad,
                    T1.WhsCode      AS Bodega,
                    T1.Quantity     AS Cantidad,
                    T1.PriceBefDi   AS PrecioSinDesc,
                    T1.Price        AS PrecioUnitario,
                    T1.DiscPrcnt    AS PctDescuento,
                    T1.LineTotal    AS TotalNeto,
                    T1.VatPrcnt     AS PctIVA,
                    T1.VatSum       AS IvaMonto,
                    T1.GTotal       AS TotalBruto
                FROM $tabla T1
                WHERE T1.DocEntry = ?
                ORDER BY T1.LineNum
            ";

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([$docEntry]);

            return $stmt->fetchAll();
        }

        /**
         * Consulta v2: TODAS las líneas de facturas (INV1) y notas de crédito (RIN1)
         * en un solo listado plano, con datos del documento para identificar cada línea.
         * Mismo filtro opcional por fecha del documento (DocDate) que la consulta de cabeceras.
         * Los montos van tal cual (positivos); las sumas del pie son aditivas, no neteadas.
         *
         * @param  string $desde Fecha documento desde (inclusive), '' = sin límite.
         * @param  string $hasta Fecha documento hasta (inclusive), '' = sin límite.
         * @return array Lista de filas (arreglos asociativos).
         */
        public function lineasFacturasNotasCredito($desde = '', $hasta = '')
        {
            $desde = preg_match('/^\d{4}-\d{2}-\d{2}$/', $desde) ? $desde : '';
            $hasta = preg_match('/^\d{4}-\d{2}-\d{2}$/', $hasta) ? $hasta : '';

            $filtroFecha = '';
            $params      = [];

            if ($desde !== '') {
                $filtroFecha .= " AND T0.DocDate >= ?";
                $params[]     = $desde;
            }
            if ($hasta !== '') {
                $filtroFecha .= " AND T0.DocDate <= ?";
                $params[]     = $hasta;
            }

            $sql = "
                SELECT
                    T0.DocEntry     AS DocEntry,
                    'Factura'       AS TipoDoc,
                    T0.DocNum       AS NumDoc,
                    T0.DocDate      AS FechaDocumento,
                    T0.CardName     AS Cliente,
                    T1.LineNum      AS Linea,
                    T1.ItemCode     AS CodArticulo,
                    T1.Dscription   AS Articulo,
                    UF.Descr        AS Familia,
                    US.Descr        AS SubFamilia,
                    T1.unitMsr      AS Unidad,
                    T1.Quantity     AS Cantidad,
                    T1.PriceBefDi   AS PrecioSinDesc,
                    T1.DiscPrcnt    AS PctDescuento,
                    T1.Price        AS PrecioUnitario,
                    T1.LineTotal    AS TotalNeto,
                    T1.VatPrcnt     AS PctIVA,
                    T1.VatSum       AS IvaMonto,
                    T1.GTotal       AS TotalBruto
                FROM OINV T0
                INNER JOIN INV1 T1 ON T0.DocEntry = T1.DocEntry
                LEFT JOIN OITM IT ON IT.ItemCode = T1.ItemCode
                LEFT JOIN UFD1 UF ON UF.TableID = 'OITM' AND UF.FieldID = (SELECT FieldID FROM CUFD WHERE TableID = 'OITM' AND AliasID = 'Familia') AND UF.FldValue = IT.U_Familia
                LEFT JOIN UFD1 US ON US.TableID = 'OITM' AND US.FieldID = (SELECT FieldID FROM CUFD WHERE TableID = 'OITM' AND AliasID = 'SubFamilia') AND US.FldValue = IT.U_SubFamilia
                WHERE T0.CANCELED = 'N' $filtroFecha

                UNION ALL

                SELECT
                    T0.DocEntry,
                    'Nota de Crédito',
                    T0.DocNum,
                    T0.DocDate,
                    T0.CardName,
                    T1.LineNum,
                    T1.ItemCode,
                    T1.Dscription,
                    UF.Descr,
                    US.Descr,
                    T1.unitMsr,
                    -T1.Quantity,
                    T1.PriceBefDi,
                    T1.DiscPrcnt,
                    T1.Price,
                    -T1.LineTotal,
                    T1.VatPrcnt,
                    -T1.VatSum,
                    -T1.GTotal
                FROM ORIN T0
                INNER JOIN RIN1 T1 ON T0.DocEntry = T1.DocEntry
                LEFT JOIN OITM IT ON IT.ItemCode = T1.ItemCode
                LEFT JOIN UFD1 UF ON UF.TableID = 'OITM' AND UF.FieldID = (SELECT FieldID FROM CUFD WHERE TableID = 'OITM' AND AliasID = 'Familia') AND UF.FldValue = IT.U_Familia
                LEFT JOIN UFD1 US ON US.TableID = 'OITM' AND US.FieldID = (SELECT FieldID FROM CUFD WHERE TableID = 'OITM' AND AliasID = 'SubFamilia') AND US.FldValue = IT.U_SubFamilia
                WHERE T0.CANCELED = 'N' $filtroFecha

                ORDER BY FechaDocumento, TipoDoc, NumDoc, Linea
            ";

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute(array_merge($params, $params));

            return $stmt->fetchAll();
        }

        /**
         * Consulta v3: líneas de facturas (INV1) + NC (RIN1) AGRUPADAS por fecha del documento
         * y código de artículo. Suma cantidad, precio s/desc, neto, IVA y bruto de cada grupo.
         * Familia/Sub-Familia viajan en el resultado (para los filtros) aunque no se muestren
         * como columnas. Mismo filtro por fecha del documento que la v2.
         *
         * @param  string $desde Fecha documento desde (inclusive), '' = sin límite.
         * @param  string $hasta Fecha documento hasta (inclusive), '' = sin límite.
         * @return array Lista de filas (arreglos asociativos).
         */
        public function facturasNotasCreditoPorArticulo($desde = '', $hasta = '')
        {
            $desde = preg_match('/^\d{4}-\d{2}-\d{2}$/', $desde) ? $desde : '';
            $hasta = preg_match('/^\d{4}-\d{2}-\d{2}$/', $hasta) ? $hasta : '';

            $filtroFecha = '';
            $params      = [];

            if ($desde !== '') {
                $filtroFecha .= " AND T0.DocDate >= ?";
                $params[]     = $desde;
            }
            if ($hasta !== '') {
                $filtroFecha .= " AND T0.DocDate <= ?";
                $params[]     = $hasta;
            }

            // Se aplana INV1 + RIN1 (subconsulta) y luego se agrupa por fecha + artículo.
            $sql = "
                SELECT
                    X.FechaDocumento,
                    X.CodArticulo,
                    X.Articulo,
                    X.Familia,
                    X.SubFamilia,
                    SUM(X.Cantidad)      AS Cantidad,
                    SUM(X.PrecioSinDesc) AS PrecioSinDesc,
                    SUM(X.TotalNeto)     AS TotalNeto,
                    SUM(X.IvaMonto)      AS IvaMonto,
                    SUM(X.TotalBruto)    AS TotalBruto
                FROM (
                    SELECT
                        CONVERT(char(7), T0.DocDate, 126) AS FechaDocumento,
                        T1.ItemCode   AS CodArticulo,
                        IT.ItemName   AS Articulo,
                        UF.Descr      AS Familia,
                        US.Descr      AS SubFamilia,
                        T1.Quantity   AS Cantidad,
                        T1.PriceBefDi AS PrecioSinDesc,
                        T1.LineTotal  AS TotalNeto,
                        T1.VatSum     AS IvaMonto,
                        T1.GTotal     AS TotalBruto
                    FROM OINV T0
                    INNER JOIN INV1 T1 ON T0.DocEntry = T1.DocEntry
                    LEFT JOIN OITM IT ON IT.ItemCode = T1.ItemCode
                    LEFT JOIN UFD1 UF ON UF.TableID = 'OITM' AND UF.FieldID = (SELECT FieldID FROM CUFD WHERE TableID = 'OITM' AND AliasID = 'Familia') AND UF.FldValue = IT.U_Familia
                    LEFT JOIN UFD1 US ON US.TableID = 'OITM' AND US.FieldID = (SELECT FieldID FROM CUFD WHERE TableID = 'OITM' AND AliasID = 'SubFamilia') AND US.FldValue = IT.U_SubFamilia
                    WHERE T0.CANCELED = 'N'
                      AND UF.Descr IS NOT NULL
                      AND US.Descr IS NOT NULL $filtroFecha

                    UNION ALL

                    SELECT
                        CONVERT(char(7), T0.DocDate, 126),
                        T1.ItemCode,
                        IT.ItemName,
                        UF.Descr,
                        US.Descr,
                        -T1.Quantity,
                        T1.PriceBefDi,
                        -T1.LineTotal,
                        -T1.VatSum,
                        -T1.GTotal
                    FROM ORIN T0
                    INNER JOIN RIN1 T1 ON T0.DocEntry = T1.DocEntry
                    LEFT JOIN OITM IT ON IT.ItemCode = T1.ItemCode
                    LEFT JOIN UFD1 UF ON UF.TableID = 'OITM' AND UF.FieldID = (SELECT FieldID FROM CUFD WHERE TableID = 'OITM' AND AliasID = 'Familia') AND UF.FldValue = IT.U_Familia
                    LEFT JOIN UFD1 US ON US.TableID = 'OITM' AND US.FieldID = (SELECT FieldID FROM CUFD WHERE TableID = 'OITM' AND AliasID = 'SubFamilia') AND US.FldValue = IT.U_SubFamilia
                    WHERE T0.CANCELED = 'N'
                      AND UF.Descr IS NOT NULL
                      AND US.Descr IS NOT NULL $filtroFecha
                ) X
                GROUP BY X.FechaDocumento, X.CodArticulo, X.Articulo, X.Familia, X.SubFamilia
                ORDER BY X.FechaDocumento, X.CodArticulo
            ";

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute(array_merge($params, $params));

            return $stmt->fetchAll();
        }

        /**
         * Demanda (Cantidad) DIARIA por artículo: facturas (INV1) menos NC (RIN1), agrupada por
         * DÍA del documento y código de artículo, con familia/sub-familia. Igual que
         * facturasNotasCreditoPorArticulo pero al grano DÍA ('yyyy-MM-dd') y solo Cantidad
         * (la usa el forecast semanal para bucketizar a semana ISO en PHP).
         *
         * @param  string $desde Fecha documento desde (inclusive), '' = sin límite.
         * @param  string $hasta Fecha documento hasta (inclusive), '' = sin límite.
         * @return array Filas: ['Fecha' => 'yyyy-MM-dd', 'CodArticulo', 'Articulo', 'Familia', 'SubFamilia',
         *                       'Cantidad', 'Neto' ($ neto de la línea, facturas - NC)].
         */
        public function demandaDiariaPorArticulo($desde = '', $hasta = '')
        {
            $desde = preg_match('/^\d{4}-\d{2}-\d{2}$/', $desde) ? $desde : '';
            $hasta = preg_match('/^\d{4}-\d{2}-\d{2}$/', $hasta) ? $hasta : '';

            $filtroFecha = '';
            $params      = [];

            if ($desde !== '') {
                $filtroFecha .= " AND T0.DocDate >= ?";
                $params[]     = $desde;
            }
            if ($hasta !== '') {
                $filtroFecha .= " AND T0.DocDate <= ?";
                $params[]     = $hasta;
            }

            $sql = "
                SELECT
                    X.Fecha,
                    X.CodArticulo,
                    X.Articulo,
                    X.Familia,
                    X.SubFamilia,
                    SUM(X.Cantidad) AS Cantidad,
                    SUM(X.Neto)     AS Neto
                FROM (
                    SELECT
                        CONVERT(char(10), T0.DocDate, 126) AS Fecha,
                        T1.ItemCode AS CodArticulo,
                        IT.ItemName AS Articulo,
                        UF.Descr    AS Familia,
                        US.Descr    AS SubFamilia,
                        T1.Quantity AS Cantidad,
                        T1.LineTotal AS Neto
                    FROM OINV T0
                    INNER JOIN INV1 T1 ON T0.DocEntry = T1.DocEntry
                    LEFT JOIN OITM IT ON IT.ItemCode = T1.ItemCode
                    LEFT JOIN UFD1 UF ON UF.TableID = 'OITM' AND UF.FieldID = (SELECT FieldID FROM CUFD WHERE TableID = 'OITM' AND AliasID = 'Familia') AND UF.FldValue = IT.U_Familia
                    LEFT JOIN UFD1 US ON US.TableID = 'OITM' AND US.FieldID = (SELECT FieldID FROM CUFD WHERE TableID = 'OITM' AND AliasID = 'SubFamilia') AND US.FldValue = IT.U_SubFamilia
                    WHERE T0.CANCELED = 'N'
                      AND UF.Descr IS NOT NULL
                      AND US.Descr IS NOT NULL $filtroFecha

                    UNION ALL

                    SELECT
                        CONVERT(char(10), T0.DocDate, 126),
                        T1.ItemCode,
                        IT.ItemName,
                        UF.Descr,
                        US.Descr,
                        -T1.Quantity,
                        -T1.LineTotal
                    FROM ORIN T0
                    INNER JOIN RIN1 T1 ON T0.DocEntry = T1.DocEntry
                    LEFT JOIN OITM IT ON IT.ItemCode = T1.ItemCode
                    LEFT JOIN UFD1 UF ON UF.TableID = 'OITM' AND UF.FieldID = (SELECT FieldID FROM CUFD WHERE TableID = 'OITM' AND AliasID = 'Familia') AND UF.FldValue = IT.U_Familia
                    LEFT JOIN UFD1 US ON US.TableID = 'OITM' AND US.FieldID = (SELECT FieldID FROM CUFD WHERE TableID = 'OITM' AND AliasID = 'SubFamilia') AND US.FldValue = IT.U_SubFamilia
                    WHERE T0.CANCELED = 'N'
                      AND UF.Descr IS NOT NULL
                      AND US.Descr IS NOT NULL $filtroFecha
                ) X
                GROUP BY X.Fecha, X.CodArticulo, X.Articulo, X.Familia, X.SubFamilia
                ORDER BY X.Fecha, X.CodArticulo
            ";

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute(array_merge($params, $params));

            return $stmt->fetchAll();
        }

        /**
         * Detalle de la v3: facturas (INV1) y NC (RIN1) donde aparece un artículo dentro de
         * un año-mes ('yyyy-MM'). Devuelve una fila por línea de ese artículo en cada documento.
         *
         * @param  string $anioMes  Año-mes en formato 'yyyy-MM'.
         * @param  string $itemCode Código de artículo (ItemCode).
         * @return array Lista de filas (arreglos asociativos).
         */
        public function documentosPorArticuloMes($anioMes, $itemCode)
        {
            // El año-mes debe venir como 'yyyy-MM'; si no, no se consulta nada.
            if (!preg_match('/^\d{4}-\d{2}$/', $anioMes)) {
                return [];
            }

            $sql = "
                SELECT
                    T0.DocEntry   AS DocEntry,
                    'Factura'     AS TipoDoc,
                    T0.DocNum     AS NumDoc,
                    T0.DocDate    AS FechaDocumento,
                    T0.CardName   AS Cliente,
                    T1.LineNum    AS Linea,
                    T1.Quantity   AS Cantidad,
                    T1.LineTotal  AS TotalNeto,
                    T1.VatSum     AS IvaMonto,
                    T1.GTotal     AS TotalBruto
                FROM OINV T0
                INNER JOIN INV1 T1 ON T0.DocEntry = T1.DocEntry
                WHERE T0.CANCELED = 'N'
                  AND T1.ItemCode = ?
                  AND CONVERT(char(7), T0.DocDate, 126) = ?

                UNION ALL

                SELECT
                    T0.DocEntry,
                    'Nota de Crédito',
                    T0.DocNum,
                    T0.DocDate,
                    T0.CardName,
                    T1.LineNum,
                    -T1.Quantity,
                    -T1.LineTotal,
                    -T1.VatSum,
                    -T1.GTotal
                FROM ORIN T0
                INNER JOIN RIN1 T1 ON T0.DocEntry = T1.DocEntry
                WHERE T0.CANCELED = 'N'
                  AND T1.ItemCode = ?
                  AND CONVERT(char(7), T0.DocDate, 126) = ?

                ORDER BY FechaDocumento, TipoDoc, NumDoc
            ";

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([$itemCode, $anioMes, $itemCode, $anioMes]);

            return $stmt->fetchAll();
        }

        /**
         * Consulta v4: líneas de facturas (INV1) + NC (RIN1) AGRUPADAS por año-mes y FAMILIA.
         * Suma cantidad, neto, IVA y bruto por familia. Solo líneas de artículos con familia y
         * sub-familia identificadas (mismas exclusiones que la v3). Las NC quedan neteadas.
         *
         * @param  string $desde Fecha documento desde (inclusive), '' = sin límite.
         * @param  string $hasta Fecha documento hasta (inclusive), '' = sin límite.
         * @return array Lista de filas (arreglos asociativos).
         */
        public function facturasNotasCreditoPorFamilia($desde = '', $hasta = '')
        {
            $desde = preg_match('/^\d{4}-\d{2}-\d{2}$/', $desde) ? $desde : '';
            $hasta = preg_match('/^\d{4}-\d{2}-\d{2}$/', $hasta) ? $hasta : '';

            $filtroFecha = '';
            $params      = [];

            if ($desde !== '') {
                $filtroFecha .= " AND T0.DocDate >= ?";
                $params[]     = $desde;
            }
            if ($hasta !== '') {
                $filtroFecha .= " AND T0.DocDate <= ?";
                $params[]     = $hasta;
            }

            $sql = "
                SELECT
                    X.FechaDocumento,
                    X.Familia,
                    SUM(X.Cantidad)   AS Cantidad,
                    SUM(X.TotalNeto)  AS TotalNeto,
                    SUM(X.IvaMonto)   AS IvaMonto,
                    SUM(X.TotalBruto) AS TotalBruto
                FROM (
                    SELECT
                        CONVERT(char(7), T0.DocDate, 126) AS FechaDocumento,
                        UF.Descr     AS Familia,
                        T1.Quantity  AS Cantidad,
                        T1.LineTotal AS TotalNeto,
                        T1.VatSum    AS IvaMonto,
                        T1.GTotal    AS TotalBruto
                    FROM OINV T0
                    INNER JOIN INV1 T1 ON T0.DocEntry = T1.DocEntry
                    LEFT JOIN OITM IT ON IT.ItemCode = T1.ItemCode
                    LEFT JOIN UFD1 UF ON UF.TableID = 'OITM' AND UF.FieldID = (SELECT FieldID FROM CUFD WHERE TableID = 'OITM' AND AliasID = 'Familia') AND UF.FldValue = IT.U_Familia
                    LEFT JOIN UFD1 US ON US.TableID = 'OITM' AND US.FieldID = (SELECT FieldID FROM CUFD WHERE TableID = 'OITM' AND AliasID = 'SubFamilia') AND US.FldValue = IT.U_SubFamilia
                    WHERE T0.CANCELED = 'N'
                      AND UF.Descr IS NOT NULL
                      AND US.Descr IS NOT NULL $filtroFecha

                    UNION ALL

                    SELECT
                        CONVERT(char(7), T0.DocDate, 126),
                        UF.Descr,
                        -T1.Quantity,
                        -T1.LineTotal,
                        -T1.VatSum,
                        -T1.GTotal
                    FROM ORIN T0
                    INNER JOIN RIN1 T1 ON T0.DocEntry = T1.DocEntry
                    LEFT JOIN OITM IT ON IT.ItemCode = T1.ItemCode
                    LEFT JOIN UFD1 UF ON UF.TableID = 'OITM' AND UF.FieldID = (SELECT FieldID FROM CUFD WHERE TableID = 'OITM' AND AliasID = 'Familia') AND UF.FldValue = IT.U_Familia
                    LEFT JOIN UFD1 US ON US.TableID = 'OITM' AND US.FieldID = (SELECT FieldID FROM CUFD WHERE TableID = 'OITM' AND AliasID = 'SubFamilia') AND US.FldValue = IT.U_SubFamilia
                    WHERE T0.CANCELED = 'N'
                      AND UF.Descr IS NOT NULL
                      AND US.Descr IS NOT NULL $filtroFecha
                ) X
                GROUP BY X.FechaDocumento, X.Familia
                ORDER BY X.FechaDocumento, X.Familia
            ";

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute(array_merge($params, $params));

            return $stmt->fetchAll();
        }

        /**
         * Demanda mensual (cantidad) de un artículo a lo largo de TODA su historia,
         * SIN filtro de fecha. Facturas (INV1) en positivo y NC (RIN1) en negativo (netas).
         * Una fila por año-mes ('yyyy-MM'), en orden ascendente. Pensada para graficar.
         *
         * @param  string $itemCode Código de artículo (ItemCode).
         * @return array Filas: ['FechaDocumento' => 'yyyy-MM', 'Demanda' => float, 'Neto' => float].
         */
        public function demandaMensualProducto($itemCode)
        {
            $sql = "
                SELECT
                    X.FechaDocumento,
                    SUM(X.Cantidad)  AS Demanda,
                    SUM(X.TotalNeto) AS Neto
                FROM (
                    SELECT
                        CONVERT(char(7), T0.DocDate, 126) AS FechaDocumento,
                        T1.Quantity  AS Cantidad,
                        T1.LineTotal AS TotalNeto
                    FROM OINV T0
                    INNER JOIN INV1 T1 ON T0.DocEntry = T1.DocEntry
                    WHERE T0.CANCELED = 'N' AND T1.ItemCode = ?

                    UNION ALL

                    SELECT
                        CONVERT(char(7), T0.DocDate, 126),
                        -T1.Quantity,
                        -T1.LineTotal
                    FROM ORIN T0
                    INNER JOIN RIN1 T1 ON T0.DocEntry = T1.DocEntry
                    WHERE T0.CANCELED = 'N' AND T1.ItemCode = ?
                ) X
                GROUP BY X.FechaDocumento
                ORDER BY X.FechaDocumento
            ";

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([$itemCode, $itemCode]);

            return $stmt->fetchAll();
        }

        /**
         * Demanda (Cantidad) y neto DIARIOS de un artículo: facturas menos NC, por DÍA del
         * documento ('yyyy-MM-dd'). Igual que demandaMensualProducto pero al grano día, para
         * que el gráfico agregue a SEMANA ISO en PHP.
         *
         * @return array Filas: ['Fecha' => 'yyyy-MM-dd', 'Demanda' => ..., 'Neto' => ...].
         */
        public function demandaDiariaProducto($itemCode)
        {
            $sql = "
                SELECT
                    X.Fecha,
                    SUM(X.Cantidad)  AS Demanda,
                    SUM(X.TotalNeto) AS Neto
                FROM (
                    SELECT
                        CONVERT(char(10), T0.DocDate, 126) AS Fecha,
                        T1.Quantity  AS Cantidad,
                        T1.LineTotal AS TotalNeto
                    FROM OINV T0
                    INNER JOIN INV1 T1 ON T0.DocEntry = T1.DocEntry
                    WHERE T0.CANCELED = 'N' AND T1.ItemCode = ?

                    UNION ALL

                    SELECT
                        CONVERT(char(10), T0.DocDate, 126),
                        -T1.Quantity,
                        -T1.LineTotal
                    FROM ORIN T0
                    INNER JOIN RIN1 T1 ON T0.DocEntry = T1.DocEntry
                    WHERE T0.CANCELED = 'N' AND T1.ItemCode = ?
                ) X
                GROUP BY X.Fecha
                ORDER BY X.Fecha
            ";

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([$itemCode, $itemCode]);

            return $stmt->fetchAll();
        }

        /**
         * Ventas de un artículo POR CLIENTE y DÍA: facturas menos NC, agrupadas por día del
         * documento y cliente. Sirve para el desglose por cliente del tooltip de "Venta Neta"
         * del gráfico (el controlador agrega a semana ISO).
         *
         * @return array Filas: ['Fecha'=>'yyyy-MM-dd', 'CodCliente'=>..., 'Cliente'=>..., 'Neto'=>..., 'Cantidad'=>...].
         */
        public function ventasClienteDiariaProducto($itemCode)
        {
            $sql = "
                SELECT
                    X.Fecha,
                    X.CodCliente,
                    X.Cliente,
                    SUM(X.TotalNeto) AS Neto,
                    SUM(X.Cantidad)  AS Cantidad
                FROM (
                    SELECT
                        CONVERT(char(10), T0.DocDate, 126) AS Fecha,
                        LTRIM(RTRIM(T0.CardCode)) AS CodCliente,
                        LTRIM(RTRIM(T0.CardName)) AS Cliente,
                        T1.Quantity  AS Cantidad,
                        T1.LineTotal AS TotalNeto
                    FROM OINV T0
                    INNER JOIN INV1 T1 ON T0.DocEntry = T1.DocEntry
                    WHERE T0.CANCELED = 'N' AND T1.ItemCode = ?

                    UNION ALL

                    SELECT
                        CONVERT(char(10), T0.DocDate, 126),
                        LTRIM(RTRIM(T0.CardCode)),
                        LTRIM(RTRIM(T0.CardName)),
                        -T1.Quantity,
                        -T1.LineTotal
                    FROM ORIN T0
                    INNER JOIN RIN1 T1 ON T0.DocEntry = T1.DocEntry
                    WHERE T0.CANCELED = 'N' AND T1.ItemCode = ?
                ) X
                GROUP BY X.Fecha, X.CodCliente, X.Cliente
                ORDER BY X.Fecha
            ";

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([$itemCode, $itemCode]);

            return $stmt->fetchAll();
        }

        /**
         * Parámetros para MRP de un producto en la bodega 010: maestro de ítem (OITM),
         * stock por bodega (OITW), nombre de bodega (OWHS) y proveedor predeterminado (OCRD).
         * Devuelve una fila por bodega (con WhsCode fijo en '010', típicamente una).
         *
         * @return array
         */
        public function parametrosMrpProducto($itemCode)
        {
            $sql = "
                SELECT
                    " . $this->columnasMrpSeguras() . "
                FROM OITM T0
                INNER JOIN OITW T1 ON T0.ItemCode = T1.ItemCode
                LEFT  JOIN UFD1 UF  ON UF.TableID  = 'OITM' AND UF.FieldID  = (SELECT FieldID FROM CUFD WHERE TableID = 'OITM' AND AliasID = 'Familia')  AND UF.FldValue  = T0.U_Familia
                LEFT  JOIN UFD1 US  ON US.TableID  = 'OITM' AND US.FieldID  = (SELECT FieldID FROM CUFD WHERE TableID = 'OITM' AND AliasID = 'SubFamilia')  AND US.FldValue  = T0.U_SubFamilia
                LEFT  JOIN UFD1 UO  ON UO.TableID  = 'OITM' AND UO.FieldID  = (SELECT FieldID FROM CUFD WHERE TableID = 'OITM' AND AliasID = 'Origin')  AND UO.FldValue  = T0.U_Origin
                LEFT  JOIN UFD1 UMP ON UMP.TableID = 'OITM' AND UMP.FieldID = (SELECT FieldID FROM CUFD WHERE TableID = 'OITM' AND AliasID = 'MPropia') AND UMP.FldValue = T0.U_MPropia
                LEFT  JOIN UFD1 UEC ON UEC.TableID = 'OITM' AND UEC.FieldID = (SELECT FieldID FROM CUFD WHERE TableID = 'OITM' AND AliasID = 'ECommerce') AND UEC.FldValue = T0.U_ECommerce
                LEFT  JOIN [@PROVEEDORES] PV ON LTRIM(RTRIM(PV.Code)) = LTRIM(RTRIM(T0.U_NX_Proveedor))
                WHERE T1.WhsCode = '010' AND T0.ItemCode = ?
                ORDER BY T0.ItemCode, T1.WhsCode
            ";

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([$itemCode]);

            return $stmt->fetchAll();
        }

        /**
         * Parámetros para MRP de TODOS los productos en la bodega 010 (misma consulta que
         * parametrosMrpProducto, sin el filtro por producto). Para el listado del mantenedor.
         *
         * @return array
         */
        public function parametrosMrp()
        {
            $sql = "
                SELECT
                    " . $this->columnasMrpSeguras() . "
                FROM OITM T0
                INNER JOIN OITW T1 ON T0.ItemCode = T1.ItemCode
                LEFT  JOIN UFD1 UF  ON UF.TableID  = 'OITM' AND UF.FieldID  = (SELECT FieldID FROM CUFD WHERE TableID = 'OITM' AND AliasID = 'Familia')  AND UF.FldValue  = T0.U_Familia
                LEFT  JOIN UFD1 US  ON US.TableID  = 'OITM' AND US.FieldID  = (SELECT FieldID FROM CUFD WHERE TableID = 'OITM' AND AliasID = 'SubFamilia')  AND US.FldValue  = T0.U_SubFamilia
                LEFT  JOIN UFD1 UO  ON UO.TableID  = 'OITM' AND UO.FieldID  = (SELECT FieldID FROM CUFD WHERE TableID = 'OITM' AND AliasID = 'Origin')  AND UO.FldValue  = T0.U_Origin
                LEFT  JOIN UFD1 UMP ON UMP.TableID = 'OITM' AND UMP.FieldID = (SELECT FieldID FROM CUFD WHERE TableID = 'OITM' AND AliasID = 'MPropia') AND UMP.FldValue = T0.U_MPropia
                LEFT  JOIN UFD1 UEC ON UEC.TableID = 'OITM' AND UEC.FieldID = (SELECT FieldID FROM CUFD WHERE TableID = 'OITM' AND AliasID = 'ECommerce') AND UEC.FldValue = T0.U_ECommerce
                LEFT  JOIN [@PROVEEDORES] PV ON LTRIM(RTRIM(PV.Code)) = LTRIM(RTRIM(T0.U_NX_Proveedor))
                WHERE T1.WhsCode = '010'
                ORDER BY T0.ItemCode, T1.WhsCode
            ";

            return $this->pdo->query($sql)->fetchAll();
        }

        /**
         * Estado de actividad de los artículos (maestro OITM). Dos nociones de estado:
         *   U_Sta_Art = 'Activo' | 'Descontinuado' -> estado de NEGOCIO (UDF). Criterio del forecast.
         *   validFor = 'Y'/'N', frozenFor = 'Y'/'N' -> flags estándar SAP (referencia).
         * El forecast usa U_Sta_Art: los 'Descontinuado' se excluyen del cálculo. Los flags
         * estándar están desactualizados (muchos descontinuados siguen con validFor='Y').
         *
         * @return array Filas: ['ItemCode'=>..., 'U_Sta_Art'=>..., 'validFor'=>..., 'frozenFor'=>...].
         */
        public function estadoActividadProductos()
        {
            return $this->pdo->query("SELECT ItemCode, U_Sta_Art, validFor, frozenFor FROM OITM")->fetchAll();
        }

        /**
         * Productos ACTIVOS del negocio (OITM.U_Sta_Art = 'Activo') con Familia y Sub-Familia de
         * negocio (UDF U_Familia / U_SubFamilia con descripción en UFD1), tengan o no ventas. Los
         * usa el forecast para que todo producto activo entre a la explosión, aunque nunca haya
         * vendido (sin historia recibe participación 0 en su grupo).
         *
         * @return array Filas: ['ItemCode', 'ItemName', 'Familia', 'SubFamilia'].
         */
        public function productosActivosConFamilia()
        {
            $sql = "
                SELECT IT.ItemCode, IT.ItemName, UF.Descr AS Familia, US.Descr AS SubFamilia
                FROM OITM IT
                INNER JOIN UFD1 UF ON UF.TableID = 'OITM' AND UF.FieldID = (SELECT FieldID FROM CUFD WHERE TableID = 'OITM' AND AliasID = 'Familia') AND UF.FldValue = IT.U_Familia
                INNER JOIN UFD1 US ON US.TableID = 'OITM' AND US.FieldID = (SELECT FieldID FROM CUFD WHERE TableID = 'OITM' AND AliasID = 'SubFamilia') AND US.FldValue = IT.U_SubFamilia
                WHERE IT.U_Sta_Art = 'Activo'
            ";
            return $this->pdo->query($sql)->fetchAll();
        }

        /**
         * Abastecimiento por producto para el MRP (bodega 010), en versión reducida:
         *   - Comprometido = salidas reservadas: OV abiertas + consumo de producción liberada (bodega 010).
         *   - EnPedido     = entradas por compra (OC pendiente): bodegas 010 + IMP01 (Importaciones),
         *                    porque las compras de importados se reciben en IMP01 antes de pasar a 010.
         *   - EnProduccion = entradas por producción (órdenes liberadas hacia 010).
         * Solo artículos con ficha en la bodega 010. Incluye también LeadTime (U_LeadTime, en semanas).
         *
         * @return array Filas: ['ItemCode'=>..., 'LeadTime'=>..., 'Comprometido'=>..., 'EnPedido'=>..., 'EnProduccion'=>..., 'StockMin'=>..., 'StockMax'=>...].
         */
        public function abastecimientoPorProducto()
        {
            $sql = "
                SELECT
                    T0.ItemCode,
                    T0.U_LeadTime AS LeadTime,
                    -- Proveedor del negocio (UDF U_NX_Proveedor) resuelto a nombre en @PROVEEDORES.
                    LTRIM(RTRIM(PV.Name)) AS Proveedor,
                    ISNULL((
                        SELECT SUM(r.OpenQty)
                        FROM RDR1 r INNER JOIN ORDR o ON o.DocEntry = r.DocEntry
                        WHERE o.CANCELED = 'N' AND o.DocStatus = 'O' AND r.LineStatus = 'O' AND r.OpenQty > 0
                          AND r.WhsCode = '010' AND r.ItemCode = T0.ItemCode
                    ), 0)
                    + ISNULL((
                        SELECT SUM(c.PlannedQty - c.IssuedQty)
                        FROM WOR1 c INNER JOIN OWOR w ON w.DocEntry = c.DocEntry
                        WHERE w.Status = 'R' AND (c.PlannedQty - c.IssuedQty) > 0
                          AND c.Warehouse = '010' AND c.ItemCode = T0.ItemCode
                    ), 0) AS Comprometido,
                    (ISNULL((
                        SELECT SUM(p.OpenQty)
                        FROM POR1 p INNER JOIN OPOR op ON op.DocEntry = p.DocEntry
                        WHERE op.CANCELED = 'N' AND op.DocStatus = 'O' AND p.LineStatus = 'O' AND p.OpenQty > 0
                          AND p.WhsCode IN ('010', 'IMP01') AND p.ItemCode = T0.ItemCode
                    ), 0)
                    -- + Facturas de Reserva de proveedor (OPCH.isIns='Y'): compra facturada pendiente de recibir.
                    + ISNULL((
                        SELECT SUM(pi.OpenQty)
                        FROM PCH1 pi INNER JOIN OPCH oi ON oi.DocEntry = pi.DocEntry
                        WHERE oi.isIns = 'Y' AND oi.CANCELED = 'N' AND oi.DocStatus = 'O' AND pi.OpenQty > 0
                          AND pi.WhsCode IN ('010', 'IMP01') AND pi.ItemCode = T0.ItemCode
                    ), 0)) AS EnPedido,
                    ISNULL((
                        SELECT SUM(w2.PlannedQty - w2.CmpltQty)
                        FROM OWOR w2
                        WHERE w2.Status = 'R' AND (w2.PlannedQty - w2.CmpltQty) > 0
                          AND w2.Warehouse = '010' AND w2.ItemCode = T0.ItemCode
                    ), 0) AS EnProduccion,
                    -- Stock mínimo / máximo definido en SAP para la bodega principal (010).
                    -- Hoy suelen venir en 0 (no cargados); se muestran cuando SAP los pueble.
                    ISNULL(TW.MinStock, 0) AS StockMin,
                    ISNULL(TW.MaxStock, 0) AS StockMax
                FROM OITM T0
                LEFT JOIN [@PROVEEDORES] PV ON LTRIM(RTRIM(PV.Code)) = LTRIM(RTRIM(T0.U_NX_Proveedor))
                LEFT JOIN OITW TW ON TW.ItemCode = T0.ItemCode AND TW.WhsCode = '010'
                WHERE EXISTS (SELECT 1 FROM OITW t WHERE t.ItemCode = T0.ItemCode AND t.WhsCode = '010')
            ";

            return $this->pdo->query($sql)->fetchAll();
        }

        /**
         * Entradas EN CAMINO por producto con su FECHA de llegada esperada, para el plan
         * time-phased del MRP. Une las mismas fuentes/filtros que "En Pedido" + "En Producción"
         * de abastecimientoPorProducto():
         *   - OC pendientes (POR1/OPOR, bodegas 010 e IMP01)          -> Fecha Ingreso Bodega
         *   - Facturas de reserva de proveedor (PCH1/OPCH, isIns='Y') -> Fecha Ingreso Bodega
         *   - Producción liberada (OWOR, Status 'R', bodega 010)      -> OWOR.DueDate
         * Fecha Ingreso Bodega = UDF U_FIngBodega (fecha esperada de llegada a bodega); si viene
         * vacía (o la base no tiene la UDF), se usa la Fecha Comprometida (DocDueDate).
         * Devuelve una fila por documento; el controlador las agrupa por semana (lunes ISO).
         *
         * @return array Filas ['ItemCode', 'Fecha'=>'yyyy-mm-dd', 'Cantidad'].
         */
        public function entradasEnCaminoPorSemana()
        {
            // Llegada a bodega: U_FIngBodega con respaldo DocDueDate (NULL si la SAP no tiene la UDF).
            $fIngOpor = $this->exprFechaIngresoBodega('OPOR', 'op');
            $fIngOpch = $this->exprFechaIngresoBodega('OPCH', 'oi');

            $sql = "
                SELECT ItemCode, Fecha, Cantidad FROM (
                    SELECT LTRIM(RTRIM(p.ItemCode))              AS ItemCode,
                           CONVERT(char(10), COALESCE({$fIngOpor}, op.DocDueDate), 126) AS Fecha,
                           p.OpenQty                             AS Cantidad
                    FROM POR1 p INNER JOIN OPOR op ON op.DocEntry = p.DocEntry
                    WHERE op.CANCELED = 'N' AND op.DocStatus = 'O' AND p.LineStatus = 'O' AND p.OpenQty > 0
                      AND p.WhsCode IN ('010', 'IMP01')

                    UNION ALL

                    SELECT LTRIM(RTRIM(pi.ItemCode)),
                           CONVERT(char(10), COALESCE({$fIngOpch}, oi.DocDueDate), 126),
                           pi.OpenQty
                    FROM PCH1 pi INNER JOIN OPCH oi ON oi.DocEntry = pi.DocEntry
                    WHERE oi.isIns = 'Y' AND oi.CANCELED = 'N' AND oi.DocStatus = 'O' AND pi.OpenQty > 0
                      AND pi.WhsCode IN ('010', 'IMP01')

                    UNION ALL

                    SELECT LTRIM(RTRIM(w2.ItemCode)),
                           CONVERT(char(10), w2.DueDate, 126),
                           (w2.PlannedQty - w2.CmpltQty)
                    FROM OWOR w2
                    WHERE w2.Status = 'R' AND (w2.PlannedQty - w2.CmpltQty) > 0
                      AND w2.Warehouse = '010'
                ) X
            ";
            return $this->pdo->query($sql)->fetchAll();
        }

        /**
         * Comprometido de VENTAS por producto con su FECHA de entrega esperada, para el
         * time-phase del MRP. Misma base y filtros que la parte de ventas del "Comprometido"
         * de abastecimientoPorProducto() (ORDR/RDR1, no anuladas, cabecera y línea abiertas,
         * OpenQty > 0, bodega 010), pero desglosada por línea con su DocDueDate. El controlador
         * la agrupa por semana (lunes ISO) y aplica demanda = max(forecast, OV) por semana.
         * El consumo de producción (componentes de OP) se obtiene aparte en
         * comprometidoProduccionPorSemana() y se suma al comprometido de cada semana.
         *
         * @return array Filas ['ItemCode', 'Fecha'=>'yyyy-mm-dd'|null, 'Cantidad'].
         */
        public function comprometidoVentasPorSemana()
        {
            $sql = "
                SELECT LTRIM(RTRIM(r.ItemCode))             AS ItemCode,
                       CONVERT(char(10), o.DocDueDate, 126) AS Fecha,
                       r.OpenQty                            AS Cantidad
                FROM RDR1 r INNER JOIN ORDR o ON o.DocEntry = r.DocEntry
                WHERE o.CANCELED = 'N' AND o.DocStatus = 'O' AND r.LineStatus = 'O' AND r.OpenQty > 0
                  AND r.WhsCode = '010'
            ";
            return $this->pdo->query($sql)->fetchAll();
        }

        /**
         * Comprometido de PRODUCCIÓN por producto con su FECHA (para el time-phase del MRP).
         * Es el consumo interno de componentes por órdenes de producción LIBERADAS (OWOR
         * Status='R', bodega 010): por cada componente (WOR1), la cantidad pendiente de
         * consumir (PlannedQty − IssuedQty) con la fecha de la OP (OWOR.DueDate). Misma base
         * que la parte de producción del "Comprometido" de abastecimientoPorProducto().
         * El controlador la agrupa por semana (lunes ISO) y la SUMA al comprometido de OV
         * (es consumo adicional, no venta: no entra al max con el forecast).
         *
         * @return array Filas ['ItemCode', 'Fecha'=>'yyyy-mm-dd'|null, 'Cantidad'].
         */
        public function comprometidoProduccionPorSemana()
        {
            $sql = "
                SELECT LTRIM(RTRIM(c.ItemCode))            AS ItemCode,
                       CONVERT(char(10), w.DueDate, 126)   AS Fecha,
                       (c.PlannedQty - c.IssuedQty)        AS Cantidad
                FROM WOR1 c INNER JOIN OWOR w ON w.DocEntry = c.DocEntry
                WHERE w.Status = 'R' AND (c.PlannedQty - c.IssuedQty) > 0
                  AND c.Warehouse = '010'
            ";
            return $this->pdo->query($sql)->fetchAll();
        }

        /**
         * Socios de negocio PROVEEDORES (OCRD, CardType='S') activos, con su país y dirección.
         * El país se resuelve del código ISO (OCRD.Country, ej. 'CL') a su nombre vía OCRY
         * ('Chile'); si no hay coincidencia, se deja el código. Base del mantenedor de
         * Proveedores. Solo tablas estándar -> sirve para cualquier empresa.
         *
         * @return array Filas ['codigo','nombre','pais_codigo','pais','direccion'].
         */
        public function proveedoresOcrd()
        {
            $sql = "
                SELECT
                    LTRIM(RTRIM(T0.CardCode))                     AS codigo,
                    LTRIM(RTRIM(T0.CardName))                     AS nombre,
                    LTRIM(RTRIM(ISNULL(T0.Country, '')))          AS pais_codigo,
                    LTRIM(RTRIM(ISNULL(CY.Name, T0.Country)))     AS pais,
                    LTRIM(RTRIM(ISNULL(T0.Address, '')))          AS direccion
                FROM OCRD T0
                LEFT JOIN OCRY CY ON CY.Code = T0.Country
                WHERE T0.CardType = 'S' AND T0.validFor = 'Y'
                ORDER BY T0.CardName
            ";

            return $this->pdo->query($sql)->fetchAll();
        }

        /**
         * Lead time REAL por proveedor: días entre la creación de la OC (OPOR.DocDate) y la
         * llegada a bodega (Entrada de Mercancía OPDN.DocDate). Cubre las DOS rutas de recepción:
         *   - Directa:            OC -> GRPO            (PDN1.BaseType = 22)
         *   - Vía Fact. Reserva:  OC -> OPCH -> GRPO    (PCH1.BaseType = 22 y PDN1.BaseType = 18)
         * Se agrupa por CÓDIGO NORMALIZADO del proveedor (CardCode sin guiones), para consolidar
         * las variantes duplicadas. Descarta diferencias negativas (recepción previa a la OC).
         *
         * @return array Filas ['norm','recepciones','promedio','mediana'].
         */
        public function leadTimePorProveedor()
        {
            $sql = "
                WITH recep AS (
                    SELECT REPLACE(LTRIM(RTRIM(o.CardCode)), '-', '') AS norm,
                           DATEDIFF(day, o.DocDate, g.DocDate)        AS dias
                    FROM OPOR o
                    INNER JOIN POR1 p ON p.DocEntry = o.DocEntry
                    INNER JOIN PDN1 d ON d.BaseType = 22 AND d.BaseEntry = p.DocEntry AND d.BaseLine = p.LineNum
                    INNER JOIN OPDN g ON g.DocEntry = d.DocEntry
                    WHERE o.CANCELED = 'N'
                      AND g.DocDate >= DATEADD(MONTH, -24, CAST(GETDATE() AS DATE))   -- ventana de recencia (24 meses)

                    UNION ALL

                    SELECT REPLACE(LTRIM(RTRIM(o.CardCode)), '-', ''),
                           DATEDIFF(day, o.DocDate, g.DocDate)
                    FROM OPOR o
                    INNER JOIN POR1 p  ON p.DocEntry = o.DocEntry
                    INNER JOIN PCH1 pi ON pi.BaseType = 22 AND pi.BaseEntry = p.DocEntry AND pi.BaseLine = p.LineNum
                    INNER JOIN PDN1 d  ON d.BaseType = 18 AND d.BaseEntry = pi.DocEntry AND d.BaseLine = pi.LineNum
                    INNER JOIN OPDN g  ON g.DocEntry = d.DocEntry
                    WHERE o.CANCELED = 'N'
                      AND g.DocDate >= DATEADD(MONTH, -24, CAST(GETDATE() AS DATE))   -- ventana de recencia (24 meses)
                ),
                f AS (SELECT norm, dias FROM recep WHERE dias >= 0)
                SELECT DISTINCT
                    norm,
                    COUNT(*)      OVER (PARTITION BY norm)                        AS recepciones,
                    AVG(dias*1.0) OVER (PARTITION BY norm)                        AS promedio,
                    PERCENTILE_CONT(0.5) WITHIN GROUP (ORDER BY dias) OVER (PARTITION BY norm) AS mediana
                FROM f
            ";

            return $this->pdo->query($sql)->fetchAll();
        }

        /**
         * Lead time REAL por PRODUCTO: mediana de días entre la creación de la OC y la llegada a
         * bodega, por artículo, en la ventana de recencia (24 meses) y por las dos rutas de
         * recepción (directa + factura de reserva). Es el lead time que usa el MRP para proyectar.
         *
         * @return array Filas ['item','recepciones','mediana'].
         */
        public function leadTimePorProducto()
        {
            $sql = "
                WITH recep AS (
                    SELECT LTRIM(RTRIM(p.ItemCode)) AS item,
                           DATEDIFF(day, o.DocDate, g.DocDate) AS dias
                    FROM OPOR o
                    INNER JOIN POR1 p ON p.DocEntry = o.DocEntry
                    INNER JOIN PDN1 d ON d.BaseType = 22 AND d.BaseEntry = p.DocEntry AND d.BaseLine = p.LineNum
                    INNER JOIN OPDN g ON g.DocEntry = d.DocEntry
                    WHERE o.CANCELED = 'N'
                      AND g.DocDate >= DATEADD(MONTH, -24, CAST(GETDATE() AS DATE))

                    UNION ALL

                    SELECT LTRIM(RTRIM(pi.ItemCode)),
                           DATEDIFF(day, o.DocDate, g.DocDate)
                    FROM OPOR o
                    INNER JOIN POR1 p  ON p.DocEntry = o.DocEntry
                    INNER JOIN PCH1 pi ON pi.BaseType = 22 AND pi.BaseEntry = p.DocEntry AND pi.BaseLine = p.LineNum
                    INNER JOIN PDN1 d  ON d.BaseType = 18 AND d.BaseEntry = pi.DocEntry AND d.BaseLine = pi.LineNum
                    INNER JOIN OPDN g  ON g.DocEntry = d.DocEntry
                    WHERE o.CANCELED = 'N'
                      AND g.DocDate >= DATEADD(MONTH, -24, CAST(GETDATE() AS DATE))
                ),
                f AS (SELECT item, dias FROM recep WHERE dias >= 0)
                SELECT DISTINCT
                    item,
                    COUNT(*) OVER (PARTITION BY item) AS recepciones,
                    PERCENTILE_CONT(0.5) WITHIN GROUP (ORDER BY dias) OVER (PARTITION BY item) AS mediana
                FROM f
            ";

            return $this->pdo->query($sql)->fetchAll();
        }

        /**
         * Detalle de las recepciones de OC de UN proveedor (por código normalizado, sin guiones):
         * cada línea de OC recibida, con fecha de creación, fecha de llegada a bodega, días de
         * lead time, la vía (Directa / Factura de Reserva) y el artículo. Es el detalle de la
         * columna "Lead Time" del mantenedor de Proveedores.
         *
         * @param string $codigo CardCode del proveedor (se normaliza quitando guiones).
         * @return array Filas ['OrdenCompra','FechaOC','FechaRecepcion','Dias','Via','CodArticulo','Articulo','Cantidad','Entrada'].
         */
        public function detalleOcProveedor($codigo)
        {
            $norm = str_replace('-', '', trim($codigo));

            $sql = "
                SELECT
                    o.DocNum                             AS OrdenCompra,
                    CONVERT(char(10), o.DocDate, 126)    AS FechaOC,
                    CONVERT(char(10), g.DocDate, 126)    AS FechaRecepcion,
                    DATEDIFF(day, o.DocDate, g.DocDate)  AS Dias,
                    'Directa'                            AS Via,
                    LTRIM(RTRIM(p.ItemCode))             AS CodArticulo,
                    LTRIM(RTRIM(p.Dscription))           AS Articulo,
                    d.Quantity                           AS Cantidad,
                    g.DocNum                             AS Entrada
                FROM OPOR o
                INNER JOIN POR1 p ON p.DocEntry = o.DocEntry
                INNER JOIN PDN1 d ON d.BaseType = 22 AND d.BaseEntry = p.DocEntry AND d.BaseLine = p.LineNum
                INNER JOIN OPDN g ON g.DocEntry = d.DocEntry
                WHERE o.CANCELED = 'N'
                  AND REPLACE(LTRIM(RTRIM(o.CardCode)), '-', '') = ?
                  AND DATEDIFF(day, o.DocDate, g.DocDate) >= 0
                  AND g.DocDate >= DATEADD(MONTH, -24, CAST(GETDATE() AS DATE))   -- ventana de recencia (24 meses)

                UNION ALL

                SELECT
                    o.DocNum,
                    CONVERT(char(10), o.DocDate, 126),
                    CONVERT(char(10), g.DocDate, 126),
                    DATEDIFF(day, o.DocDate, g.DocDate),
                    'Factura de Reserva',
                    LTRIM(RTRIM(p.ItemCode)),
                    LTRIM(RTRIM(p.Dscription)),
                    d.Quantity,
                    g.DocNum
                FROM OPOR o
                INNER JOIN POR1 p  ON p.DocEntry = o.DocEntry
                INNER JOIN PCH1 pi ON pi.BaseType = 22 AND pi.BaseEntry = p.DocEntry AND pi.BaseLine = p.LineNum
                INNER JOIN PDN1 d  ON d.BaseType = 18 AND d.BaseEntry = pi.DocEntry AND d.BaseLine = pi.LineNum
                INNER JOIN OPDN g  ON g.DocEntry = d.DocEntry
                WHERE o.CANCELED = 'N'
                  AND REPLACE(LTRIM(RTRIM(o.CardCode)), '-', '') = ?
                  AND DATEDIFF(day, o.DocDate, g.DocDate) >= 0
                  AND g.DocDate >= DATEADD(MONTH, -24, CAST(GETDATE() AS DATE))   -- ventana de recencia (24 meses)

                ORDER BY FechaOC DESC, OrdenCompra
            ";

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([$norm, $norm]);

            return $stmt->fetchAll();
        }

        /** Mediana de un arreglo de números (o null si está vacío). */
        private static function mediana(array $vals)
        {
            $n = count($vals);
            if ($n === 0) { return null; }
            sort($vals);
            $m = intdiv($n, 2);
            return ($n % 2) ? (float) $vals[$m] : ($vals[$m - 1] + $vals[$m]) / 2;
        }

        /** Arma un bloque global (mediana + n por trimestre 1..4, más 'todo') desde [t => [dias]]. */
        private static function bucketGlobal(array $b)
        {
            $todo = array_merge($b[1], $b[2], $b[3], $b[4]);
            $out  = [];
            foreach ([1, 2, 3, 4] as $t) {
                $out[$t] = ['mediana' => self::mediana($b[$t]), 'n' => count($b[$t])];
            }
            $out['todo'] = ['mediana' => self::mediana($todo), 'n' => count($todo)];
            return $out;
        }

        /**
         * Lead time REAL por PAÍS × TRIMESTRE (Q1=ene-mar … Q4=oct-dic). Modela que el plazo de
         * abastecimiento depende del ORIGEN y de la temporalidad propia de cada país (la cordillera
         * en invierno para los vecinos terrestres; el Año Nuevo Chino, vacaciones, etc. para los
         * lejanos). No impone una estación: cada país revela su patrón desde sus propios datos.
         * Usa las dos rutas de recepción (directa + factura de reserva) y la MEDIANA por segmento.
         *
         * Devuelve la referencia para el resolver con fallback (trimestre = 1..4):
         *   [
         *     'por_pais_trimestre' => ['BR' => [1=>['mediana'=>..,'n'=>..], 2=>[...], 3=>[...], 4=>[...]], ...],
         *     'por_pais'           => ['BR' => ['mediana'=>..,'n'=>..], ...],   // todos los trimestres
         *     'global'             => ['import'=>[1..4,'todo'], 'local'=>[1..4,'todo']],  // fallback por origen
         *   ]
         *
         * @return array
         */
        public function leadTimeEstacionalPorPais()
        {
            $sql = "
                WITH recep AS (
                    SELECT LTRIM(RTRIM(o.CardCode)) cc,
                           DATEDIFF(day, o.DocDate, g.DocDate) dias,
                           DATEPART(QUARTER, g.DocDate) trimestre
                    FROM OPOR o
                    INNER JOIN POR1 p ON p.DocEntry = o.DocEntry
                    INNER JOIN PDN1 d ON d.BaseType = 22 AND d.BaseEntry = p.DocEntry AND d.BaseLine = p.LineNum
                    INNER JOIN OPDN g ON g.DocEntry = d.DocEntry
                    WHERE o.CANCELED = 'N'
                      AND g.DocDate >= DATEADD(MONTH, -24, CAST(GETDATE() AS DATE))   -- ventana de recencia (24 meses)

                    UNION ALL

                    SELECT LTRIM(RTRIM(o.CardCode)),
                           DATEDIFF(day, o.DocDate, g.DocDate),
                           DATEPART(QUARTER, g.DocDate)
                    FROM OPOR o
                    INNER JOIN POR1 p  ON p.DocEntry = o.DocEntry
                    INNER JOIN PCH1 pi ON pi.BaseType = 22 AND pi.BaseEntry = p.DocEntry AND pi.BaseLine = p.LineNum
                    INNER JOIN PDN1 d  ON d.BaseType = 18 AND d.BaseEntry = pi.DocEntry AND d.BaseLine = pi.LineNum
                    INNER JOIN OPDN g  ON g.DocEntry = d.DocEntry
                    WHERE o.CANCELED = 'N'
                      AND g.DocDate >= DATEADD(MONTH, -24, CAST(GETDATE() AS DATE))   -- ventana de recencia (24 meses)
                )
                SELECT LTRIM(RTRIM(ISNULL(c.Country, ''))) AS pais, r.trimestre, r.dias
                FROM recep r
                INNER JOIN OCRD c ON LTRIM(RTRIM(c.CardCode)) = r.cc
                WHERE r.dias >= 0
            ";

            $pt = [];   // [pais][trimestre] => [dias...]
            $pp = [];   // [pais] => [dias...]
            // Fallback global SEGÚN ORIGEN: local (Chile) e importado (resto). No se mezclan,
            // porque un proveedor local no debe caer al promedio de importaciones (ni al revés).
            $gImp = [1 => [], 2 => [], 3 => [], 4 => []];
            $gLoc = [1 => [], 2 => [], 3 => [], 4 => []];
            foreach ($this->pdo->query($sql) as $r) {
                $pais = trim((string) $r['pais']);
                if ($pais === '') { continue; }        // sin país no sirve para segmentar
                $d = (int) $r['dias'];
                $t = (int) $r['trimestre'];
                $pt[$pais][$t][] = $d;
                $pp[$pais][] = $d;
                if ($pais === 'CL') { $gLoc[$t][] = $d; } else { $gImp[$t][] = $d; }
            }

            $porPaisTrim = [];
            foreach ($pt as $pais => $trims) {
                foreach ($trims as $t => $vals) {
                    $porPaisTrim[$pais][$t] = ['mediana' => self::mediana($vals), 'n' => count($vals)];
                }
            }
            $porPais = [];
            foreach ($pp as $pais => $vals) {
                $porPais[$pais] = ['mediana' => self::mediana($vals), 'n' => count($vals)];
            }

            return [
                'por_pais_trimestre' => $porPaisTrim,
                'por_pais'           => $porPais,
                'global'             => [
                    'import' => self::bucketGlobal($gImp),
                    'local'  => self::bucketGlobal($gLoc),
                ],
            ];
        }

        /** Trimestre (1..4) de una fecha 'yyyy-mm-dd'. */
        public static function trimestreDeFecha($fecha)
        {
            $mes = (int) date('n', strtotime((string) $fecha));
            return $mes >= 1 ? intdiv($mes - 1, 3) + 1 : 1;
        }

        /**
         * Resuelve el lead time para un país y trimestre, con FALLBACK en cascada:
         *   país × trimestre (si n >= umbral) -> país (todos los trimestres, si n >= umbral)
         *   -> global del trimestre (importados sin Chile) -> global 'todo'.
         *
         * @param array $ref       Estructura de leadTimeEstacionalPorPais().
         * @param string $pais     Código ISO2 del país (OCRD.Country).
         * @param int   $trimestre 1..4.
         * @param int   $umbral    Mínimo de recepciones para confiar en un segmento.
         * @return array ['mediana'=>int|null, 'n'=>int, 'fuente'=>'pais_trimestre'|'pais'|'global']
         */
        public static function resolverLeadTime(array $ref, $pais, $trimestre, $umbral = 8)
        {
            $pais = trim((string) $pais);
            $t    = (int) $trimestre;

            $pt = $ref['por_pais_trimestre'][$pais][$t] ?? null;
            if ($pt && $pt['n'] >= $umbral && $pt['mediana'] !== null) {
                return ['mediana' => (int) round($pt['mediana']), 'n' => $pt['n'], 'fuente' => 'pais_trimestre'];
            }

            $p = $ref['por_pais'][$pais] ?? null;
            if ($p && $p['n'] >= $umbral && $p['mediana'] !== null) {
                return ['mediana' => (int) round($p['mediana']), 'n' => $p['n'], 'fuente' => 'pais'];
            }

            // Global según el ORIGEN: local (Chile) o importado (resto). No se cruza esa frontera:
            // un proveedor local no debe caer al promedio de importaciones (ni al revés).
            $bucket = ($pais === 'CL') ? 'local' : 'import';
            $g = $ref['global'][$bucket][$t] ?? null;
            if (!$g || $g['mediana'] === null) { $g = $ref['global'][$bucket]['todo']; }
            if (!$g || $g['mediana'] === null) { $g = $ref['global']['import']['todo']; }   // respaldo extremo
            return [
                'mediana' => $g['mediana'] !== null ? (int) round($g['mediana']) : null,
                'n'       => $g['n'],
                'fuente'  => 'global',
            ];
        }
    }
