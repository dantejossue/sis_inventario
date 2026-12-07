<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Un equipo que reporta a OCS Inventory y su vínculo con un activo de GAPTI. */
class OcsEquipo extends Model
{
    protected $table      = 'ocs_equipos';
    protected $primaryKey = 'id_ocs_equipo';

    public $timestamps = true;
    const CREATED_AT   = 'creado_en';
    const UPDATED_AT   = 'actualizado_en';

    public const ESTADOS = [
        'VINCULADO'      => 'Vinculado',
        'SIN_VINCULAR'   => 'Sin vincular',
        'SERIE_DISTINTA' => 'Serie distinta',
        'IGNORADO'       => 'Ignorado',
    ];

    protected $fillable = [
        'ocs_id', 'deviceid', 'nombre', 'tag', 'codigo_patrimonial', 'serie',
        'fabricante', 'modelo', 'sistema_operativo', 'ip', 'usuario',
        'ultimo_inventario', 'ultimo_contacto',
        'id_activo', 'id_activo_sugerido', 'estado', 'vinculado_por', 'manual', 'motivo', 'sincronizado_en',
    ];

    protected $casts = [
        'ultimo_inventario' => 'datetime',
        'ultimo_contacto'   => 'datetime',
        'sincronizado_en'   => 'datetime',
        'manual'            => 'boolean',
    ];

    public function activo()
    {
        return $this->belongsTo(Activo::class, 'id_activo', 'id_activo');
    }

    public function activoSugerido()
    {
        return $this->belongsTo(Activo::class, 'id_activo_sugerido', 'id_activo');
    }
}
