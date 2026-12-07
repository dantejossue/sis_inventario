<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Integración OCS Inventory (etapa 2 de la ficha técnica).
     *
     * - ocs_equipos: cada equipo que reporta a OCS y su vínculo con un activo.
     *   Guarda solo lo necesario para identificarlo y conciliarlo; los datos
     *   técnicos van a la ficha del activo (activo_tecnico + tecnico_componentes).
     * - tecnico_componentes: lo que un equipo tiene varias veces (memorias,
     *   discos, interfaces de red, monitores…), por activo.
     * - activo_tecnico.campos_ocs: qué campos de la ficha llenó OCS (esos no se
     *   editan a mano mientras el equipo esté vinculado).
     */
    public function up(): void
    {
        Schema::create('ocs_equipos', function (Blueprint $table) {
            $table->integer('id_ocs_equipo')->autoIncrement();
            $table->integer('ocs_id')->unique();
            $table->string('deviceid', 255)->nullable();
            $table->string('nombre', 255)->nullable();
            $table->string('tag', 100)->nullable();
            $table->string('codigo_patrimonial', 100)->nullable();
            $table->string('serie', 150)->nullable();
            $table->string('fabricante', 150)->nullable();
            $table->string('modelo', 150)->nullable();
            $table->string('sistema_operativo', 150)->nullable();
            $table->string('ip', 60)->nullable();
            $table->string('usuario', 150)->nullable();
            $table->dateTime('ultimo_inventario')->nullable();
            $table->dateTime('ultimo_contacto')->nullable();

            $table->integer('id_activo')->nullable()->unique();
            $table->integer('id_activo_sugerido')->nullable();
            $table->enum('estado', ['VINCULADO', 'SIN_VINCULAR', 'SERIE_DISTINTA', 'IGNORADO'])->default('SIN_VINCULAR');
            $table->enum('vinculado_por', ['CODIGO_PATRIMONIAL', 'MANUAL'])->nullable();
            // Decidido a mano (vincular, desvincular, ignorar): la sincronización no lo cambia.
            $table->boolean('manual')->default(false);
            $table->string('motivo', 255)->nullable();

            $table->dateTime('sincronizado_en')->nullable();
            $table->dateTime('creado_en')->useCurrent();
            $table->dateTime('actualizado_en')->nullable()->useCurrentOnUpdate();

            $table->foreign('id_activo')->references('id_activo')->on('activo')->nullOnDelete();
            $table->foreign('id_activo_sugerido')->references('id_activo')->on('activo')->nullOnDelete();
            $table->index('estado');
            $table->index('codigo_patrimonial');
            $table->index('serie');
        });

        Schema::create('tecnico_componentes', function (Blueprint $table) {
            $table->integer('id_componente')->autoIncrement();
            $table->integer('id_activo');
            $table->string('tipo', 30);
            $table->smallInteger('orden')->default(0);
            $table->json('datos');
            $table->enum('origen', ['OCS', 'MANUAL'])->default('OCS');
            $table->dateTime('creado_en')->useCurrent();

            $table->foreign('id_activo')->references('id_activo')->on('activo')->cascadeOnDelete();
            $table->index(['id_activo', 'tipo']);
        });

        Schema::table('activo_tecnico', function (Blueprint $table) {
            $table->json('campos_ocs')->nullable()->after('atributos');
        });

        Schema::table('ocs_sincronizaciones', function (Blueprint $table) {
            // Inicio de la consulta a OCS: la próxima pide lo cambiado desde aquí.
            $table->dateTime('desde')->nullable()->after('fecha_sincronizacion');
            $table->integer('total_sin_vincular')->default(0)->after('total_con_diferencias');
        });
    }

    public function down(): void
    {
        Schema::table('ocs_sincronizaciones', function (Blueprint $table) {
            $table->dropColumn(['desde', 'total_sin_vincular']);
        });
        Schema::table('activo_tecnico', function (Blueprint $table) {
            $table->dropColumn('campos_ocs');
        });
        Schema::dropIfExists('tecnico_componentes');
        Schema::dropIfExists('ocs_equipos');
    }
};
