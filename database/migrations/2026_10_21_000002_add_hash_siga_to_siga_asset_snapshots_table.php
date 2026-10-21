<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Huella de la fila de siga_patrimonio_ti que originó el snapshot. siga:sync
 * la compara para reescribir el snapshot (y su raw_siga) solo cuando lo que
 * trae SIGA cambió. Los snapshots existentes quedan sin hash y se reescriben
 * una vez en la primera corrida.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('siga_asset_snapshots', function (Blueprint $table) {
            $table->char('hash_siga', 40)->nullable()->after('situacion_actual_siga');
        });
    }

    public function down(): void
    {
        Schema::table('siga_asset_snapshots', function (Blueprint $table) {
            $table->dropColumn('hash_siga');
        });
    }
};
