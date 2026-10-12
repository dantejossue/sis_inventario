<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cola de valores de SIGA que el sync NO pudo resolver contra las tablas de
 * correspondencia (marca/modelo/categoria/ubicacion/colaborador nuevos que
 * aparecieron en SIGA y todavía no existen en GAPTI). El sync nunca bloquea
 * por esto: el activo se guarda con lo que SÍ pudo resolver y la dimensión
 * sin resolver queda NULL + un registro aquí para revisión manual.
 *
 * Una vez RESUELTO, la fila funciona como alias permanente: el resolver lee
 * (tipo, valor_origen, contexto) -> id_destino_resuelto en cada corrida, así
 * "HP INC" de SIGA queda mapeado a la marca "HP" sin renombrar el catálogo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('siga_pendientes', function (Blueprint $table) {
            $table->id('id_pendiente');
            $table->enum('tipo', ['CATEGORIA', 'MARCA', 'MODELO', 'COLABORADOR', 'UBICACION', 'DEPENDENCIA']);
            $table->string('valor_origen', 255)->comment('Texto/código tal cual viene de SIGA (categoria_ti, marca_siga, modelo_siga, EMPLEADO_FINAL, etc.)');
            $table->string('contexto', 255)->nullable()->comment('Dato adicional para ubicar el caso: id_marca para MODELO, id_sede para UBICACION');
            $table->string('codigo_siga_activo', 60)->nullable()->comment('codigo_siga del último activo donde se detectó, para trazabilidad');
            $table->unsignedInteger('veces_visto')->default(1);
            $table->enum('estado', ['PENDIENTE', 'RESUELTO', 'IGNORADO'])->default('PENDIENTE');
            $table->unsignedInteger('id_destino_resuelto')->nullable()->comment('PK de la tabla destino una vez que el usuario lo resuelve manualmente');

            // ── Trazabilidad de la resolución manual ──────────────────
            $table->integer('resuelto_por')->nullable();
            $table->dateTime('resuelto_en')->nullable();

            $table->dateTime('primera_vez_en')->useCurrent();
            $table->dateTime('ultima_vez_en')->useCurrent();
            $table->dateTime('creado_en')->useCurrent();
            $table->dateTime('actualizado_en')->nullable()->useCurrentOnUpdate();

            $table->unique(['tipo', 'valor_origen', 'contexto'], 'siga_pendientes_unico');
            $table->foreign('resuelto_por')->references('id_usuario')->on('usuarios')->nullOnDelete();
            $table->index('estado');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('siga_pendientes');
    }
};
