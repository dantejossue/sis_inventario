# Evidencia: trazabilidad de bienes TI en el SIGA

Análisis de solo lectura sobre la copia local del SIGA (`SIGA_1372`), hecho el 2026-12-07. Solo incluye conteos, sin nombres de personas.

- **Universo:** bienes TI según el mismo filtro que usa `siga:extraer` (`SigaExtractor::FILTRO_TI`). Son 3 779 bienes: 3 290 vigentes y 489 de baja.
- **Fotos anuales:** salen de `SIG_DET_MOVIM_PATRIMONIO`. Hay una fila por bien y por año, sin duplicados, en dos series:
  - **Cierre:** `MES_PROCESO = '12'`.
  - **Apertura:** `MES_PROCESO` vacío, con fecha de movimiento el 1 de enero.

  Las 1 052 filas de otros meses no se usaron.
- **Desplazamientos registrados:** salen de `SIG_MOVIM_ASIGNACION`. Hay 43 filas en total (8 documentos, de 2018 a 2025); 14 son de bienes TI.
- **Cambio de usuario final:** `EMPLEADO_FINAL` distinto entre dos cortes seguidos.
- **Cambio de ubicación:** `TIPO_UBICAC-COD_UBICAC` distinto entre dos cortes seguidos.
- **Comparación estricta:** solo se compara un bien si tiene fila en los dos cortes.

## 1. Por qué la comparación incluye 2 103 bienes y no los 3 290 vigentes

**2 103 es la cantidad de bienes TI (vigentes y de baja) que tienen al menos una foto de cierre.** La serie de cierre solo contiene bienes con `TIPO_ACTIVO = 1`, es decir, activo fijo depreciable.

| Bienes TI | TIPO_ACTIVO 1 | TIPO_ACTIVO 2 | Total |
|---|---:|---:|---:|
| Vigentes | 1 887 | 1 403 | 3 290 |
| De baja | 236 | 253 | 489 |
| **Total** | **2 123** | **1 656** | **3 779** |
| Con al menos una foto de cierre | 2 103 | 0 | 2 103 |
| Con al menos una foto de apertura | 590 | 1 656 | 2 246 |

- **TIPO_ACTIVO 1:** mediana del valor inicial S/ 3 198.
- **TIPO_ACTIVO 2:** mediana del valor inicial S/ 145 (bienes de menor valor). Solo aparecen en la serie de apertura.
- De los 3 290 vigentes, 1 867 tienen foto de cierre, 1 823 tienen foto de apertura y 3 289 tienen alguna de las dos.
- Cada transición compara menos bienes que 2 103: solo los que tienen fila en los dos cortes (de 522 a 1 656 según el año, ver tabla 3).

## 2. El corte de 2023 existe, pero no muestra cambios

El corte de 2023 existe: tiene 1 203 filas TI en el cierre y 1 182 en la apertura. Lo que falta es el cambio, no el corte.

**Cierre 2022 → 2023**
- Se compararon 1 026 bienes.
- Hubo 0 cambios de usuario y 0 cambios de ubicación.
- En los 1 026 bienes, `FECHA_REG` y `FECHA_ACT` son iguales a las de 2022.

**Apertura 2022 → 2023**
- Se compararon 892 bienes, con 1 solo cambio.

Lo mismo pasa con el cierre 2017 → 2018 (522 bienes comparados, 0 cambios).

**Por qué ese corte no recogió lo que pasó en el año:**
- Hay 12 cambios con fecha de 2023 que recién aparecen en el cierre de 2024.
- Hay 81 cambios con fecha de 2018 que recién aparecen en el cierre de 2019.

Esto es consistente con que el corte de 2023 (y el de 2018) se generó repitiendo los datos del año anterior.

## 3. Cambios por año

### Serie de cierre (dic. año anterior → dic. año)

Es la serie principal, porque el periodo entre cortes coincide con el año.

| Corte anterior → siguiente | Bienes comparados | Cambios de usuario final | Cambios de ubicación | Bienes con algún cambio | Desplazamientos registrados ese año (todos / TI) | Desplazamientos TI en bienes que cambiaron |
|---|---:|---:|---:|---:|---:|---:|
| 2017 → 2018 | 522 | 0 | 0 | 0 | 14 / 2 | 0 |
| 2018 → 2019 | 499 | 433 | 469 | 486 | 0 / 0 | 0 |
| 2019 → 2020 | 766 | 532 | 372 | 630 | 7 / 3 | 1 |
| 2020 → 2021 | 898 | 602 | 840 | 840 | 0 / 0 | 0 |
| 2021 → 2022 | 972 | 652 | 384 | 775 | 6 / 4 | 2 |
| 2022 → 2023 | 1 026 | 0 | 0 | 0 | 2 / 0 | 0 |
| 2023 → 2024 | 1 037 | 147 | 261 | 262 | 11 / 5 | 0 |
| 2024 → 2025 | 1 656 | 17 | 0 | 17 | 3 / 0 | 0 |
| 2025 → hoy (vigentes) | 1 867 | 0 | 0 | 0 | 0 / 0 | 0 |
| **Total** | | **2 383** | **2 326** | **3 010** | **43 / 14** | **3** |

### Serie de apertura (1-ene → 1-ene del año siguiente)

En esta serie, los desplazamientos se cuentan en el año del corte anterior.

| Corte anterior → siguiente | Bienes comparados | Cambios de usuario final | Cambios de ubicación | Bienes con algún cambio | Desplazamientos registrados ese año (todos / TI) | Desplazamientos TI en bienes que cambiaron |
|---|---:|---:|---:|---:|---:|---:|
| 2017 → 2018 | 709 | 0 | 0 | 0 | 0 / 0 | 0 |
| 2018 → 2019 | 629 | 557 | 593 | 610 | 14 / 2 | 0 |
| 2019 → 2020 | 758 | 519 | 376 | 617 | 0 / 0 | 0 |
| 2020 → 2021 | 794 | 557 | 746 | 746 | 7 / 3 | 0 |
| 2021 → 2022 | 810 | 529 | 296 | 639 | 0 / 0 | 0 |
| 2022 → 2023 | 892 | 1 | 1 | 1 | 6 / 4 | 0 |
| 2023 → 2024 | 989 | 161 | 245 | 257 | 2 / 0 | 0 |
| 2024 → 2025 | 1 025 | 13 | 0 | 13 | 11 / 5 | 0 |
| 2025 → hoy (vigentes) | 1 314 | 0 | 0 | 0 | 3 / 0 | 0 |
| **Total** | | **2 337** | **2 257** | **2 883** | | **0** |

**Resumen:** en la serie de cierre hay 3 010 bienes con cambio entre cortes. En el mismo periodo, solo 3 de esos bienes tienen un desplazamiento registrado en `SIG_MOVIM_ASIGNACION`.

## 4. ¿Se concentran cerca del cierre de diciembre?

**Con las fechas del SIGA no se puede estimar.** La fila de cada corte no guarda la fecha del cambio. `FECHA_REG` y `FECHA_ACT` se repiten de un corte a otro aunque el usuario o la ubicación cambien:

- En 7 de las 8 transiciones de cierre, el 100 % de los bienes comparados tiene las mismas dos fechas que en el corte anterior.
- La única excepción es 2023 → 2024: 934 de 1 037 bienes tienen las mismas fechas.

Si aun así se usa `FECHA_ACT` de la fila del corte siguiente, los 3 010 cambios de la serie de cierre se reparten así:

| Fecha de `FECHA_ACT` | Bienes con cambio |
|---|---:|
| Sin fecha | 1 393 |
| Anterior al año del periodo (no puede ser la fecha del cambio) | 1 432 |
| Dentro del año del periodo, de enero a marzo | 185 |
| Dentro del año del periodo, de abril a octubre | 0 |
| Dentro del año del periodo, de noviembre a diciembre (cerca del cierre) | 0 |
| **Total** | **3 010** |

- **Cambios con fecha dentro del año:** son 185, todos de enero a marzo, y casi todos en 2024 (145). Las tres fechas con más cambios son 2024-02-09 (53), 2024-03-23 (46) y 2024-03-25 (19). Podrían ser ajustes del inventario del año anterior hechos a inicio de año, pero esta fecha no permite confirmarlo.
- **Ningún cambio fechado** cae en noviembre o diciembre del año del periodo.
- **Serie de apertura:** el resultado es parecido. De 2 883 cambios:
  - 1 700 no tienen fecha.
  - 617 tienen fecha anterior al año del periodo.
  - 271 tienen fecha posterior al corte.
  - 295 caen dentro del año: 136 de enero a marzo, 142 de abril a octubre y 17 de noviembre a diciembre.
