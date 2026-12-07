<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Componente de un equipo (memoria, disco, interfaz de red…), con sus datos en JSON. */
class TecnicoComponente extends Model
{
    protected $table      = 'tecnico_componentes';
    protected $primaryKey = 'id_componente';

    public $timestamps = false;

    protected $fillable = ['id_activo', 'tipo', 'orden', 'datos', 'origen'];

    protected $casts = ['datos' => 'array'];
}
