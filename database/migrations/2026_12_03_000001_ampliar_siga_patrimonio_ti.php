<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El espejo refleja todo lo que SIGA registra de cada bien TI, con el nombre
 * de cada código (catálogos de SIGA), para leerlo sin ir a SIGA. Solo son
 * columnas nuevas y opcionales: siga:sync sigue leyendo las mismas de antes.
 *
 * Quedan fuera las columnas internas de SIGA (depreciación histórica,
 * digitación, ESNI, componentes, transferencias, inmuebles) y las que la UNDC
 * no llena (compartido, etiquetado, reparación) o que repiten otro dato
 * (custodia = baja). Ver docs/integracion-siga.md.
 */
return new class extends Migration
{
    /** Columnas nuevas, cada una junto a las de su grupo. */
    private function columnas(Blueprint $table): void
    {
        // Identificación
        $table->string('codigo_barra', 15)->nullable()->after('codigo_activo');
        $table->string('descripcion', 200)->nullable()->after('codigo_barra')->comment('Denominación del bien en SIGA');
        $table->string('medidas', 30)->nullable()->after('observ_fisico');
        $table->string('pais', 4)->nullable()->after('medidas');
        $table->string('pais_nombre', 150)->nullable()->after('pais')->comment('PAIS.nombre');

        // Catálogo del bien
        $table->string('tipo_bien', 1)->nullable()->after('pais_nombre');
        $table->string('grupo_nombre', 100)->nullable()->after('grupo_bien')->comment('GRUPO_BIEN_SERV.nombre_grupo');
        $table->string('clase_nombre', 100)->nullable()->after('clase_bien')->comment('CLASE_BIEN_SERV.nombre_clase');
        $table->string('familia_nombre', 100)->nullable()->after('familia_bien')->comment('FAMILIA_BIEN_SERV.nombre_fam');
        $table->tinyInteger('tipo_patrim')->nullable()->after('nombre_item');
        $table->tinyInteger('clase_patrim')->nullable()->after('tipo_patrim');
        $table->tinyInteger('subtipo')->nullable()->after('clase_patrim');
        $table->string('tipo_patrimonio_nombre', 100)->nullable()->after('subtipo')->comment('SIG_TIPO_PATRIMONIO.descripcion');
        $table->string('subtipo_nombre', 80)->nullable()->after('tipo_patrimonio_nombre')->comment('SIG_SUBTIPOS_PATRIMONIO.nombre_subtipo');
        $table->string('tipo_activo', 1)->nullable()->after('subtipo_nombre');

        // Estado
        $table->string('estado_conserv_nombre', 100)->nullable()->after('estado_conserv')->comment('MP_ESTADO.DESCRIPCION');
        $table->string('estado_conserv_fin', 1)->nullable()->after('estado_conserv_baja')->comment('SIG_PATRIMONIO.ESTADO_CONSERV_FIN');
        $table->string('estado_conserv_fin_nombre', 100)->nullable()->after('estado_conserv_fin')->comment('MP_ESTADO.DESCRIPCION');
        $table->string('flag_ubica', 1)->nullable()->after('estado_conserv_fin_nombre')->comment('Ubicado en el inventario físico (por confirmar con Patrimonio)');
        $table->string('invent_scaner', 1)->nullable()->after('flag_ubica');
        $table->string('flag_salida', 1)->nullable()->after('invent_scaner')->comment('S = fuera de la entidad');

        // Baja
        $table->tinyInteger('tipo_causal')->nullable()->after('flag_salida');
        $table->tinyInteger('clase_causal')->nullable()->after('tipo_causal');
        $table->string('causal_baja_nombre', 120)->nullable()->after('clase_causal')->comment('SIG_CAUSAL_BAJA.CAUSAL_BAJA');
        $table->dateTime('fec_baja_ctble')->nullable()->after('causal_baja_nombre');
        $table->dateTime('fec_baja_fisica')->nullable()->after('fec_baja_ctble');
        $table->string('observ_baja', 150)->nullable()->after('fec_baja_fisica');
        $table->string('nro_expediente_baja', 20)->nullable()->after('observ_baja');

        // Adquisición
        $table->string('flag_contrato', 1)->nullable()->after('fecha_garantia_fin');
        $table->string('nro_contrato', 50)->nullable()->after('flag_contrato');
        $table->string('tipo_mov_ingr', 1)->nullable()->after('nro_contrato');
        $table->tinyInteger('tipo_tran_ingr')->nullable()->after('tipo_mov_ingr');
        $table->string('forma_ingreso', 50)->nullable()->after('tipo_tran_ingr')->comment('SIG_TIPO_MOVIMIENTO.NOMBRE_MOVIMTO');
        $table->integer('nro_mov_ingr')->nullable()->after('forma_ingreso');
        $table->string('tipo_doc_refer', 3)->nullable()->after('nro_mov_ingr');
        $table->string('tipo_documento', 3)->nullable()->after('tipo_doc_refer');
        $table->string('nro_documento', 10)->nullable()->after('tipo_documento');
        $table->dateTime('fecha_alta')->nullable()->after('nro_documento');
        $table->decimal('valor_nea', 16, 6)->nullable()->after('fecha_alta');
        $table->dateTime('fecha_nea')->nullable()->after('valor_nea');
        $table->string('almacen', 3)->nullable()->after('fecha_nea');
        $table->string('sec_almacen', 3)->nullable()->after('almacen');
        $table->string('almacen_nombre', 40)->nullable()->after('sec_almacen')->comment('SIG_ALMACEN.NOMBRE_ALM');

        // Contable
        $table->string('mayor', 4)->nullable()->after('almacen_nombre');
        $table->string('sub_cta', 8)->nullable()->after('mayor');
        $table->string('cuenta_nombre', 150)->nullable()->after('sub_cta')->comment('PLAN_CTB_SUB_CTA.NOMBRE del año del bien');
        $table->string('clasificador', 20)->nullable()->after('cuenta_nombre');
        $table->decimal('valor_inicial', 16, 2)->nullable()->after('clasificador');
        $table->decimal('adepr_acumul', 16, 2)->nullable()->after('valor_inicial')->comment('Depreciación acumulada al último cierre');
        $table->decimal('vida_util', 16, 6)->nullable()->after('adepr_acumul');
        $table->decimal('tasa_deprec', 8, 4)->nullable()->after('vida_util');
        $table->dateTime('fec_fin_vida')->nullable()->after('tasa_deprec');
        $table->smallInteger('ano_proceso')->nullable()->after('fec_fin_vida');
        $table->string('mes_proceso', 2)->nullable()->after('ano_proceso');

        // Asignación en SIGA (solo referencia)
        $table->string('empleado_final_nombre', 60)->nullable()->after('empleado_final')->comment('SIG_PERSONAL.nombre_completo');
        $table->string('sede_nombre', 50)->nullable()->after('pliego')->comment('SIG_SEDES.nombre_sede');
        $table->string('empleado', 15)->nullable()->after('centro_costo_nombre')->comment('Responsable del centro de costo');
        $table->string('empleado_nombre', 60)->nullable()->after('empleado')->comment('SIG_PERSONAL.nombre_completo');

        // Trazabilidad en SIGA
        $table->dateTime('fecha_reg')->nullable()->after('empleado_nombre');
        $table->dateTime('fecha_act')->nullable()->after('fecha_reg');
        $table->dateTime('fecha_mod')->nullable()->after('fecha_act');
    }

    private const NUEVAS = [
        'codigo_barra', 'descripcion', 'medidas', 'pais', 'pais_nombre',
        'tipo_bien', 'grupo_nombre', 'clase_nombre', 'familia_nombre', 'tipo_patrim', 'clase_patrim', 'subtipo',
        'tipo_patrimonio_nombre', 'subtipo_nombre', 'tipo_activo',
        'estado_conserv_nombre', 'estado_conserv_fin', 'estado_conserv_fin_nombre', 'flag_ubica', 'invent_scaner', 'flag_salida',
        'tipo_causal', 'clase_causal', 'causal_baja_nombre', 'fec_baja_ctble', 'fec_baja_fisica', 'observ_baja', 'nro_expediente_baja',
        'flag_contrato', 'nro_contrato', 'tipo_mov_ingr', 'tipo_tran_ingr', 'forma_ingreso', 'nro_mov_ingr',
        'tipo_doc_refer', 'tipo_documento', 'nro_documento', 'fecha_alta', 'valor_nea', 'fecha_nea',
        'almacen', 'sec_almacen', 'almacen_nombre',
        'mayor', 'sub_cta', 'cuenta_nombre', 'clasificador', 'valor_inicial', 'adepr_acumul', 'vida_util', 'tasa_deprec',
        'fec_fin_vida', 'ano_proceso', 'mes_proceso',
        'empleado_final_nombre', 'sede_nombre', 'empleado', 'empleado_nombre',
        'fecha_reg', 'fecha_act', 'fecha_mod',
    ];

    public function up(): void
    {
        Schema::table('siga_patrimonio_ti', fn (Blueprint $table) => $this->columnas($table));
    }

    public function down(): void
    {
        Schema::table('siga_patrimonio_ti', fn (Blueprint $table) => $table->dropColumn(self::NUEVAS));
    }
};
