<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ActivoTecnico extends Model
{
    protected $table      = 'activo_tecnico';
    protected $primaryKey = 'id_activo_tecnico';

    public $timestamps = true;
    const CREATED_AT   = 'creado_en';
    const UPDATED_AT   = 'actualizado_en';

    protected $fillable = [
        'id_activo',
        'procesador', 'memoria_ram', 'almacenamiento', 'tipo_almacenamiento',
        'sistema_operativo', 'direccion_mac', 'direccion_ip', 'nombre_equipo', 'dominio',
        'licencia_office', 'antivirus', 'accesorios', 'observaciones_tecnicas',
        'estado_operativo',
    ];

    /** Campos que cuentan como especificación registrada (no estado ni metadatos OCS). */
    public const CAMPOS_ESPECIFICACION = [
        'procesador', 'memoria_ram', 'almacenamiento', 'tipo_almacenamiento',
        'sistema_operativo', 'version_sistema_operativo', 'arquitectura',
        'direccion_mac', 'direccion_ip', 'nombre_equipo', 'dominio',
        'licencia_office', 'antivirus', 'accesorios', 'observaciones_tecnicas',
    ];

    /**
     * Estado operativo que corresponde a cada situación del activo. Las
     * situaciones no listadas (DISPONIBLE, EN_USO, EN_PRESTAMO) son OPERATIVO.
     */
    public const ESTADO_OPERATIVO_POR_SITUACION = [
        'EN_MANTENIMIENTO' => 'EN_MANTENIMIENTO',
        'EN_PROVEEDOR'     => 'EN_MANTENIMIENTO',
        'OBSERVADO'        => 'PENDIENTE_BAJA',
        'DADO_DE_BAJA'     => 'DADO_DE_BAJA',
    ];

    public static function estadoOperativoPara(?string $situacion): string
    {
        return self::ESTADO_OPERATIVO_POR_SITUACION[$situacion] ?? 'OPERATIVO';
    }

    public function tieneEspecificaciones(): bool
    {
        foreach (self::CAMPOS_ESPECIFICACION as $campo) {
            if (! blank($this->{$campo})) {
                return true;
            }
        }

        return false;
    }

    public function activo()
    {
        return $this->belongsTo(Activo::class, 'id_activo', 'id_activo');
    }
}
