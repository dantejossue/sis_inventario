# Diagnóstico de la integración SIGA → GAPTI (2026-11-30)

Alcance: **solo análisis**. No se modificó código, migraciones ni datos. Las cifras salen de la BD local `gapti` (MySQL 8.4, Laragon) y de la copia local de SIGA `SIGA_1372` (SQL Server Express), consultada en solo lectura.

Convenciones:

- **Código patrimonial** = código SBN (`SIG_PATRIMONIO.CODIGO_ACTIVO`, 12 dígitos). Es el único código patrimonial.
- **codigo_siga** = `SEC_EJEC-TIPO_MODALIDAD-SECUENCIA`, el código de registro del SIGA.
- Sedes GAPTI (`sedes.id_sede` → `codigo_siga_sede`):

  | id_sede | Sede | Código SIGA |
  |---|---|---|
  | 1 | San Agustín | 1-547 |
  | 2 | Hualcará | 7-547 |
  | 3 | Casa de la Cultura | 2-547 |
  | 4 | Fundo Don Luis | 6-547 |
  | 5 | Lunahuaná | 5-547 |

- En este informe solo hay conteos: ningún nombre de persona ni DNI.

---

## Resumen

1. **El espejo tiene 38 días.** La última extracción fue el 23-oct. En local no hay ninguna tarea programada que corra `schedule:run`, y el servidor de pruebas no tiene la integración (corre `main`, sin los 13 commits).
2. **Las 101 ubicaciones pendientes afectan a 1,012 bienes vigentes.** La causa es de diseño: en SIGA los ambientes **no pertenecen a ninguna sede** (`TIPO_UBICAC + COD_UBICAC` es la clave primaria y es único en todo el SIGA). En cambio, GAPTI los ata a una sede y los busca por *sede + texto*.
   - Simulación: se resuelven **101/101 sin mover ningún activo**: 80 directos y 21 desempatando por la ubicación donde ya está el activo.
   - Antes hay que corregir el snapshot, que guardó `NULL` y perdió la línea base de esos 1,012 bienes.
3. **El formulario de edición no deja guardar casi ningún activo traído de SIGA:**
   - Exige `codigo_interno`, que les falta a 3,778 de 3,779.
   - Exige una serie única: 410 activos tienen la serie cruda repetida.
   - Exige un modelo: 134 no tienen.
   - Si el modelo tiene categoría, se la impone al activo y puede borrarle la ficha técnica.
4. **Los 489 bienes de baja** se crearon directamente como `DADO_DE_BAJA` y se muestran por defecto en el listado y en el KPI "Total activos". Ningún pendiente depende *solo* de ellos.
5. **Catálogos:**
   - 553 activos apuntan a 56 modelos de relleno "SIN MODELO".
   - 796 activos salen sin categoría en el Excel exportado, aunque 768 de ellos sí la tienen.
   - Separar Categoría/Marca/Modelo resuelve esto. Conviene hacerlo **junto con** el arreglo del formulario, después de las ubicaciones.
6. **Los datos están bien en lo esencial:**
   - Ningún código SBN discrepa (0 de 3,779).
   - Ningún bien desapareció del SIGA.
   - Hay solo 18 pares de activos con la misma serie normalizada.

---

## 0) Estado del repositorio

| Ítem | Estado |
|---|---|
| Rama actual | `develop`, árbol limpio |
| Commits sin subir | **13** (`origin/develop..develop`). `origin/main` = `origin/develop` = `ce21e19` → **el servidor de pruebas no tiene nada de la integración SIGA** |
| Migraciones pendientes | **0** (`php artisan migrate:status`: todas `Ran`; la última es `2026_10_21_000002_add_hash_siga_to_siga_asset_snapshots_table`) |
| Tests | `php artisan test` → **2 passed** (2 assertions, 13.8 s). Son solo los `ExampleTest` de Laravel: **ninguna prueba cubre SIGA, activos ni catálogos**. Nota: `phpunit.xml` tiene SQLite comentado, así que un test futuro con `RefreshDatabase` **borraría la BD `gapti`**. Hay que configurar una BD de pruebas antes de escribir tests. |

Commits sin subir, del más antiguo al más nuevo:

| Commit | Resumen |
|---|---|
| `db7e436` | `tipo_colaborador` pasa a ser la condición laboral del padrón SIGA. `app:create-admin` reutiliza al colaborador si ya existe. |
| `ca9b0ea` | Refactor: los tipos de ubicación registrables pasan al modelo `Ubicacion`. |
| `b3056f6` | Primera versión de `siga:sync`: conexión `siga` (SQL Server), resolver de correspondencias, conciliación en 3 vías con snapshot. Tablas `siga_pendientes`, `siga_asset_snapshots`, `siga_sync_logs`, `sedes.codigo_siga_sede`. |
| `6be0274` | Pantalla de pendientes SIGA (asociar / crear / ignorar / reabrir). Lo resuelto actúa como alias. |
| `7a8e6aa` | `Activo::categoriaEfectiva`, `asegurarFichaTecnica` y `sincronizarEstadoOperativo`. Comando `activos:asegurar-fichas`. |
| `bb03b72` | Fixes: DNI sin ceros, modelo genérico "SIN MODELO" por marca, categoría All in One. |
| `49f31c8` | Consolida modelos SIGA duplicados (alias RESUELTO). El formulario pide categoría si el modelo no la tiene. La importación rechaza modelos sin categoría. |
| `b2b4a67` | Software y licencias fuera de GAPTI: se borraron 4,434 activos del grupo 14-04. |
| `976a522` | Botón "Sincronizar ahora" (versión con cola, reemplazada después). |
| `e22af5e` | `siga:extraer` + tabla espejo `siga_patrimonio_ti`. |
| `3fd2738` | `siga:sync` lee solo del espejo (`SigaReglas` en PHP). Pasa de 134 s a ~6 s. Se elimina la cola. El botón corre en línea. |
| `893308e` | Una sola tarea programada: `siga:sync --extraer`. Si la extracción falla, no concilia. |
| `1a1dbcc` | Agrega la corrida de las 13:00 (`twiceDaily(2, 13)`). |

---

## 1) Cifras base

### 1.1 Espejo `siga_patrimonio_ti`

Extracción única: **2026-10-23 11:00:05** (38 días de antigüedad).

| Estado SIGA | Bienes | Ambientes distintos (texto `ubicac_fisica`) | Ambientes distintos (`tipo_ubicac`+`cod_ubicac`) | Responsables distintos (`empleado_final`) |
|---|---:|---:|---:|---:|
| `1` vigente | 3,290 | 194 | 195 | 113 |
| `2` baja | 489 | 34 | 34 | 14 |
| **Total** | **3,779** | **202** | **203** | **116** |

- Ningún bien está sin `empleado_final`. Hay 1 bien vigente sin `ubicac_fisica`.
- La diferencia de 1 entre "texto" y "código" se explica porque **un texto de ambiente corresponde a dos códigos distintos** (ver §3).
- La copia local de SIGA (`SIGA_1372`) **no cambió** desde la extracción. Se comparó en vivo y en solo lectura con la misma consulta del extractor: 3,779 filas, 0 nuevas, 0 desaparecidas, 0 con cambios en estado, sede, ambiente, responsable, conservación, marca/modelo, serie, código SBN o familia.

### 1.2 Activos (`deleted_at IS NULL`; hoy no hay borrados lógicos)

| origen_registro | n |
|---|---:|
| REGULARIZACION | 3,779 |

| situacion_actual | n |
|---|---:|
| EN_USO | 3,092 |
| DISPONIBLE | 198 |
| DADO_DE_BAJA | 489 |

| estado_siga | n |
|---|---:|
| REGISTRADO | 3,065 |
| OBSERVADO | 714 |
| PENDIENTE_ACTUALIZACION | 0 |

**Todos los activos de GAPTI salen del SIGA.** Hay 3,779 activos, 3,779 filas en el espejo y 0 activos fuera del espejo. Tampoco hay movimientos, mantenimientos ni bajas registradas en GAPTI (0 filas en `movimientos`, `mantenimientos` y `bajas_activo`).

### 1.3 `siga_pendientes`

| Tipo | Estado | Valores | Σ veces_visto |
|---|---|---:|---:|
| CATEGORIA | PENDIENTE | 1 | 336 |
| MARCA | PENDIENTE | 1 | 7 |
| MARCA | RESUELTO | 1 | 1 |
| MODELO | RESUELTO | 4 | 4 |
| UBICACION | PENDIENTE | 101 | 7,084 |
| **Total** | | **108** | **7,432** |

> ⚠️ **`veces_visto` no cuenta bienes.** Es un acumulado de *filas × corridas* (`SigaCorrespondenceResolver.php:297-306` suma +1 por cada fila de cada corrida). Ejemplos:
> - Tableta: 336 = 28 bienes × 12 corridas.
> - GCS: 7 = 1 bien × 7 corridas.
> - Ubicaciones: 7,084 = 1,012 bienes × 7 corridas.
>
> La cifra "336 bienes Tableta" que se manejaba antes es incorrecta: **son 28**. Además, `codigo_siga_activo` guarda solo el *último* bien visto, así que la pantalla no puede listar todos los bienes afectados.

Últimas corridas (`siga_sync_logs`):

- La 6 (21-oct, 552 s, todavía con código anterior al espejo) fue la que creó los 102 pendientes de ubicación y marca.
- De la 7 a la 12 (21 y 23-oct): 0 cambios, entre 4 y 10 s.
- **No hubo ninguna corrida después del 23-oct.**

---

## 2) Bienes dados de baja en el SIGA

**Qué pasa hoy**

- `SigaReglas::situacion()` (`app/Services/Siga/SigaReglas.php:133-140`) convierte `estado='2'` en `DADO_DE_BAJA`.
- `SigaSyncService::crearActivo()` (`app/Services/Siga/SigaSyncService.php:209-249`) crea el activo directamente en esa situación (`:238`), con `origen_registro = REGULARIZACION` y la condición de la baja (`SigaReglas.php:124-131`). **No pasa por el flujo de bajas de GAPTI**: `bajas_activo` tiene 0 filas.
- Un activo vigente que SIGA da de baja después se pasa **automáticamente** a `DADO_DE_BAJA` si GAPTI no había cambiado su situación. Lo hace la conciliación en 3 vías (`SigaSyncService.php:36-41`, `:315-327`). Esto choca con la regla de que "GAPTI registra la actividad real y SIGA es solo referencia".

**Cifras**

| | Activos | Con ficha técnica | Sin ficha |
|---|---:|---:|---:|
| Creados ya como DADO_DE_BAJA | **489** | **150** (todas con `estado_operativo = DADO_DE_BAJA`) | 339 (categorías que no llevan ficha: teclados, telefonía, CCTV…) |
| Vigentes (referencia) | 3,290 | 1,093 | 2,197 |

- Categorías de los dados de baja: CPU 128, Monitor 128, Teclado 110, Telefonía 25, CCTV 21, Proyección 18, otras 59.
- 92 de los 489 están en `OBSERVADO` (82 con "SIN MODELO" y 10 sin modelo). Inflan la lista de trabajo de catálogos con bienes que ya no existen.

**¿El listado los muestra por defecto?** **Sí.**

- `ActivoController::index()` (`app/Http/Controllers/ActivoController.php:31-39`) carga todos los activos sin filtrar.
- El filtro de situación arranca en "Todas" (`resources/views/content/activos/index.blade.php:176-177`) y solo filtra si se elige un valor (`resources/js/pages/activos/activos-table.js:322-323`).
- El KPI "Total activos" (`index.blade.php:55`) cuenta 3,779, incluidos los 489 de baja (13 %).

**Pendientes PENDIENTE frente a filas de baja del espejo**

| Tipo | Valores | Solo en bienes de baja | En ≥1 bien vigente | Bienes vigentes | Bienes de baja |
|---|---:|---:|---:|---:|---:|
| CATEGORIA (Tableta) | 1 | 0 | 1 | 28 | 0 |
| MARCA (GCS) | 1 | 0 | 1 | 1 | 0 |
| UBICACION | 101 | 0 | 101 | 1,012 | 0 |

Ningún pendiente se cerraría excluyendo las bajas. Todos afectan a bienes vigentes.

**Riesgo**

- Medio. El listado y los KPIs mezclan inventario operativo con bienes que ya no existen.
- La baja automática desde SIGA salta el flujo de bajas de GAPTI y no deja documento ni trazabilidad propia.

**Recomendación y alternativas**

- **A (recomendada):**
  - Mantener los 489 activos, porque son historia y conservan el vínculo con SIGA.
  - Ocultarlos por defecto en el listado (filtro inicial "Vigentes" y KPI "Total" sin bajas, con un acceso a "Ver dados de baja").
  - Excluir de `OBSERVADO` a los que están de baja, para que no ensucien la lista de catálogos.
  - **La baja que llegue de SIGA no se aplica sola:** se marca el activo con `estado_siga = PENDIENTE_ACTUALIZACION` (o en un pendiente nuevo) para que se registre la baja en GAPTI.
- **B:** no crear en GAPTI los bienes que ya vienen de baja (solo actualizar los existentes). Con los datos actuales habría que archivar los 489, y eso pierde la conciliación por código.
- **C:** borrado lógico (`deleted_at`). El sync los respeta (`SigaSyncService.php:198-203`), pero dejan de verse en reportes históricos.

Dependencias: ninguna para A. Conviene decidirlo antes de la verificación en campo (§8).

---

## 3) Las 101 ubicaciones pendientes por cambio de sede

### 3.1 Causa

- **En SIGA el ambiente no pertenece a ninguna sede.**
  - `SIG_UBICAC_FISICA` tiene solo `TIPO_UBICAC, COD_UBICAC, UBICAC_FISICA, FLAG_TIPO, …, ubicac_sbn`.
  - Su PK es `PK_SIG_UBICAC_FISICA (TIPO_UBICAC, COD_UBICAC)`.
  - La sede es un campo aparte del **bien** (`SIG_PATRIMONIO.SEDE`).
- **GAPTI, en cambio, ata cada ubicación a una sede** (`ubicaciones.id_sede NOT NULL`). El resolver la busca por *sede del bien + texto del ambiente* (`app/Services/Siga/SigaCorrespondenceResolver.php:79-82` y `:252-265`).
- Entre el 19 y el 21-oct, SIGA cambió la `SEDE` de 1,012 bienes **sin cambiarles el ambiente**. La clave *(sede nueva, texto)* ya no existía en GAPTI y se generaron 101 pendientes. Los activos conservan su ubicación GAPTI anterior, porque el sync nunca escribe NULL en el activo (`SigaSyncService.php:293-294`).

Movimientos de sede de los 1,012 bienes (sede de su ubicación GAPTI actual → sede que dice SIGA ahora):

| Sede GAPTI actual → sede SIGA | Bienes | Valores pendientes |
|---|---:|---:|
| Casa de la Cultura → Fundo Don Luis | 726 | 66 |
| San Agustín → Hualcará | 201 | 23 |
| Casa de la Cultura → San Agustín | 53 | 9 |
| Lunahuaná → Fundo Don Luis | 19 | 2 |
| Hualcará → Fundo Don Luis | 9 | 1 |
| San Agustín → Fundo Don Luis | 4 | 1 |

Hay 102 combinaciones para 101 valores porque un pendiente reúne bienes que venían de dos sedes.

Ejemplos (ambientes, sin personas):

- `SEDE CNI - PISO 01 - SL02 LA10 - LABORATORIO DE REDES` (código 125-103): 120 bienes que SIGA ahora pone en Fundo Don Luis. El ambiente existe en GAPTI en **3 sedes** (San Agustín, Hualcará y Casa de la Cultura).
- `SEDE CASA DE LA CULTURA - PISO 01 - SL01 - DIRECCION DE ESCUELAS PROFESIONALES` (122-102): 64 bienes que SIGA pone en Fundo Don Luis, **aunque el propio nombre del ambiente dice Casa de la Cultura**.
- `FUNDO DON LUIS - PISO 01 - - MAESTRANZA` (109-106): 99 bienes que SIGA pone en Hualcará. En GAPTI el ambiente está colgado de San Agustín.

Conclusión: **el campo SEDE del bien en SIGA no es confiable como ubicación física.** A veces contradice el nombre del ambiente. El ambiente (código) es el dato estable.

### 3.2 ¿`TIPO_UBICAC + COD_UBICAC` es único?

**Sí, en todo el SIGA. El comentario de `resolverUbicacion` (`SigaCorrespondenceResolver.php:246-251`) es incorrecto en lo que importa.**

| Comprobación (SQL Server, `SIG_UBICAC_FISICA`) | Resultado |
|---|---|
| Filas / combinaciones distintas `TIPO+COD` | 499 / 499 → **0 combinaciones repetidas** (y además es la PK) |
| `COD_UBICAC` solo | 74 valores distintos; **50 se repiten entre tipos** → `COD` por sí solo **no** es único (esto sí lo dice bien el comentario) |
| Repetición "entre sedes" | No aplica: el catálogo no tiene sede |
| Textos `UBICAC_FISICA` repetidos | 3 textos en 9 filas. En el espejo, 1 texto tiene 2 códigos |
| En el espejo: combinaciones `TIPO+COD` usadas por bienes de más de una `SEDE` | 33 (23 entre bienes vigentes) |

Efecto colateral: el `JOIN` del extractor por `TIPO_UBICAC + COD_UBICAC` (`app/Services/Siga/SigaExtractor.php:81`) es seguro y no duplica filas.

**En GAPTI falta el dato para resolver por código.**

- `ubicaciones.codigo` guarda **solo `COD_UBICAC`**: en 247 de 249 cruces coincide con `cod_ubicac` y con `tipo_ubicac` solo en 4.
- Hay 35 valores distintos para 252 ubicaciones, y 20 códigos repetidos cubren 237 filas.
- Además, el mismo ambiente está duplicado por sede: 252 filas, pero solo 206 nombres distintos.
- Esto también inutiliza la columna `UBICACION_CODIGO` de la importación Excel: con 237 de 252 ubicaciones, el código es ambiguo (`app/Http/Controllers/ActivoImportController.php:427-436`).

### 3.3 Simulación: resolver por código sin depender de la sede

Se cruzó cada pendiente con las ubicaciones GAPTI del mismo ambiente en **cualquier** sede. Como en el SIGA texto → código es 1:1 para estos 101, equivale a cruzar por código.

| Resultado | Pendientes | Bienes | Detalle |
|---|---:|---:|---|
| **Se resuelve directo** (1 sola ubicación GAPTI con ese ambiente) | **80** | 712 | Los 712 ya están en esa ubicación → 0 cambios |
| **Ambiguo** (el ambiente está duplicado en GAPTI en 2 o 3 sedes) | **21** | 300 | 18 en 2 sedes y 3 en 3 sedes |
| No se resuelve | **0** | 0 | |

Para los 21 ambiguos, la **ubicación GAPTI actual del activo** está siempre entre los candidatos: 300 de 300 bienes (en 20 de los 21 valores todos los bienes están en la misma). Con la regla "si hay varios candidatos, quedarse con donde ya está el activo", se resuelven **1,012 de 1,012 sin mover ningún activo**.

### 3.4 Problema previo que hay que corregir primero: el snapshot perdió la línea base

- Cuando la ubicación no se resuelve, el snapshot se guarda con `id_ubicacion_siga = NULL` (`SigaSyncService.php:171-176` y `:391-412`). Hoy los **1,012** snapshots afectados tienen `NULL`.
- Si después la ubicación se resuelve a un id **distinto** del que tiene el activo, la conciliación ve "SIGA cambió (NULL → X) y GAPTI divergió (Y ≠ NULL)". Eso es un conflicto y marca `PENDIENTE_ACTUALIZACION` (`SigaSyncService.php:306-323`).
- Es lo que pasaría si se usa la pantalla de pendientes, porque **solo permite asociar o crear dentro de la sede del pendiente** (`app/Http/Controllers/SigaPendienteController.php:34`, `:268-269`, `:355-379`). La única salida sería crear 101 ubicaciones duplicadas en la sede nueva, y eso pondría en conflicto hasta 1,012 activos.

### 3.5 Recomendación y alternativas

1. **Corregir el snapshot (prerrequisito):** si el valor de SIGA no se resuelve, conservar el valor anterior del snapshot en vez de escribir `NULL`. Para los 1,012 actuales no hace falta tocar datos: si la resolución da el mismo id que el activo, no hay conflicto (`SigaSyncService.php:297`).
2. **Guardar el código SIGA del ambiente en GAPTI:** columna `ubicaciones.codigo_siga` = `TIPO-COD`, rellenada desde el espejo por texto. Solo 1 texto tiene 2 códigos y se revisa a mano. Resolver por código y, si hay varios candidatos, por la ubicación actual del activo; si no, dejarlo pendiente.
3. **Ambiguos, alternativas:**
   - **(a) Desempate por ubicación actual** (recomendado ahora): resuelve los 21 sin tocar el catálogo.
   - **(b) Consolidar duplicados:** una ubicación por código SIGA, con la sede como atributo GAPTI. Bajaría de 252 a unas 206 ubicaciones y requiere reapuntar activos. Hoy es barato porque hay 0 movimientos, 0 mantenimientos y 0 bajas que referencien ubicaciones; después costará más.
   - **(c) La sede del bien en SIGA, solo como referencia:** guardarla en el snapshot y avisar si no coincide con la sede GAPTI, pero sin usarla para resolver.
4. **Pantalla de pendientes:** si se mantiene el modelo por sede, permitir "asociar" a una ubicación de otra sede.

Dependencias: 1 antes que 2. La opción 3b conviene antes de la verificación en campo (§8) y antes de usar la importación Excel por ubicación.

---

## 4) Catálogos: categoría, marca y modelo

### 4.1 Diseño actual

- `activo.id_categoria` (nullable) y `activo.id_modelo` (nullable) → `modelo.id_marca` (NOT NULL) y `modelo.id_categoria` (nullable).
- **La marca solo existe a través del modelo.**
- Índice único de modelo: `(id_marca, id_categoria, nombre)`. Permite el mismo nombre y marca en dos categorías, e ilimitados duplicados con `id_categoria NULL`.
- Categoría que manda: la del activo y, si no tiene, la del modelo (`app/Models/Activo.php:154-157`).

Cómo se cruzan:

| Flujo | Comportamiento | Referencia |
|---|---|---|
| **Sync** | Categoría por familia SIGA (`SigaReglas::CATEGORIA_POR_FAMILIA`). Marca por nombre. Modelo por `marca\|nombre`. Si la marca existe pero el modelo falta o no se encuentra, usa el modelo de relleno **"SIN MODELO"** de esa marca, que se crea al vuelo. Sin marca: modelo `NULL`. El relleno cuenta como vacío: un modelo real lo reemplaza. Con categoría o modelo faltante, o con relleno, el activo queda `OBSERVADO`. | `SigaCorrespondenceResolver.php:171-220`, `SigaSyncService.php:255-260`, `:334-341` |
| **Formulario** | `id_modelo` **obligatorio**. Si el modelo tiene categoría, **esa se impone al activo**. Si no la tiene, se exige elegir una. Si la categoría resultante no lleva ficha, **borra la ficha técnica existente**. | `ActivoController.php:332`, `:417`, `:587-599`, `:606-613` |
| **Importación Excel** | Columnas MARCA + MODELO (sin CATEGORIA). 0 coincidencias → error; más de 1 → "ambiguo". Rechaza modelos sin categoría, incluido "SIN MODELO". La categoría del activo es la del modelo. | `ActivoImportController.php:399-416`, `:467-468` |
| **Exportación Excel** | Toma la categoría **del modelo**, no la efectiva. | `ActivoController.php:841` |

### 4.2 Cifras

| Indicador | n |
|---|---:|
| Activos sin modelo (y por tanto sin marca) | 134 (124 vigentes, 10 de baja). 133 tienen marca vacía, "S/M" o "SIN MARCA" en SIGA; el otro es el de GCS |
| Activos con modelo de relleno "SIN MODELO" | **553** (471 vigentes, 82 de baja) |
| Activos sin categoría | 28 (las tabletas, ver §4.4) |
| Activos cuya categoría difiere de la de su modelo | 1 (un All in One con modelo de teclado KM105, error de origen en SIGA) |
| Activos que salen **sin categoría en la exportación** | **796**, aunque 768 tienen categoría propia |
| Modelos | 819: 56 de relleno "SIN MODELO" (uno por marca) y 17 reales sin categoría |
| Marcas / categorías | 147 / 31 |
| Modelos con igual marca + nombre en más de una fila | **0 hoy**. El caché `marca\|nombre` del resolver (`SigaCorrespondenceResolver.php:63-64`) se quedaría con el último, pero hoy no hay colisiones. El índice único sí lo permite. |

> Las cifras anteriores (2,039 con "SIN MODELO" y 1,549 sin modelo) eran de antes de borrar software y licencias. Las actuales son las de esta tabla.

**Impacto adicional en el formulario de edición**: no se puede guardar un activo traído de SIGA sin "corregir" datos que no tiene.

| Regla del formulario (`ActivoController.php:331-336` y `:416-421`) | Activos que la incumplen hoy |
|---|---:|
| `codigo_interno` required + unique | **3,778** (el sync no lo llena) |
| `numero_serie` required + unique (serie cruda) | 218 vacías o nulas, y **410** con la serie cruda repetida (`S/S` ×220, vacía ×127, `SIN SERIE` ×35, …) |
| `id_modelo` required | 134 |

Hay además un riesgo de pérdida de datos al editar: si el modelo tiene otra categoría, el activo la cambia y puede perder su ficha técnica (`ActivoController.php:589-590` + `:611-613`). Hoy afecta a 1 activo.

### 4.3 "Separar Categoría, Marca y Modelo": qué significa

**Cambio de modelo de datos**

- `activo.id_marca` (nullable, FK a `marca`) como dato propio del activo.
- `activo.id_categoria` pasa a ser **la** categoría y se exige en el formulario.
- `activo.id_modelo` pasa a ser opcional y, si existe, debe ser de esa marca: FK compuesta `(id_modelo, id_marca) → modelo(id_modelo, id_marca)`, que requiere un índice único `modelo(id_modelo, id_marca)`.
- `modelo.id_categoria` queda como **sugerencia** para el formulario y deja de mandar.
- Índice único de modelo: `(id_marca, nombre)`.
- **Se eliminan los 56 modelos "SIN MODELO".**

**Migración de datos**

- 553 activos con relleno: `id_marca` = la marca del relleno y `id_modelo` = NULL.
- Los 3,092 restantes que tienen modelo: `id_marca` = la del modelo.
- 134 sin modelo: quedan sin marca, como hoy.
- Borrar los 56 rellenos.
- Revisar si quedan nombres de modelo duplicados por marca (hoy 0).
- Antes: respaldo, como en las migraciones de octubre.

**Qué toca**

- Migración nueva, `Activo` (relación `marca`, `categoriaEfectiva`).
- `ActivoController`: `store`, `update`, `categoriaDelActivo`, `formatActivo`, exportación (`:841-843`).
- Formulario `activos/partials/form-fields.blade.php` + `activos-form.js`, en cascada categoría → marca → modelo opcional.
- `ver.blade.php`, etiquetas, `MovimientoController`, `MantenimientoController`, `BajaActivoController`, `dashboard/Analytics.php` y su vista, `AsegurarFichasTecnicasCommand`.
- `MarcaController` (catálogo).
- Sync: `SigaCorrespondenceResolver::resolverModelo` (sin relleno) y `SigaSyncService` (conciliar `id_marca`, `estadoCatalogos`).
- `SigaPendienteController::crearModelo`.
- Importación: columna CATEGORIA, MODELO opcional, plantilla e instrucciones.

En total hay **46 usos de `modelo→marca` / `categoriaActivo` en 13 archivos PHP/Blade**, más el JS del formulario.

**Qué resuelve que hoy no está resuelto**

- 553 activos dejan de apuntar a un "modelo" que no existe. Los reportes por modelo dejan de mostrar "SIN MODELO" como si fuera un modelo.
- Se puede registrar un activo con categoría y marca conocidas y modelo desconocido sin trucos, tanto en el formulario como en la importación.
- La categoría del activo deja de depender del modelo. Desaparece el riesgo de que el formulario cambie la categoría y borre la ficha, y la exportación deja de salir vacía en 796 activos.
- Facilita la integración OCS, que trae fabricante y modelo por separado.

**Qué no resuelve**: los 134 bienes que SIGA trae sin marca, los pendientes de ubicación y las tabletas.

**¿Antes o después de los pendientes?** **Después de las ubicaciones y de Tableta, y junto con el arreglo del formulario (§4.2):**

- Las ubicaciones y Tableta son independientes de este cambio y tienen más impacto.
- Toca los mismos archivos que el arreglo del formulario (reglas de `store`/`update`, vista y JS). Hacerlos juntos evita rehacer la pantalla dos veces.
- Debe estar hecho antes de producción, antes de usar la importación Excel y antes de la integración OCS.
- GCS sí conviene después: con el diseño actual, crear la marca genera un pendiente de MODELO y otro relleno (ver §4.4).

### 4.4 Tableta y GCS

**Tableta**

- **28 bienes vigentes**, todos `OBSERVADO` y sin categoría. La familia SIGA es `74-9493` ("TABLETA PAD").
- `SigaReglas` ya tiene la regla `'74-9493' => 'Tableta'` (`SigaReglas.php:26`), pero **la categoría no existe en GAPTI**. Es la única regla sin categoría destino, y las 87 familias del espejo tienen regla.
- Los 28 tienen modelo, pero ninguno de esos modelos tiene categoría.
- **Basta con crear la categoría** "Tableta": el resolver la encuentra por nombre normalizado y la conciliación completa `id_categoria` vacío (`SigaSyncService.php:334-336`).
- Hay que decidir `requiere_ficha_tecnica`: si es sí, se crean 28 fichas.
- Revisar la regla para 1 bien: el modelo `DECO 01` (XP-PEN) es una **tableta gráfica / pantalla para lápiz**, no una tableta. Opciones: una excepción por ítem, o reclasificarlo a mano después, porque la categoría del activo ya no se pisa.

**GCS**

- **1 bien vigente**, familia `74-7868` (All in One), con modelo SIGA `PC27I712D1`. Ya tiene categoría All in One y no tiene modelo ni marca.
- Crear la marca no basta: en la siguiente corrida el modelo no existirá. Se generará un pendiente MODELO y el activo quedará con "SIN MODELO" de GCS.
- Para cerrarlo hay que crear marca y modelo, o esperar a la separación (§4.3), con la que bastaría la marca.
- No hace falta tocar `SigaReglas`.

---

## 5) Duplicados

Normalización: `UPPER(TRIM(serie))` sin espacios ni guiones.

- Series no válidas según tu lista: vacía, `S/N`, `SN`, `SIN SERIE`, `-`, `0`.
- **Se agregó `S/S`**, que no estaba en la lista y aparece 220 veces. Conviene incluirla.

**Activos de GAPTI con la misma serie normalizada (series válidas)**

| Indicador | n |
|---|---:|
| Grupos / activos | **18 grupos / 36 activos** (todos pares) |
| Misma categoría | 12 grupos (UPS 3, teclado 4, proyección 2, CPU 2, laptop 1) |
| Distinta categoría | 6 grupos: 4 *disco externo + audio* comprados la misma fecha (probable kit con la serie del kit) y 2 *teclado + mouse* (combo) |
| Mezclan baja y vigente | 4 grupos (probable reemplazo o reutilización de etiqueta) |
| Los dos de baja | 2 grupos |
| Solo coinciden al normalizar (la serie cruda difiere) | 4 grupos |

Activos de GAPTI con serie no válida: 253 según tu lista, más 220 `S/S` (en total 473).

**Filas del espejo cuya serie coincide con un activo GAPTI de otro código SBN o sin código**

- 36 filas, que son las mismas 36 de arriba vistas desde el espejo, porque cada activo de GAPTI es una fila del espejo.
- 0 coinciden con un activo sin código patrimonial: los 3,779 tienen código.

**Series no válidas en el espejo**

| | Vigentes | Baja | Total |
|---|---:|---:|---:|
| Lista del usuario (91 nulas, 127 vacías, 35 `SIN SERIE`) | 252 | 1 | 253 |
| `S/S` | 170 | 50 | 220 |
| **Total no válidas** | 422 | 51 | **473** |

**Riesgo**

- Bajo para datos: no hay duplicados de código.
- **Alto para la operación**, por el formulario: la regla `unique` sobre la serie cruda bloquea la edición de 410 activos (§4.2).
- La serie importará en la integración OCS, que vincula por serial BIOS si falta el TAG.

**Recomendación**

- Centralizar en una función la lista de series no válidas (con `S/S`) y la normalización.
- En el formulario e importación, cambiar `unique` por: "única entre series válidas normalizadas" o, mejor, un **aviso** en lugar de un bloqueo, porque los kits comparten serie legítimamente.
- Mostrar los 18 grupos en un reporte de calidad de datos para revisarlos en campo (§8).

Alternativa: no exigir serie para activos de origen SIGA.

---

## 6) Bienes que desaparecen del SIGA

**Hoy**: 3,779 snapshots y **0** con `codigo_siga` fuera del espejo. Tampoco hay diferencias contra la copia local de SIGA (§1.1).

**Qué les pasaría**: **nada.**

- `SigaSyncService::ejecutar()` recorre solo las filas del espejo (`:65`, `:73`).
- El `UPDATE … sincronizado_en` hace JOIN con el espejo (`:78-81`). La única huella sería un `sincronizado_en` que deja de avanzar.
- El activo sigue con su última situación, sin aviso, sin pendiente y sin cambio de `estado_siga`.

**Riesgo**: medio y silencioso.

- Un bien anulado o reclasificado en SIGA, o un cambio en el filtro TI del extractor (`SigaExtractor.php:87-97`), dejaría activos "huérfanos" sin que nadie lo note.
- Un error parcial de extracción (por ejemplo, permisos sobre una parte de la tabla) haría "desaparecer" muchos bienes de golpe. Hoy solo se protege el caso de extracción vacía (`SigaExtractor.php:117-119`).

**Recomendación**

- Al final de cada corrida, listar los snapshots no vistos (`sincronizado_en` anterior al inicio de la corrida).
- Marcarlos con un estado visible (por ejemplo `estado_siga = NO_ENCONTRADO_EN_SIGA`, o un tipo nuevo en `siga_pendientes`). **Nunca darlos de baja automáticamente.**
- Agregar un umbral: si desaparece más de un porcentaje del espejo (por ejemplo, 5 %), no reemplazarlo y alertar.

Dependencias: ninguna. Conviene antes de que la tarea programada corra sola (§9).

---

## 7) Código SBN

| Comprobación | Resultado |
|---|---|
| Activos cuyo `codigo_patrimonial` ≠ `codigo_activo` del espejo para el mismo `codigo_siga` | **0 de 3,779** |
| Filas del espejo con `codigo_activo` vacío | 0 |
| `codigo_activo` repetido en el espejo | 0 |
| `codigo_patrimonial` con 12 dígitos | 3,779 de 3,779 |
| `codigo_siga` repetido en `activo` | 0 (pero solo tiene índice simple, no `UNIQUE`) |

**Por qué cuadra**:

- Todos los activos los creó el sync con `codigo_patrimonial = codigo_activo` (`SigaSyncService.php:224`).
- Primero se busca por `codigo_siga` y, si no aparece, por el código patrimonial (`:178-182`).

**Riesgos a futuro**:

- El formulario acepta cualquier texto de hasta 100 caracteres (`ActivoController.php:334`).
- La plantilla Excel trae como ejemplo `1234-2026` (`ActivoImportController.php:130`), que no es un código SBN.
- En OCS, el TAG "Inv. Patrimonial" se definió con formato *número-año* (etiqueta física). Según esta nota de dominio, **ese número no es el código patrimonial**: hay que decidir dónde se guarda antes de la integración OCS.
- `activo.codigo_siga` sin `UNIQUE` permitiría duplicar un registro SIGA.

**Recomendación**: validar `^[0-9]{12}$` en el formulario e importación (o aceptar otro formato solo para bienes sin SBN, con un indicador), corregir la plantilla y agregar `UNIQUE` a `activo.codigo_siga`.

---

## 8) Verificación en campo

**No existe** en GAPTI ningún concepto de verificación o inventario físico operativo:

- No hay tabla, campo (por ejemplo, fecha de última verificación), pantalla ni comando. Una búsqueda de `verificaci|inventario físico|toma de inventario|constatac` en `app`, `database/migrations`, `resources` y `routes` no encuentra nada funcional.
- Hay restos que lo anticipan, sin ningún código que los use:
  - El origen `INVENTARIO` en `historial_condicion_activo.origen` (migración `2026_08_08_000001`, etiqueta en `activos/ver.blade.php:99`). Hoy las 3,779 filas son `REGULARIZACION`.
  - La entidad `INVENTARIO` en `documentos_adjuntos` / `tramites_referencias` (`app/Models/DocumentoAdjunto.php:17`, `TramiteReferencia.php:17`): 0 documentos.
- Hay ruta QR (`routes/web.php:122` → `ActivoController::qrShow`, `:702-707`, que redirige al listado con login), pero **3,731 de 3,779 activos no tienen `qr_token`**. El sync no lo genera; solo `store` (`:393`) y la importación (`ActivoImportController.php:484`). Sus etiquetas no tendrían QR útil.

**Riesgo**: alto en lo funcional. Hoy "GAPTI = actividad real" se apoya en datos que vinieron todos de SIGA (100 % `REGULARIZACION`) y que nadie ha constatado. Sin verificación no hay forma de saber cuáles de los 1,012 bienes con cambio de sede o de los 18 pares con serie repetida reflejan la realidad.

**Recomendación**:

- Módulo mínimo de **campañas de verificación**:
  - Campaña (alcance por sede/ubicación, fechas, responsables).
  - Verificación por activo: encontrado sí/no, ubicación y responsable encontrados, condición, observación y foto, quién y cuándo.
- Generar `qr_token` para todos los activos.
- Las diferencias generan, con aprobación, un movimiento `REGULARIZACION` o un registro de historial con origen `INVENTARIO`.
- Alternativa liviana: solo un campo "última verificación" más un botón en la ficha del activo (sin campañas ni diferencias).

Dependencias: antes, decidir las bajas (§2) y las ubicaciones (§3, idealmente con la consolidación 3b).

---

## 9) Sincronización: botón frente a tarea programada

| | Botón "Sincronizar ahora" | Tarea programada |
|---|---|---|
| Qué ejecuta | `POST siga/sync` → `SigaSyncController::ejecutar` (`app/Http/Controllers/SigaSyncController.php:19-40`) → `SigaSyncRunner` → `SigaSyncService` | `siga:sync --extraer` (`routes/console.php:20-23`, `twiceDaily(2, 13)`, `withoutOverlapping()`, `onOneServer()`) |
| ¿Lee SIGA? | **No.** Solo concilia lo que ya está en el espejo (decisión del 23-oct). | **Sí:** primero `siga:extraer` (SQL Server → espejo). Si falla, no concilia y sale con código de error (`SigaSyncCommand.php:20-24`). |
| Registro | `siga_sync_logs` origen `MANUAL`, con usuario | `siga_sync_logs` origen `PROGRAMADO` |
| Candado | Compartido: `Cache::lock('siga:sync', 1800)` (`SigaSyncRunner.php:45-48`). Con `CACHE_STORE=database` funciona entre web y consola. | Igual |
| Alertas | Respuesta JSON en pantalla | Correo solo si `SIGA_SYNC_ALERT_EMAIL` está definido (`routes/console.php:25-27`). **Hoy no está definido** y `MAIL_MAILER=log`, así que un fallo no avisa a nadie. |
| Aviso de copia vieja | La pantalla de pendientes avisa si el espejo tiene más de 26 h (`SigaPendienteController.php:88`). **Hoy debería mostrarlo: tiene unas 920 h.** | |

Nota: el cuerpo del commit `3fd2738` dice "02:00 y 02:10", pero eso quedó reemplazado por `893308e` y `1a1dbcc`. `php artisan schedule:list` confirma `0 2,13 * * *`.

**Qué falta para que corra la tarea programada**

*Local (Windows + Laragon)*

- Laravel necesita `php artisan schedule:run` cada minuto. **No hay ninguna tarea en el Programador de tareas de Windows**: se revisaron 219 tareas y ninguna ejecuta `artisan`. Por eso no hubo corridas después del 23-oct.
- Opciones:
  - Tarea de Windows cada minuto: `php.exe artisan schedule:run`, iniciar en la carpeta del proyecto, "ejecutar aunque el usuario no haya iniciado sesión".
  - Dos disparadores diarios (02:00 y 13:00) que llamen directo a `php artisan siga:sync --extraer`.
- Requisitos: PC encendida a esas horas, MySQL de Laragon y SQL Server levantados (hoy lo están). Opcionalmente, `SIGA_SYNC_ALERT_EMAIL` y un `MAIL_*` real.

*Servidor Docker (pruebas)*

1. Desplegar los 13 commits: push → merge a `main` → `git pull` → `docker compose up -d --build` → `php artisan migrate`, con respaldo previo.
2. **La imagen no tiene la extensión SQL Server.** El `Dockerfile` instala solo `pdo_mysql` (`Dockerfile:29-36`). Para `siga:extraer` hacen falta `msodbcsql18` + `pecl sqlsrv pdo_sqlsrv`.
3. **`compose.yaml` no pasa `SIGA_DB_*`, `SIGA_SYNC_ALERT_EMAIL` ni `MAIL_*`** (`compose.yaml:42-66`, lista fija). Es el hallazgo 3 de §10.
4. **No hay scheduler:** hace falta un servicio `scheduler` (misma imagen, `php artisan schedule:work`) o un cron en el host con `docker compose exec -T -u www-data app php artisan schedule:run`. Es el hallazgo 9.
5. **Red:** el VPS está en internet. El SQL Server de SIGA está en la red de la UNDC (puerto 1433). Es muy probable que el contenedor no pueda llegar.

**Esto lleva a la decisión pendiente: ¿quién llena el espejo en el servidor?**

- **Si lo llena un proceso del lado de SIGA** (escribe en `siga_patrimonio_ti`, que ya está preparada para eso: `codigo_siga` es una columna generada): en el servidor sobran los puntos 2 y 5, y la tarea pasa a ser solo `siga:sync`, sin `--extraer`.
- **Si lo llena GAPTI:** hacen falta 2, 3, 4 y una VPN o regla de firewall hacia SIGA.

---

## 10) Servidor de pruebas Docker: hallazgos de la revisión del 09-nov

Se volvieron a comprobar en el repositorio: **ninguno está corregido** (no hay commits después del 23-oct).

| # | Hallazgo | Severidad | ¿Afecta a producción? | Esfuerzo | Evidencia hoy |
|---|---|---|---|---|---|
| 1 | Login sin límite de intentos | **Alta** | Sí | Bajo (1–2 h: `RateLimiter` en `LoginBasic::authenticate`) | `app/Http/Controllers/authentications/LoginBasic.php:19` sin throttle |
| 2 | El login revela si el usuario existe | Media | Sí | Muy bajo (30 min) | Mensajes distintos en `LoginBasic.php:40` y `:48`. Hay un mensaje genérico comentado más abajo |
| 3 | `compose.yaml` pasa una lista fija de variables (faltan `MAIL_*`, `LOG_*`, `SIGA_*`, `SESSION_LIFETIME`) | **Alta** | Sí: sin SIGA ni alertas | Bajo (`env_file: .env`) | `compose.yaml:42-66` |
| 4 | Sin respaldo programado de MySQL (volumen) | **Alta** | Sí | Medio (cron de `mysqldump` + rotación + copia fuera del VPS) | Volumen `sis-inventario-mysql-data` sin tarea |
| 5 | `storage/logs` no persiste | Media | Sí | Bajo (volumen o `LOG_CHANNEL=stderr`) | Solo `storage/app` es volumen |
| 6 | Sin `php.ini` de producción (`display_errors` y `expose_php` activos) | Media | Sí | Bajo (copiar `php.ini-production` en el `Dockerfile`) | `Dockerfile` sin `php.ini` |
| 7 | `client_max_body_size` 1 MB (default de nginx) / `upload_max_filesize` 2 MB | Media (**funcional**: la app acepta documentos de 5 MB, `ActivoController.php:643`, y nginx los cortaría con 413) | Sí | Bajo | `docker/nginx/default.conf` sin `client_max_body_size` |
| 8 | Faltan HSTS y `Referrer-Policy` | Baja/Media | Sí | Muy bajo (mejor en Apache, que termina el HTTPS) | `default.conf:14-15` solo tiene X-Frame-Options y nosniff |
| 9 | Sin contenedor scheduler | **Alta** para SIGA | Sí | Bajo/Medio | Ver §9 |
| 10 | Imágenes con etiqueta `:dev` | Baja | Sí: no hay forma de volver a una versión | Bajo (etiquetar por versión o commit) | `compose.yaml:7`, `:36` |
| 11 | `app` sin healthcheck | Baja | Sí | Bajo | Solo `web` y `mysql` tienen healthcheck |
| 12 | `test.php` y `a.js` en la raíz entran a la imagen | Baja: están fuera de `public/` y no se sirven. `test.php` solo genera el hash de la contraseña `123456` | No directamente | Muy bajo (borrarlos o agregarlos a `.dockerignore`) | Están versionados |

Aparte de los 12 hallazgos: SQL Server falta en la imagen (§9, punto 2) y el servidor corre `main` sin la integración (§0).

---

## Prioridades

| Orden | Tema | Impacto | Esfuerzo | Depende de |
|---:|---|---|---|---|
| 1 | Decidir **quién llena el espejo** y programar la tarea en local (Programador de tareas) + correo de alerta | Alto (espejo con 38 días) | Bajo | — |
| 2 | **Snapshot:** no escribir `NULL` cuando un valor no se resuelve (§3.4) | Alto (evita hasta 1,012 conflictos falsos) | Bajo | — |
| 3 | **Ubicaciones por código SIGA** (`ubicaciones.codigo_siga` = TIPO-COD + desempate por ubicación actual) → cierra los 101 pendientes | Alto (1,012 bienes) | Medio | 2 |
| 4 | Crear la categoría **Tableta** (decidir ficha; revisar DECO 01) | Medio (28 bienes) | Muy bajo | — (independiente) |
| 5 | **Bajas:** ocultarlas por defecto en listado y KPI, sacarlas de `OBSERVADO`, no aplicar sola la baja que llega de SIGA | Medio | Bajo | — |
| 6 | **Bienes que desaparecen:** marcar los no vistos + umbral de seguridad | Medio (hoy 0, riesgo silencioso) | Bajo | Antes de que 1 corra sola en el servidor |
| 7 | **Formulario de edición:** `codigo_interno` opcional o generado, serie con aviso en vez de `unique`, SBN `^[0-9]{12}$`, `UNIQUE` en `codigo_siga`, lista común de series no válidas (con `S/S`) | Alto (hoy casi ningún activo SIGA se puede guardar) | Bajo/Medio | Hacerlo junto con 8 |
| 8 | **Separar Categoría / Marca / Modelo** (quitar 56 rellenos, 553 activos; arregla exportación e importación) | Alto | Alto | 3 y 4 hechos; junto con 7; antes de producción, de la importación Excel y de OCS |
| 9 | Marca **GCS** (1 bien) | Bajo | Muy bajo | 8 (con el diseño actual genera otro pendiente) |
| 10 | Consolidar **ubicaciones duplicadas** por sede (252 → ~206) | Medio | Medio | 3; antes de 12 y mientras haya 0 movimientos |
| 11 | **Servidor de pruebas:** desplegar los 13 commits + hallazgos rápidos 1, 2, 3, 7, 8, 12 | Alto (seguridad) | Bajo | Push/merge (decisión tuya) |
| 12 | **Verificación en campo** (campañas + `qr_token` para todos) | Alto (funcional) | Alto | 5, 3 (ideal también 10) |
| 13 | Servidor: respaldos MySQL (4), scheduler (9), SQL Server en la imagen o espejo externo, logs y `php.ini` (5, 6), etiquetas y healthcheck (10, 11) | Alto (4, 9) / Bajo (resto) | Medio | 1 (quién llena el espejo), 11 |
| 14 | **Tests:** BD de pruebas aislada + pruebas de `SigaReglas`, resolver y conciliación | Medio | Medio | Antes de 3 y 8, idealmente |
| — | Reporte de las **18 series duplicadas** para revisión | Bajo | Bajo | 12 (se revisan en campo) |

---

## Anexo: cómo se obtuvieron las cifras

Consultas principales (MySQL `gapti`, salvo indicación):

```sql
-- §1 espejo por estado
SELECT estado, COUNT(*), COUNT(DISTINCT ubicac_fisica), COUNT(DISTINCT tipo_ubicac, cod_ubicac),
       COUNT(DISTINCT empleado_final)
FROM siga_patrimonio_ti GROUP BY estado WITH ROLLUP;

-- §1 pendientes
SELECT tipo, estado, COUNT(*), SUM(veces_visto) FROM siga_pendientes GROUP BY tipo, estado WITH ROLLUP;

-- §2/§3 bienes por pendiente (sede SIGA -> id_sede GAPTI por sedes.codigo_siga_sede = 'SEDE-PLIEGO')
-- UBICACION: UPPER(TRIM(ubicac_fisica)) = UPPER(TRIM(valor_origen)) AND id_sede = contexto
-- CATEGORIA Tableta: CONCAT(grupo_bien,'-',familia_bien) = '74-9493';  MARCA: marca_nombre = valor_origen

-- §3 unicidad en SIGA (SQL Server, solo lectura)
SELECT COUNT(*), COUNT(DISTINCT STR(TIPO_UBICAC)+'|'+COD_UBICAC) FROM dbo.SIG_UBICAC_FISICA;   -- 499 / 499
-- + sys.indexes: PK_SIG_UBICAC_FISICA (TIPO_UBICAC, COD_UBICAC)

-- §3 simulación: candidatos = ubicaciones GAPTI con el mismo nombre en cualquier sede;
--     se compara contra activo.id_ubicacion_actual de cada bien afectado.

-- §5 serie normalizada
UPPER(REPLACE(REPLACE(TRIM(COALESCE(numero_serie,'')),' ',''),'-',''))
-- no válidas: '', 'S/N', 'SN', 'SINSERIE', '0' (+ 'S/S')

-- §7 SBN
SELECT COUNT(*), SUM(TRIM(a.codigo_patrimonial) <> TRIM(t.codigo_activo))
FROM activo a JOIN siga_patrimonio_ti t ON t.codigo_siga = a.codigo_siga;
```

- **Comparación espejo frente a SIGA vivo (§1.1):** se ejecutó en memoria la constante `SigaExtractor::QUERY` (solo lectura) y se comparó por `codigo_siga`. No se escribió nada.
- **Programador de tareas (§9):** `Get-ScheduledTask`, filtrando las acciones que contienen `artisan`, `schedule` o `sis_inventario`.
