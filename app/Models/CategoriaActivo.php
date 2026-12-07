<?php

namespace App\Models;

use App\Support\FichaTecnica\PerfilTecnico;
use Illuminate\Database\Eloquent\Model;

class CategoriaActivo extends Model
{
    protected $table      = 'categoria_activo';
    protected $primaryKey = 'id_categoria';

    public $timestamps = true;
    const CREATED_AT   = 'creado_en';
    const UPDATED_AT   = 'actualizado_en';

    protected $fillable = ['nombre', 'descripcion', 'icono', 'perfil_tecnico', 'estado'];

    protected $appends = ['perfil_tecnico_nombre'];

    /** Lleva ficha técnica si tiene perfil técnico (App\Support\FichaTecnica\PerfilTecnico). */
    public function getRequiereFichaTecnicaAttribute(): bool
    {
        return PerfilTecnico::existe($this->perfil_tecnico);
    }

    public function getPerfilTecnicoNombreAttribute(): ?string
    {
        return PerfilTecnico::nombre($this->perfil_tecnico);
    }

    /** Íconos Boxicons disponibles para representar tipos de activo. */
    public const ICONOS = [
        'bx-laptop',
        'bx-desktop',
        'bxs-server',
        'bxs-hdd',
        'bxs-chip',
        'bxs-network-chart',
        'bx-wifi',
        'bx-broadcast',
        'bxs-devices',
        'bxs-tv',
        'bxs-printer',
        'bxs-video-recording',
        'bxs-camera',
        'bxs-plug',
        'bxs-mobile',
        'bx-tab',
        'bx-headphone',
        'bxs-mouse',
        'bxs-keyboard',
        'bx-projector',
        'bxs-microchip',
        'bxs-package',
    ];

    /** Ícono efectivo (con fallback genérico). */
    public function iconoOrDefault(): string
    {
        return $this->icono ?: 'bx-package';
    }

    public function modelos()
    {
        return $this->hasMany(Modelo::class, 'id_categoria', 'id_categoria');
    }

    /** Familias del SIGA que siga:sync clasifica en esta categoría. */
    public function familiasSiga()
    {
        return $this->hasMany(SigaFamiliaCategoria::class, 'id_categoria', 'id_categoria')->orderBy('codigo_familia');
    }
}
