<#
.SYNOPSIS
    Ejecuta el programador de Laravel (php artisan schedule:run) de GAPTI.

.DESCRIPTION
    Pensado para el Programador de tareas de Windows, cada minuto, aunque no
    haya sesión iniciada. Guía completa: docs/tarea-programada-windows.md.

    1. Entra a la carpeta del proyecto.
    2. Si MySQL no responde (el de Laragon solo arranca al abrir Laragon), lo
       inicia con la misma línea de comandos que usa Laragon y espera hasta
       30 s. Lo deja anotado en storage/logs/scheduler.log.
    3. Ejecuta php artisan schedule:run. Laravel decide qué tareas tocan en
       ese minuto (siga:sync --extraer a las 02:00 y 13:00).
    4. Anota en scheduler.log solo cuando pasó algo: el minuto sin tareas
       ("No scheduled commands are ready to run.") no se registra.
    5. Sale con el código de artisan, para que el Programador de tareas
       muestre el fallo en "Resultado de la última ejecución".

    Compatible con Windows PowerShell 5.1 (powershell.exe).
#>
[CmdletBinding()]
param(
    # Carpeta raíz de GAPTI. Por defecto, dos niveles arriba de este script.
    [string] $ProjectPath = '',

    # php.exe con ruta absoluta: el PATH de una tarea programada no es el de tu sesión.
    [string] $PhpPath = 'C:\laragon\bin\php\php-8.4.26-Win32-vs17-x64\php.exe',

    # mysqld de Laragon. Lee su configuración de my.ini en su carpeta base.
    [string] $MysqldPath = 'C:\laragon\bin\mysql\mysql-8.4.3-winx64\bin\mysqld.exe',
    [string] $MysqlErrorLog = 'C:\laragon\data\mysql-8.4\mysqld.log',

    [int] $MysqlTimeoutSeconds = 30
)

$ErrorActionPreference = 'Stop'
[Console]::OutputEncoding = [System.Text.Encoding]::UTF8

# En PowerShell 5.1 $PSScriptRoot no está disponible en los valores por defecto del param().
if ($ProjectPath -eq '') {
    $ProjectPath = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
}

$logPath = Join-Path $ProjectPath 'storage\logs\scheduler.log'
$utf8SinBom = New-Object System.Text.UTF8Encoding($false)

function Write-SchedulerLog([string] $Mensaje) {
    $linea = '[{0}] {1}{2}' -f (Get-Date -Format 'yyyy-MM-dd HH:mm:ss'), $Mensaje, [Environment]::NewLine
    [System.IO.File]::AppendAllText($logPath, $linea, $utf8SinBom)
}

# Host y puerto de MySQL tomados del .env del proyecto.
function Get-DbEndpoint {
    $dbHost = '127.0.0.1'
    $dbPort = 3306
    $envFile = Join-Path $ProjectPath '.env'
    if (Test-Path $envFile) {
        foreach ($linea in Get-Content $envFile) {
            if ($linea -match '^\s*DB_HOST\s*=\s*"?([^"\s#]+)') { $dbHost = $Matches[1] }
            if ($linea -match '^\s*DB_PORT\s*=\s*"?(\d+)') { $dbPort = [int] $Matches[1] }
        }
    }
    if ($dbHost -eq 'localhost') { $dbHost = '127.0.0.1' }
    return @{ Host = $dbHost; Port = $dbPort }
}

function Test-TcpPort([string] $Destino, [int] $Puerto) {
    $cliente = New-Object System.Net.Sockets.TcpClient
    try {
        $intento = $cliente.BeginConnect($Destino, $Puerto, $null, $null)
        if (-not $intento.AsyncWaitHandle.WaitOne(1000)) { return $false }
        $cliente.EndConnect($intento)
        return $true
    } catch {
        return $false
    } finally {
        $cliente.Close()
    }
}

try {
    Set-Location -LiteralPath $ProjectPath

    $db = Get-DbEndpoint
    if (-not (Test-TcpPort $db.Host $db.Port)) {
        if (-not (Test-Path $MysqldPath)) {
            Write-SchedulerLog "ERROR: MySQL no responde en $($db.Host):$($db.Port) y no existe $MysqldPath."
            exit 2
        }

        Write-SchedulerLog "MySQL no respondía en $($db.Host):$($db.Port); se inicia $MysqldPath."
        Start-Process -FilePath $MysqldPath -ArgumentList "--log-error=`"$MysqlErrorLog`"" -WindowStyle Hidden

        $limite = (Get-Date).AddSeconds($MysqlTimeoutSeconds)
        while (-not (Test-TcpPort $db.Host $db.Port)) {
            if ((Get-Date) -gt $limite) {
                Write-SchedulerLog "ERROR: MySQL no respondió tras $MysqlTimeoutSeconds s. Revisa $MysqlErrorLog."
                exit 2
            }
            Start-Sleep -Seconds 1
        }
        Write-SchedulerLog 'MySQL iniciado y respondiendo.'
    }

    # En PowerShell 5.1, con 'Stop' cualquier línea de stderr de php se
    # convertiría en excepción; aquí se captura como texto y manda el código de salida.
    $ErrorActionPreference = 'Continue'
    $salida = & $PhpPath artisan schedule:run --no-interaction 2>&1 | ForEach-Object { "$_" }
    $codigo = $LASTEXITCODE
    $ErrorActionPreference = 'Stop'

    $texto = (($salida | Where-Object { $_.Trim() -ne '' }) -join [Environment]::NewLine).Trim()
    $sinTareas = $texto -match '^\s*(INFO\s+)?No scheduled commands are ready to run\.?\s*$'

    if ($codigo -ne 0) {
        Write-SchedulerLog "ERROR: schedule:run terminó con código $codigo.$([Environment]::NewLine)$texto"
    } elseif ($texto -ne '' -and -not $sinTareas) {
        Write-SchedulerLog $texto
    }

    exit $codigo
} catch {
    Write-SchedulerLog "ERROR: $($_.Exception.Message)"
    exit 1
}
