<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Familia del SIGA ("GRUPO-FAMILIA", p. ej. 74-7868) y la categoría de GAPTI
 * que le corresponde. siga:sync decide la categoría de un bien por este código.
 */
class SigaFamiliaCategoria extends Model
{
    protected $table = 'siga_familia_categoria';
    protected $primaryKey = 'codigo_familia';
    protected $keyType = 'string';
    public $incrementing = false;

    const CREATED_AT = 'creado_en';
    const UPDATED_AT = 'actualizado_en';

    protected $fillable = ['codigo_familia', 'grupo_bien', 'familia_bien', 'nombre_familia_siga', 'id_categoria'];

    /** "GRUPO-FAMILIA" de una fila del espejo, o null si el SIGA no trae alguno de los dos. */
    public static function codigo(?string $grupoBien, ?string $familiaBien): ?string
    {
        return blank($grupoBien) || blank($familiaBien) ? null : trim($grupoBien) . '-' . trim($familiaBien);
    }

    public static function esCodigo(?string $valor): bool
    {
        return $valor !== null && preg_match('/^\d{2}-\d{4}$/', $valor) === 1;
    }

    public function categoria(): BelongsTo
    {
        return $this->belongsTo(CategoriaActivo::class, 'id_categoria', 'id_categoria');
    }
}
