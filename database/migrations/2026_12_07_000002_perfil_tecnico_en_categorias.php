<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ficha técnica por perfiles (App\Support\FichaTecnica\PerfilTecnico).
     *
     * - categoria_activo.perfil_tecnico reemplaza a requiere_ficha_tecnica: la
     *   categoría ya no solo dice si lleva ficha, sino qué secciones tiene.
     *   Sin perfil = sin ficha técnica.
     * - activo_tecnico.atributos guarda los campos propios de cada perfil que
     *   no tienen columna (puertos de un switch, contador de una impresora…).
     */
    private const PERFIL_POR_NOMBRE = [
        'CPU'                              => 'COMPUTO',
        'ALL IN ONE'                       => 'COMPUTO',
        'LAPTOP'                           => 'COMPUTO',
        'SERVIDOR'                         => 'COMPUTO',
        'TABLETA'                          => 'COMPUTO',
        'RED'                              => 'RED',
        'BALANCEADOR DE CARGA'             => 'RED',
        'ALMACENAMIENTO'                   => 'ALMACENAMIENTO',
        'IMPRESORA'                        => 'IMPRESION',
        'MULTIFUNCIONAL/FOTOCOPIADORA'     => 'IMPRESION',
        'IMPRESION ESPECIAL (3D/TARJETAS)' => 'IMPRESION',
    ];

    public function up(): void
    {
        Schema::table('categoria_activo', function (Blueprint $table) {
            $table->string('perfil_tecnico', 20)->nullable()->after('icono');
        });

        foreach (DB::table('categoria_activo')->get(['id_categoria', 'nombre', 'requiere_ficha_tecnica']) as $c) {
            $nombre = mb_strtoupper(strtr(trim($c->nombre), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U']));
            // Una categoría que ya llevaba ficha y no está en la lista conserva la de cómputo.
            $perfil = self::PERFIL_POR_NOMBRE[$nombre] ?? ($c->requiere_ficha_tecnica ? 'COMPUTO' : null);

            if ($perfil) {
                DB::table('categoria_activo')->where('id_categoria', $c->id_categoria)->update(['perfil_tecnico' => $perfil]);
            }
        }

        Schema::table('categoria_activo', function (Blueprint $table) {
            $table->dropColumn('requiere_ficha_tecnica');
        });

        Schema::table('activo_tecnico', function (Blueprint $table) {
            $table->json('atributos')->nullable()->after('observaciones_tecnicas');
        });
    }

    public function down(): void
    {
        Schema::table('activo_tecnico', function (Blueprint $table) {
            $table->dropColumn('atributos');
        });

        Schema::table('categoria_activo', function (Blueprint $table) {
            $table->boolean('requiere_ficha_tecnica')->default(false)->after('icono');
        });

        DB::table('categoria_activo')->whereNotNull('perfil_tecnico')->update(['requiere_ficha_tecnica' => true]);

        Schema::table('categoria_activo', function (Blueprint $table) {
            $table->dropColumn('perfil_tecnico');
        });
    }
};
