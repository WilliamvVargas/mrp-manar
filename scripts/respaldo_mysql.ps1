# ============================================================================
#  Respaldo diario de la base MySQL/MariaDB de la aplicación (mrp_manar)
# ----------------------------------------------------------------------------
#  - Exporta la base completa con mysqldump (de XAMPP), en una transacción
#    consistente: se puede ejecutar con la aplicación en uso.
#  - Guarda un ZIP con fecha y hora en la carpeta de respaldos y deja un log.
#  - Borra los respaldos más antiguos que $DiasRetencion.
#  - Las credenciales se leen de config/config_mysql.php (las mismas de la
#    aplicación) y se pasan a mysqldump en un archivo temporal que se borra al
#    terminar: no quedan escritas en este script ni en la línea de comandos.
#
#  Uso manual:   powershell -ExecutionPolicy Bypass -File scripts\respaldo_mysql.ps1
#  Programado:   tarea "Respaldo MySQL mrp_manar" del Programador de tareas.
# ============================================================================

param(
    [string] $CarpetaRespaldos = 'C:\Respaldos MySQL',
    [int]    $DiasRetencion    = 30,
    [string] $Mysqldump        = '',   # vacío = se detecta (XAMPP o MariaDB instalado aparte)
    [string] $Php              = '',   # vacío = se detecta (XAMPP o C:\php)
    [string] $ConfigMysql      = (Join-Path $PSScriptRoot '..\config\config_mysql.php'),
    [string] $CarpetaCopia     = ''    # opcional: 2ª copia fuera del servidor (ej. \\nas\respaldos\mrp)
)

$ErrorActionPreference = 'Stop'

# Detección de ejecutables: primero XAMPP (desarrollo), luego la instalación del servidor.
function Primer-Existente([string[]] $rutas) {
    foreach ($r in $rutas) { if ($r -and (Test-Path $r)) { return $r } }
    return $rutas[0]
}
if (-not $Mysqldump) {
    $mariadb = @(Get-ChildItem 'C:\Program Files\MariaDB *\bin\mariadb-dump.exe' -ErrorAction SilentlyContinue |
                 Sort-Object FullName -Descending | ForEach-Object { $_.FullName })
    $Mysqldump = Primer-Existente (@('C:\xampp\mysql\bin\mysqldump.exe') + $mariadb)
}
if (-not $Php) { $Php = Primer-Existente @('C:\xampp\php\php.exe', 'C:\php\php.exe') }
$inicio = Get-Date
$sello  = $inicio.ToString('yyyy-MM-dd_HHmm')
New-Item -ItemType Directory -Force -Path $CarpetaRespaldos | Out-Null
$log = Join-Path $CarpetaRespaldos 'respaldo.log'

function Escribir-Log([string] $msg) {
    $linea = '{0}  {1}' -f (Get-Date -Format 'yyyy-MM-dd HH:mm:ss'), $msg
    Add-Content -Path $log -Value $linea -Encoding UTF8
    Write-Output $linea
}

$cnf = $null
$sql = $null
try {
    if (-not (Test-Path $Mysqldump))   { throw "No se encuentra mysqldump: $Mysqldump" }
    if (-not (Test-Path $Php))         { throw "No se encuentra php: $Php" }
    if (-not (Test-Path $ConfigMysql)) { throw "No se encuentra la configuración: $ConfigMysql" }

    # Credenciales de la aplicación -> archivo de opciones temporal para mysqldump.
    $cnf = Join-Path $env:TEMP ('respaldo_mysql_' + [guid]::NewGuid().ToString('N') + '.cnf')
    $phpCode = @'
<?php
include $argv[1];
$h = MYSQL_HOST; $port = '';
if (strpos($h, ':') !== false) { list($h, $port) = explode(':', $h, 2); }
$q = function ($v) { return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $v) . '"'; };
$out = "[client]\nhost=" . $q($h) . "\n" . ($port !== '' ? "port=$port\n" : '')
     . "user=" . $q(MYSQL_USER) . "\npassword=" . $q(MYSQL_PASS) . "\n";
file_put_contents($argv[2], $out);
echo MYSQL_DB;
'@
    # El código PHP va en un archivo temporal (PowerShell 5.1 altera las comillas al pasarlo con -r).
    $phpTmp = Join-Path $env:TEMP ('respaldo_mysql_' + [guid]::NewGuid().ToString('N') + '.php')
    Set-Content -Path $phpTmp -Value $phpCode -Encoding ASCII
    try { $base = & $Php $phpTmp $ConfigMysql $cnf } finally { Remove-Item $phpTmp -ErrorAction SilentlyContinue }
    if ($LASTEXITCODE -ne 0 -or -not $base -or -not (Test-Path $cnf)) { throw 'No se pudieron leer las credenciales de config_mysql.php' }
    $base = $base.Trim()

    # Volcado completo. --single-transaction: foto consistente sin bloquear la aplicación.
    $sql = Join-Path $CarpetaRespaldos ("{0}_{1}.sql" -f $base, $sello)
    $err = Join-Path $env:TEMP ('respaldo_mysql_' + [guid]::NewGuid().ToString('N') + '.err')
    $argsDump = @(
        "--defaults-extra-file=$cnf",
        '--single-transaction', '--quick', '--routines', '--triggers', '--events',
        '--default-character-set=utf8mb4', '--add-drop-table',
        "--result-file=$sql",
        $base
    )
    $p = Start-Process -FilePath $Mysqldump -ArgumentList ($argsDump | ForEach-Object { '"' + $_ + '"' }) `
                       -NoNewWindow -Wait -PassThru -RedirectStandardError $err
    $msgErr = if (Test-Path $err) { (Get-Content $err -Raw) } else { '' }
    Remove-Item $err -ErrorAction SilentlyContinue
    if ($p.ExitCode -ne 0) { throw "mysqldump terminó con código $($p.ExitCode): $msgErr" }

    # mysqldump escribe "-- Dump completed" al final solo si terminó bien.
    $fin = Get-Content $sql -Tail 1
    if ($fin -notmatch 'Dump completed') { throw "El respaldo quedó incompleto (no termina en 'Dump completed'). $msgErr" }

    # Comprime y deja solo el ZIP.
    $zip = [IO.Path]::ChangeExtension($sql, '.zip')
    Compress-Archive -Path $sql -DestinationPath $zip -CompressionLevel Optimal -Force
    $tamSql = (Get-Item $sql).Length
    Remove-Item $sql
    $sql = $null
    $tamZip = (Get-Item $zip).Length

    # Retención: borra los respaldos (ZIP) más antiguos que $DiasRetencion.
    $limite  = (Get-Date).AddDays(-$DiasRetencion)
    $viejos  = Get-ChildItem -Path $CarpetaRespaldos -Filter "$($base)_*.zip" | Where-Object { $_.LastWriteTime -lt $limite }
    $viejos | Remove-Item -ErrorAction SilentlyContinue

    Escribir-Log ("OK     {0}  ({1:N1} MB sql -> {2:N1} MB zip, {3:N0} s, {4} respaldo(s) antiguo(s) borrado(s))" -f `
        (Split-Path $zip -Leaf), ($tamSql / 1MB), ($tamZip / 1MB), ((Get-Date) - $inicio).TotalSeconds, @($viejos).Count)

    # Copia externa (opcional). Si falla, el respaldo local ya quedó hecho, pero la tarea
    # termina con error para que se note en el Programador de tareas y en el log.
    if ($CarpetaCopia) {
        try {
            New-Item -ItemType Directory -Force -Path $CarpetaCopia | Out-Null
            Copy-Item -Path $zip -Destination $CarpetaCopia -Force
            $viejosCopia = Get-ChildItem -Path $CarpetaCopia -Filter "$($base)_*.zip" | Where-Object { $_.LastWriteTime -lt $limite }
            $viejosCopia | Remove-Item -ErrorAction SilentlyContinue
            Escribir-Log ("COPIA  {0} -> {1}" -f (Split-Path $zip -Leaf), $CarpetaCopia)
        }
        catch {
            Escribir-Log ("ERROR  copia externa a {0}: {1}" -f $CarpetaCopia, $_.Exception.Message)
            exit 1
        }
    }
    exit 0
}
catch {
    Escribir-Log ("ERROR  {0}" -f $_.Exception.Message)
    if ($sql -and (Test-Path $sql)) { Remove-Item $sql -ErrorAction SilentlyContinue }   # no deja .sql a medias
    exit 1
}
finally {
    if ($cnf -and (Test-Path $cnf)) { Remove-Item $cnf -Force -ErrorAction SilentlyContinue }
}
