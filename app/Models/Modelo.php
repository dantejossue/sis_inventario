<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Modelo extends Model
{
    protected $table      = 'modelo';
    protected $primaryKey = 'id_modelo';

    public $timestamps = true;
    const CREATED_AT   = 'creado_en';
    const UPDATED_AT   = 'actualizado_en';

    protected $fillable = ['id_marca', 'id_categoria', 'nombre', 'descripcion', 'estado'];

    public function marca()
    {
        return $this->belongsTo(Marca::class, 'id_marca', 'id_marca');
    }

    /** Categoría SUGERIDA para el formulario: la del activo es la que manda. */
    public function categoriaActivo()
    {
        return $this->belongsTo(CategoriaActivo::class, 'id_categoria', 'id_categoria');
    }

    /** Textos de modelo del SIGA que siga:sync reconoce como este modelo. */
    public function textosSiga()
    {
        return $this->hasMany(SigaModelo::class, 'id_modelo', 'id_modelo')->orderBy('texto_siga');
    }

    public function activos()
    {
        return $this->hasMany(Activo::class, 'id_modelo', 'id_modelo');
    }
}
