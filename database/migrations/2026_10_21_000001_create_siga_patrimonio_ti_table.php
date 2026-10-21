<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Espejo plano de los bienes TI de SIGA (zona intermedia SIGA -> GAPTI).
 *
 * La llena `php artisan siga:extraer` (o, en producción, un proceso del lado
 * de SIGA): se reemplaza completa en cada extracción. Guarda los datos tal
 * como vienen de SIGA, sin reglas de GAPTI (familia -> categoría, estado ->
 * condición, etc.); esas reglas se aplican en la conciliación (siga:sync).
 * Columnas = nombres de SIGA en minúsculas; las que vienen de tablas unidas
 * llevan nombre descriptivo (nombre_item, marca_nombre, ...).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('siga_patrimonio_ti', function (Blueprint $table) {
            // Llave de SIG_PATRIMONIO.
            $table->integer('sec_ejec');
            $table->tinyInteger('tipo_modalidad');
            $table->integer('secuencia');
            $table->string('codigo_siga', 30)
                ->storedAs("CONCAT(sec_ejec, '-', tipo_modalidad, '-', secuencia)")
                ->unique();

            $table->string('codigo_activo', 12)->nullable();
            $table->string('nro_serie', 50)->nullable();
            $table->string('caracteristicas', 300)->nullable();
            $table->string('observaciones', 300)->nullable();
            $table->string('observ_fisico', 250)->nullable();

            $table->string('grupo_bien', 2)->nullable();
            $table->string('clase_bien', 2)->nullable();
            $table->string('familia_bien', 4)->nullable();
            $table->string('item_bien', 4)->nullable();
            $table->string('nombre_item', 150)->nullable()->comment('CATALOGO_BIEN_SERV.NOMBRE_ITEM');

            $table->string('tipo_marca', 1)->nullable();
            $table->integer('marca')->nullable();
            $table->string('marca_nombre', 100)->nullable()->comment('MARCA.NOMBRE');
            $table->string('modelo', 40)->nullable();

            $table->string('estado', 1)->nullable()->comment('1 = activo, 2 = dado de baja');
            $table->string('estado_actual', 1)->nullable()->comment('S = en uso, N = sin uso');
            $table->string('estado_conserv', 1)->nullable();
            $table->integer('nro_mov_baja')->nullable();
            $table->string('estado_conserv_baja', 1)->nullable()->comment('SIG_DET_MOVIM_PATRIMONIO.ESTADO_CONSERV_FIN del movimiento de baja');

            $table->dateTime('fecha_compra')->nullable();
            $table->decimal('valor_compra', 16, 6)->nullable();
            $table->integer('nro_pecosa')->nullable();
            $table->integer('nro_orden')->nullable();
            $table->integer('proveedor')->nullable();
            $table->string('proveedor_nombre', 100)->nullable()->comment('SIG_CONTRATISTAS.NOMBRE_PROV');
            $table->dateTime('fecha_garantia')->nullable();
            $table->dateTime('fecha_garantia_fin')->nullable();

            $table->string('empleado_final', 15)->nullable();
            $table->smallInteger('tipo_ubicac')->nullable();
            $table->string('cod_ubicac', 3)->nullable();
            $table->string('ubicac_fisica', 100)->nullable()->comment('SIG_UBICAC_FISICA.UBICAC_FISICA');
            $table->smallInteger('sede')->nullable();
            $table->string('pliego', 3)->nullable();
            $table->smallInteger('ano_eje')->nullable();
            $table->string('centro_costo', 15)->nullable();
            $table->string('centro_costo_nombre', 100)->nullable()->comment('SIG_CENTRO_COSTO.NOMBRE_DEPEND');

            $table->dateTime('extraido_en');

            $table->primary(['sec_ejec', 'tipo_modalidad', 'secuencia']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('siga_patrimonio_ti');
    }
};
