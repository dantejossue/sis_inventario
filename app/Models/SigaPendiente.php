<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Valor de SIGA que siga:sync no pudo resolver contra los catálogos de GAPTI.
 * Al resolverlo (asociado o creado) queda como alias permanente para las
 * siguientes corridas: ver SigaCorrespondenceResolver.
 */
class SigaPendiente extends Model
{
    protected $table      = 'siga_pendientes';
    protected $primaryKey = 'id_pendiente';

    public $timestamps = true;
    const CREATED_AT   = 'creado_en';
    const UPDATED_AT   = 'actualizado_en';

    public const TIPOS   = ['CATEGORIA', 'MARCA', 'MODELO', 'UBICACION', 'COLABORADOR', 'DEPENDENCIA'];
    public const ESTADOS = ['PENDIENTE', 'RESUELTO', 'IGNORADO'];

    public const TIPO_LABELS = [
        'CATEGORIA'   => 'Categoría',
        'MARCA'       => 'Marca',
        'MODELO'      => 'Modelo',
        'UBICACION'   => 'Ubicación',
        'COLABORADOR' => 'Colaborador',
        'DEPENDENCIA' => 'Dependencia',
    ];

    protected $fillable = [
        'estado', 'id_destino_resuelto', 'resuelto_por', 'resuelto_en',
    ];

    protected $casts = [
        'veces_visto'    => 'integer',
        'primera_vez_en' => 'datetime',
        'ultima_vez_en'  => 'datetime',
        'resuelto_en'    => 'datetime',
    ];

    public function resueltoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resuelto_por', 'id_usuario');
    }

    public function tipoLabel(): string
    {
        return self::TIPO_LABELS[$this->tipo] ?? $this->tipo;
    }
}
