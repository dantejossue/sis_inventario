# Integración SIGA → GAPTI

GAPTI registra la actividad real de los activos TI (movimientos, mantenimientos,
bajas). SIGA es la referencia patrimonial: la integración **concilia**, no
reemplaza. Este documento describe cómo funciona después de la fase 1
(2026-11-30/12-01); el diagnóstico que la motivó está en
`docs/diagnostico-siga-2026-11-30.md`.

- **Código patrimonial = código SBN** (`SIG_PATRIMONIO.CODIGO_ACTIVO`, 12 dígitos). Es el único código patrimonial.
- **`codigo_siga`** = `SEC_EJEC-TIPO_MODALIDAD-SECUENCIA`: solo el código de registro del bien en SIGA.

## 1. Flujo

```
SQL Server SIGA (solo lectura)
   │  (1) siga:extraer   SigaExtractor lee  ──►  SigaEspejo valida + reemplaza
   ▼
siga_patrimonio_ti  (espejo en MySQL)
   │  (2) siga:sync      SigaSyncService (+ SigaCorrespondenceResolver, SigaReglas)
   ▼
activo  +  siga_asset_snapshots (lo último que dijo SIGA)  +  siga_pendientes (lo que no se pudo resolver)
```

| Pieza | Archivo | Qué hace |
|---|---|---|
| Lectura de SIGA | `app/Services/Siga/SigaExtractor.php` | Una consulta a `SIG_PATRIMONIO` con sus catálogos; filtra qué bienes son TI. No aplica reglas de GAPTI. |
| Validación | `app/Services/Siga/SigaEspejoValidador.php` | Revisa la copia completa (§5). No sabe de dónde vienen las filas. |
| Escritura del espejo | `app/Services/Siga/SigaEspejo.php` | Valida y, solo si todo pasa, reemplaza la tabla en una transacción. La usará también el endpoint del extractor externo. |
| Conciliación | `app/Services/Siga/SigaSyncService.php` | Lee solo el espejo; crea o concilia cada activo; marca desaparecidos; cierra pendientes. |
| Correspondencias | `app/Services/Siga/SigaCorrespondenceResolver.php` | Traduce marca, modelo, categoría, ubicación y responsable a ids de GAPTI. |
| Reglas | `app/Services/Siga/SigaReglas.php` | Familia SIGA → categoría; estado de conservación → condición; estado → situación. |
| Candado y log | `app/Services/Siga/SigaSyncRunner.php` | Evita corridas simultáneas (`Cache::lock('siga:sync')`) y registra cada corrida en `siga_sync_logs`. |

**Cuándo corre** (estado actual del código; lo decidido para desarrollo y producción está en §9)

- Programado: `siga:sync --extraer` a las 02:00 y 13:00 (`routes/console.php`), sin superponerse. Si la extracción falla, no concilia.
- En Windows (local) lo podría disparar el Programador de tareas (`docs/tarea-programada-windows.md`), pero **no se usa en desarrollo** (§9).
- Botón **Sincronizar ahora** (Pendientes SIGA): solo el paso 2, sobre el espejo que ya hay.
- A mano: `php artisan siga:extraer [--forzar-umbral]`, `php artisan siga:sync [--extraer]`.

## 2. Reglas de conciliación

Para ubicación, responsable, condición y situación se comparan tres valores: lo que tiene GAPTI, lo que SIGA dijo la última vez (snapshot) y lo que dice ahora.

| Situación | Resultado |
|---|---|
| SIGA no trae un valor resoluble (NULL) | No se toca GAPTI **ni la línea base del snapshot** (se conserva el valor anterior). `raw_siga` sí guarda lo que SIGA trajo. |
| GAPTI ya coincide con SIGA | Nada. |
| GAPTI está vacío | Se completa con SIGA. |
| Sin línea base (activo sin snapshot o campo del snapshot en NULL) | Se respeta GAPTI, sin conflicto; el valor de SIGA queda como línea base. |
| Solo cambió GAPTI | Se respeta GAPTI (va adelantado a SIGA). |
| Solo cambió SIGA | Se actualiza GAPTI automáticamente. |
| Cambiaron los dos, distinto | Conflicto: `estado_siga = PENDIENTE_ACTUALIZACION`; GAPTI no se pisa. Se mantiene hasta que coincidan. |
| SIGA da de baja un activo vigente en GAPTI | **No se aplica**: ver §4. |

Categoría y modelo: solo se completan si están vacíos (el modelo genérico "SIN MODELO" cuenta como vacío). Una categoría puesta a mano nunca se pisa.

**`estado_siga`** (en orden de prioridad):

| Valor | Cuándo |
|---|---|
| `NO_ENCONTRADO_EN_SIGA` | El bien ya no está en el espejo (§5). |
| `BAJA_EN_SIGA` | SIGA lo tiene de baja y GAPTI no (§4). |
| `PENDIENTE_ACTUALIZACION` | Conflicto real entre GAPTI y SIGA. |
| `OBSERVADO` | Vigente con catálogo por resolver: sin categoría, sin modelo o con "SIN MODELO". |
| `REGISTRADO` | Todo resuelto. **Los dados de baja cuentan siempre como REGISTRADO.** |
| `NO_APLICA` | Activo sin relación con SIGA. |

Un activo con borrado lógico (`deleted_at`) no se toca: solo se refresca su snapshot.

**Pendientes** (`siga_pendientes`): cada valor que no se pudo resolver (categoría, marca, modelo, ubicación, colaborador) queda para resolverlo a mano en *Integración SIGA › Pendientes de conciliación* (asociar a una fila existente, crear una nueva o ignorar).

- Al terminar una corrida **completa y sin filas con error**, los pendientes que ya no aparecieron se cierran solos (`RESUELTO` sin destino, con auditoría). Si vuelven a aparecer se reabren. Los `IGNORADO` no cambian.
- `veces_visto` suma una vez por fila y por corrida: no es el número de bienes.

## 3. Ubicaciones por código SIGA

En SIGA el ambiente se identifica por `TIPO_UBICAC + COD_UBICAC` (PK de `SIG_UBICAC_FISICA`, única en todo el SIGA) y **no pertenece a ninguna sede**; la `SEDE` es un dato del bien y a veces contradice el propio ambiente. Por eso:

- `ubicaciones.codigo_siga` = `"TIPO-COD"` (no único: un mismo ambiente puede estar en varias sedes de GAPTI). Se rellena con `php artisan siga:codigos-ubicacion [--dry-run]`, que compara el nombre de la ubicación con el texto del ambiente en el espejo, nunca sobrescribe y lista los textos con más de un código para resolverlos a mano.
- `resolverUbicacion`:
  1. un solo candidato con ese código → ese;
  2. varios → la ubicación actual del activo, si está entre ellos;
  3. un alias resuelto a mano para ese código;
  4. si no, pendiente con `valor_origen` = texto del ambiente y `contexto` = código.
- La sede del bien en SIGA solo se guarda como referencia en `siga_asset_snapshots.id_sede_siga`; no resuelve ni se concilia.
- En la pantalla de pendientes, una ubicación se puede **asociar a una de cualquier sede** (primero las que ya tienen el código) o **crear eligiendo la sede**; en ambos casos la ubicación queda con el código SIGA.

## 4. Bajas

- Un bien que **llega ya de baja** de SIGA se crea `DADO_DE_BAJA` (como historia, conserva su vínculo con SIGA).
- Si SIGA **da de baja un activo vigente** en GAPTI, la situación no cambia: el activo queda en `BAJA_EN_SIGA` en cada corrida hasta que la OTI registre y ejecute la baja en **Bajas de Equipos**; al ejecutarla vuelve a `REGISTRADO`. La condición física se sigue conciliando.
- El listado de activos muestra por defecto solo los vigentes: el filtro **Situación** arranca en *Vigentes (sin bajas)*; *Dado de baja* muestra solo las bajas y *Todas (con bajas)*, todo. El subtítulo "N dados de baja" de la tarjeta Observados aplica *Dado de baja*. El KPI *Total activos* solo cuenta vigentes. El filtro **Estado SIGA** permite encontrar los `BAJA_EN_SIGA`.

## 5. Bienes que desaparecen y validación del espejo

**Desaparecidos**: al final de cada corrida, los activos con snapshot cuyo bien ya no está en el espejo quedan en `NO_ENCONTRADO_EN_SIGA`. Nunca se dan de baja ni cambian de situación; si el bien vuelve, la marca se limpia en esa misma corrida.

**Validación** (`SigaEspejoValidador`): una copia se acepta solo si pasa **todas** las comprobaciones; si falla una, se rechaza entera y el espejo queda como estaba (descartar filas sueltas las haría aparecer como desaparecidas).

1. No viene vacía.
2. Cada fila trae exactamente las 39 columnas del espejo (todas menos `codigo_siga`, que calcula MySQL, y `extraido_en`).
3. Columnas obligatorias no vacías: `sec_ejec`, `tipo_modalidad`, `secuencia`, `codigo_activo`, `estado`.
4. Código SBN de 12 dígitos.
5. `codigo_siga` sin repetir.
6. Al menos el **95 %** de las filas del espejo actual. `siga:extraer --forzar-umbral` salta solo esta comprobación y deja en el log las filas de la copia, las del espejo y el porcentaje.

Un rechazo: `siga:extraer` termina con error (y `siga:sync --extraer` no concilia), queda en `storage/logs/laravel.log`, se envía la salida a `SIGA_SYNC_ALERT_EMAIL` si está configurado, y la pantalla de pendientes muestra el aviso hasta la siguiente copia aceptada.

## 6. Formulario de edición de activos

- **Código interno**: si falta, se genera al crear el activo: `TI-` + `id_activo` con 6 dígitos (`TI-032850`); si ese código ya existe, se agrega `-2`, `-3`… Opcional al crear, obligatorio al editar.
- **Número de serie**: normalización y lista de series no válidas en `App\Support\NumeroSerie` (vacía, `S/N`, `SN`, `SIN SERIE`, `-`, `0`, `S/S`). En activos de SIGA la serie no es obligatoria ni única; si otro activo tiene la misma serie normalizada y válida, se **avisa** (al abrir la edición y al guardar), sin bloquear: hay kits y combos que comparten serie.
- **Categoría**: al editar, el activo conserva su categoría; solo toma la del modelo si se elige otro modelo con categoría o si no tenía.
- **Ficha técnica**: editar nunca la borra.
- **Modelo**: obligatorio, salvo para el activo que ya no tenía modelo (SIGA sin marca).

## 7. Casos de prueba

Las pruebas corren sobre la BD **`gapti_test`** (`phpunit.xml`); `tests/TestCase.php` aborta si la conexión no apunta a una BD `*_test`, y la conexión `siga` apunta a una BD inexistente. `tests/Concerns/EscenarioSiga.php` arma catálogos, filas del espejo y corridas.

| Archivo | Qué cubre |
|---|---|
| `tests/Feature/BaseDatosPruebasTest.php` | Aislamiento de la BD de pruebas. |
| `tests/Feature/ProgramacionSigaTest.php` | Programación de `siga:sync --extraer`. |
| `tests/Feature/Siga/SnapshotSigaTest.php` | Línea base del snapshot y conflictos. |
| `tests/Feature/Siga/UbicacionPorCodigoTest.php` | Resolución por código, desempate, cierre y reapertura de pendientes, `siga:codigos-ubicacion`. |
| `tests/Feature/Siga/PendientesUbicacionTest.php` | Pantalla de pendientes: asociar o crear en cualquier sede. |
| `tests/Feature/Siga/CategoriaTabletaTest.php` | Categoría Tableta con ficha. |
| `tests/Feature/Siga/BajasSigaTest.php` | `BAJA_EN_SIGA`, bajas como REGISTRADO, ejecutar la baja. |
| `tests/Feature/ListadoActivosTest.php` | KPI sin bajas y filtros del listado. |
| `tests/Feature/Siga/BienesDesaparecidosTest.php` | `NO_ENCONTRADO_EN_SIGA`. |
| `tests/Feature/Siga/SigaEspejoValidadorTest.php`, `SigaEspejoTest.php` | Validación del espejo, umbral, `--forzar-umbral`, aviso de rechazo. |
| `tests/Feature/Activos/CodigoInternoTest.php`, `tests/Unit/NumeroSerieTest.php`, `tests/Feature/Activos/EditarActivoSigaTest.php` | Formulario de edición: código interno, serie, modelo, categoría y ficha. |

```bash
php artisan test
```

## 8. Pendiente (fase 2 en adelante)

- Separación Categoría / Marca / Modelo (y abrir el modelo opcional a todos los activos).
- Endpoint que reciba la copia desde un extractor externo (usará `SigaEspejo::reemplazar`) y el resto de la arquitectura de producción decidida en §9.
- Servidor Docker: variables `MAIL_*` en `compose.yaml` y los 12 hallazgos de seguridad. (Con lo decidido en §9, el servidor de GAPTI no necesita `sqlsrv` ni `SIGA_*`: no se conecta al SIGA.)
- Verificación en campo y QR (3 731 activos sin `qr_token`).
- Fase 3: botón "Actualizar desde SIGA" (§9.3).

## 9. Decisiones de ejecución por entorno (2026-12-01)

Decisiones tomadas; **aún no implementadas** salvo donde se indica.

### 9.1 Desarrollo

- **No se usa** la tarea de Windows que corre `schedule:run` cada minuto (`docs/tarea-programada-windows.md` queda solo como referencia).
- La sincronización se ejecuta **a mano**, para demostrar el flujo:
  - `php artisan siga:extraer` — solo copia el SIGA al espejo;
  - `php artisan siga:sync` — solo concilia desde el espejo;
  - `php artisan siga:sync --extraer` — los dos pasos seguidos.

### 9.2 Producción

```
Máquina del SIGA                                Servidor de GAPTI (Docker)
────────────────                                ──────────────────────────
Tarea de Windows 02:00 y 13:00
  └─ extractor aparte
       lee SQL Server SIGA
       └─ POST HTTPS + token ──────────────►  endpoint de recepción
                                                 └─ SigaEspejo / SigaEspejoValidador
                                                      └─ siga_patrimonio_ti (espejo)
                                               contenedor scheduler (schedule:work)
                                                 └─ siga:sync  (sin --extraer)
```

- **En la máquina del SIGA**: una tarea de Windows a horas fijas (**02:00 y 13:00**) ejecuta un **extractor aparte** (fuera de GAPTI) que lee el SIGA y envía la copia a GAPTI por un **endpoint HTTPS autenticado con token**.
- **El endpoint** valida y escribe con `SigaEspejo` / `SigaEspejoValidador`: las mismas reglas de §5 (rechazo total, umbral 95 %).
- **En el servidor de GAPTI**: `siga:sync` **sin `--extraer`**, disparado por un **contenedor scheduler** que corre `schedule:work`.
- **GAPTI nunca se conecta al SIGA.**

Implica, al implementarlo: separar la programación por entorno (en producción el scheduler no debe llamar a `siga:extraer`), definir el horario de `siga:sync` respecto a la llegada de la copia, el endpoint con su token y el contenedor scheduler en `compose.yaml`.

### 9.3 A futuro (fase 3): botón "Actualizar desde SIGA"

- Hoy el botón **Sincronizar ahora** solo concilia el espejo que ya hay.
- Como en producción GAPTI no lee el SIGA, un botón que traiga datos frescos **no puede extraer directamente**: debería dejar una **solicitud** que el extractor revise y atienda en su siguiente consulta (o un mecanismo equivalente).
- Se evalúa en la fase 3.
