<?php
/**
 * ============================================================================
 *  Presupuesto a nivel FAMILIA -> grupos (familia, sub-familia) de SAP.
 * ----------------------------------------------------------------------------
 *  El forecast arma los grupos con la familia + sub-familia de SAP, pero hay presupuestos
 *  cargados solo por familia (sub-familia vacía/NULL, ej. Molderil) o con la sub-familia
 *  igual a la familia (ej. Manar "Chocolatería / Chocolatería"), que no existen en SAP y por
 *  eso no cruzaban con ningún grupo.
 *
 *  Regla:
 *    1) Si el grupo de SAP tiene presupuesto propio (familia + sub-familia exactas), se usa
 *       ese, como siempre.
 *    2) Si no, y su familia tiene presupuesto a nivel familia, se le asigna una parte de ese
 *       presupuesto, proporcional a la venta neta ($) del grupo en las últimas 52 semanas
 *       dentro de su familia (si no tiene venta en ese período, sobre toda su historia; si
 *       ninguno tiene venta, partes iguales). Solo se reparte entre los grupos SIN presupuesto
 *       propio de esa familia.
 *    3) Si tampoco hay presupuesto de familia, el grupo queda sin presupuesto.
 *
 *  Lo usan forecast_export.php y forecast_backtest_export.php.
 * ============================================================================
 */

if (!function_exists('cargarPresupuestoGrupoMes')) {

    /**
     * Presupuesto por grupo y mes desde MySQL. La sub-familia NULL se toma como '' (familia).
     * @return array [claveGrupo(fam, sub)]['yyyy-MM'] => $
     */
    function cargarPresupuestoGrupoMes(PDO $pdo, $empresaId, $version)
    {
        $cond = ['familia IS NOT NULL', 'venta IS NOT NULL'];
        $par  = [];
        if ($empresaId !== null) { $cond[] = 'empresa_id = ?'; $par[] = $empresaId; }
        if ($version !== null)   { $cond[] = 'version = ?';    $par[] = $version; }

        $st = $pdo->prepare("
            SELECT anio, mes, TRIM(familia) fam, TRIM(COALESCE(sub_familia, '')) sub, SUM(venta) p
            FROM presupuestos
            WHERE " . implode(' AND ', $cond) . "
            GROUP BY anio, mes, TRIM(familia), TRIM(COALESCE(sub_familia, ''))
        ");
        $st->execute($par);
        $out = [];
        foreach ($st->fetchAll() as $r) {
            $k = claveGrupo($r['fam'], $r['sub']);
            $m = sprintf('%04d-%02d', $r['anio'], $r['mes']);
            $out[$k][$m] = ($out[$k][$m] ?? 0.0) + (float) $r['p'];
        }
        return $out;
    }

    /**
     * Reparte el presupuesto de nivel familia entre los grupos de SAP sin presupuesto propio.
     * Modifica $presGrupoMes agregando las claves de esos grupos.
     *
     * @param array $presGrupoMes [clave]['yyyy-MM'] => $   (de cargarPresupuestoGrupoMes)
     * @param array $gruposInfo   [id] => [familia, sub_familia]   (grupos de SAP)
     * @param array $neto52       [id] => $ venta neta últimas 52 semanas (hasta el corte)
     * @param array $netoTotal    [id] => $ venta neta de toda la historia (hasta el corte)
     * @return array Líneas de resumen para el log.
     */
    function aplicarPresupuestoFamilia(array &$presGrupoMes, array $gruposInfo, array $neto52, array $netoTotal)
    {
        $clavesSap = [];
        foreach ($gruposInfo as $id => $g) { $clavesSap[claveGrupo($g[0], $g[1])] = $id; }

        // Presupuesto de nivel familia: sub vacía, o sub = familia cuando ese grupo no existe en SAP.
        $presFam = [];   // [FAMILIA]['yyyy-MM'] => $
        foreach ($presGrupoMes as $k => $meses) {
            if (isset($clavesSap[$k])) { continue; }
            [$fam, $sub] = explode('||', $k, 2);
            if ($sub !== '' && $sub !== $fam) { continue; }
            foreach ($meses as $m => $v) { $presFam[$fam][$m] = ($presFam[$fam][$m] ?? 0.0) + $v; }
        }
        if (!$presFam) { return ['Presupuesto por familia: no hay (solo familia + sub-familia exactas)']; }

        // Grupos de SAP por familia.
        $grpFam = [];   // [FAMILIA] => [clave => id]
        foreach ($clavesSap as $k => $id) {
            [$fam] = explode('||', $k, 2);
            $grpFam[$fam][$k] = $id;
        }
        $propio = $presGrupoMes;   // presupuesto exacto (familia + sub-familia) antes del reparto

        // Se decide MES A MES: en cada mes, el presupuesto de familia se reparte entre los grupos
        // de esa familia que no tienen presupuesto propio ESE mes. Así sirve también si el
        // cliente agrega un año por familia en una familia que antes venía por sub-familia.
        $log = [];
        foreach ($presFam as $fam => $meses) {
            if (empty($grpFam[$fam])) {
                $log[] = "Presupuesto familia $fam: no se reparte (no hay grupos con venta de esa familia en SAP)";
                continue;
            }
            $grp = $grpFam[$fam];
            // Base del reparto: venta neta 52 semanas -> toda la historia -> partes iguales.
            $base = [];
            foreach ($grp as $k => $id) { $base[$k] = max(0.0, (float) ($neto52[$id] ?? 0)); }
            $criterio = 'venta 52 sem';
            if (array_sum($base) <= 0) {
                foreach ($grp as $k => $id) { $base[$k] = max(0.0, (float) ($netoTotal[$id] ?? 0)); }
                $criterio = 'venta histórica';
            }

            $mesesRep = 0; $recibe = [];
            foreach ($meses as $m => $v) {
                $eleg = [];
                foreach ($grp as $k => $id) { if (!isset($propio[$k][$m])) { $eleg[$k] = $base[$k]; } }
                if (!$eleg) { continue; }   // todos los grupos tienen presupuesto propio ese mes
                $tot = array_sum($eleg);
                foreach ($eleg as $k => $b) {
                    $presGrupoMes[$k][$m] = $v * (($tot > 0) ? $b / $tot : 1.0 / count($eleg));
                    $recibe[$k] = true;
                }
                $mesesRep++;
            }
            if ($mesesRep === 0) {
                $log[] = "Presupuesto familia $fam: no se reparte (todos sus grupos tienen presupuesto propio esos meses)";
                continue;
            }
            $tb = array_sum(array_intersect_key($base, $recibe));
            $partes = [];
            foreach (array_keys($recibe) as $k) {
                $sh = ($tb > 0) ? $base[$k] / $tb : 1.0 / count($recibe);
                $partes[] = explode('||', $k, 2)[1] . ' ' . number_format($sh * 100, 1) . '%';
            }
            $log[] = "Presupuesto familia $fam -> " . count($recibe) . " grupos, $mesesRep meses ($criterio): " . implode(', ', $partes);
        }
        return $log;
    }
}
