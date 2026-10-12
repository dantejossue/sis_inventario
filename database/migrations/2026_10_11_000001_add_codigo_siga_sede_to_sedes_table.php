<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SIGA identifica cada sede con el par (SEDE, pliego) de SIG_PATRIMONIO / SIG_SEDES.
 * GAPTI no tenía ninguna columna para guardar esa llave, así que el resolver de
 * sincronización no tenía cómo volver de "SEDE=2, pliego=547" a id_sede=3 sin un
 * mapa hardcodeado en PHP. Esta columna guarda esa llave tal cual viene de SIGA
 * ("SEDE-pliego", p.ej. "2-547") para que el resolver haga un lookup normal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sedes', function (Blueprint $table) {
            $table->string('codigo_siga_sede', 20)->nullable()->unique()->after('nombre_sede');
        });
    }

    public function down(): void
    {
        Schema::table('sedes', function (Blueprint $table) {
            $table->dropColumn('codigo_siga_sede');
        });
    }
};
