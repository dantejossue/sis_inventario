# Tarea programada de GAPTI en Windows (local)

La sincronización SIGA → GAPTI (`siga:sync --extraer`, a las 02:00 y 13:00) la
dispara el programador de Laravel, que necesita que algo ejecute
`php artisan schedule:run` **cada minuto**. En Windows ese "algo" es el
Programador de tareas, que llama a
[`scripts/windows/gapti-schedule-run.ps1`](../scripts/windows/gapti-schedule-run.ps1).

## Qué hace el script

1. Entra a la carpeta del proyecto.
2. Comprueba que MySQL responda en el `DB_HOST`/`DB_PORT` del `.env`. El MySQL de
   Laragon solo arranca al abrir Laragon; si no responde (p. ej. no hay sesión
   iniciada), el script lo inicia con la misma línea de comandos que usa
   Laragon y espera hasta 30 s. **Lo anota en `storage/logs/scheduler.log`**
   ("MySQL no respondía…" y "MySQL iniciado y respondiendo").
3. Ejecuta `php artisan schedule:run`.
4. Escribe en `storage/logs/scheduler.log` solo cuando pasó algo (una tarea
   corrió, hubo un error o tuvo que arrancar MySQL). Los minutos sin tareas no
   dejan rastro.
5. Termina con el código de salida de artisan (0 = bien), que el Programador de
   tareas muestra como "Resultado de la última ejecución".

Parámetros (todos opcionales): `-ProjectPath`, `-PhpPath`, `-MysqldPath`,
`-MysqlErrorLog`, `-MysqlTimeoutSeconds`. Si Laragon cambia de versión de PHP o
MySQL, actualiza `-PhpPath`/`-MysqldPath` en la acción de la tarea.

## Requisitos

- **Cuenta de la tarea = tu usuario de Windows, con su contraseña guardada.**
  La conexión a SIGA usa autenticación de Windows (`SIGA_DB_USERNAME` vacío),
  así que la tarea no puede correr como SYSTEM. Es la contraseña de Windows,
  **no el PIN** (si inicias sesión con cuenta Microsoft, es la de esa cuenta).
- SQL Server Express (`MSSQL$SQLEXPRESS`) es un servicio automático: arranca solo.
- **El equipo debe estar encendido** a las 02:00 y 13:00. La tarea despierta al
  equipo si está suspendido (`WakeToRun`), pero no si está apagado o hibernado
  sin temporizadores de activación. El programador de Laravel **no recupera
  corridas perdidas**: si se perdió una, ejecútala a mano con
  `php artisan siga:sync --extraer`.
- Opcional, para recibir avisos de fallo: `SIGA_SYNC_ALERT_EMAIL` y un `MAIL_*`
  real en `.env` (ver los comentarios en `.env.example`).

## Registrar la tarea

En **PowerShell como administrador** (Windows PowerShell 5.1 o PowerShell 7):

```powershell
$proyecto = 'C:\laragon\www\sis_inventario'
$script   = "$proyecto\scripts\windows\gapti-schedule-run.ps1"

$accion = New-ScheduledTaskAction -Execute 'powershell.exe' `
    -Argument "-NoProfile -NonInteractive -ExecutionPolicy Bypass -File `"$script`"" `
    -WorkingDirectory $proyecto

# Cada minuto, sin fecha de término.
$disparador = New-ScheduledTaskTrigger -Once -At (Get-Date).Date `
    -RepetitionInterval (New-TimeSpan -Minutes 1)

$opciones = New-ScheduledTaskSettingsSet `
    -StartWhenAvailable -WakeToRun `
    -MultipleInstances IgnoreNew `
    -ExecutionTimeLimit (New-TimeSpan -Minutes 30) `
    -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries

$cred = Get-Credential -UserName "$env:USERDOMAIN\$env:USERNAME" `
    -Message 'Contraseña de Windows (no el PIN) para ejecutar la tarea sin sesión iniciada'

# -User + -Password = "Ejecutar tanto si el usuario inició sesión como si no".
Register-ScheduledTask -TaskPath '\GAPTI\' -TaskName 'schedule-run' `
    -Description 'GAPTI: php artisan schedule:run cada minuto (siga:sync --extraer 02:00 y 13:00)' `
    -Action $accion -Trigger $disparador -Settings $opciones `
    -User $cred.UserName -Password $cred.GetNetworkCredential().Password `
    -RunLevel Limited
```

Queda en el Programador de tareas bajo **Biblioteca > GAPTI > schedule-run**.

## Comprobar que funciona

```powershell
Start-ScheduledTask -TaskPath '\GAPTI\' -TaskName 'schedule-run'
Get-ScheduledTaskInfo -TaskPath '\GAPTI\' -TaskName 'schedule-run' |
    Select-Object LastRunTime, LastTaskResult, NextRunTime
```

- `LastTaskResult = 0`: bien. Fuera de las 02:00/13:00 no corre ninguna tarea y
  `scheduler.log` no cambia; es lo esperado.
- Para ver una corrida real, espera a las 13:00 o ejecuta
  `php artisan siga:sync --extraer` a mano.
- `Get-Content storage\logs\scheduler.log -Tail 20` muestra lo que hizo.

**Probar el arranque de MySQL:** detén MySQL desde Laragon (Stop) y espera un
minuto. En `scheduler.log` deben aparecer "MySQL no respondía…" y "MySQL
iniciado y respondiendo", y la página de GAPTI debe volver a cargar. Si luego
Laragon avisa que el puerto 3306 está ocupado, es ese MySQL: puedes dejarlo
(Laragon lo usa igual) o detenerlo desde Laragon.

## Si cambias la contraseña de tu usuario de Windows

La tarea guarda una copia de la contraseña. Al cambiarla en Windows, la tarea
**deja de ejecutarse** y `LastTaskResult` pasa a `-2147023570` (0x8007052E,
"nombre de usuario o contraseña incorrectos"); en el historial aparece "Error de
inicio de sesión". Actualízala con:

```powershell
# PowerShell como administrador
$cred = Get-Credential -UserName "$env:USERDOMAIN\$env:USERNAME" -Message 'Nueva contraseña de Windows'
Set-ScheduledTask -TaskPath '\GAPTI\' -TaskName 'schedule-run' `
    -User $cred.UserName -Password $cred.GetNetworkCredential().Password
```

O desde la interfaz: Programador de tareas > GAPTI > `schedule-run` >
Propiedades > **Aceptar** (sin cambiar nada); Windows pide la contraseña y la
vuelve a guardar.

Después, `Start-ScheduledTask` y `Get-ScheduledTaskInfo` (arriba) para confirmar
que `LastTaskResult` vuelve a 0.

## Desactivar o quitar la tarea

```powershell
Disable-ScheduledTask    -TaskPath '\GAPTI\' -TaskName 'schedule-run'   # pausar
Enable-ScheduledTask     -TaskPath '\GAPTI\' -TaskName 'schedule-run'   # reanudar
Unregister-ScheduledTask -TaskPath '\GAPTI\' -TaskName 'schedule-run' -Confirm:$false   # borrar
```

## Historial

Por defecto el historial de tareas de Windows está apagado. Para activarlo:
Programador de tareas > panel derecho > **Habilitar el historial de todas las
tareas**. De todos modos, lo importante queda en `storage/logs/scheduler.log`
y `storage/logs/laravel.log`.
