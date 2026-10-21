<?php

namespace App\Services\Siga;

/**
 * Reglas de GAPTI para interpretar una fila cruda de siga_patrimonio_ti:
 * qué categoría TI le corresponde y cómo se traducen su estado de
 * conservación y su situación. Antes vivían como CASE dentro de la consulta a
 * SIGA; aquí no dependen de quién llene la tabla espejo.
 */
final class SigaReglas
{
    /** "GRUPO_BIEN-FAMILIA_BIEN" de SIGA => nombre de categoria_activo. */
    public const CATEGORIA_POR_FAMILIA = [
        '74-0500' => 'Laptop',
        '74-9950' => 'CPU',
        '74-9956' => 'CPU',
        '74-0950' => 'CPU',
        '74-7700' => 'Monitor',
        '74-8037' => 'Monitor',
        '74-7868' => 'All in One',
        '95-5835' => 'Monitor',
        '74-9500' => 'Teclado',
        '74-9556' => 'Teclado',
        '74-8224' => 'Mouse',
        '74-9493' => 'Tableta',
        '74-9200' => 'Servidor',
        '74-3650' => 'Impresora',
        '74-4100' => 'Impresora',
        '74-4550' => 'Impresora',
        '74-5000' => 'Impresora',
        '74-3200' => 'Impresora',
        '74-3875' => 'Impresora',
        '74-2358' => 'Multifuncional/Fotocopiadora',
        '74-2726' => 'Multifuncional/Fotocopiadora',
        '74-2325' => 'Multifuncional/Fotocopiadora',
        '74-0050' => 'Escáner',
        '74-1850' => 'Almacenamiento',
        '74-9481' => 'Almacenamiento',
        '95-8117' => 'Red',
        '95-7536' => 'Red',
        '95-6742' => 'Red',
        '95-7832' => 'Red',
        '74-0029' => 'Balanceador de carga',
        '74-9992' => 'Cámara web',
        '74-5675' => 'Lector tarjetas/códigos',
        '74-7095' => 'Lector tarjetas/códigos',
        '74-6350' => 'Lector tarjetas/códigos',
        '46-0050' => 'UPS/Protección de energía',
        '46-5215' => 'UPS/Protección de energía',
        '46-8659' => 'UPS/Protección de energía',
        '46-6076' => 'UPS/Protección de energía',
        '46-1341' => 'UPS/Protección de energía',
        '95-6644' => 'Proyección/Pantallas',
        '95-7834' => 'Proyección/Pantallas',
        '74-6070' => 'Proyección/Pantallas',
        '95-1561' => 'Telefonía',
        '95-3465' => 'Telefonía',
        '95-8287' => 'Telefonía',
        '95-8325' => 'Telefonía',
        '95-8363' => 'Telefonía',
        '95-1474' => 'CCTV/Cámaras de seguridad',
        '95-1467' => 'CCTV/Cámaras de seguridad',
        '95-1470' => 'CCTV/Cámaras de seguridad',
        '95-1599' => 'CCTV/Cámaras de seguridad',
        '95-5491' => 'Audio',
        '95-5529' => 'Audio',
        '95-6039' => 'Audio',
        '95-5340' => 'Audio',
        '95-0163' => 'Audio',
        '95-1335' => 'Audio',
        '95-2846' => 'Audio',
        '95-1070' => 'Audio',
        '95-6058' => 'Audio',
        '95-1864' => 'Audio',
        '95-2166' => 'Audio',
        '95-6549' => 'Audio',
        '95-6637' => 'Audio',
        '95-5472' => 'Audio',
        '95-7003' => 'Audio',
        '95-8586' => 'Televisor',
        '95-8514' => 'Televisor',
        '95-3337' => 'Radio',
        '95-7044' => 'Radio',
        '95-4528' => 'Video (grabadores/reproductores)',
        '95-7498' => 'Video (grabadores/reproductores)',
        '95-5554' => 'Video (grabadores/reproductores)',
        '95-4565' => 'Video (grabadores/reproductores)',
        '95-5845' => 'Video (grabadores/reproductores)',
        '95-7513' => 'Video (grabadores/reproductores)',
        '95-7449' => 'Video (grabadores/reproductores)',
        '95-3186' => 'GPS',
        '95-9081' => 'Transmisor HDMI',
        '95-4615' => 'Impresión especial (3D/tarjetas)',
        '95-4627' => 'Impresión especial (3D/tarjetas)',
        '95-0503' => 'Antena',
        '95-7814' => 'Biométrico',
        '95-3384' => 'Videoconferencia',
        '74-7123' => 'Lentes de realidad virtual',
        '95-3077' => 'Certificación de cableado',
        '95-0466' => 'Certificación de cableado',
    ];

    /** Código de estado de conservación de SIGA => condicion_actual de GAPTI. */
    public const CONDICION_POR_ESTADO_CONSERV = [
        '1' => 'BUENO',
        '2' => 'REGULAR',
        '3' => 'MALO',
        '4' => 'MALO',
        '5' => 'NUEVO',
        '6' => 'MALO',
        '7' => 'MALO',
    ];

    /** Familia sin regla: el resolver la trata como "sin categoría" (no genera pendiente). */
    public const SIN_CLASIFICAR = 'Sin clasificar';

    public static function categoria(object $fila): string
    {
        return self::CATEGORIA_POR_FAMILIA["{$fila->grupo_bien}-{$fila->familia_bien}"] ?? self::SIN_CLASIFICAR;
    }

    /** Un bien dado de baja toma el estado de conservación con que se registró la baja, si lo hay. */
    public static function condicion(object $fila): ?string
    {
        $codigo = self::dadoDeBaja($fila) && $fila->estado_conserv_baja !== null
            ? $fila->estado_conserv_baja
            : $fila->estado_conserv;

        return self::CONDICION_POR_ESTADO_CONSERV[$codigo] ?? null;
    }

    public static function situacion(object $fila): string
    {
        if (self::dadoDeBaja($fila)) {
            return 'DADO_DE_BAJA';
        }

        return $fila->estado === '1' && $fila->estado_actual === 'S' ? 'EN_USO' : 'DISPONIBLE';
    }

    private static function dadoDeBaja(object $fila): bool
    {
        return $fila->estado === '2';
    }
}
