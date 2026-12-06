# Carga inicial de catálogos por Excel

Para no registrar uno por uno: sedes, dependencias, dependencias por sede, ubicaciones (en árbol) y colaboradores se corrigen y completan en un Excel y se cargan de una vez.

## Pasos

```bash
# 1. Generar el Excel lleno con lo que hay hoy en GAPTI
php artisan carga-inicial:plantilla            # storage/app/carga-inicial/carga-inicial-FECHA.xlsx
php artisan carga-inicial:plantilla ruta.xlsx  # o donde se indique

# 2. Corregir/completar el Excel (la hoja Instrucciones lo explica)

# 3. Revisar sin guardar nada: reporte de nuevos, actualizados, avisos y errores (hoja y fila)
php artisan carga-inicial:importar ruta.xlsx --dry-run

# 4. Cargar (antes, un respaldo de la BD)
php artisan carga-inicial:importar ruta.xlsx
```

## Reglas

- **Todo o nada:** con un solo error no se guarda nada. `--dry-run` hace exactamente lo mismo y al final deshace todo.
- **Columna ID:** con ID se actualiza ese registro (así se puede renombrar). Sin ID se busca por clave natural (nombre de sede o dependencia; sede + dependencia; sede + ubicación superior + nombre; DNI) y, si no existe, se crea.
- **Nunca borra.** Lo que no está en el Excel no se toca; para dar de baja, `ESTADO = INACTIVO`.
- Exportar e importar sin cambios no cambia nada (los nombres se guardan tal cual, solo sin espacios en los extremos; la comparación ignora mayúsculas, tildes y espacios dobles).
- **Nombres enlazados:** en *Dependencias por sede*, *Ubicaciones* y *Colaboradores*, las columnas SEDE y DEPENDENCIA de las filas exportadas son fórmulas que leen el nombre de las hojas *Sedes* / *Dependencias* por el ID (columnas ocultas `ID SEDE` / `ID DEPENDENCIA`): si se corrige el nombre allí, se actualiza solo en todas. En filas nuevas, o para cambiar a otra, se elige de la lista (el valor elegido manda sobre la fórmula).
- Una sede o dependencia renombrada en esta misma carga se puede citar en las otras hojas por el nombre nuevo o el de antes.
- **Origen:** el Excel guarda la base en que se generó (`APP_URL · base de datos`). Los ID solo valen ahí: si trae ID y se importa en otra base, se rechaza. Para otro servidor (p. ej. producción) se genera la plantilla allí. `--ignorar-origen` solo si la base destino es una copia exacta de la de origen.
- **Ubicaciones:** una fila por nivel; en `NOMBRE` va solo ese nivel. `RUTA COMPLETA` (fórmula, también en filas nuevas) = `SEDE › superior › NOMBRE`, y `UBICACIÓN SUPERIOR` se elige de una lista con esas rutas (p. ej. `HUALCARA › EDIFICIO CEPRE › PISO 01`). Se acepta también escrita a mano, con o sin la sede al inicio, separada con `›` o `>`; si empieza con otra sede, es error. El orden de las filas no importa. La superior debe ser de la misma sede; no se permiten ciclos. Avisos: una ubicación con bienes que cambia de sede (los bienes van con ella) o que pasa a tener sububicaciones.
- **Unir copias (`UNIR A (ID)`, hoja Ubicaciones):** si una fila con ID es el mismo ambiente que otra, se pone el ID de la que se conserva. Sus bienes (`activo.id_ubicacion_actual`), las referencias del SIGA (`siga_asset_snapshots.id_ubicacion_siga`, pendientes resueltos) pasan a esa y la copia se **elimina** (única excepción a "nunca borra"). Si la copia tenía otro código SIGA, queda como alias resuelto (`siga_pendientes` RESUELTO) para que `siga:sync` lo siga reconociendo. Se rechaza: fila sin ID, destino inexistente o que también se une a otra, copia con sububicaciones o con movimientos registrados.
- **Colaboradores:** DNI de 8 a 12 caracteres; si Excel lo volvió número y perdió ceros (5 a 7 dígitos) se recuperan. `SEDE` y `DEPENDENCIA` van juntas; si esa dependencia no estaba en esa sede, se agrega sola (con aviso). Fechas `dd/mm/aaaa`.

## Código

| Pieza | Archivo |
|---|---|
| Hojas, columnas y valores permitidos | `app/Services/CargaInicial/HojasCargaInicial.php` |
| Plantilla (exportar) | `app/Services/CargaInicial/CargaInicialPlantilla.php` |
| Importador | `app/Services/CargaInicial/CargaInicialImportador.php` |
| Comandos | `app/Console/Commands/CargaInicialPlantillaCommand.php`, `CargaInicialImportarCommand.php` |
| Pruebas | `tests/Feature/CargaInicial/CargaInicialTest.php` |

## 2026-12-05 — primer Excel

`storage/app/carga-inicial/carga-inicial-2026-12-05-v3.xlsx` (no se versiona; v2 = nombres enlazados, v3 = ruta completa y superior por lista): lo de GAPTI (5 sedes, 36 dependencias, 49 dependencias por sede, 252 ubicaciones, 122 colaboradores) más 3 sedes nuevas con observación: CNI (3-547), CASUARINAS (4-547, probablemente ya no vigente) y CHINCHA (no está en el SIGA). Sedes confirmadas por el usuario: San Agustín = sede central; Fundo Don Luis = Sede/Fundo San Luis; Hualcará = edificio administrativo + CEPRE. Las ubicaciones se dejan como están (referencia) hasta rehacer el árbol. `--dry-run`: 3 sedes nuevas, todo lo demás sin cambios, 0 errores.

## 2026-12-05 — v4: árbol de ubicaciones

`carga-inicial-2026-12-05-v4.xlsx`: Sedes y Dependencias con los nombres corregidos por el usuario en el v2 (FUNDO DON LUIS → FUNDO SAN LUIS, 16 dependencias con tildes). Ubicaciones divididas en niveles a partir del nombre del SIGA (script de una vez, no versionado):

- La sede sale del nombre, no de la sede que traía (93 cambian): SEDE ADMINISTRATIVA → SAN AGUSTIN; SEDE ADMINISTRATIVA HUALCARÁ → HUALCARA › EDIFICIO ADMINISTRATIVO; FUNDO DON LUIS / SEDE PRINCIPAL SAN LUIS → FUNDO SAN LUIS; SEDE CENTRO PRE → HUALCARA › EDIFICIO CEPRE (confirmado por el usuario); SEDE CNI → CNI; SEDE CASUARINAS → CASUARINAS.
- `- PISO NN -` y `PRIMER/SEGUNDO/TERCER PISO` → nivel `PISO NN`; `SOTANO` y `SEMISOTANO` → `SÓTANO`. Código del ambiente (SL01 A03, LA04…) a la columna CÓDIGO; si dos ambientes distintos se llaman igual, también va en el nombre.
- "Toda la sede" / "todo el piso" → `SIN AMBIENTE ESPECÍFICO`. Códigos antiguos (`001010102A …`): se quedan en su sede, en la raíz, con observación.
- 20 niveles nuevos (pisos, edificios); 53 copias unidas (mismo nombre en el mismo lugar); sugerencias de posibles duplicados en OBSERVACIÓN para que el usuario decida.
- `--dry-run`: 0 errores. Simulación con rollback: 252 → 219 ubicaciones, los 3 778 bienes con ubicación la conservan, ninguno queda en una ubicación con hijas.
- **Cargado en `gapti` local el 2026-12-05** (respaldo previo en `storage/app/respaldos/gapti-antes-carga-inicial-v4-20261205-2026.sql`, no versionado). Después: 219 ubicaciones (161 con superior), 0 bienes en ubicaciones con hijas o inexistentes; plantilla nueva (v5) reimportada en seco = todo sin cambios; `siga:sync` = 0 cambios, 0 pendientes, ubicación y responsable de los bienes idénticos a antes.
