<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * H1 (conciliación 2026-12-07): el snapshot guarda la categoría, la marca y el
 * modelo que GAPTI reconoce en lo que trae SIGA, para avisar cuando Patrimonio
 * corrige uno de ellos en un bien ya registrado. GAPTI no los cambia solo (son
 * suyos): solo avisa. Sin valor anterior no hay aviso, así que al desplegar
 * esto no salen avisos de golpe: la primera corrida solo fija la línea base.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('siga_asset_snapshots', function (Blueprint $table) {
            $table->integer('id_categoria_siga')->nullable()->after('id_sede_siga')
                ->comment('Categoría de GAPTI que corresponde a la familia del SIGA; solo referencia');
            $table->integer('id_marca_siga')->nullable()->after('id_categoria_siga')
                ->comment('Marca de GAPTI que corresponde a la marca del SIGA; solo referencia');
            $table->integer('id_modelo_siga')->nullable()->after('id_marca_siga')
                ->comment('Modelo de GAPTI que corresponde al texto del SIGA; solo referencia');
            $table->string('aviso_catalogo', 60)->nullable()->after('id_modelo_siga')
                ->comment('Campos (id_categoria, id_marca, id_modelo) que SIGA cambió y difieren de GAPTI; null = sin aviso');
        });
    }

    public function down(): void
    {
        Schema::table('siga_asset_snapshots', function (Blueprint $table) {
            $table->dropColumn(['id_categoria_siga', 'id_marca_siga', 'id_modelo_siga', 'aviso_catalogo']);
        });
    }
};
