<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Código de marca del SIGA ("TIPO_MARCA-MARCA", p. ej. 1-1122) y la marca de
 * GAPTI que le corresponde. siga:sync decide la marca de un bien por este código.
 */
class SigaMarca extends Model
{
    protected $table = 'siga_marca';
    protected $primaryKey = 'codigo_marca';
    protected $keyType = 'string';
    public $incrementing = false;

    const CREATED_AT = 'creado_en';
    const UPDATED_AT = 'actualizado_en';

    protected $fillable = ['codigo_marca', 'tipo_marca', 'marca', 'nombre_marca_siga', 'id_marca', 'sin_dato'];

    protected $casts = ['sin_dato' => 'boolean'];

    /** "TIPO_MARCA-MARCA" de una fila del espejo, o null si el SIGA no trae alguno de los dos. */
    public static function codigo(mixed $tipoMarca, mixed $marca): ?string
    {
        return blank($tipoMarca) || blank($marca) ? null : trim((string) $tipoMarca) . '-' . (int) $marca;
    }

    public static function esCodigo(?string $valor): bool
    {
        return $valor !== null && preg_match('/^\d+-\d+$/', $valor) === 1;
    }

    public function marcaGapti(): BelongsTo
    {
        return $this->belongsTo(Marca::class, 'id_marca', 'id_marca');
    }
}
