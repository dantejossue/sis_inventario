<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Deja en el espejo solo lo que sirve para conocer un equipo TI y validar la
 * importación (decisión del 2026-12-03). Sale lo que GAPTI no usa: país,
 * medidas, la mayor parte del bloque contable (se quedan valor inicial y vida
 * útil), almacén, contrato, documento y número de ingreso, invent_scaner (repite
 * flag_ubica), fecha de baja contable y fechas de registro/actualización
 * (basta la de última modificación).
 */
return new class extends Migration
{
    private const QUITAR = [
        'pais', 'pais_nombre', 'medidas',
        'mayor', 'sub_cta', 'cuenta_nombre', 'clasificador', 'adepr_acumul', 'tasa_deprec',
        'fec_fin_vida', 'ano_proceso', 'mes_proceso',
        'almacen', 'sec_almacen', 'almacen_nombre',
        'flag_contrato', 'nro_contrato', 'tipo_doc_refer', 'tipo_documento', 'nro_documento', 'nro_mov_ingr',
        'invent_scaner', 'fec_baja_ctble', 'fecha_reg', 'fecha_act',
    ];

    public function up(): void
    {
        Schema::table('siga_patrimonio_ti', fn (Blueprint $table) => $table->dropColumn(self::QUITAR));
    }

    /** Las restaura como las creó 2026_12_03_000001 (vacías hasta la siguiente extracción). */
    public function down(): void
    {
        Schema::table('siga_patrimonio_ti', function (Blueprint $table) {
            $table->string('medidas', 30)->nullable()->after('observ_fisico');
            $table->string('pais', 4)->nullable()->after('medidas');
            $table->string('pais_nombre', 150)->nullable()->after('pais');
            $table->string('invent_scaner', 1)->nullable()->after('flag_ubica');
            $table->dateTime('fec_baja_ctble')->nullable()->after('causal_baja_nombre');
            $table->string('flag_contrato', 1)->nullable()->after('fecha_garantia_fin');
            $table->string('nro_contrato', 50)->nullable()->after('flag_contrato');
            $table->integer('nro_mov_ingr')->nullable()->after('forma_ingreso');
            $table->string('tipo_doc_refer', 3)->nullable()->after('nro_mov_ingr');
            $table->string('tipo_documento', 3)->nullable()->after('tipo_doc_refer');
            $table->string('nro_documento', 10)->nullable()->after('tipo_documento');
            $table->string('almacen', 3)->nullable()->after('fecha_nea');
            $table->string('sec_almacen', 3)->nullable()->after('almacen');
            $table->string('almacen_nombre', 40)->nullable()->after('sec_almacen');
            $table->string('mayor', 4)->nullable()->after('almacen_nombre');
            $table->string('sub_cta', 8)->nullable()->after('mayor');
            $table->string('cuenta_nombre', 150)->nullable()->after('sub_cta');
            $table->string('clasificador', 20)->nullable()->after('cuenta_nombre');
            $table->decimal('adepr_acumul', 16, 2)->nullable()->after('valor_inicial');
            $table->decimal('tasa_deprec', 8, 4)->nullable()->after('vida_util');
            $table->dateTime('fec_fin_vida')->nullable()->after('tasa_deprec');
            $table->smallInteger('ano_proceso')->nullable()->after('fec_fin_vida');
            $table->string('mes_proceso', 2)->nullable()->after('ano_proceso');
            $table->dateTime('fecha_reg')->nullable()->after('empleado_nombre');
            $table->dateTime('fecha_act')->nullable()->after('fecha_reg');
        });
    }
};
