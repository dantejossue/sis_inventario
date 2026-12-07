<?php

namespace App\Services\Siga;

use App\Models\Activo;
use App\Models\AuditoriaCambio;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Orquesta una corrida de sincronización SIGA -> GAPTI (paso 2 de la
 * integración; el paso 1 es siga:extraer):
 *
 *  1. Lee la tabla espejo siga_patrimonio_ti (MySQL); nunca consulta SIGA.
 *  2. Interpreta cada fila con las reglas de GAPTI (SigaReglas) y resuelve
 *     categoría/marca/modelo/colaborador/ubicación contra las tablas de
 *     correspondencia (SigaCorrespondenceResolver).
 *  3. Si el codigo_siga ya existe en `activo`, reconcilia en 3 vías contra
 *     el snapshot guardado en la última corrida; si no existe, lo crea.
 *
 * Ubicación y responsable los lleva GAPTI (decisión 2026-12-05): en el SIGA
 * la ubicación es poco fiable (la mayoría de bienes está en "toda la sede" o
 * en códigos antiguos). Un bien nuevo entra con el responsable de SIGA (DNI)
 * y SIN ubicación ("Por ubicar"): la fija la OTI al entregarlo. Después del
 * alta SIGA no vuelve a cambiar ninguno de los dos; lo que SIGA diga queda en
 * el snapshot solo como referencia.
 *
 * Procesa por bloques: una transacción por bloque, con un savepoint por fila,
 * y activos/snapshots del bloque precargados. Nunca bloquea la corrida
 * completa por una fila con datos faltantes: esa fila se guarda igual, con lo
 * que se pudo resolver, y las dimensiones sin resolver quedan como pendientes
 * para revisión manual.
 */
class SigaSyncService
{
    private const TABLA_ESPEJO = 'siga_patrimonio_ti';

    private const FILAS_POR_BLOQUE = 500;

    /**
     * Campos que GAPTI y SIGA pueden mover por separado => conciliación de 3 vías.
     * Ubicación y responsable no están: los lleva GAPTI (ver el comentario de la clase).
     */
    public const CAMPOS_CONCILIADOS = [
        'condicion_actual' => 'condicion_actual_siga',
        'situacion_actual' => 'situacion_actual_siga',
    ];

    /**
     * Catálogos: los lleva GAPTI y la sincronización solo completa vacíos. Si
     * SIGA cambia uno en un bien ya registrado y no coincide con GAPTI, se
     * avisa (snapshot.aviso_catalogo) sin tocar el bien.
     */
    public const CAMPOS_CATALOGO = [
        'id_categoria' => 'id_categoria_siga',
        'id_marca' => 'id_marca_siga',
        'id_modelo' => 'id_modelo_siga',
    ];

    private const MOTIVO_HISTORIAL = 'Sincronización SIGA (siga:sync)';

    private SigaCorrespondenceResolver $resolver;

    private int $filasLeidas = 0;
    private int $activosNuevos = 0;
    private int $activosActualizados = 0;
    private int $activosMarcadosPendiente = 0;
    private int $activosBajaEnSiga = 0;
    private int $activosNoEncontrados = 0;
    private int $filasConError = 0;

    public function __construct(?SigaCorrespondenceResolver $resolver = null)
    {
        $this->resolver = $resolver ?? new SigaCorrespondenceResolver();
    }

    /**
     * @throws RuntimeException si la tabla espejo está vacía (nunca se corrió siga:extraer).
     */
    public function ejecutar(): array
    {
        // Se lee completa de una vez: si siga:extraer la reemplaza a mitad de
        // la corrida, esta sigue trabajando sobre una sola copia coherente.
        $filas = DB::table(self::TABLA_ESPEJO)->orderBy('codigo_siga')->get();

        if ($filas->isEmpty()) {
            throw new RuntimeException('La tabla espejo ' . self::TABLA_ESPEJO . ' está vacía; ejecuta primero php artisan siga:extraer.');
        }

        $pendientesAntes = DB::table('siga_pendientes')->count();

        foreach ($filas->chunk(self::FILAS_POR_BLOQUE) as $bloque) {
            $this->procesarBloque($bloque);
        }

        // Los snapshots sin cambios no se reescriben; igual queda constancia de que se leyeron.
        DB::update(
            'UPDATE siga_asset_snapshots s JOIN ' . self::TABLA_ESPEJO . ' t ON t.codigo_siga = s.codigo_siga SET s.sincronizado_en = ?',
            [now()],
        );

        $this->activosNoEncontrados = $this->marcarNoEncontrados();

        $pendientesDespues = DB::table('siga_pendientes')->count();

        // Solo con la corrida completa y sin filas con error se sabe qué
        // pendientes ya no aparecen (una fila que falló no registró los suyos).
        $pendientesCerrados = $this->filasConError === 0 ? $this->cerrarPendientesNoVistos() : 0;

        return [
            'filas_leidas' => $this->filasLeidas,
            'activos_nuevos' => $this->activosNuevos,
            'activos_actualizados' => $this->activosActualizados,
            'activos_marcados_pendiente' => $this->activosMarcadosPendiente,
            'activos_baja_en_siga' => $this->activosBajaEnSiga,
            'activos_no_encontrados' => $this->activosNoEncontrados,
            'valores_pendientes_nuevos' => max(0, $pendientesDespues - $pendientesAntes),
            'pendientes_cerrados' => $pendientesCerrados,
            'filas_con_error' => $this->filasConError,
        ];
    }

    /**
     * Activos que SIGA trajo alguna vez (tienen snapshot) pero cuyo bien ya no
     * está en el espejo: quedan en NO_ENCONTRADO_EN_SIGA. No se toca nada más
     * (ni situación, ni baja, ni borrado lógico); si el bien vuelve, la
     * conciliación recalcula su estado_siga en esa misma corrida. Los activos
     * con baja lógica se saltan, igual que en la conciliación.
     *
     * @return int activos no encontrados en esta corrida (nuevos y de antes)
     */
    private function marcarNoEncontrados(): int
    {
        $noEncontrados = DB::table('activo as a')
            ->join('siga_asset_snapshots as s', 's.id_activo', '=', 'a.id_activo')
            ->leftJoin(self::TABLA_ESPEJO . ' as t', 't.codigo_siga', '=', 's.codigo_siga')
            ->whereNull('t.codigo_siga')
            ->whereNull('a.deleted_at')
            ->pluck('a.id_activo');

        if ($noEncontrados->isNotEmpty()) {
            DB::table('activo')
                ->whereIn('id_activo', $noEncontrados)
                ->where('estado_siga', '!=', 'NO_ENCONTRADO_EN_SIGA')
                ->update(['estado_siga' => 'NO_ENCONTRADO_EN_SIGA']);

            Log::warning("siga:sync — {$noEncontrados->count()} activo(s) ya no están en la copia de SIGA (NO_ENCONTRADO_EN_SIGA).");
        }

        return $noEncontrados->count();
    }

    /** Cierra los pendientes que no aparecieron en la corrida y deja constancia en auditoría. */
    private function cerrarPendientesNoVistos(): int
    {
        $cerrados = $this->resolver->cerrarPendientesNoVistos();

        foreach ($cerrados as $p) {
            AuditoriaCambio::registrar('SIGA_PENDIENTE', $p->id_pendiente, 'ACTUALIZAR',
                ['estado' => 'PENDIENTE'],
                ['estado' => 'RESUELTO', 'tipo' => $p->tipo, 'id_destino' => null],
                "Cerrado por " . self::MOTIVO_HISTORIAL . ": ya no aparece en la sincronización — {$p->tipo}: {$p->valor_origen}");
        }

        return count($cerrados);
    }

    private function procesarBloque(Collection $bloque): void
    {
        $activos = $this->precargarActivos($bloque);
        $snapshots = DB::table('siga_asset_snapshots')
            ->whereIn('id_activo', $activos->pluck('id_activo'))
            ->get()
            ->keyBy('id_activo');

        DB::transaction(function () use ($bloque, $activos, $snapshots): void {
            foreach ($bloque as $fila) {
                $this->filasLeidas++;

                // Una fila con datos inválidos (p. ej. sin código patrimonial) no
                // debe tumbar el bloque: se deshace solo su savepoint, se loguea y se sigue.
                try {
                    DB::transaction(fn () => $this->procesarFila($fila, $activos, $snapshots));
                } catch (Throwable $e) {
                    $this->filasConError++;
                    Log::warning('siga:sync — fila omitida por error: ' . $e->getMessage(), [
                        'codigo_siga' => $fila->codigo_siga ?? null,
                        'codigo_patrimonial' => $fila->codigo_activo ?? null,
                    ]);
                }
            }
        });
    }

    /**
     * Activos del bloque indexados por codigo_siga y, para los que no aparecen
     * así, por codigo_patrimonial: los registrados antes del sync pueden tener
     * codigo_siga vacío o en otro formato. Incluye los dados de baja lógica
     * para no duplicarlos. Trae las relaciones que usa asegurarFichaTecnica.
     *
     * @return Collection<string, Activo> claves "siga:<codigo>" y "pat:<codigo>"
     */
    private function precargarActivos(Collection $bloque): Collection
    {
        $relaciones = ['categoria', 'activoTecnico'];

        $porCodigoSiga = Activo::withTrashed()->with($relaciones)
            ->whereIn('codigo_siga', $bloque->pluck('codigo_siga'))
            ->get()
            ->keyBy(fn (Activo $a) => 'siga:' . $a->codigo_siga);

        $patrimonialesSinMatch = $bloque
            ->reject(fn (object $f) => $porCodigoSiga->has('siga:' . $f->codigo_siga))
            ->map(fn (object $f) => trim((string) $f->codigo_activo))
            ->filter()
            ->values();

        $porPatrimonial = $patrimonialesSinMatch->isEmpty()
            ? collect()
            : Activo::withTrashed()->with($relaciones)
                ->whereIn('codigo_patrimonial', $patrimonialesSinMatch)
                ->get()
                ->keyBy(fn (Activo $a) => 'pat:' . $a->codigo_patrimonial);

        return $porCodigoSiga->union($porPatrimonial);
    }

    private function procesarFila(object $fila, Collection $activos, Collection $snapshots): void
    {
        $codigoSiga = $fila->codigo_siga;
        $codigoPatrimonial = trim((string) $fila->codigo_activo);

        $datos = (array) $fila;
        unset($datos['extraido_en']);
        $hash = sha1(json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));

        // El activo se busca primero: la ubicación usa la actual para desempatar.
        $activo = $activos->get('siga:' . $codigoSiga);
        if ($activo === null && $codigoPatrimonial !== '') {
            $activo = $activos->get('pat:' . $codigoPatrimonial);
            $activo?->forceFill(['codigo_siga' => $codigoSiga]);
        }

        $idCategoria = $this->resolver->resolverCategoria($fila->grupo_bien, $fila->familia_bien, $fila->familia_nombre, $codigoSiga);
        $idMarca = $this->resolver->resolverMarca($fila->tipo_marca, $fila->marca, $fila->marca_nombre, $codigoSiga);
        $idModelo = $this->resolver->resolverModelo($idMarca, $fila->modelo, $codigoSiga);
        $idUbicacion = $this->resolver->resolverUbicacion(
            SigaCorrespondenceResolver::codigoUbicacion($fila->tipo_ubicac, $fila->cod_ubicac),
            $fila->ubicac_fisica,
            $activo?->id_ubicacion_actual,
            $codigoSiga,
        );
        $idResponsable = $this->resolver->resolverColaborador($fila->empleado_final, $codigoSiga);

        $snapshotNuevo = [
            'id_ubicacion_siga' => $idUbicacion,
            'id_responsable_siga' => $idResponsable,
            'condicion_actual_siga' => SigaReglas::condicion($fila),
            'situacion_actual_siga' => SigaReglas::situacion($fila),
            // Solo referencia: la sede del bien en SIGA no resuelve la ubicación ni se concilia.
            'id_sede_siga' => $this->resolver->resolverSede($fila->sede, $fila->pliego),
            // Solo referencia: lo que GAPTI reconoce del catálogo de SIGA (aviso H1).
            'id_categoria_siga' => $idCategoria,
            'id_marca_siga' => $idMarca,
            'id_modelo_siga' => $idModelo,
        ];

        if ($activo === null) {
            if ($codigoPatrimonial === '') {
                throw new RuntimeException("Fila SIGA {$codigoSiga} sin código patrimonial; no se puede crear el activo.");
            }

            $activo = $this->crearActivo($fila, $codigoSiga, $codigoPatrimonial, $idCategoria, $idMarca, $idModelo, $idResponsable, $snapshotNuevo);
            $this->guardarSnapshot($activo->id_activo, $codigoSiga, $snapshotNuevo + ['aviso_catalogo' => null], $datos, $hash, null);
            $this->activosNuevos++;

            return;
        }

        $snapshotAnterior = $snapshots->get($activo->id_activo);
        $snapshotAGuardar = $this->conservarLineaBase($snapshotNuevo, $snapshotAnterior);

        // Un activo dado de baja lógica en GAPTI no se toca; solo se refresca su snapshot.
        if ($activo->trashed()) {
            $this->guardarSnapshot($activo->id_activo, $codigoSiga, $snapshotAGuardar + ['aviso_catalogo' => null], $datos, $hash, $snapshotAnterior);

            return;
        }

        // La conciliación ve el NULL tal cual ("SIGA no trae dato resoluble");
        // el snapshot, en cambio, guarda la línea base conservada.
        $this->reconciliar($activo, $snapshotAnterior, $snapshotNuevo, $idCategoria, $idMarca, $idModelo, $fila);
        $snapshotAGuardar['aviso_catalogo'] = $this->avisoCatalogo($activo, $snapshotAnterior, $snapshotAGuardar);
        $this->guardarSnapshot($activo->id_activo, $codigoSiga, $snapshotAGuardar, $datos, $hash, $snapshotAnterior);
    }

    /**
     * H1: campos de catálogo que SIGA cambió en un bien ya registrado y que no
     * coinciden con GAPTI. Un aviso se mantiene hasta que GAPTI coincida con
     * SIGA o alguien lo marque como revisado en la ficha. Sin valor anterior
     * (bien recién vinculado o snapshot previo a H1) solo se fija la línea
     * base: una diferencia que ya existía no es un cambio del SIGA.
     *
     * @return ?string JSON con la lista de campos, o null si no hay aviso
     */
    private function avisoCatalogo(Activo $activo, ?object $anterior, array $snapshot): ?string
    {
        $avisados = json_decode($anterior->aviso_catalogo ?? 'null', true) ?? [];
        $campos = [];

        foreach (self::CAMPOS_CATALOGO as $campoGapti => $campoSiga) {
            $siga = $snapshot[$campoSiga];
            if ($siga === null || $activo->{$campoGapti} == $siga) {
                continue;
            }

            $antes = $anterior->{$campoSiga} ?? null;
            if (in_array($campoGapti, $avisados, true) || ($antes !== null && $antes != $siga)) {
                $campos[] = $campoGapti;
            }
        }

        return $campos === [] ? null : json_encode($campos);
    }

    /**
     * Un valor que SIGA trae pero GAPTI no pudo resolver (NULL: ubicación sin
     * correspondencia, DNI sin colaborador, estado de conservación desconocido)
     * no borra la línea base: se conserva el del snapshot anterior. Si se
     * guardara el NULL, cuando el valor se resolviera en una corrida posterior
     * la conciliación lo leería como "SIGA cambió" y, si GAPTI tiene un valor,
     * como un conflicto que no existe. raw_siga/hash_siga sí guardan lo que
     * SIGA trajo de verdad.
     */
    private function conservarLineaBase(array $snapshotNuevo, ?object $anterior): array
    {
        if ($anterior === null) {
            return $snapshotNuevo;
        }

        foreach ($snapshotNuevo as $campo => $valor) {
            if ($valor === null) {
                $snapshotNuevo[$campo] = $anterior->{$campo};
            }
        }

        return $snapshotNuevo;
    }

    private function crearActivo(
        object $fila,
        string $codigoSiga,
        string $codigoPatrimonial,
        ?int $idCategoria,
        ?int $idMarca,
        ?int $idModelo,
        ?int $idResponsable,
        array $snapshotNuevo,
    ): Activo {
        $activo = new Activo([
            'id_marca' => $idMarca,
            'id_modelo' => $idModelo,
            'id_categoria' => $idCategoria,
            // "Por ubicar": la ubicación de SIGA solo queda de referencia en el snapshot.
            'id_ubicacion_actual' => null,
            'id_responsable_actual' => $idResponsable,
            'codigo_patrimonial' => $codigoPatrimonial,
            'codigo_siga' => $codigoSiga,
            'numero_pecosa' => $fila->nro_pecosa,
            'numero_orden_compra' => $fila->nro_orden,
            'fecha_alta_siga' => now()->toDateString(),
            'numero_serie' => $fila->nro_serie,
            'descripcion' => $fila->caracteristicas,
            'fecha_adquisicion' => $fila->fecha_compra,
            'valor_compra' => $fila->valor_compra,
            'proveedor' => $fila->proveedor_nombre,
            'garantia_inicio' => $fila->fecha_garantia,
            'garantia_fin' => $fila->fecha_garantia_fin,
            'observaciones' => $fila->observaciones,
            'condicion_actual' => $snapshotNuevo['condicion_actual_siga'] ?? 'BUENO',
            'situacion_actual' => $snapshotNuevo['situacion_actual_siga'],
            'origen_registro' => 'REGULARIZACION',
            'estado_siga' => $this->estadoCatalogos($idCategoria, $idMarca, $snapshotNuevo['situacion_actual_siga']),
        ]);

        $activo->marcarOrigenCondicion('REGULARIZACION', null, null, self::MOTIVO_HISTORIAL);
        $activo->save();

        $activo->asegurarFichaTecnica($this->valoresInicialesFicha($fila));

        return $activo;
    }

    /**
     * OBSERVADO = vigente con catálogos por completar: sin categoría o sin
     * marca. El modelo es opcional: uno que SIGA trae y GAPTI no resolvió
     * queda como pendiente MODELO, pero no deja el activo en OBSERVADO.
     * Un activo dado de baja no entra en esa lista de trabajo: ya no existe.
     */
    public static function estadoCatalogos(?int $idCategoria, ?int $idMarca, ?string $situacion): string
    {
        if ($situacion === 'DADO_DE_BAJA') {
            return 'REGISTRADO';
        }

        return ($idCategoria === null || $idMarca === null) ? 'OBSERVADO' : 'REGISTRADO';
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
     * - Un campo sin línea base (snapshot anterior en NULL, p. ej. guardado
     *   antes de que existiera conservarLineaBase) se trata igual: se respeta
     *   GAPTI, no hay conflicto y el valor de SIGA queda como nueva línea base.
     * - Un valor de SIGA que no se pudo resolver (NULL) nunca reemplaza un
     *   valor existente en GAPTI ni la línea base del snapshot.
     * - Si GAPTI y SIGA ya coinciden, no hay conflicto aunque ambos se movieran.
     * - Un PENDIENTE_ACTUALIZACION se mantiene hasta que GAPTI y SIGA vuelvan a
     *   coincidir; no se limpia solo en la corrida siguiente.
     * - Una baja de SIGA nunca se aplica sola a un activo vigente en GAPTI: la
     *   situación no se toca y el activo queda en BAJA_EN_SIGA (en cada
     *   corrida, mientras SIGA lo tenga de baja y GAPTI no) hasta que la OTI
     *   la registre en Bajas de Equipos. Tiene prioridad sobre un conflicto.
     */
    private function reconciliar(
        Activo $activo,
        ?object $snapshotAnterior,
        array $snapshotNuevo,
        ?int $idCategoria,
        ?int $idMarca,
        ?int $idModelo,
        object $fila,
    ): void {
        $cambiosAutomaticos = [];
        $hayConflicto = false;
        $hayDiferencia = false;

        $bajaEnSiga = $snapshotNuevo['situacion_actual_siga'] === 'DADO_DE_BAJA'
            && $activo->situacion_actual !== 'DADO_DE_BAJA';

        foreach (self::CAMPOS_CONCILIADOS as $campoGapti => $campoSiga) {
            if ($bajaEnSiga && $campoGapti === 'situacion_actual') {
                continue; // La baja la registra la OTI en Bajas de Equipos, no la sincronización.
            }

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

            if ($snapshotAnterior === null || $snapshotAnterior->{$campoSiga} === null) {
                $hayDiferencia = true; // Sin línea base para este campo: se respeta GAPTI.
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

        // Responsable: solo se completa una vez, cuando un DNI que al dar de alta
        // no tenía colaborador en GAPTI se resuelve (la línea base sigue en NULL).
        // Si la línea base ya tenía a alguien, un vacío en GAPTI es decisión de
        // GAPTI (p. ej. una baja) y no se vuelve a llenar.
        if ($activo->id_responsable_actual === null
            && $snapshotNuevo['id_responsable_siga'] !== null
            && ($snapshotAnterior === null || $snapshotAnterior->id_responsable_siga === null)
            && $activo->situacion_actual !== 'DADO_DE_BAJA') {
            $cambiosAutomaticos['id_responsable_actual'] = $snapshotNuevo['id_responsable_siga'];
        }

        // Los catálogos (categoría/marca/modelo) nunca generan conflicto de "quién
        // manda": solo GAPTI los asigna, así que si SIGA ahora resuelve algo que
        // antes estaba NULL se completa; si ya había un valor puesto a mano, se respeta.
        if ($activo->id_categoria === null && $idCategoria !== null) {
            $cambiosAutomaticos['id_categoria'] = $idCategoria;
        }
        if ($activo->id_marca === null && $idMarca !== null) {
            $cambiosAutomaticos['id_marca'] = $idMarca;
        }
        // El modelo solo se completa si es de la marca que queda en el activo
        // (una marca puesta a mano en GAPTI puede no ser la de SIGA).
        $marcaFinal = $cambiosAutomaticos['id_marca'] ?? $activo->id_marca;
        if ($activo->id_modelo === null && $idModelo !== null
            && $this->resolver->marcaDelModelo($idModelo) === $marcaFinal) {
            $cambiosAutomaticos['id_modelo'] = $idModelo;
        }

        if ($cambiosAutomaticos !== []) {
            $activo->fill($cambiosAutomaticos);

            // Las relaciones precargadas quedaron viejas: asegurarFichaTecnica debe ver la categoría nueva.
            if (array_key_exists('id_categoria', $cambiosAutomaticos)) {
                $activo->unsetRelation('categoria');
            }
            if (array_key_exists('id_marca', $cambiosAutomaticos)) {
                $activo->unsetRelation('marca');
            }
            if (array_key_exists('id_modelo', $cambiosAutomaticos)) {
                $activo->unsetRelation('modelo');
            }
        }

        $conflictoPrevioAbierto = $activo->getOriginal('estado_siga') === 'PENDIENTE_ACTUALIZACION' && $hayDiferencia;

        $activo->estado_siga = match (true) {
            $bajaEnSiga => 'BAJA_EN_SIGA',
            $hayConflicto || $conflictoPrevioAbierto => 'PENDIENTE_ACTUALIZACION',
            default => $this->estadoCatalogos($activo->id_categoria, $activo->id_marca, $activo->situacion_actual),
        };

        if ($activo->isDirty('condicion_actual')) {
            $activo->marcarOrigenCondicion('REGULARIZACION', null, null, self::MOTIVO_HISTORIAL);
        }

        $activo->save();

        // Completa la ficha que falte (p. ej. activos de corridas anteriores o
        // cuya categoría se resolvió ahora); una ficha existente no se toca.
        $activo->asegurarFichaTecnica($this->valoresInicialesFicha($fila));

        if ($bajaEnSiga) {
            $this->activosBajaEnSiga++;
        }

        if ($hayConflicto) {
            $this->activosMarcadosPendiente++;
            Log::info("siga:sync — conflicto de reconciliación en {$activo->codigo_siga}, revisar manualmente.");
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
        return blank($fila->observ_fisico)
            ? []
            : ['observaciones_tecnicas' => $fila->observ_fisico];
    }

    /** Solo escribe si cambió lo que trae SIGA (hash) o lo que GAPTI resolvió de ello. */
    private function guardarSnapshot(int $idActivo, string $codigoSiga, array $snapshot, array $datos, string $hash, ?object $anterior): void
    {
        if ($anterior !== null
            && $anterior->hash_siga === $hash
            && $anterior->codigo_siga === $codigoSiga
            && $this->mismosValores($anterior, $snapshot)) {
            return;
        }

        $valores = $snapshot + [
            'codigo_siga' => $codigoSiga,
            'hash_siga' => $hash,
            'raw_siga' => json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            'sincronizado_en' => now(),
        ];

        $anterior === null
            ? DB::table('siga_asset_snapshots')->insert($valores + ['id_activo' => $idActivo])
            : DB::table('siga_asset_snapshots')->where('id_activo', $idActivo)->update($valores);
    }

    /** Los valores resueltos del snapshot ya guardado son los mismos (null distinto de cualquier valor). */
    private function mismosValores(object $anterior, array $snapshot): bool
    {
        foreach ($snapshot as $campo => $valor) {
            $antes = $anterior->{$campo} ?? null;
            if (($antes === null) !== ($valor === null) || $antes != $valor) {
                return false;
            }
        }

        return true;
    }
}
