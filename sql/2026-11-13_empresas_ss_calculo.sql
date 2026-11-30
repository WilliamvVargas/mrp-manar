-- ============================================================================
--  Empresas: parámetro "Cálculo de stock de seguridad" del MRP (2026-11-13)
-- ----------------------------------------------------------------------------
--  'calculado' : SS estadístico actual (clásico Z x sigma x raíz(LT + X), o estacional
--                con CV). Es el valor por defecto: no cambia nada de lo existente.
--  'cobertura' : SS = demanda proyectada de las X semanas siguientes a la llegada del
--                pedido (X = mrp_semanas_cobertura). En este modo X se usa solo como SS:
--                la cantidad del pedido cubre hasta la llegada + el SS.
--
--  Ejecutar UNA vez en cada base MySQL de la aplicación (desarrollo, producción...).
--  Mientras una base no tenga la columna, el MRP usa 'calculado'.
-- ============================================================================

ALTER TABLE `empresas`
    ADD COLUMN `mrp_ss_calculo` enum('calculado','cobertura') NOT NULL DEFAULT 'calculado'
        COMMENT 'MRP: calculo del stock de seguridad, calculado (Z, sigma/CV) o cobertura (demanda de X semanas tras la llegada)'
        AFTER `mrp_semanas_cobertura`;

-- Verificación
SELECT nombre, mrp_z_seguridad, mrp_semanas_cobertura, mrp_ss_calculo FROM empresas ORDER BY posicion;
