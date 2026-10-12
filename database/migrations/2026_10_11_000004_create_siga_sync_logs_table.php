<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Historial de corridas de `php artisan siga:sync`, para auditoría. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('siga_sync_logs', function (Blueprint $table) {
            $table->id('id_sync_log');
            $table->dateTime('iniciado_en');
            $table->dateTime('finalizado_en')->nullable();
            $table->unsignedInteger('filas_leidas')->default(0);
            $table->unsignedInteger('activos_nuevos')->default(0);
            $table->unsignedInteger('activos_actualizados')->default(0);
            $table->unsignedInteger('activos_marcados_pendiente')->default(0);
            $table->unsignedInteger('valores_pendientes_nuevos')->default(0);
            // Filas que fallaron individualmente (se loguean y la corrida sigue).
            $table->unsignedInteger('filas_con_error')->default(0);
            $table->enum('estado', ['EN_CURSO', 'COMPLETADO', 'FALLIDO'])->default('EN_CURSO');
            $table->text('error')->nullable();
            $table->dateTime('creado_en')->useCurrent();
            $table->dateTime('actualizado_en')->nullable()->useCurrentOnUpdate();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('siga_sync_logs');
    }
};
