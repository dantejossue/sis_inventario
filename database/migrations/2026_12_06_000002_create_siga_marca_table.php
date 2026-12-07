<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * F2 de catálogos curados (plan 2026-12-06): la marca de un bien del SIGA se
 * decide por el CÓDIGO de marca del SIGA ("TIPO_MARCA-MARCA", p. ej. 1-1122),
 * no por su nombre. Contenido aprobado por TI en
 * storage/app/carga-inicial/analisis-catalogos-siga-2026-12-06-v2.xlsx (hoja Marcas).
 *
 * - Varios códigos pueden apuntar a la misma marca de GAPTI (D LINK y D-LINK).
 *   Si en GAPTI eran dos marcas, se unen en la que lleva el nombre aprobado:
 *   sus modelos y activos pasan a ella (un modelo con el mismo nombre se une
 *   al existente) y la duplicada se elimina.
 * - La marca que queda toma el nombre aprobado (PEAVY -> PEAVEY).
 * - S/M y SIN MARCA quedan como "sin dato": no son marca ni generan pendiente.
 * - Un código que el SIGA traiga y no esté aquí queda como pendiente MARCA y,
 *   al resolverse en la pantalla de pendientes, se agrega a esta tabla.
 */
return new class extends Migration
{
    /** código SIGA (TIPO_MARCA-MARCA) => [nombre en el SIGA, marca de GAPTI (null = sin dato), marca en GAPTI antes de F2] */
    private const MARCAS = [
        '1-53' => ['CANON', 'CANON', 'CANON'],
        '1-67' => ['CIBERTEC', 'CIBERTEC', 'CIBERTEC'],
        '1-93' => ['DELL', 'DELL', 'DELL'],
        '1-115' => ['EPSON', 'EPSON', 'EPSON'],
        '1-142' => ['GENIUS', 'GENIUS', 'GENIUS'],
        '1-208' => ['LOGITECH', 'LOGITECH', 'LOGITECH'],
        '1-221' => ['MIRAY', 'MIRAY', 'MIRAY'],
        '1-227' => ['MOTOROLA', 'MOTOROLA', 'MOTOROLA'],
        '1-258' => ['PANASONIC', 'PANASONIC', 'PANASONIC'],
        '1-276' => ['PHILIPS', 'PHILIPS', 'PHILIPS'],
        '1-281' => ['POWER', 'POWER', 'POWER'],
        '1-311' => ['SAMSUNG', 'SAMSUNG', 'SAMSUNG'],
        '1-322' => ['SHARP', 'SHARP', 'SHARP'],
        '1-328' => ['SIN MARCA', null, null],
        '1-331' => ['SONY', 'SONY', 'SONY'],
        '1-385' => ['XEROX', 'XEROX', 'XEROX'],
        '1-418' => ['TOSHIBA', 'TOSHIBA', 'TOSHIBA'],
        '1-429' => ['SHURE', 'SHURE', 'SHURE'],
        '1-462' => ['MICROSOFT', 'MICROSOFT', 'MICROSOFT'],
        '1-464' => ['CREATIVE LABS', 'CREATIVE LABS', 'CREATIVE LABS'],
        '1-471' => ['CISCO', 'CISCO', 'CISCO'],
        '1-474' => ['KEYBOARD', 'VASTEC', 'VASTEC'],
        '1-477' => ['MICRONICS', 'MICRONICS', 'MICRONICS'],
        '1-654' => ['MAXELL', 'MAXELL', 'MAXELL'],
        '1-672' => ['ENCORE', 'ENCORE', 'ENCORE'],
        '1-680' => ['SEAGATE', 'SEAGATE', 'SEAGATE'],
        '1-691' => ['D LINK', 'D-LINK', 'D LINK'],
        '1-814' => ['ENERJET', 'ENERJET', 'ENERJET'],
        '1-829' => ['LG', 'LG', 'LG'],
        '1-885' => ['SATRA', 'SATRA', 'SATRA'],
        '1-949' => ['IMPORTADO', 'IMPORTADO', 'IMPORTADO'],
        '1-953' => ['HP DESKJET', 'HP', 'HP DESKJET'],
        '1-997' => ['APC', 'APC', 'APC'],
        '1-1070' => ['HALION', 'HALION', 'HALION'],
        '1-1098' => ['OHAUS', 'OHAUS', 'OHAUS'],
        '1-1122' => ['HP', 'HP', 'HP'],
        '1-1123' => ['KONIKA MINOLTA', 'KONICA MINOLTA', 'KONIKA MINOLTA'],
        '1-1169' => ['THERMALTAKE', 'THERMALTAKE', 'THERMALTAKE'],
        '1-1170' => ['WESTERN DIGITAL', 'WESTERN DIGITAL', 'WESTERN DIGITAL'],
        '1-1176' => ['LABNET ENDURO', 'LABNET ENDURO', 'LABNET ENDURO'],
        '1-1195' => ['KONICA MINOLTA', 'KONICA MINOLTA', 'KONICA MINOLTA'],
        '1-1196' => ['LENOVO', 'LENOVO', 'LENOVO'],
        '1-1201' => ['AOC', 'AOC', 'AOC'],
        '1-1202' => ['ARGOX', 'ARGOX', 'ARGOX'],
        '1-1204' => ['ASKEY', 'ASKEY', 'ASKEY'],
        '1-1209' => ['BEHRINGER', 'BEHRINGER', 'BEHRINGER'],
        '1-1211' => ['BLACKBERRY', 'BLACKBERRY', 'BLACKBERRY'],
        '1-1212' => ['BOOMER', 'BOOMER', 'BOOMER'],
        '1-1220' => ['CDP', 'CDP', 'CDP'],
        '1-1228' => ['DENON', 'DENON', 'DENON'],
        '1-1229' => ['D-LINK', 'D-LINK', 'D-LINK'],
        '1-1231' => ['ECOTREND', 'ECOTREND', 'ECOTREND'],
        '1-1238' => ['EUROLIVE', 'EUROLIVE', 'EUROLIVE'],
        '1-1245' => ['FORZA', 'FORZA', 'FORZA'],
        '1-1246' => ['FUJITSU', 'FUJITSU', 'FUJITSU'],
        '1-1247' => ['GARMIN', 'GARMIN', 'GARMIN'],
        '1-1251' => ['GIGABYTE', 'GIGABYTE', 'GIGABYTE'],
        '1-1259' => ['HIKVISION', 'HIKVISION', 'HIKVISION'],
        '1-1264' => ['INTELBRAS', 'INTELBRAS', 'INTELBRAS'],
        '1-1265' => ['IONIC', 'IONIC', 'IONIC'],
        '1-1266' => ['IT', 'IT', 'IT'],
        '1-1268' => ['JOMAR', 'JOMAR', 'JOMAR'],
        '1-1270' => ['KEO', 'KEO', 'KEO'],
        '1-1278' => ['LEXSEN', 'LEXSEN', 'LEXSEN'],
        '1-1279' => ['LEYBOLD', 'LEYBOLD', 'LEYBOLD'],
        '1-1285' => ['MIMIO TEACH', 'MIMIO TEACH', 'MIMIO TEACH'],
        '1-1286' => ['MOBILE', 'MOBILE', 'MOBILE'],
        '1-1288' => ['MOVISTAR', 'MOVISTAR', 'MOVISTAR'],
        '1-1294' => ['PEAVY', 'PEAVEY', 'PEAVY'],
        '1-1301' => ['PRV', 'PRV', 'PRV'],
        '1-1304' => ['REELTAS', 'REELTAS', 'REELTAS'],
        '1-1307' => ['S/M', null, null],
        '1-1310' => ['SATO', 'SATO', 'SATO'],
        '1-1311' => ['SCANTRON', 'SCANTRON', 'SCANTRON'],
        '1-1312' => ['SIEMENS', 'SIEMENS', 'SIEMENS'],
        '1-1317' => ['TELEFONICA', 'TELEFONICA', 'TELEFONICA'],
        '1-1322' => ['TOPP PRO', 'TOPP PRO', 'TOPP PRO'],
        '1-1323' => ['TP-LINK', 'TP-LINK', 'TP-LINK'],
        '1-1326' => ['TRENDNET', 'TRENDNET', 'TRENDNET'],
        '1-1330' => ['UNITECH', 'UNITECH', 'UNITECH'],
        '1-1333' => ['VASTEC', 'VASTEC', 'VASTEC'],
        '1-1335' => ['VIEW SONIC', 'VIEWSONIC', 'VIEW SONIC'],
        '1-1337' => ['WD ELEMENTS', 'WESTERN DIGITAL', 'WD ELEMENTS'],
        '1-1339' => ['ZEBRA', 'ZEBRA', 'ZEBRA'],
        '1-1340' => ['ZKTECO', 'ZKTECO', 'ZKTECO'],
        '1-1362' => ['RCF', 'RCF', 'RCF'],
        '1-1363' => ['SOUND   CRAFT', 'SOUNDCRAFT', 'SOUND   CRAFT'],
        '1-1364' => ['DBX', 'DBX', 'DBX'],
        '1-1365' => ['SOOM', 'SOOM', 'SOOM'],
        '1-1366' => ['CROSOVER', 'CROSOVER', 'CROSOVER'],
        '1-1418' => ['QOMO', 'QOMO', 'QOMO'],
        '1-1439' => ['GOLDSOURCE', 'GOLDSOURCE', 'GOLDSOURCE'],
        '1-1447' => ['ADVANCE', 'ADVANCE', 'ADVANCE'],
        '1-1462' => ['MICROTIK', 'MIKROTIK', 'MICROTIK'],
        '1-1463' => ['UBIQUITI', 'UBIQUITI', 'UBIQUITI'],
        '1-1464' => ['UBIQUITE', 'UBIQUITI', 'UBIQUITE'],
        '1-1469' => ['RICOH', 'RICOH', 'RICOH'],
        '1-1506' => ['TARGUS', 'TARGUS', 'TARGUS'],
        '1-1520' => ['DAHUA', 'DAHUA', 'DAHUA'],
        '1-1524' => ['HUAWEI', 'HUAWEI', 'HUAWEI'],
        '1-1527' => ['STAR BOARD', 'STAR BOARD', 'STAR BOARD'],
        '1-1546' => ['FORTINET', 'FORTINET', 'FORTINET'],
        '1-1618' => ['RICO ROYAL', 'RICO ROYAL', 'RICO ROYAL'],
        '1-1651' => ['MIKROTIK', 'MIKROTIK', 'MIKROTIK'],
        '1-1663' => ['BATBLACK', 'BATBLACK', 'BATBLACK'],
        '1-1672' => ['HID', 'HID', 'HID'],
        '1-1673' => ['EVOLIS', 'EVOLIS', 'EVOLIS'],
        '1-1704' => ['ENERGI', 'ENERGIT', 'ENERGI'],
        '1-1713' => ['BOYA', 'BOYA', 'BOYA'],
        '1-1714' => ['BIT4ID', 'BIT4ID', 'BIT4ID'],
        '1-1726' => ['ALTAS POWER', 'ALTAS POWER', 'ALTAS POWER'],
        '1-1752' => ['EAST', 'EAST', 'EAST'],
        '1-1814' => ['BROTHER', 'BROTHER', 'BROTHER'],
        '1-1831' => ['LEXEN', 'LEXSEN', 'LEXEN'],
        '1-1832' => ['VOX', 'VOX', 'VOX'],
        '1-1849' => ['BARRACUDA', 'BARRACUDA', 'BARRACUDA'],
        '1-1864' => ['PANTUM', 'PANTUM', 'PANTUM'],
        '1-1865' => ['ANTRYX', 'ANTRYX', 'ANTRYX'],
        '1-1885' => ['RHINOBOX', 'RHINOBOX', 'RHINOBOX'],
        '1-1886' => ['PLUGYPOWER', 'PLUGYPOWER', 'PLUGYPOWER'],
        '1-1914' => ['APPLE', 'APPLE', 'APPLE'],
        '1-1920' => ['DUPLO', 'DUPLO', 'DUPLO'],
        '1-1934' => ['CIBER', 'CIBER', 'CIBER'],
        '1-1941' => ['SMART CARD', 'SMART CARD', 'SMART CARD'],
        '1-1948' => ['HAO TECH', 'HAO TECH', 'HAO TECH'],
        '1-1954' => ['ENERGIT', 'ENERGIT', 'ENERGIT'],
        '1-1965' => ['CBX', 'CBX', 'CBX'],
        '1-1969' => ['BUYTITI', 'BUYTITI', 'BUYTITI'],
        '1-2004' => ['PRUSA RESEARCH', 'PRUSA RESEARCH', 'PRUSA RESEARCH'],
        '1-2005' => ['CYBERTEL NEWTON', 'CYBERTEL NEWTON', 'CYBERTEL NEWTON'],
        '1-2008' => ['META', 'META', 'META'],
        '1-2014' => ['ADATA', 'ADATA', 'ADATA'],
        '1-2023' => ['SMART CARD READER', 'SMART CARD', 'SMART CARD READER'],
        '1-2026' => ['MSI', 'MSI', 'MSI'],
        '1-2032' => ['ALTO', 'ALTO', 'ALTO'],
        '1-2046' => ['RADIOSHACK', 'RADIOSHACK', 'RADIOSHACK'],
        '1-2078' => ['XP-PEN', 'XP-PEN', 'XP-PEN'],
        '1-2079' => ['BAMBU LAB', 'BAMBU LAB', 'BAMBU LAB'],
        '1-2080' => ['QNAP', 'QNAP', 'QNAP'],
        '1-2081' => ['MS SOLUCIONES', 'MS SOLUCIONES', 'MS SOLUCIONES'],
        '1-2089' => ['CAMPRO', 'CAMPRO', 'CAMPRO'],
        '1-2090' => ['EZVIZ', 'EZVIZ', 'EZVIZ'],
        '1-2092' => ['KYOCERA', 'KYOCERA', 'KYOCERA'],
        '1-2095' => ['DYNABOOK', 'DYNABOOK', 'DYNABOOK'],
        '1-2098' => ['INSTA 360', 'INSTA 360', 'INSTA 360'],
        '1-2128' => ['GRANDSTREAM', 'GRANDSTREAM', 'GRANDSTREAM'],
        '1-2136' => ['AKG', 'AKG', 'AKG'],
        '1-2137' => ['@JHUA TECHNOLOGY', '@JHUA TECHNOLOGY', '@JHUA TECHNOLOGY'],
        '1-2138' => ['TXPRO', 'TXPRO', 'TXPRO'],
        '1-2147' => ['CAMELION', 'CAMELION', 'CAMELION'],
        '1-2155' => ['GCS', 'GCS', 'GCS'],
    ];

    public function up(): void
    {
        Schema::create('siga_marca', function (Blueprint $table) {
            $table->string('codigo_marca', 15)->primary()->comment('TIPO_MARCA-MARCA del SIGA, p. ej. 1-1122');
            $table->string('tipo_marca', 1);
            $table->unsignedInteger('marca');
            $table->string('nombre_marca_siga', 100)->nullable()->comment('Nombre de la marca en el SIGA al enlazarla (solo referencia)');
            $table->unsignedInteger('id_marca')->nullable();
            $table->boolean('sin_dato')->default(false)->comment('El SIGA usa este código para "sin marca" (S/M)');
            $table->dateTime('creado_en')->useCurrent();
            $table->dateTime('actualizado_en')->nullable()->useCurrentOnUpdate();

            // Si se elimina la marca, el código queda sin marca y vuelve a pendientes.
            $table->foreign('id_marca')->references('id_marca')->on('marca')->nullOnDelete();
            $table->index('id_marca');
        });

        DB::transaction(function (): void {
            $idsPorFinal = $this->unificarMarcas();

            $now = now();
            $filas = [];
            foreach (self::MARCAS as $codigo => [$nombreSiga, $final]) {
                [$tipo, $marca] = explode('-', $codigo);
                $filas[] = [
                    'codigo_marca' => $codigo,
                    'tipo_marca' => $tipo,
                    'marca' => (int) $marca,
                    'nombre_marca_siga' => $nombreSiga,
                    'id_marca' => $final === null ? null : $idsPorFinal[self::clave($final)],
                    'sin_dato' => $final === null,
                    'creado_en' => $now,
                ];
            }
            DB::table('siga_marca')->insert($filas);

            // Como en la revisión de TI, toda marca de GAPTI corresponde a un código del
            // SIGA: las de ejemplo de la migración inicial (ACER, ASUS) se quitan si no se usan.
            DB::table('marca')
                ->whereNotIn('id_marca', DB::table('siga_marca')->whereNotNull('id_marca')->select('id_marca'))
                ->whereNotIn('id_marca', DB::table('modelo')->select('id_marca'))
                ->whereNotIn('id_marca', DB::table('activo')->whereNotNull('id_marca')->select('id_marca'))
                ->delete();
        });
    }

    public function down(): void
    {
        // Las uniones de marcas no se deshacen: restaurar el respaldo previo si hace falta.
        Schema::dropIfExists('siga_marca');
    }

    /**
     * Deja una sola marca de GAPTI por nombre aprobado y devuelve sus ids.
     *
     * @return array<string, int> nombre aprobado normalizado => id_marca
     */
    private function unificarMarcas(): array
    {
        $grupos = [];
        foreach (self::MARCAS as [, $final, $antes]) {
            if ($final === null) {
                continue;
            }
            $grupos[self::clave($final)]['final'] = $final;
            $grupos[self::clave($final)]['nombres'][] = $final;
            if ($antes !== null) {
                $grupos[self::clave($final)]['nombres'][] = $antes;
            }
        }

        $existentes = [];
        foreach (DB::table('marca')->get(['id_marca', 'nombre']) as $m) {
            $existentes[self::clave($m->nombre)] ??= (int) $m->id_marca;
        }

        $ids = [];
        foreach ($grupos as $clave => $grupo) {
            $encontradas = [];
            foreach ($grupo['nombres'] as $nombre) {
                if (isset($existentes[self::clave($nombre)])) {
                    $encontradas[self::clave($nombre)] = $existentes[self::clave($nombre)];
                }
            }

            if ($encontradas === []) {
                $ids[$clave] = DB::table('marca')->insertGetId(
                    ['nombre' => $grupo['final'], 'estado' => 'ACTIVO', 'creado_en' => now()], 'id_marca');
                continue;
            }

            // Queda la que ya tiene el nombre aprobado; si ninguna, la primera encontrada.
            $destino = $encontradas[$clave] ?? reset($encontradas);
            foreach (array_unique($encontradas) as $origen) {
                if ($origen !== $destino) {
                    $this->unirMarca($origen, $destino);
                }
            }
            DB::table('marca')->where('id_marca', $destino)->update(['nombre' => $grupo['final']]);
            $ids[$clave] = $destino;
        }

        return $ids;
    }

    /** Pasa modelos, activos y pendientes de la marca $origen a $destino y la elimina. */
    private function unirMarca(int $origen, int $destino): void
    {
        $modelosDestino = [];
        foreach (DB::table('modelo')->where('id_marca', $destino)->get(['id_modelo', 'nombre']) as $m) {
            $modelosDestino[self::clave($m->nombre)] = (int) $m->id_modelo;
        }

        foreach (DB::table('modelo')->where('id_marca', $origen)->get(['id_modelo', 'nombre']) as $m) {
            $igual = $modelosDestino[self::clave($m->nombre)] ?? null;

            if ($igual !== null) {
                // Mismo modelo en las dos marcas: sus activos pasan al de la marca que queda.
                DB::table('activo')->where('id_modelo', $m->id_modelo)
                    ->update(['id_marca' => $destino, 'id_modelo' => $igual]);
                DB::table('siga_pendientes')->where('tipo', 'MODELO')->where('id_destino_resuelto', $m->id_modelo)
                    ->update(['id_destino_resuelto' => $igual]);
                DB::table('modelo')->where('id_modelo', $m->id_modelo)->delete();
                continue;
            }

            // La FK (id_modelo, id_marca) no deja cambiar la marca de un modelo en uso:
            // se sueltan sus activos, se mueve el modelo y se vuelven a asignar.
            $activos = DB::table('activo')->where('id_modelo', $m->id_modelo)->pluck('id_activo');
            DB::table('activo')->whereIn('id_activo', $activos)->update(['id_modelo' => null]);
            DB::table('modelo')->where('id_modelo', $m->id_modelo)->update(['id_marca' => $destino]);
            DB::table('activo')->whereIn('id_activo', $activos)
                ->update(['id_marca' => $destino, 'id_modelo' => $m->id_modelo]);
        }

        DB::table('activo')->where('id_marca', $origen)->update(['id_marca' => $destino]);

        // Pendientes de modelo: su contexto es el id de la marca.
        foreach (DB::table('siga_pendientes')->where('tipo', 'MODELO')->where('contexto', (string) $origen)->get() as $p) {
            $duplicado = DB::table('siga_pendientes')->where('tipo', 'MODELO')
                ->where('valor_origen', $p->valor_origen)->where('contexto', (string) $destino)->exists();
            $duplicado
                ? DB::table('siga_pendientes')->where('id_pendiente', $p->id_pendiente)->delete()
                : DB::table('siga_pendientes')->where('id_pendiente', $p->id_pendiente)->update(['contexto' => (string) $destino]);
        }
        DB::table('siga_pendientes')->where('tipo', 'MARCA')->where('id_destino_resuelto', $origen)
            ->update(['id_destino_resuelto' => $destino]);

        DB::table('marca')->where('id_marca', $origen)->delete();
    }

    private static function clave(string $nombre): string
    {
        return preg_replace('/\s+/', ' ', Str::upper(Str::ascii(trim($nombre))));
    }
};
