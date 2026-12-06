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
