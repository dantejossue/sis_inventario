# Integración SIGA → GAPTI

GAPTI registra la actividad real de los activos TI (movimientos, mantenimientos,
bajas). SIGA es la referencia patrimonial: la integración **concilia**, no
reemplaza. Este documento describe cómo funciona después de la fase 1
(2026-11-30/12-01) y la fase 2 (2026-12-01, separación de Categoría, Marca y
Modelo, §10); el diagnóstico que las motivó está en
`docs/diagnostico-siga-2026-11-30.md`.

- **Código patrimonial = código SBN** (`SIG_PATRIMONIO.CODIGO_ACTIVO`, 12 dígitos). Es el único código patrimonial; obligatorio y validado con `^[0-9]{12}$` (`Activo::FORMATO_SBN`).
- **`codigo_siga`** = `SEC_EJEC-TIPO_MODALIDAD-SECUENCIA`: solo el código de registro del bien en SIGA. Único en `activo` (`activo_codigo_siga_unique`).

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
| Lectura de SIGA | `app/Services/Siga/SigaExtractor.php` | Una consulta a `SIG_PATRIMONIO` (+ catálogo de ítems, que pide el filtro TI); filtra qué bienes son TI. No aplica reglas de GAPTI. |
| Nombres de los códigos | `app/Services/Siga/SigaNombres.php` | Lee aparte cada catálogo de SIGA y pone al lado de cada código su nombre (§1.1). |
| Validación | `app/Services/Siga/SigaEspejoValidador.php` | Revisa la copia completa (§5). No sabe de dónde vienen las filas. |
| Escritura del espejo | `app/Services/Siga/SigaEspejo.php` | Valida y, solo si todo pasa, reemplaza la tabla en una transacción. La usará también el endpoint del extractor externo. |
| Conciliación | `app/Services/Siga/SigaSyncService.php` | Lee solo el espejo; crea o concilia cada activo; marca desaparecidos; cierra pendientes. |
| Correspondencias | `app/Services/Siga/SigaCorrespondenceResolver.php` | Traduce marca, modelo, categoría, ubicación y responsable a ids de GAPTI. Un modelo solo se devuelve si es de la marca resuelta. |
| Reglas | `app/Services/Siga/SigaReglas.php` | Familia SIGA → categoría; estado de conservación → condición; estado → situación. |
| Candado y log | `app/Services/Siga/SigaSyncRunner.php` | Evita corridas simultáneas (`Cache::lock('siga:sync')`) y registra cada corrida en `siga_sync_logs`. |
| Motivo del estado | `app/Support/EstadoSiga.php` | Explica el `estado_siga` de un activo (qué falta, qué campo choca, cuándo se vio por última vez) para la ficha, el formulario y el listado. |

### 1.1 Qué guarda el espejo (2026-12-03)

El espejo es una **copia legible** de lo que SIGA registra de cada bien TI y le sirve a GAPTI: sus datos y, al lado de cada código, el nombre de su catálogo (75 columnas). Es una zona intermedia de solo lectura: la usan `siga:sync` y el módulo Integración SIGA, nunca los módulos de negocio. Ampliarlo no cambia los activos: `siga:sync` lee las mismas columnas de siempre.

| Grupo | Columnas (código → nombre) | Catálogo SIGA |
|---|---|---|
| Identificación | código SIGA, SBN, código de barras, denominación (`descripcion`), serie, características, observaciones, observación física | — |
| Catálogo del bien | tipo de bien; grupo, clase, familia → `grupo_nombre`, `clase_nombre`, `familia_nombre`; ítem → `nombre_item`; tipo/clase/subtipo de patrimonio → `tipo_patrimonio_nombre`, `subtipo_nombre`; tipo de activo | `GRUPO_BIEN_SERV`, `CLASE_BIEN_SERV`, `FAMILIA_BIEN_SERV`, `CATALOGO_BIEN_SERV`, `SIG_TIPO_PATRIMONIO`, `SIG_SUBTIPOS_PATRIMONIO` |
| Marca y modelo | tipo de marca + marca → `marca_nombre`; modelo (texto libre) | `MARCA` |
| Estado | estado (1 vigente, 2 baja), en uso, conservación → `estado_conserv_nombre`, conservación final → `estado_conserv_fin_nombre` (6 Chatarra, 7 RAEE), `estado_conserv_baja`, ubicado en inventario físico (`flag_ubica`), fuera de la entidad (`flag_salida`) | `MP_ESTADO` |
| Baja | movimiento, causal → `causal_baja_nombre`, fecha de baja física, observación, expediente | `SIG_CAUSAL_BAJA` |
| Adquisición | fecha y valor de compra, orden, PECOSA, proveedor → `proveedor_nombre`, garantía, forma de ingreso → `forma_ingreso`, **fecha de alta**, NEA (valor y fecha) | `SIG_CONTRATISTAS`, `SIG_TIPO_MOVIMIENTO` |
| Contable | valor inicial, vida útil | — |
| Asignación en SIGA (referencia) | usuario final → `empleado_final_nombre`; ambiente → `ubicac_fisica`; sede → `sede_nombre`; centro de costo → `centro_costo_nombre`; responsable del centro de costo (`empleado`) → `empleado_nombre` | `SIG_PERSONAL`, `SIG_UBICAC_FISICA`, `SIG_SEDES`, `SIG_CENTRO_COSTO` (por año) |
| Trazabilidad | fecha de última modificación en SIGA | — |

- **Pantalla:** *Integración SIGA › Espejo SIGA* (`SigaEspejoController`, solo administradores, solo lectura). Listado con pestañas (vigentes, dados de baja, no ubicados en inventario, fuera de la entidad, sin activo en GAPTI, todos) y buscador (SBN, código SIGA, serie, marca/modelo, ambiente, usuario final por nombre o DNI, centro de costo). El detalle de un bien muestra sus datos agrupados con cada código y su nombre (`App\Support\FichaEspejoSiga`) y, al lado, cómo lo interpretan las reglas de GAPTI (categoría, condición, situación) y el activo de GAPTI con su Estado SIGA; avisa si la categoría o la serie de GAPTI difieren de SIGA.
- **Fuera del espejo:** columnas internas de SIGA (depreciación histórica, digitación, ESNI, componentes, transferencias, inmuebles); las que la UNDC no llena: compartido (nunca "S"), etiquetado (1 bien), reparación (nunca), custodia (= baja); y las que GAPTI no usa (decisión 2026-12-03, migración `depurar_siga_patrimonio_ti`): país, medidas, cuenta contable, clasificador, depreciación acumulada, tasa, fin de vida, año/mes de proceso, almacén, contrato, documento y número de ingreso, `invent_scaner` (repite `flag_ubica`), fecha de baja contable, fechas de registro y actualización.
- **Por confirmar con Control Patrimonial:** `flag_ubica` = "ubicado en el último inventario físico" (167 vigentes en 0); `estado_conserv_fin` en bienes vigentes.
- **Por qué los nombres se ponen en PHP** (`SigaNombres`) y no con joins: con ~20 joins SQL Server pedía una reserva de memoria (~14 MB) que un Express con poca RAM libre no tiene; la lectura esperaba minutos (`RESOURCE_SEMAPHORE`). Los catálogos son tablas chicas que se leen enteras y se cruzan por su llave primaria (nunca duplica filas). Un código sin fila en su catálogo deja el nombre en `null`. Los nombres se guardan sin espacios ni saltos de línea al borde (165 bienes traían el proveedor con `\r` final).
- Un test (`test_el_extractor_produce_exactamente_las_columnas_del_espejo`) comprueba que los alias de la consulta más los nombres de `SigaNombres` son exactamente las columnas del espejo.
- **Verificación al ampliarlo (2026-12-03):** 3,779 filas; todos los nombres nuevos llenos; marca, ambiente, centro de costo, ítem, usuario final y conservación de baja idénticos a la extracción anterior; `siga:sync` con 0 cambios y la misma huella de `activo` antes y después. La lectura tardó 445 s con el equipo a ~1 GB de RAM libre (SQL Server esperando disco) y 0.7 s con memoria disponible. Al depurarlo: misma verificación, 0 cambios.
- `estado_conserv_baja` sale ahora de `SIG_PATRIMONIO.ESTADO_CONSERV_FIN` (antes de `SIG_DET_MOVIM_PATRIMONIO`, cuya llave empieza por el año): mismo valor en las 489 bajas al 2026-12-03.

**Cuándo corre** (estado actual del código; lo decidido para desarrollo y producción está en §9)

- Programado: `siga:sync --extraer` a las 02:00 y 13:00 (`routes/console.php`), sin superponerse. Si la extracción falla, no concilia.
- En Windows (local) lo podría disparar el Programador de tareas (`docs/tarea-programada-windows.md`), pero **no se usa en desarrollo** (§9).
- Botón **Sincronizar ahora** (Pendientes SIGA): solo el paso 2, sobre el espejo que ya hay.
- A mano: `php artisan siga:extraer [--forzar-umbral]`, `php artisan siga:sync [--extraer]`.

## 2. Reglas de conciliación

Para condición y situación se comparan tres valores: lo que tiene GAPTI, lo que SIGA dijo la última vez (snapshot) y lo que dice ahora. **Ubicación y responsable ya no se concilian** (§11): los lleva GAPTI.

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

Categoría, marca y modelo (catálogos, §10): solo se completan si están vacíos y nunca generan conflicto. Una categoría o marca puesta a mano nunca se pisa. El modelo solo se completa si es de la marca que queda en el activo. Ya no existe el modelo de relleno "SIN MODELO": sin modelo utilizable en SIGA (vacío, "S/M") el activo queda con su marca y sin modelo; un modelo que no está en el catálogo queda como pendiente MODELO.

**`estado_siga`** (en orden de prioridad). Lo calcula `siga:sync`; el formulario lo muestra de solo lectura con su motivo (`App\Support\EstadoSiga`), igual que la ficha y el listado (badge "SIGA: …" con el motivo al pasar el mouse).

| Valor | Etiqueta | Cuándo | Motivo que se muestra |
|---|---|---|---|
| `NO_ENCONTRADO_EN_SIGA` | No encontrado en SIGA | El bien ya no está en el espejo (§5). | Fecha en que se vio por última vez. |
| `BAJA_EN_SIGA` | Dado de baja en SIGA: registrar la baja | SIGA lo tiene de baja y GAPTI no (§4). | Enlace a Bajas de Equipos. |
| `PENDIENTE_ACTUALIZACION` | Pendiente de actualización | Conflicto real entre GAPTI y SIGA. | Campos que difieren, con el valor de GAPTI y el de SIGA. |
| `OBSERVADO` | **Datos incompletos** | Vigente **sin categoría o sin marca**. El modelo es opcional: uno sin resolver deja su pendiente MODELO pero no cambia el estado. | "Falta: marca" / "Falta: categoría". |
| `REGISTRADO` | Registrado | Vigente con categoría y marca. **Los dados de baja cuentan siempre como REGISTRADO.** | — |
| `NO_APLICA` | No aplica | Activo sin relación con SIGA. | — |

El valor interno `OBSERVADO` se rotula "Datos incompletos" para no confundirlo con la **situación** Observado (propuesta de baja en curso), que es otra cosa.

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
2. Cada fila trae exactamente las 75 columnas del espejo (todas menos `codigo_siga`, que calcula MySQL, y `extraido_en`).
3. Columnas obligatorias no vacías: `sec_ejec`, `tipo_modalidad`, `secuencia`, `codigo_activo`, `estado`.
4. Código SBN de 12 dígitos.
5. `codigo_siga` sin repetir.
6. Al menos el **95 %** de las filas del espejo actual. `siga:extraer --forzar-umbral` salta solo esta comprobación y deja en el log las filas de la copia, las del espejo y el porcentaje.

Un rechazo: `siga:extraer` termina con error (y `siga:sync --extraer` no concilia), queda en `storage/logs/laravel.log`, se envía la salida a `SIGA_SYNC_ALERT_EMAIL` si está configurado, y la pantalla de pendientes muestra el aviso hasta la siguiente copia aceptada.

## 6. Formulario de activos e importación Excel

- **Categoría → marca → modelo** (en cascada): la categoría es obligatoria y la decide el activo (elegir un modelo no la cambia); la marca es obligatoria, salvo en el activo que ya no la tenía (SIGA sin marca); el modelo es opcional y solo se ofrecen los de la marca elegida, primero los que sugieren la categoría del activo.
- **Código patrimonial**: SBN de 12 dígitos.
- **Código SIGA**: no puede repetirse.
- En un activo **vinculado a SIGA** (`Activo::vinculadoASiga()`: tiene snapshot de la sincronización), el código patrimonial y el código SIGA son de **solo lectura**: `siga:sync` los usa para reconocer el bien; lo enviado se ignora. Un activo manual con un código SIGA escrito a mano aún no está vinculado y se puede corregir.
- **Estado SIGA**: de solo lectura, con su motivo (§2).
- **Código interno**: si falta, se genera al crear el activo: `TI-` + `id_activo` con 6 dígitos (`TI-032850`); si ese código ya existe, se agrega `-2`, `-3`… Opcional al crear, obligatorio al editar.
- **Número de serie**: normalización y lista de series no válidas en `App\Support\NumeroSerie` (vacía, `S/N`, `SN`, `SIN SERIE`, `-`, `0`, `S/S`). En activos de SIGA la serie no es obligatoria ni única; si otro activo tiene la misma serie normalizada y válida, se **avisa** (al abrir la edición y al guardar), sin bloquear: hay kits y combos que comparten serie.
- **Ficha técnica**: se muestra según la categoría del activo; editar nunca la borra, aunque la categoría deje de requerirla.

**Importación Excel** (misma lógica): columnas `CATEGORIA` y `MARCA` obligatorias, `MODELO` opcional y de esa marca; `CODIGO_PATRIMONIAL` validado como SBN; `CODIGO_INTERNO` opcional (se genera); `NUMERO_SERIE` obligatoria salvo si la fila trae `CODIGO_SIGA`; una serie repetida **se importa con aviso**; un `CODIGO_SIGA` repetido se rechaza. La plantilla trae el desplegable de categorías (hoja oculta `Listas`), SBN y DNI como texto, y en *Instrucciones* las categorías, marcas y marca/modelo con su categoría sugerida.

**Exportación Excel**: categoría y marca del activo; modelo opcional.

**Diferencia que queda**: en el formulario, un activo **manual** (sin `codigo_siga`) todavía exige una serie no repetida; la importación solo avisa.

## 7. Casos de prueba

Las pruebas corren sobre la BD **`gapti_test`** (`phpunit.xml`); `tests/TestCase.php` aborta si la conexión no apunta a una BD `*_test`, y la conexión `siga` apunta a una BD inexistente. `tests/Concerns/EscenarioSiga.php` arma catálogos, filas del espejo y corridas.

| Archivo | Qué cubre |
|---|---|
| `tests/Feature/BaseDatosPruebasTest.php` | Aislamiento de la BD de pruebas. |
| `tests/Feature/ProgramacionSigaTest.php` | Programación de `siga:sync --extraer`. |
| `tests/Feature/Siga/SnapshotSigaTest.php` | Línea base del snapshot y conflictos. |
| `tests/Feature/Siga/UbicacionResponsableGaptiTest.php` | Bien nuevo con responsable y "Por ubicar"; SIGA no cambia ubicación ni responsable después del alta (§11). |
| `tests/Feature/Siga/UbicacionPorCodigoTest.php` | Resolución por código, desempate, cierre y reapertura de pendientes, `siga:codigos-ubicacion`. |
| `tests/Feature/Siga/PendientesUbicacionTest.php` | Pantalla de pendientes: asociar o crear en cualquier sede. |
| `tests/Feature/Siga/CategoriaTabletaTest.php` | Categoría Tableta con ficha. |
| `tests/Feature/Siga/BajasSigaTest.php` | `BAJA_EN_SIGA`, bajas como REGISTRADO, ejecutar la baja. |
| `tests/Feature/ListadoActivosTest.php` | KPI sin bajas y filtros del listado. |
| `tests/Feature/Siga/BienesDesaparecidosTest.php` | `NO_ENCONTRADO_EN_SIGA`. |
| `tests/Feature/Siga/SigaEspejoValidadorTest.php`, `SigaEspejoTest.php` | Validación del espejo, umbral, `--forzar-umbral`, aviso de rechazo. |
| `tests/Feature/Activos/CodigoInternoTest.php`, `tests/Unit/NumeroSerieTest.php`, `tests/Feature/Activos/EditarActivoSigaTest.php` | Formulario de edición: código interno, serie, categoría, marca, modelo, ficha y SBN de solo lectura. |
| `tests/Feature/Activos/RegistrarActivoTest.php` | Alta en cascada, SBN de 12 dígitos, `codigo_siga` único. |
| `tests/Feature/Activos/ExcelActivosTest.php` | Importación (CATEGORIA/MARCA/MODELO, SBN, avisos de serie, `CODIGO_SIGA` repetido), plantilla y exportación. |
| `tests/Feature/Catalogos/MarcaDelActivoTest.php` | FK compuesta, CHECK, RESTRICT, unicidad del modelo por marca y de `codigo_siga`. |
| `tests/Feature/Catalogos/PantallasConMarcaTest.php` | Pantallas con marca sin modelo y reglas del catálogo de modelos. |
| `tests/Feature/Siga/MarcaSigaTest.php` | Sync sin relleno, conciliación de marca/modelo, REGISTRADO = categoría + marca, GCS. |
| `tests/Feature/Siga/MotivoEstadoSigaTest.php` | Motivo del Estado SIGA en ficha, formulario y listado; el formulario no lo cambia. |

```bash
php artisan test
```

## 8. Pendiente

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

## 10. Fase 2: Categoría, Marca y Modelo separados (2026-12-01)

**Modelo de datos** (migración `2026_12_01_000001_separar_marca_de_modelo`):

- `activo.id_marca` es un dato propio del activo (FK a `marca`).
- `activo.id_modelo` es opcional y, si existe, debe ser de esa marca: FK compuesta `activo(id_modelo, id_marca) → modelo(id_modelo, id_marca)` (requiere `UNIQUE modelo(id_modelo, id_marca)`) más `CHECK (id_modelo IS NULL OR id_marca IS NOT NULL)`. Las FK son **RESTRICT** (MySQL no admite un CHECK sobre columnas con FK en CASCADE/SET NULL): no se puede borrar un modelo ni una marca en uso, ni cambiar la marca de un modelo con activos (el catálogo lo avisa).
- `activo.id_categoria` es **la** categoría (`Activo::categoriaEfectiva()` devuelve solo la propia). `modelo.id_categoria` es solo una sugerencia para el formulario.
- Modelo único por `(id_marca, nombre)`.
- `Activo::marcaModelo()` da "HP PRODESK 400", o solo "HP" sin modelo. Si se guarda un activo con modelo y sin marca, o si solo cambia el modelo, la marca se toma del modelo.
- Marca **GCS** creada (`2026_12_01_000002`). `UNIQUE activo.codigo_siga` (`2026_12_01_000003`).

**Migración de datos y cifras en `gapti`** (respaldos `C:\laragon\www\respaldos\gapti-2026-12-01-pre-fase2-*.sql`):

| | Antes | Después |
|---|---:|---:|
| Activos | 3,779 | 3,779 |
| Con categoría | 3,779 | 3,779 |
| Con marca | 3,645 | **3,646** (+ GCS) |
| Con modelo | 3,645 (553 eran el relleno "SIN MODELO") | **3,092** (todos reales) |
| Modelos | 819 (56 rellenos) | **763** (0 rellenos) |
| Estado SIGA "Datos incompletos" (`OBSERVADO`) | 595 | **123** (todos "Falta: marca": SIGA trae "SIN MARCA" o "S/M") |
| `REGISTRADO` | 3,184 | 3,656 |
| Exportación sin categoría | 796 | 0 |
| Pendientes abiertos | MARCA GCS | MODELO `PC27I712D1` (de GCS) |

Verificaciones: cada activo conserva la misma marca y el mismo modelo visibles (checksum), los datos operativos no cambian (checksum de ubicación, responsable, condición, situación, categoría y códigos), el `down()` deja la BD idéntica a la de antes, y `siga:sync` después de la migración: 3,779 filas, 0 cambios, 0 conflictos, 0 errores, ningún relleno nuevo.

## 11. Ubicación y responsable los lleva GAPTI (2026-12-05)

**Por qué.** En el SIGA la ubicación es poco fiable para TI. De los 3,290 bienes vigentes del espejo:

| Cómo está ubicado en SIGA | Bienes | % |
|---|---|---|
| Ambiente de código actual (`COD_UBICAC` = sede; nombre y código coinciden en la sede) | 1,369 | 42 % |
| "Toda la sede" (`TIPO_UBICAC` = 0: Sede Hualcará 670, Principal San Luis 381, San Agustín 182…) | 1,245 | 38 % |
| Códigos antiguos de nombre libre | 675 | 20 % |

Además 79 nombres de ambiente tienen huecos o errores de tipeo, y la `SEDE` del bien es la del centro de costo, no la física. Las ubicaciones actuales de GAPTI (252, planas, sin jerarquía) son copia de ese texto y tienen 38 ambientes repetidos en 82 filas (uno por sede administrativa).

**Regla.**

- **Bien nuevo:** entra con el **responsable** de SIGA (`EMPLEADO_FINAL`, por DNI) y **sin ubicación** ("Por ubicar"). La ubicación la fija la OTI al entregar o instalar el bien (movimiento o edición).
- **Después del alta:** SIGA no cambia ni la ubicación ni el responsable, y una diferencia no es conflicto. Lo que SIGA diga queda en el snapshot como referencia (`id_ubicacion_siga`, `id_responsable_siga`, el texto en `raw_siga`).
- **Única excepción:** si al dar de alta el DNI no tenía colaborador en GAPTI (pendiente COLABORADOR), el responsable se completa **una vez**, cuando se resuelve. Si la línea base ya tenía a alguien, un vacío en GAPTI (p. ej. una baja) no se vuelve a llenar.
- La resolución por código (§3) y los pendientes UBICACION siguen funcionando, pero solo alimentan la referencia "según SIGA".
- Los bienes que ya existían conservan su ubicación (vino de la carga inicial, con los mismos problemas): se corrige con el inventario físico desde GAPTI.

**Pantallas.**

- Ficha: "Por ubicar" con "Según SIGA: …" (texto del ambiente) como referencia.
- Listado: la columna Sede muestra "Por ubicar"; el filtro Sede tiene la opción "Por ubicar (sin ubicación)" (sin filtro nuevo).
- Formulario de edición: responsable y ubicación son opcionales **solo si el bien aún no los tiene**; si ya los tiene, no se pueden quitar.

**Verificación en `gapti`:** `siga:sync` 3,779 filas, 0 cambios, misma huella de ubicación/responsable/condición/situación/estado de los 3,779 activos; un bien nuevo simulado (transacción revertida) entró con responsable, sin ubicación y REGISTRADO.

**Siguiente:** catálogo de ubicaciones propio de GAPTI con jerarquía (sede → pabellón/piso → ambiente), armado por la OTI; el módulo Ubicaciones ya soporta ubicación superior.
