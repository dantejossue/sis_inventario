<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Limpieza del catálogo de modelos heredado del zip, verificada contra SIGA:
 *
 * 1. Modelos que SIGA usa en varias familias (línea THINKCENTRE = AIO + CPU,
 *    kit SLIMSTAR = teclado + mouse, impresoras Epson/Pantum registradas como
 *    Impresora y como Multifuncional) quedan SIN categoría: la del activo manda
 *    (Activo::categoriaEfectiva) y el formulario la pide cuando falta.
 * 2. Variantes de texto del mismo modelo se fusionan en uno solo; la variante
 *    queda como alias RESUELTO en siga_pendientes para que siga:sync no la
 *    vuelva a crear.
 * 3. La marca "KEYBOARD" de SIGA (solo usada por el KM105) se fusiona en VASTEC.
 *
 * Se resuelve por nombre, no por id, para que corra igual en cualquier BD.
 */
return new class extends Migration
{
    /** [marca, modelo] que pasan a no tener categoría. */
    private const SIN_CATEGORIA = [
        ['LENOVO', 'THINKCENTRE'],
        ['GENIUS', 'SLIMSTAR 8230/M'],
        ['PANTUM', 'CM1100ADW'],
        ['EPSON', 'L555'],
        ['EPSON', 'L575'],
        ['EPSON', 'L850'],
        ['EPSON', 'L6270'],
    ];

    /** [marca origen, modelo origen, marca destino, modelo destino]. */
    private const FUSIONES = [
        ['EPSON', 'ECOTANK L6270', 'EPSON', 'L6270'],
        ['EPSON', 'EPSON SCOTANK L6270', 'EPSON', 'L6270'],
        ['EPSON', 'L575 - C463C', 'EPSON', 'L575'],
        ['EPSON', 'L575 C11CE90303', 'EPSON', 'L575'],
        ['KEYBOARD', 'KM105 KEYBOARD', 'VASTEC', 'KM105 KEYBOARD'],
    ];

    public function up(): void
    {
        DB::transaction(function () {
            foreach (self::SIN_CATEGORIA as [$marca, $modelo]) {
                if ($id = $this->idModelo($marca, $modelo)) {
                    DB::table('modelo')->where('id_modelo', $id)->update([
                        'id_categoria' => null,
                        'descripcion' => 'Usado por varios tipos de equipo en SIGA; la categoría la define cada activo.',
                    ]);
                }
            }

            foreach (self::FUSIONES as [$marcaOrigen, $modeloOrigen, $marcaDestino, $modeloDestino]) {
                $idOrigen = $this->idModelo($marcaOrigen, $modeloOrigen);
                $idDestino = $this->idModelo($marcaDestino, $modeloDestino);
                if (! $idOrigen || ! $idDestino) {
                    continue;
                }

                DB::table('activo')->where('id_modelo', $idOrigen)->update(['id_modelo' => $idDestino]);
                DB::table('modelo')->where('id_modelo', $idOrigen)->delete();

                // Mismo marca: alias de modelo. Marca distinta: lo cubre el alias de marca.
                if ($marcaOrigen === $marcaDestino) {
                    $this->alias('MODELO', $modeloOrigen, (string) $this->idMarca($marcaOrigen), $idDestino);
                }
            }

            $idKeyboard = $this->idMarca('KEYBOARD');
            $idVastec = $this->idMarca('VASTEC');
            if ($idKeyboard && $idVastec && ! DB::table('modelo')->where('id_marca', $idKeyboard)->exists()) {
                DB::table('marca')->where('id_marca', $idKeyboard)->delete();
                $this->alias('MARCA', 'KEYBOARD', null, $idVastec);
            }
        });
    }

    public function down(): void
    {
        // Fusión de datos sin vuelta atrás automática:
        // restaurar backups/gapti_pre_consolidar_modelos_2026-10-15.sql.
    }

    private function idMarca(string $nombre): ?int
    {
        return DB::table('marca')->whereRaw('UPPER(TRIM(nombre)) = ?', [$nombre])->value('id_marca');
    }

    private function idModelo(string $marca, string $modelo): ?int
    {
        return DB::table('modelo')
            ->join('marca', 'marca.id_marca', '=', 'modelo.id_marca')
            ->whereRaw('UPPER(TRIM(marca.nombre)) = ?', [$marca])
            ->whereRaw('UPPER(TRIM(modelo.nombre)) = ?', [$modelo])
            ->value('modelo.id_modelo');
    }

    private function alias(string $tipo, string $valorOrigen, ?string $contexto, int $idDestino): void
    {
        DB::table('siga_pendientes')->updateOrInsert(
            ['tipo' => $tipo, 'valor_origen' => $valorOrigen, 'contexto' => $contexto],
            [
                'estado' => 'RESUELTO',
                'id_destino_resuelto' => $idDestino,
                'resuelto_en' => now(),
                'ultima_vez_en' => now(),
            ],
        );
    }
};
