-- ============================================================================
--  Empresas: forecast propio por PRODUCTO en los grupos SIN presupuesto (2026-12-13)
-- ----------------------------------------------------------------------------
--  0 : (por defecto) todo se pronostica por grupo (familia / sub-familia) y se reparte a
--      los productos por participación. No cambia nada de lo existente.
--  1 : en los grupos que NO tienen presupuesto en el horizonte del forecast (suma 0), los
--      productos de venta regular (venta en >= 26 de las últimas 52 semanas y >= 2 años de
--      historia) se pronostican con su propia serie (Prophet). Los de venta irregular siguen
--      con el reparto del grupo. Los grupos CON presupuesto quedan igual que hoy.
--
--  Ejecutar UNA vez en cada base MySQL de la aplicación (desarrollo, producción...).
--  Mientras una base no tenga la columna, el forecast funciona como antes (apagado).
--  Activar por empresa solo después de validarlo con el backtest
--  (assets/librerias/python/experimento_producto_sin_pres.py).
-- ============================================================================

ALTER TABLE `empresas`
    ADD COLUMN `forecast_producto_sin_pres` tinyint(1) NOT NULL DEFAULT 0
        COMMENT 'Forecast propio por producto (venta regular) en los grupos sin presupuesto (validado por empresa)'
        AFTER `forecast_ensamble`;

-- Activar para una empresa (ejemplo):
-- UPDATE empresas SET forecast_producto_sin_pres = 1 WHERE nombre = 'Manar Spa';

-- Verificación
SELECT nombre, forecast_imputar_censura, forecast_capar_outliers, forecast_ensamble, forecast_producto_sin_pres
FROM empresas ORDER BY posicion;
