<?php

namespace App\Services\Siga;

use App\Models\Activo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Orquesta una corrida de sincronización SIGA -> GAPTI:
 *
 *  1. Lee el query consolidado contra la conexión 'siga' (solo lectura).
 *  2. Por cada fila, resuelve categoría/marca/modelo/colaborador/ubicación
 *     contra las tablas de correspondencia (SigaCorrespondenceResolver).
 *  3. Si el codigo_siga ya existe en `activo`, reconcilia en 3 vías contra
 *     el snapshot guardado en la última corrida; si no existe, lo crea.
 *
 * Nunca escribe en SIGA. Nunca bloquea la corrida completa por una fila con
 * datos faltantes: esa fila se guarda igual, con lo que se pudo resolver, y
 * las dimensiones sin resolver quedan como pendientes para revisión manual.
 */
class SigaSyncService
{
    private const QUERY_CONSOLIDADO = <<<'SQL'
        SELECT
            p.CODIGO_ACTIVO AS codigo_patrimonial,
            CONCAT(p.SEC_EJEC, '-', p.TIPO_MODALIDAD, '-', p.SECUENCIA) AS codigo_siga,
            p.NRO_SERIE AS numero_serie,
            p.CARACTERISTICAS AS descripcion,
            p.OBSERVACIONES AS observaciones,

            CASE CONCAT(p.GRUPO_BIEN, '-', p.FAMILIA_BIEN)
                WHEN '14-0003' THEN 'Software/Licencia'
                WHEN '14-0004' THEN 'Software/Licencia'
                WHEN '74-0500' THEN 'Laptop'
                WHEN '74-9950' THEN 'CPU'
                WHEN '74-9956' THEN 'CPU'
                WHEN '74-0950' THEN 'CPU'
                WHEN '74-7700' THEN 'Monitor'
                WHEN '74-8037' THEN 'Monitor'
                WHEN '74-7868' THEN 'All in One'
                WHEN '95-5835' THEN 'Monitor'
                WHEN '74-9500' THEN 'Teclado'
                WHEN '74-9556' THEN 'Teclado'
                WHEN '74-8224' THEN 'Mouse'
                WHEN '74-9493' THEN 'Tableta'
                WHEN '74-9200' THEN 'Servidor'
                WHEN '74-3650' THEN 'Impresora'
                WHEN '74-4100' THEN 'Impresora'
                WHEN '74-4550' THEN 'Impresora'
                WHEN '74-5000' THEN 'Impresora'
                WHEN '74-3200' THEN 'Impresora'
                WHEN '74-3875' THEN 'Impresora'
                WHEN '74-2358' THEN 'Multifuncional/Fotocopiadora'
                WHEN '74-2726' THEN 'Multifuncional/Fotocopiadora'
                WHEN '74-2325' THEN 'Multifuncional/Fotocopiadora'
                WHEN '74-0050' THEN 'Escáner'
                WHEN '74-1850' THEN 'Almacenamiento'
                WHEN '74-9481' THEN 'Almacenamiento'
                WHEN '95-8117' THEN 'Red'
                WHEN '95-7536' THEN 'Red'
                WHEN '95-6742' THEN 'Red'
                WHEN '95-7832' THEN 'Red'
                WHEN '74-0029' THEN 'Balanceador de carga'
                WHEN '74-9992' THEN 'Cámara web'
                WHEN '74-5675' THEN 'Lector tarjetas/códigos'
                WHEN '74-7095' THEN 'Lector tarjetas/códigos'
                WHEN '74-6350' THEN 'Lector tarjetas/códigos'
                WHEN '46-0050' THEN 'UPS/Protección de energía'
                WHEN '46-5215' THEN 'UPS/Protección de energía'
                WHEN '46-8659' THEN 'UPS/Protección de energía'
                WHEN '46-6076' THEN 'UPS/Protección de energía'
                WHEN '46-1341' THEN 'UPS/Protección de energía'
                WHEN '95-6644' THEN 'Proyección/Pantallas'
                WHEN '95-7834' THEN 'Proyección/Pantallas'
                WHEN '74-6070' THEN 'Proyección/Pantallas'
                WHEN '95-1561' THEN 'Telefonía'
                WHEN '95-3465' THEN 'Telefonía'
                WHEN '95-8287' THEN 'Telefonía'
                WHEN '95-8325' THEN 'Telefonía'
                WHEN '95-8363' THEN 'Telefonía'
                WHEN '95-1474' THEN 'CCTV/Cámaras de seguridad'
                WHEN '95-1467' THEN 'CCTV/Cámaras de seguridad'
                WHEN '95-1470' THEN 'CCTV/Cámaras de seguridad'
                WHEN '95-1599' THEN 'CCTV/Cámaras de seguridad'
                WHEN '95-5491' THEN 'Audio'
                WHEN '95-5529' THEN 'Audio'
                WHEN '95-6039' THEN 'Audio'
                WHEN '95-5340' THEN 'Audio'
                WHEN '95-0163' THEN 'Audio'
                WHEN '95-1335' THEN 'Audio'
                WHEN '95-2846' THEN 'Audio'
                WHEN '95-1070' THEN 'Audio'
                WHEN '95-6058' THEN 'Audio'
                WHEN '95-1864' THEN 'Audio'
                WHEN '95-2166' THEN 'Audio'
                WHEN '95-6549' THEN 'Audio'
                WHEN '95-6637' THEN 'Audio'
                WHEN '95-5472' THEN 'Audio'
                WHEN '95-7003' THEN 'Audio'
                WHEN '95-8586' THEN 'Televisor'
                WHEN '95-8514' THEN 'Televisor'
                WHEN '95-3337' THEN 'Radio'
                WHEN '95-7044' THEN 'Radio'
                WHEN '95-4528' THEN 'Video (grabadores/reproductores)'
                WHEN '95-7498' THEN 'Video (grabadores/reproductores)'
                WHEN '95-5554' THEN 'Video (grabadores/reproductores)'
                WHEN '95-4565' THEN 'Video (grabadores/reproductores)'
                WHEN '95-5845' THEN 'Video (grabadores/reproductores)'
                WHEN '95-7513' THEN 'Video (grabadores/reproductores)'
                WHEN '95-7449' THEN 'Video (grabadores/reproductores)'
                WHEN '95-3186' THEN 'GPS'
                WHEN '95-9081' THEN 'Transmisor HDMI'
                WHEN '95-4615' THEN 'Impresión especial (3D/tarjetas)'
                WHEN '95-4627' THEN 'Impresión especial (3D/tarjetas)'
                WHEN '95-0503' THEN 'Antena'
                WHEN '95-7814' THEN 'Biométrico'
                WHEN '95-3384' THEN 'Videoconferencia'
                WHEN '74-7123' THEN 'Lentes de realidad virtual'
                WHEN '95-3077' THEN 'Certificación de cableado'
                WHEN '95-0466' THEN 'Certificación de cableado'
                ELSE 'Sin clasificar'
            END AS categoria_ti,
            p.GRUPO_BIEN,
            p.CLASE_BIEN,
            p.FAMILIA_BIEN,
            p.ITEM_BIEN,

            p.TIPO_MARCA,
            p.MARCA,
            mca.NOMBRE AS marca_siga,
            p.MODELO AS modelo_siga,

            CASE
                WHEN p.ESTADO = 2 AND d.ESTADO_CONSERV_FIN IS NOT NULL THEN
                    CASE d.ESTADO_CONSERV_FIN
                        WHEN '1' THEN 'BUENO' WHEN '2' THEN 'REGULAR' WHEN '3' THEN 'MALO'
                        WHEN '4' THEN 'MALO' WHEN '5' THEN 'NUEVO' WHEN '6' THEN 'MALO' WHEN '7' THEN 'MALO'
                        ELSE NULL
                    END
                ELSE
                    CASE p.ESTADO_CONSERV
                        WHEN '1' THEN 'BUENO' WHEN '2' THEN 'REGULAR' WHEN '3' THEN 'MALO'
                        WHEN '4' THEN 'MALO' WHEN '5' THEN 'NUEVO' WHEN '6' THEN 'MALO' WHEN '7' THEN 'MALO'
                        ELSE NULL
                    END
            END AS condicion_actual,

            CASE
                WHEN p.ESTADO = 2 THEN 'DADO_DE_BAJA'
                WHEN p.ESTADO = 1 AND p.ESTADO_ACTUAL = 'S' THEN 'EN_USO'
                WHEN p.ESTADO = 1 AND p.ESTADO_ACTUAL = 'N' THEN 'DISPONIBLE'
                ELSE 'DISPONIBLE'
            END AS situacion_actual,

            p.FECHA_COMPRA AS fecha_adquisicion,
            p.VALOR_COMPRA AS valor_compra,
            p.NRO_PECOSA AS numero_pecosa,
            p.NRO_ORDEN AS numero_orden_compra,
            prov.NOMBRE_PROV AS proveedor_nombre,
            p.FECHA_GARANTIA AS garantia_inicio,
            p.FECHA_GARANTIA_FIN AS garantia_fin,

            p.EMPLEADO_FINAL,
            p.TIPO_UBICAC,
            p.COD_UBICAC,
            ubi.UBICAC_FISICA AS ubicacion_siga,
            p.SEDE,
            p.pliego,

            p.OBSERV_FISICO AS observaciones_tecnicas,
            p.ANO_EJE,
            p.CENTRO_COSTO,
            cc.NOMBRE_DEPEND AS CENTRO_COSTO_DESC

        FROM dbo.SIG_PATRIMONIO p
        LEFT JOIN dbo.CATALOGO_BIEN_SERV cat
            ON cat.SEC_EJEC = p.SEC_EJEC AND cat.TIPO_BIEN = p.TIPO_BIEN
           AND cat.GRUPO_BIEN = p.GRUPO_BIEN AND cat.CLASE_BIEN = p.CLASE_BIEN
           AND cat.FAMILIA_BIEN = p.FAMILIA_BIEN AND cat.ITEM_BIEN = p.ITEM_BIEN
        LEFT JOIN dbo.MARCA mca ON mca.TIPO_MARCA = p.TIPO_MARCA AND mca.MARCA = p.MARCA
        LEFT JOIN dbo.SIG_CONTRATISTAS prov ON prov.PROVEEDOR = p.PROVEEDOR
        LEFT JOIN dbo.SIG_UBICAC_FISICA ubi ON ubi.TIPO_UBICAC = p.TIPO_UBICAC AND ubi.COD_UBICAC = p.COD_UBICAC
        LEFT JOIN dbo.SIG_SEDES sed ON sed.sede = p.SEDE AND sed.pliego = p.pliego
        LEFT JOIN dbo.SIG_CENTRO_COSTO cc ON cc.ANO_EJE = p.ANO_EJE AND cc.SEC_EJEC = p.SEC_EJEC AND cc.CENTRO_COSTO = p.CENTRO_COSTO
        LEFT JOIN dbo.SIG_DET_MOVIM_PATRIMONIO d
            ON d.SEC_EJEC = p.SEC_EJEC AND d.TIPO_MODALIDAD = p.TIPO_MODALIDAD
           AND d.SECUENCIA = p.SECUENCIA AND d.NRO_MOV_BAJA = p.NRO_MOV_BAJA

        WHERE
            (p.GRUPO_BIEN = '74' AND p.CLASE_BIEN = '08')
         OR (p.GRUPO_BIEN = '14' AND p.CLASE_BIEN = '04')
         OR (p.GRUPO_BIEN = '95' AND p.CLASE_BIEN = '22' AND p.FAMILIA_BIEN <> '8174')
         OR (p.GRUPO_BIEN = '46' AND p.CLASE_BIEN = '22' AND p.FAMILIA_BIEN IN ('0050','5215','8659','6076','1341'))
         OR (p.GRUPO_BIEN = '74' AND p.CLASE_BIEN = '22' AND (
               cat.NOMBRE_ITEM LIKE '%MULTIFUNCIONAL%'
            OR cat.NOMBRE_ITEM LIKE '%FOTOCOPIADORA%'
            OR cat.NOMBRE_ITEM LIKE '%PANTALLA INTERACTIVA%'
            OR cat.NOMBRE_ITEM LIKE '%PIZARRA DIGITAL%'
            OR cat.NOMBRE_ITEM LIKE '%DUPLICADORA%'
         ))
        SQL;

    /** Campos que GAPTI y SIGA pueden mover por separado => conciliación de 3 vías. */
    private const CAMPOS_CONCILIADOS = [
        'id_ubicacion_actual' => 'id_ubicacion_siga',
        'id_responsable_actual' => 'id_responsable_siga',
        'condicion_actual' => 'condicion_actual_siga',
        'situacion_actual' => 'situacion_actual_siga',
    ];

    private const MOTIVO_HISTORIAL = 'Sincronización SIGA (siga:sync)';

    private SigaCorrespondenceResolver $resolver;

    private int $filasLeidas = 0;
    private int $activosNuevos = 0;
    private int $activosActualizados = 0;
    private int $activosMarcadosPendiente = 0;
    private int $filasConError = 0;

    public function __construct(?SigaCorrespondenceResolver $resolver = null)
    {
        $this->resolver = $resolver ?? new SigaCorrespondenceResolver();
    }

    public function ejecutar(): array
    {
        $pendientesAntes = DB::table('siga_pendientes')->count();

        DB::connection('siga')
            ->table(DB::raw("({$this->queryTexto()}) AS x"))
            ->orderBy('codigo_siga')
            ->cursor()
            ->each(function (object $fila): void {
                $this->filasLeidas++;

                // Una fila con datos inválidos (p. ej. sin código patrimonial) no
                // debe tumbar la corrida completa: se loguea y se sigue.
                try {
                    DB::transaction(fn () => $this->procesarFila($fila));
                } catch (Throwable $e) {
                    $this->filasConError++;
                    Log::warning('siga:sync — fila omitida por error: ' . $e->getMessage(), [
                        'codigo_siga' => $fila->codigo_siga ?? null,
                        'codigo_patrimonial' => $fila->codigo_patrimonial ?? null,
                    ]);
                }
            });

        $pendientesDespues = DB::table('siga_pendientes')->count();

        return [
            'filas_leidas' => $this->filasLeidas,
            'activos_nuevos' => $this->activosNuevos,
            'activos_actualizados' => $this->activosActualizados,
            'activos_marcados_pendiente' => $this->activosMarcadosPendiente,
            'valores_pendientes_nuevos' => max(0, $pendientesDespues - $pendientesAntes),
            'filas_con_error' => $this->filasConError,
        ];
    }

    private function queryTexto(): string
    {
        return self::QUERY_CONSOLIDADO;
    }

    private function procesarFila(object $fila): void
    {
        $codigoSiga = trim((string) $fila->codigo_siga);
        $codigoPatrimonial = trim((string) $fila->codigo_patrimonial);

        $idCategoria = $this->resolver->resolverCategoria($fila->categoria_ti, $codigoSiga);
        $idMarca = $this->resolver->resolverMarca($fila->marca_siga, $codigoSiga);
        $idModelo = $this->resolver->resolverModelo($idMarca, $fila->modelo_siga, $codigoSiga);
        $idSede = $this->resolver->resolverSede($fila->SEDE, $fila->pliego);
        $idUbicacion = $this->resolver->resolverUbicacion($idSede, $fila->ubicacion_siga, $codigoSiga);
        $idResponsable = $this->resolver->resolverColaborador($fila->EMPLEADO_FINAL, $codigoSiga);

        $snapshotNuevo = [
            'id_ubicacion_siga' => $idUbicacion,
            'id_responsable_siga' => $idResponsable,
            'condicion_actual_siga' => $fila->condicion_actual,
            'situacion_actual_siga' => $fila->situacion_actual,
        ];

        $activo = $this->buscarActivo($codigoSiga, $codigoPatrimonial);

        if ($activo === null) {
            if ($codigoPatrimonial === '') {
                throw new RuntimeException("Fila SIGA {$codigoSiga} sin código patrimonial; no se puede crear el activo.");
            }

            $activo = $this->crearActivo($fila, $codigoSiga, $codigoPatrimonial, $idCategoria, $idModelo, $idUbicacion, $idResponsable);
            $this->guardarSnapshot($activo->id_activo, $codigoSiga, $snapshotNuevo, $fila);
            $this->activosNuevos++;

            return;
        }

        // Un activo dado de baja lógica en GAPTI no se toca; solo se refresca su snapshot.
        if ($activo->trashed()) {
            $this->guardarSnapshot($activo->id_activo, $codigoSiga, $snapshotNuevo, $fila);

            return;
        }

        $this->reconciliar($activo, $codigoSiga, $snapshotNuevo, $idCategoria, $idModelo, $fila);
    }

    /**
     * Busca por codigo_siga y, si no aparece, por codigo_patrimonial: los activos
     * registrados antes del sync pueden tener codigo_siga vacío o en otro formato.
     * Incluye los dados de baja lógica para no duplicarlos.
     */
    private function buscarActivo(string $codigoSiga, string $codigoPatrimonial): ?Activo
    {
        $activo = Activo::withTrashed()->where('codigo_siga', $codigoSiga)->first();

        if ($activo === null && $codigoPatrimonial !== '') {
            $activo = Activo::withTrashed()->where('codigo_patrimonial', $codigoPatrimonial)->first();
            $activo?->forceFill(['codigo_siga' => $codigoSiga]);
        }

        return $activo;
    }

    private function crearActivo(
        object $fila,
        string $codigoSiga,
        string $codigoPatrimonial,
        ?int $idCategoria,
        ?int $idModelo,
        ?int $idUbicacion,
        ?int $idResponsable,
    ): Activo {
        $activo = new Activo([
            'id_modelo' => $idModelo,
            'id_categoria' => $idCategoria,
            'id_ubicacion_actual' => $idUbicacion,
            'id_responsable_actual' => $idResponsable,
            'codigo_patrimonial' => $codigoPatrimonial,
            'codigo_siga' => $codigoSiga,
            'numero_pecosa' => $fila->numero_pecosa,
            'numero_orden_compra' => $fila->numero_orden_compra,
            'fecha_alta_siga' => now()->toDateString(),
            'numero_serie' => $fila->numero_serie,
            'descripcion' => $fila->descripcion,
            'fecha_adquisicion' => $fila->fecha_adquisicion,
            'valor_compra' => $fila->valor_compra,
            'proveedor' => $fila->proveedor_nombre,
            'garantia_inicio' => $fila->garantia_inicio,
            'garantia_fin' => $fila->garantia_fin,
            'observaciones' => $fila->observaciones,
            'condicion_actual' => $fila->condicion_actual ?? 'BUENO',
            'situacion_actual' => $fila->situacion_actual ?? 'DISPONIBLE',
            'origen_registro' => 'REGULARIZACION',
            'estado_siga' => $this->estadoCatalogos($idCategoria, $idModelo),
        ]);

        $activo->marcarOrigenCondicion('REGULARIZACION', null, null, self::MOTIVO_HISTORIAL);
        $activo->save();

        $activo->asegurarFichaTecnica($this->valoresInicialesFicha($fila));

        return $activo;
    }

    /**
     * OBSERVADO = visible pero con catálogos por resolver (categoría o modelo).
     * El modelo genérico conserva la marca, pero el modelo real sigue faltando.
     */
    private function estadoCatalogos(?int $idCategoria, ?int $idModelo): string
    {
        return ($idCategoria === null || $idModelo === null || $this->resolver->esModeloGenerico($idModelo))
            ? 'OBSERVADO'
            : 'REGISTRADO';
    }

    /**
     * Conciliación de 3 vías: valor actual en GAPTI vs. último snapshot de
     * SIGA vs. valor nuevo que SIGA trae ahora. Ver el comentario en la
     * migración de siga_asset_snapshots para el razonamiento completo.
     *
     * Reglas adicionales:
     * - Sin snapshot previo (primera corrida sobre un activo que ya existía en
     *   GAPTI) no hay contra qué comparar: solo se completan los campos vacíos
     *   y el snapshot queda como línea base. Nunca se pisa lo cargado a mano.
     * - Un valor de SIGA que no se pudo resolver (NULL) nunca reemplaza un
     *   valor existente en GAPTI.
     * - Si GAPTI y SIGA ya coinciden, no hay conflicto aunque ambos se movieran.
     * - Un PENDIENTE_ACTUALIZACION se mantiene hasta que GAPTI y SIGA vuelvan a
     *   coincidir; no se limpia solo en la corrida siguiente.
     */
    private function reconciliar(
        Activo $activo,
        string $codigoSiga,
        array $snapshotNuevo,
        ?int $idCategoria,
        ?int $idModelo,
        object $fila,
    ): void {
        $snapshotAnterior = DB::table('siga_asset_snapshots')->where('id_activo', $activo->id_activo)->first();

        $cambiosAutomaticos = [];
        $hayConflicto = false;
        $hayDiferencia = false;

        foreach (self::CAMPOS_CONCILIADOS as $campoGapti => $campoSiga) {
            $valorGapti = $activo->{$campoGapti};
            $valorSigaNuevo = $snapshotNuevo[$campoSiga];

            if ($valorSigaNuevo === null) {
                continue; // SIGA no trae dato resoluble: nada que aplicar ni comparar.
            }

            if ($valorGapti == $valorSigaNuevo) {
                continue; // Ya coinciden.
            }

            if ($valorGapti === null) {
                $cambiosAutomaticos[$campoGapti] = $valorSigaNuevo; // Completar vacío.
                continue;
            }

            if ($snapshotAnterior === null) {
                $hayDiferencia = true; // Línea base: se respeta GAPTI.
                continue;
            }

            $valorSnapshotAnterior = $snapshotAnterior->{$campoSiga};
            $sigaCambio = $valorSigaNuevo != $valorSnapshotAnterior;
            $gaptiDivergioLocalmente = $valorGapti != $valorSnapshotAnterior;

            if (! $sigaCambio) {
                $hayDiferencia = true; // Solo GAPTI se movió: va adelantado a SIGA.
                continue;
            }

            if ($gaptiDivergioLocalmente) {
                // GAPTI se movió por su cuenta Y SIGA también cambió de forma distinta: conflicto real.
                $hayConflicto = true;
                $hayDiferencia = true;
            } else {
                // GAPTI no había divergido: SIGA manda, se actualiza automáticamente.
                $cambiosAutomaticos[$campoGapti] = $valorSigaNuevo;
            }
        }

        // Los catálogos (categoría/modelo) nunca generan conflicto de "quién manda":
        // solo GAPTI los asigna, así que si SIGA ahora resuelve algo que antes
        // estaba NULL se completa; si ya había un valor puesto a mano, se respeta.
        // El modelo genérico cuenta como vacío: un modelo real de SIGA lo reemplaza.
        if ($activo->id_categoria === null && $idCategoria !== null) {
            $cambiosAutomaticos['id_categoria'] = $idCategoria;
        }
        $sigaTraeModeloReal = $idModelo !== null && ! $this->resolver->esModeloGenerico($idModelo);
        if (($activo->id_modelo === null && $idModelo !== null)
            || ($this->resolver->esModeloGenerico($activo->id_modelo) && $sigaTraeModeloReal)) {
            $cambiosAutomaticos['id_modelo'] = $idModelo;
        }

        if ($cambiosAutomaticos !== []) {
            $activo->fill($cambiosAutomaticos);
        }

        $conflictoPrevioAbierto = $activo->getOriginal('estado_siga') === 'PENDIENTE_ACTUALIZACION' && $hayDiferencia;

        $activo->estado_siga = ($hayConflicto || $conflictoPrevioAbierto)
            ? 'PENDIENTE_ACTUALIZACION'
            : $this->estadoCatalogos($activo->id_categoria, $activo->id_modelo);

        if ($activo->isDirty('condicion_actual')) {
            $activo->marcarOrigenCondicion('REGULARIZACION', null, null, self::MOTIVO_HISTORIAL);
        }

        $activo->save();

        // Completa la ficha que falte (p. ej. activos de corridas anteriores o
        // cuya categoría se resolvió ahora); una ficha existente no se toca.
        $activo->asegurarFichaTecnica($this->valoresInicialesFicha($fila));

        $this->guardarSnapshot($activo->id_activo, $codigoSiga, $snapshotNuevo, $fila);

        if ($hayConflicto) {
            $this->activosMarcadosPendiente++;
            Log::info("siga:sync — conflicto de reconciliación en {$codigoSiga}, revisar manualmente.");
        } elseif ($cambiosAutomaticos !== []) {
            $this->activosActualizados++;
        }
    }

    /**
     * OBSERV_FISICO de SIGA solo se lleva a la ficha al crearla. En categorías
     * sin ficha técnica queda únicamente en raw_siga del snapshot.
     */
    private function valoresInicialesFicha(object $fila): array
    {
        return blank($fila->observaciones_tecnicas)
            ? []
            : ['observaciones_tecnicas' => $fila->observaciones_tecnicas];
    }

    private function guardarSnapshot(int $idActivo, string $codigoSiga, array $snapshot, object $filaCruda): void
    {
        DB::table('siga_asset_snapshots')->updateOrInsert(
            ['id_activo' => $idActivo],
            [
                'codigo_siga' => $codigoSiga,
                'id_ubicacion_siga' => $snapshot['id_ubicacion_siga'],
                'id_responsable_siga' => $snapshot['id_responsable_siga'],
                'condicion_actual_siga' => $snapshot['condicion_actual_siga'],
                'situacion_actual_siga' => $snapshot['situacion_actual_siga'],
                'raw_siga' => json_encode($filaCruda, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                'sincronizado_en' => now(),
            ]
        );
    }
}
