<?php

namespace App\Models;

use App\Observers\ActivoObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

#[ObservedBy([ActivoObserver::class])]
class Activo extends Model
{
    use SoftDeletes;

    /**
     * Contexto del PRÓXIMO cambio de condición (origen, hecho relacionado y
     * motivo). Lo fija marcarOrigenCondicion() y lo consume el ActivoObserver.
     * No es un atributo persistido: vive solo durante la petición.
     */
    protected ?array $contextoCondicion = null;

    protected $table      = 'activo';
    protected $primaryKey = 'id_activo';

    public $timestamps = true;
    const CREATED_AT   = 'creado_en';
    const UPDATED_AT   = 'actualizado_en';
    const DELETED_AT   = 'deleted_at';

    /** Condición física del activo (ENUM directo, brief OTI). */
    public const CONDICIONES = ['NUEVO', 'BUENO', 'REGULAR', 'MALO'];

    /** Situación operativa del activo (ENUM directo, brief OTI). */
    public const SITUACIONES = [
        'DISPONIBLE', 'EN_USO', 'EN_PRESTAMO', 'EN_MANTENIMIENTO',
        'EN_PROVEEDOR', 'OBSERVADO', 'DADO_DE_BAJA',
    ];

    /** Etiquetas legibles para la UI. */
    public const CONDICION_LABELS = [
        'NUEVO' => 'Nuevo', 'BUENO' => 'Bueno', 'REGULAR' => 'Regular', 'MALO' => 'Malo',
    ];

    public const SITUACION_LABELS = [
        // "Sin uso": no se está usando (guardado o de reserva); puede tener un
        // responsable que lo custodia. Es el "Estado de uso: NO" del SIGA.
        'DISPONIBLE'       => 'Sin uso',
        'EN_USO'           => 'En uso',
        'EN_PRESTAMO'      => 'En préstamo',
        'EN_MANTENIMIENTO' => 'En mantenimiento',
        'EN_PROVEEDOR'     => 'En proveedor',
        'OBSERVADO'        => 'Observado',
        'DADO_DE_BAJA'     => 'Dado de baja',
    ];

    /**
     * Estado de la conciliación con SIGA: lo calcula siga:sync y no se edita.
     * OBSERVADO se muestra como "Datos incompletos" para no confundirlo con la
     * situación Observado (propuesta de baja). El motivo: App\Support\EstadoSiga.
     */
    public const ESTADO_SIGA_LABELS = [
        'NO_APLICA'               => 'No aplica',
        'PENDIENTE_ACTUALIZACION' => 'Pendiente de actualización',
        'REGISTRADO'              => 'Registrado',
        'OBSERVADO'               => 'Datos incompletos',
        'BAJA_EN_SIGA'            => 'Dado de baja en SIGA: registrar la baja',
        'NO_ENCONTRADO_EN_SIGA'   => 'No encontrado en SIGA',
    ];

    /**
     * Código patrimonial = código SBN del bien: 12 dígitos. Obligatorio siempre
     * (un bien sin SBN se registra cuando lo tenga; diagnóstico 2026-11-30, §7).
     */
    public const FORMATO_SBN = '/^[0-9]{12}$/';

    /** Prefijo del código interno generado: TI-000123 (id_activo con 6 dígitos). */
    public const PREFIJO_CODIGO_INTERNO = 'TI-';

    /**
     * Todo activo creado sin código interno (formulario, siga:sync o
     * importación) recibe uno al crearse. Se guarda sin disparar eventos: no
     * es un cambio de negocio y no debe consumir el contexto de condición.
     */
    protected static function booted(): void
    {
        // Con modelo, la marca es la del modelo: si no se indicó marca, o si solo
        // cambió el modelo, se toma de él. Una marca distinta a la del modelo la
        // rechaza la base de datos (FK compuesta activo_modelo_de_su_marca_foreign).
        static::saving(function (Activo $activo): void {
            if ($activo->id_modelo === null) {
                return;
            }

            if ($activo->id_marca === null || ($activo->isDirty('id_modelo') && ! $activo->isDirty('id_marca'))) {
                $activo->id_marca = Modelo::whereKey($activo->id_modelo)->value('id_marca');
            }
        });

        static::created(function (Activo $activo): void {
            if (blank($activo->codigo_interno)) {
                $activo->forceFill(['codigo_interno' => self::codigoInternoDisponible($activo->id_activo)])->saveQuietly();
            }
        });
    }

    /**
     * "TI-" + id_activo con 6 dígitos. Si ese código ya lo tiene otro activo
     * (alguien lo escribió a mano), se agrega un sufijo: TI-000123-2, -3…
     */
    public static function codigoInternoDisponible(int $idActivo): string
    {
        $base = self::PREFIJO_CODIGO_INTERNO . str_pad((string) $idActivo, 6, '0', STR_PAD_LEFT);
        $codigo = $base;

        for ($n = 2; static::withTrashed()->where('codigo_interno', $codigo)->where('id_activo', '!=', $idActivo)->exists(); $n++) {
            $codigo = "{$base}-{$n}";
        }

        return $codigo;
    }

    public function condicionLabel(): string
    {
        return self::CONDICION_LABELS[$this->condicion_actual] ?? (string) $this->condicion_actual;
    }

    public function situacionLabel(): string
    {
        return self::SITUACION_LABELS[$this->situacion_actual] ?? (string) $this->situacion_actual;
    }

    /**
     * Marca el contexto del PRÓXIMO cambio de condición para que el
     * ActivoObserver lo registre con precisión. Llamar justo antes del save/
     * update que cambia condicion_actual. Se consume una sola vez.
     */
    public function marcarOrigenCondicion(string $origen, ?string $entidadTipo = null, ?int $entidadId = null, ?string $motivo = null): static
    {
        $this->contextoCondicion = [
            'origen'       => $origen,
            'entidad_tipo' => $entidadTipo,
            'entidad_id'   => $entidadId,
            'motivo'       => $motivo,
        ];

        return $this;
    }

    /** Devuelve y limpia el contexto de condición marcado (o null si no hay). */
    public function consumirContextoCondicion(): ?array
    {
        $ctx = $this->contextoCondicion;
        $this->contextoCondicion = null;

        return $ctx;
    }

    protected $fillable = [
        'id_modelo', 'id_marca', 'id_categoria', 'id_ubicacion_actual', 'id_responsable_actual',
        'condicion_actual', 'situacion_actual',
        'codigo_interno', 'codigo_patrimonial', 'codigo_siga',
        'numero_pecosa', 'numero_orden_compra', 'fecha_alta_siga', 'numero_serie',
        'descripcion', 'imagen', 'fecha_adquisicion', 'fecha_asignacion', 'valor_compra', 'proveedor',
        'garantia_inicio', 'garantia_fin', 'observaciones', 'qr_token',
        'origen_registro', 'estado_siga',
        'creado_por', 'actualizado_por',
    ];

    protected $casts = [
        'fecha_alta_siga'    => 'date',
        'fecha_adquisicion'  => 'date',
        'fecha_asignacion'   => 'date',
        'garantia_inicio'    => 'date',
        'garantia_fin'       => 'date',
        'valor_compra'       => 'decimal:2',
    ];

    /**
     * Devuelve el token QR del activo, generándolo y guardándolo si aún no existe.
     */
    public function ensureQrToken(): string
    {
        if (! $this->qr_token) {
            $this->qr_token = (string) Str::uuid();
            $this->save();
        }

        return $this->qr_token;
    }

    public function modelo()
    {
        return $this->belongsTo(Modelo::class, 'id_modelo', 'id_modelo');
    }

    /** Marca del activo: dato propio (el modelo es opcional y, si existe, es de esta marca). */
    public function marca()
    {
        return $this->belongsTo(Marca::class, 'id_marca', 'id_marca');
    }

    /**
     * La sincronización ya lo vinculó a un bien de SIGA (tiene snapshot). Su
     * código patrimonial y su código SIGA son de solo lectura: siga:sync los
     * usa para reconocer el bien. Un activo manual con un código SIGA escrito
     * a mano aún no está vinculado y se puede corregir.
     */
    public function vinculadoASiga(): bool
    {
        return $this->exists
            && $this->codigo_siga !== null
            && \Illuminate\Support\Facades\DB::table('siga_asset_snapshots')->where('id_activo', $this->id_activo)->exists();
    }

    /** "HP PRODESK 400", solo "HP" si no hay modelo, o "" si tampoco hay marca. */
    public function marcaModelo(): string
    {
        return trim(($this->marca?->nombre ?? '') . ' ' . ($this->modelo?->nombre ?? ''));
    }

    public function responsable()
    {
        return $this->belongsTo(Colaborador::class, 'id_responsable_actual', 'id_colaborador');
    }

    public function ubicacion()
    {
        return $this->belongsTo(Ubicacion::class, 'id_ubicacion_actual', 'id_ubicacion');
    }

    /** Ficha técnica TI (1-a-1), solo para categorías que la requieren. */
    public function activoTecnico()
    {
        return $this->hasOne(ActivoTecnico::class, 'id_activo', 'id_activo');
    }

    public function categoria()
    {
        return $this->belongsTo(CategoriaActivo::class, 'id_categoria', 'id_categoria');
    }

    /**
     * Categoría del activo. Es siempre la propia: la del modelo es solo una
     * sugerencia para el formulario (fase 2, separación de catálogos).
     */
    public function categoriaEfectiva(): ?CategoriaActivo
    {
        return $this->categoria;
    }

    public function requiereFichaTecnica(): bool
    {
        return (bool) $this->categoriaEfectiva()?->requiere_ficha_tecnica;
    }

    /** Perfil técnico de su categoría (COMPUTO, RED…), o null si no lleva ficha. */
    public function perfilTecnico(): ?string
    {
        return $this->categoriaEfectiva()?->perfil_tecnico;
    }

    /**
     * Crea la ficha técnica vacía si la categoría la requiere y aún no existe.
     * Idempotente: una ficha existente (manual u OCS) nunca se modifica.
     * $valoresIniciales solo se usan al crearla.
     */
    public function asegurarFichaTecnica(array $valoresIniciales = []): ?ActivoTecnico
    {
        // Ficha ya cargada (p. ej. precargada por siga:sync): no hay nada que crear.
        if ($this->relationLoaded('activoTecnico') && $this->activoTecnico !== null) {
            return $this->activoTecnico;
        }

        if (! $this->requiereFichaTecnica()) {
            return ActivoTecnico::where('id_activo', $this->id_activo)->first();
        }

        $ficha = ActivoTecnico::firstOrCreate(
            ['id_activo' => $this->id_activo],
            $valoresIniciales + ['estado_operativo' => ActivoTecnico::estadoOperativoPara($this->situacion_actual)],
        );

        $this->setRelation('activoTecnico', $ficha);

        return $ficha;
    }

    /**
     * Alinea activo_tecnico.estado_operativo con la situación actual. Crea la
     * ficha si la categoría la requiere y falta, para que el cambio no se pierda.
     */
    public function sincronizarEstadoOperativo(): void
    {
        $this->asegurarFichaTecnica()
            ?->update(['estado_operativo' => ActivoTecnico::estadoOperativoPara($this->situacion_actual)]);
    }

    /** Participaciones del activo en movimientos (detalle por activo). */
    public function detallesMovimiento()
    {
        return $this->hasMany(DetalleMovimientoActivo::class, 'id_activo', 'id_activo');
    }

    /** Documentos adjuntos asociados al activo (actas, guías, fotos…). */
    public function documentos()
    {
        return $this->hasMany(DocumentoAdjunto::class, 'entidad_id', 'id_activo')
            ->where('entidad_tipo', 'ACTIVO');
    }

    /** Historial de transiciones de la condición física del activo. */
    public function historialCondicion()
    {
        return $this->hasMany(HistorialCondicionActivo::class, 'id_activo', 'id_activo');
    }

    public function creadoPor()
    {
        return $this->belongsTo(User::class, 'creado_por', 'id_usuario');
    }

    public function actualizadoPor()
    {
        return $this->belongsTo(User::class, 'actualizado_por', 'id_usuario');
    }
}
