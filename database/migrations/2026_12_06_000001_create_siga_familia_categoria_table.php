<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * F1 de catálogos curados (plan 2026-12-06): la categoría de un bien del SIGA
 * se decide por el CÓDIGO de su familia ("GRUPO-FAMILIA", p. ej. 74-7868), no
 * por el nombre. La tabla reemplaza la lista fija SigaReglas::CATEGORIA_POR_FAMILIA
 * y su contenido inicial es el aprobado por TI en
 * storage/app/carga-inicial/analisis-catalogos-siga-2026-12-06-v2.xlsx
 * (hojas Categorías y Familias).
 *
 * - Crea las 32 categorías que faltan (en una base nueva) sin tocar las que ya
 *   existen salvo para unificar el nombre (LAPTOP -> Laptop); los ids no cambian.
 * - Quita las 6 categorías de la migración inicial que ninguna familia usa,
 *   solo si no tienen activos ni modelos.
 * - Una familia que el SIGA traiga y no esté aquí queda como pendiente CATEGORIA
 *   y, al resolverse en la pantalla de pendientes, se agrega a esta tabla.
 */
return new class extends Migration
{
    private const CATEGORIAS = [
        ['All in One', 'bx-desktop', true],
        ['Almacenamiento', 'bx-hdd', true],
        ['Antena', 'bx-signal-5', false],
        ['Audio', 'bx-volume-full', false],
        ['Balanceador de carga', 'bx-transfer-alt', true],
        ['Biometrico', 'bx-fingerprint', false],
        ['CCTV/Camaras de seguridad', 'bx-camera', false],
        ['CPU', 'bx-desktop', true],
        ['Camara web', 'bx-webcam', false],
        ['Certificacion de cableado', 'bx-certification', false],
        ['Escaner', 'bx-scan', false],
        ['GPS', 'bx-navigation', false],
        ['Impresion especial (3D/tarjetas)', 'bx-cube', false],
        ['Impresora', 'bxs-printer', false],
        ['Laptop', 'bx-laptop', true],
        ['Lector tarjetas/codigos', 'bx-id-card', false],
        ['Lentes de realidad virtual', 'bx-glasses-alt', false],
        ['Monitor', 'bx-tv', false],
        ['Mouse', 'bx-mouse', false],
        ['Multifuncional/Fotocopiadora', 'bx-printer', false],
        ['Proyeccion/Pantallas', 'bx-video-recording', false],
        ['Radio', 'bx-radio', false],
        ['Red', 'bxs-network-chart', true],
        ['Servidor', 'bxs-server', true],
        ['TECLADO', 'bxs-keyboard', false],
        ['Tableta', 'bxs-devices', true],
        ['Telefonia', 'bx-phone', false],
        ['Televisor', 'bxs-tv', false],
        ['Transmisor HDMI', 'bx-broadcast', false],
        ['UPS/Proteccion de energia', 'bx-plug', false],
        ['Video (grabadores/reproductores)', 'bx-video', false],
        ['Videoconferencia', 'bx-group', false],
    ];

    private const OBSOLETAS = [ 'ACCESS POINT', 'ESTABILIZADOR', 'PROYECTOR', 'ROUTER', 'SWITCH', 'UPS' ];

    /** código SIGA (GRUPO-FAMILIA) => [nombre de la familia en el SIGA, categoría de GAPTI] */
    private const FAMILIAS = [
        '46-0050' => ['ACUMULADOR DE ENERGÍA - EQUIPO DE UPS', 'UPS/Proteccion de energia'],
        '46-1341' => ['CARGADOR DE BATERÍA EN GENERAL', 'UPS/Proteccion de energia'],
        '46-5215' => ['ESTABILIZADOR', 'UPS/Proteccion de energia'],
        '46-6076' => ['FUENTE DE PODER', 'UPS/Proteccion de energia'],
        '46-8659' => ['REGULADOR DE VOLTAJE', 'UPS/Proteccion de energia'],
        '74-0029' => ['BALANCEADOR DE CARGA DE RED - LOAD BALANCING', 'Balanceador de carga'],
        '74-0050' => ['CAPTURADOR DE IMAGEN - SCANNER', 'Escaner'],
        '74-0500' => ['COMPUTADORA PERSONAL PORTATIL', 'Laptop'],
        '74-0950' => ['COMPUTADORA SERVIDOR - MAIN FRAME', 'CPU'],
        '74-1850' => ['DISCO DURO EXTERNO', 'Almacenamiento'],
        '74-2325' => ['DUPLICADORA CON EDITOR INTELIGENTE - DUPLICADORA DIGITAL', 'Multifuncional/Fotocopiadora'],
        '74-2358' => ['EQUIPO MULTIFUNCIONAL COPIADORA IMPRESORA SCANNER Y/O FAX', 'Multifuncional/Fotocopiadora'],
        '74-2726' => ['FOTOCOPIADORA EN GENERAL', 'Multifuncional/Fotocopiadora'],
        '74-3200' => ['IMPRESORA (OTRAS)', 'Impresora'],
        '74-3650' => ['IMPRESORA A INYECCIÓN DE TINTA', 'Impresora'],
        '74-3875' => ['IMPRESORA DE CÓDIGO DE BARRAS', 'Impresora'],
        '74-4100' => ['IMPRESORA LÁSER', 'Impresora'],
        '74-4550' => ['IMPRESORA MATRIZ DE PUNTO', 'Impresora'],
        '74-5000' => ['IMPRESORA PARA PLANOS - PLOTTERS', 'Impresora'],
        '74-5675' => ['LECTOR GRABADOR DE TARJETAS DE MEMORIA', 'Lector tarjetas/codigos'],
        '74-6070' => ['PIZARRA DIGITAL INTERACTIVA', 'Proyeccion/Pantallas'],
        '74-6350' => ['LECTORA DE CÓDIGO DE BARRAS', 'Lector tarjetas/codigos'],
        '74-7095' => ['LECTORA DE TARJETA INTELIGENTE', 'Lector tarjetas/codigos'],
        '74-7123' => ['LENTES DE REALIDAD VIRTUAL', 'Lentes de realidad virtual'],
        '74-7700' => ['MONITOR A COLOR', 'Monitor'],
        '74-7868' => ['MONITOR CON PROCESADOR INTEGRADO', 'All in One'],
        '74-8037' => ['MONITOR LED', 'Monitor'],
        '74-8224' => ['MOUSE INALÁMBRICO', 'Mouse'],
        '74-9200' => ['SERVIDOR', 'Servidor'],
        '74-9481' => ['SOLUCION DE ALMACENAMIENTO EXTERNO', 'Almacenamiento'],
        '74-9493' => ['TABLETA PAD', 'Tableta'],
        '74-9500' => ['TECLADO - KEYBOARD', 'TECLADO'],
        '74-9556' => ['TECLADO INALÁMBRICO', 'TECLADO'],
        '74-9950' => ['UNIDAD CENTRAL DE PROCESO - CPU', 'CPU'],
        '74-9956' => ['UNIDAD CENTRAL DE PROCESO CON TECLADO INCORPORADO', 'CPU'],
        '74-9992' => ['VIDEO CÁMARA PARA COMPUTADORA', 'Camara web'],
        '95-0163' => ['AMPLIFICADOR DE AUDIO', 'Audio'],
        '95-0466' => ['ANALIZADORES (OTROS)', 'Certificacion de cableado'],
        '95-0503' => ['ANTENA (OTRAS) (MAYOR A 1/4 UIT)', 'Antena'],
        '95-1070' => ['AUDÍFONOS PROFESIONALES', 'Audio'],
        '95-1335' => ['CAJA ACÚSTICA', 'Audio'],
        '95-1467' => ['CÁMARA DE VIDEO', 'CCTV/Camaras de seguridad'],
        '95-1470' => ['CÁMARA DE VIDEO DIGITAL', 'CCTV/Camaras de seguridad'],
        '95-1474' => ['CÁMARA DOMO A COLOR', 'CCTV/Camaras de seguridad'],
        '95-1561' => ['CENTRAL TELEFÓNICA', 'Telefonia'],
        '95-1599' => ['CIRCUITO CERRADO DE VIDEO', 'CCTV/Camaras de seguridad'],
        '95-1864' => ['CONSOLA PARA CONTROL DE AUDIO', 'Audio'],
        '95-2166' => ['CONVERTIDOR (OTROS)', 'Audio'],
        '95-2846' => ['ECUALIZADOR', 'Audio'],
        '95-3077' => ['EQUIPO CERTIFICADOR DE CABLEADO ESTRUCTURADO', 'Certificacion de cableado'],
        '95-3186' => ['EQUIPO DE POSICIONAMIENTO - GPS', 'GPS'],
        '95-3337' => ['EQUIPO DE RADIO MÓVIL', 'Radio'],
        '95-3384' => ['EQUIPO DE VIDEOCONFERENCIA', 'Videoconferencia'],
        '95-3465' => ['EQUIPO PUERTA DE ENLACE - GATEWAY DE VOZ/FAX', 'Telefonia'],
        '95-4528' => ['GRABADOR DIGITAL DE VIDEO Y AUDIO - VIDEOGRABADOR DIGITAL', 'Video (grabadores/reproductores)'],
        '95-4565' => ['GRABADORA DIGITAL', 'Video (grabadores/reproductores)'],
        '95-4615' => ['IMPRESORA 3D', 'Impresion especial (3D/tarjetas)'],
        '95-4627' => ['IMPRESORA DE TARJETAS', 'Impresion especial (3D/tarjetas)'],
        '95-5340' => ['MEGÁFONO', 'Audio'],
        '95-5472' => ['MEZCLADORA DIGITAL DE SONIDO', 'Audio'],
        '95-5491' => ['MICRÓFONO (OTROS)', 'Audio'],
        '95-5529' => ['MICRÓFONO INALÁMBRICO', 'Audio'],
        '95-5554' => ['MINI GRABADORA DIGITAL DE AUDIO', 'Video (grabadores/reproductores)'],
        '95-5835' => ['MONITOR LCD', 'Monitor'],
        '95-5845' => ['MULTIGRABADOR DE CD/DVD EXTERNO', 'Video (grabadores/reproductores)'],
        '95-6039' => ['PARLANTE AMPLIFICADOR PORTÁTIL', 'Audio'],
        '95-6058' => ['PARLANTES EN GENERAL (MAYOR A 1/4 UIT)', 'Audio'],
        '95-6549' => ['PROCESADOR (OTROS)', 'Audio'],
        '95-6637' => ['PROCESADOR MULTIEFECTOS PROFESIONAL', 'Audio'],
        '95-6644' => ['PROYECTOR', 'Proyeccion/Pantallas'],
        '95-6742' => ['PUNTO DE ACCESO INALÁMBRICO - ACCESS POINT WIRELESS', 'Red'],
        '95-7003' => ['RADIOGRABADORA', 'Audio'],
        '95-7044' => ['RADIOENLACE DE DATOS', 'Radio'],
        '95-7449' => ['REPRODUCTOR DE DISCO BLU-RAY', 'Video (grabadores/reproductores)'],
        '95-7498' => ['REPRODUCTOR GRABADOR DE DVD - DVD GRABADOR', 'Video (grabadores/reproductores)'],
        '95-7513' => ['REPRODUCTOR MULTIFUNCIONAL MP3', 'Video (grabadores/reproductores)'],
        '95-7536' => ['RUTEADOR DE RED - ROUTER', 'Red'],
        '95-7814' => ['SISTEMA DE GRABACIÓN,VERIFICACIÓN Y RECONOCIMIENTO DE HUELLA', 'Biometrico'],
        '95-7832' => ['SISTEMA DE PROTECCIÓN Y SEGURIDAD PARA RED - FIREWALL', 'Red'],
        '95-7834' => ['SISTEMA DE PROYECCIÓN MULTIMEDIA - PROYECTOR MULTIMEDIA', 'Proyeccion/Pantallas'],
        '95-8117' => ['SWITCH PARA RED', 'Red'],
        '95-8287' => ['TELÉFONO', 'Telefonia'],
        '95-8325' => ['TELÉFONO CELULAR', 'Telefonia'],
        '95-8363' => ['TELÉFONO INALÁMBRICO', 'Telefonia'],
        '95-8514' => ['TELEVISOR A COLORES', 'Televisor'],
        '95-8586' => ['TELEVISOR LED', 'Televisor'],
        '95-9081' => ['TRANSMISOR RECEPTOR DE UHF', 'Transmisor HDMI'],
    ];

    public function up(): void
    {
        Schema::create('siga_familia_categoria', function (Blueprint $table) {
            $table->string('codigo_familia', 7)->primary()->comment('GRUPO_BIEN-FAMILIA_BIEN del SIGA, p. ej. 74-7868');
            $table->string('grupo_bien', 2);
            $table->string('familia_bien', 4);
            $table->string('nombre_familia_siga', 150)->nullable()->comment('Nombre de la familia en el SIGA al enlazarla (solo referencia)');
            $table->unsignedInteger('id_categoria')->nullable();
            $table->dateTime('creado_en')->useCurrent();
            $table->dateTime('actualizado_en')->nullable()->useCurrentOnUpdate();

            // Si se elimina la categoría, la familia queda sin categoría y vuelve a pendientes.
            $table->foreign('id_categoria')->references('id_categoria')->on('categoria_activo')->nullOnDelete();
            $table->index('id_categoria');
        });

        DB::transaction(function (): void {
            $ids = $this->asegurarCategorias();
            $this->quitarObsoletas();

            $now = now();
            $filas = [];
            foreach (self::FAMILIAS as $codigo => [$nombreSiga, $categoria]) {
                [$grupo, $familia] = explode('-', $codigo);
                $filas[] = [
                    'codigo_familia' => $codigo,
                    'grupo_bien' => $grupo,
                    'familia_bien' => $familia,
                    'nombre_familia_siga' => $nombreSiga,
                    'id_categoria' => $ids[self::clave($categoria)],
                    'creado_en' => $now,
                ];
            }
            DB::table('siga_familia_categoria')->insert($filas);
        });
    }

    public function down(): void
    {
        // Las categorías creadas o renombradas se conservan: pueden tener activos.
        Schema::dropIfExists('siga_familia_categoria');
    }

    /** @return array<string, int> nombre normalizado => id_categoria */
    private function asegurarCategorias(): array
    {
        $existentes = [];
        foreach (DB::table('categoria_activo')->get(['id_categoria', 'nombre']) as $c) {
            $existentes[self::clave($c->nombre)] = $c;
        }

        $ids = [];
        foreach (self::CATEGORIAS as [$nombre, $icono, $ficha]) {
            $actual = $existentes[self::clave($nombre)] ?? null;
            if ($actual !== null) {
                if ($actual->nombre !== $nombre) {
                    DB::table('categoria_activo')->where('id_categoria', $actual->id_categoria)->update(['nombre' => $nombre]);
                }
                $ids[self::clave($nombre)] = $actual->id_categoria;
                continue;
            }

            $ids[self::clave($nombre)] = DB::table('categoria_activo')->insertGetId([
                'nombre' => $nombre,
                'icono' => $icono,
                'requiere_ficha_tecnica' => $ficha,
                'estado' => 'ACTIVO',
                'creado_en' => now(),
            ], 'id_categoria');
        }

        return $ids;
    }

    private function quitarObsoletas(): void
    {
        foreach (self::OBSOLETAS as $nombre) {
            $id = DB::table('categoria_activo')->where('nombre', $nombre)->value('id_categoria');
            if ($id === null) {
                continue;
            }
            $enUso = DB::table('activo')->where('id_categoria', $id)->exists()
                || DB::table('modelo')->where('id_categoria', $id)->exists();
            if (! $enUso) {
                DB::table('categoria_activo')->where('id_categoria', $id)->delete();
            }
        }
    }

    private static function clave(string $nombre): string
    {
        return Str::upper(Str::ascii(trim($nombre)));
    }
};
