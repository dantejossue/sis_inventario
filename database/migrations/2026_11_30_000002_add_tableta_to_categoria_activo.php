<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * SIGA registra las tabletas en la familia 74-08-9493 "TABLETA PAD" y
 * SigaReglas ya la traduce a "Tableta", pero la categoría no existía: los
 * bienes quedaban sin categoría y con un pendiente CATEGORIA (diagnóstico
 * 2026-11-30, §4). Son equipos de cómputo y llevan ficha técnica.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('categoria_activo')->where('nombre', 'Tableta')->exists()) {
            return;
        }

        DB::table('categoria_activo')->insert([
            'nombre' => 'Tableta',
            'descripcion' => 'Tableta (SIGA 74-08-9493 TABLETA PAD)',
            'icono' => 'bxs-devices',
            'requiere_ficha_tecnica' => true,
            'estado' => 'ACTIVO',
            'creado_en' => now(),
        ]);
    }

    public function down(): void
    {
        $id = DB::table('categoria_activo')->where('nombre', 'Tableta')->value('id_categoria');
        if ($id === null) {
            return;
        }

        $enUso = DB::table('activo')->where('id_categoria', $id)->exists()
            || DB::table('modelo')->where('id_categoria', $id)->exists();

        if (! $enUso) {
            DB::table('categoria_activo')->where('id_categoria', $id)->delete();
        }
    }
};
