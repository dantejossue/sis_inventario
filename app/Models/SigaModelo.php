<?php

namespace App\Models;

use App\Services\Siga\SigaCorrespondenceResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Equivalencia de modelo: un texto de modelo del SIGA, dentro de una marca de
 * GAPTI, y el modelo de GAPTI que le corresponde. El SIGA no tiene código de
 * modelo, así que siga:sync lo reconoce por este texto normalizado (clave).
 */
class SigaModelo extends Model
{
    protected $table = 'siga_modelo';
    protected $primaryKey = 'id_siga_modelo';

    const CREATED_AT = 'creado_en';
    const UPDATED_AT = 'actualizado_en';

    protected $fillable = ['id_marca', 'texto_siga', 'clave', 'id_modelo'];

    public static function clave(?string $texto): string
    {
        return SigaCorrespondenceResolver::normalizar($texto);
    }

    public function modelo(): BelongsTo
    {
        return $this->belongsTo(Modelo::class, 'id_modelo', 'id_modelo');
    }
}
