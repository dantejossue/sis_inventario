<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Guarda, por activo, el ÚLTIMO valor que el sync leyó de SIGA para los campos
 * que GAPTI también puede cambiar por sus propios movimientos internos
 * (ubicación, responsable, condición, situación). Es la pieza que hace posible
 * la conciliación de 3 vías en cada corrida:
 *
 *   valor_actual_GAPTI  vs  ultimo_snapshot_SIGA  vs  valor_nuevo_SIGA
 *
 * - Si GAPTI no se movió desde el último snapshot y SIGA sí cambió -> se
 *   actualiza GAPTI automáticamente (SIGA manda cuando GAPTI no divergió).
 * - Si GAPTI se movió (por un movimiento/préstamo real) y SIGA también
 *   cambió de forma distinta -> conflicto real, se marca
 *   estado_siga = PENDIENTE_ACTUALIZACION y NO se sobrescribe nada en GAPTI.
 * - Si solo GAPTI se movió y SIGA sigue igual -> operación normal (GAPTI va
 *   adelantado a la actualización administrativa en SIGA), no se marca nada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('siga_asset_snapshots', function (Blueprint $table) {
            $table->id('id_snapshot');
            // INT con signo, igual que activo.id_activo (foreignId() crearía BIGINT UNSIGNED y la FK fallaría).
            $table->integer('id_activo')->unique();
            $table->string('codigo_siga', 60)->unique();

            $table->integer('id_ubicacion_siga')->nullable();
            $table->integer('id_responsable_siga')->nullable();
            $table->string('condicion_actual_siga', 20)->nullable();
            $table->string('situacion_actual_siga', 20)->nullable();

            $table->json('raw_siga')->nullable()->comment('Fila cruda del query consolidado, para auditoría/debug');
            $table->dateTime('sincronizado_en')->useCurrent();

            $table->foreign('id_activo')->references('id_activo')->on('activo')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('siga_asset_snapshots');
    }
};
