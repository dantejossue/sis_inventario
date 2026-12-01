<?php

use App\Models\Activo;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Código interno para los activos que no lo tienen (diagnóstico 2026-11-30,
 * §4.2): el formulario lo exigía y siga:sync nunca lo llenaba, así que casi
 * ningún activo de SIGA se podía editar. Formato "TI-" + id_activo con 6
 * dígitos (Activo::codigoInternoDisponible). Los códigos existentes no se tocan.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('activo')
            ->where(fn ($q) => $q->whereNull('codigo_interno')->orWhere('codigo_interno', ''))
            ->orderBy('id_activo')
            ->pluck('id_activo')
            ->each(fn (int $id) => DB::table('activo')
                ->where('id_activo', $id)
                ->update(['codigo_interno' => Activo::codigoInternoDisponible($id)]));
    }

    /** Solo quita los códigos con el formato generado; uno puesto a mano se conserva. */
    public function down(): void
    {
        DB::table('activo')
            ->where('codigo_interno', 'like', Activo::PREFIJO_CODIGO_INTERNO . '%')
            ->whereRaw("codigo_interno REGEXP '^TI-[0-9]{6}(-[0-9]+)?$'")
            ->whereRaw("SUBSTRING(codigo_interno, 4, 6) = LPAD(id_activo, 6, '0')")
            ->update(['codigo_interno' => null]);
    }
};
