<?php

namespace App\Services\Ocs;

use App\Models\Activo;
use App\Models\ActivoTecnico;
use App\Models\AuditoriaCambio;
use App\Models\OcsEquipo;
use App\Models\TecnicoComponente;
use App\Support\FichaTecnica\FichaTecnica;
use App\Support\FichaTecnica\PerfilTecnico;
use App\Support\NumeroSerie;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Sincronización OCS Inventory → GAPTI.
 *
 * Reglas (acordadas 2026-12-07):
 * - El vínculo se hace por el código patrimonial que el técnico escribe en
 *   OCS (accountinfo, campo CodPatrimonial). Si la serie de la BIOS no
 *   coincide con la del activo, NO se vincula: queda en "Serie distinta" para
 *   que alguien revise (etiqueta cruzada, placa cambiada…).
 * - Sin código, o con un código que no existe, el equipo queda "Sin vincular"
 *   con una sugerencia por serie, si la hay.
 * - Lo decidido a mano (vincular, desvincular, ignorar) no lo cambia la
 *   sincronización hasta que alguien pida volver a las reglas automáticas.
 * - OCS solo escribe la ficha técnica y sus componentes. Nunca toca
 *   ubicación, responsable ni situación del activo.
 * - Los campos que llena OCS quedan en activo_tecnico.campos_ocs y no se
 *   editan a mano mientras el equipo siga vinculado.
 */
class OcsSincronizador
{
    private const LOCK = 'ocs:sync';

    /** Margen al pedir "lo cambiado desde": cubre relojes desfasados entre servidores. */
    private const MARGEN_SEGUNDOS = 3600;

    public const MOTIVO_AUDITORIA = 'OCS Inventory';

    private array $totales = [];

    public function __construct(
        private readonly FuenteOcs $fuente,
        private readonly string $campoCodigo = 'fields_3',
    ) {}

    public static function desdeConfig(): self
    {
        $c = config('services.ocs');

        $fuente = ($c['fuente'] ?? 'api') === 'bd'
            ? new OcsBaseDatos('ocs')
            : new OcsApi((string) ($c['url'] ?? ''), $c['usuario'] ?? null, $c['clave'] ?? null, (int) ($c['timeout'] ?? 15));

        return new self($fuente, $c['campo_codigo_patrimonial'] ?? 'fields_3');
    }

    public function fuente(): FuenteOcs
    {
        return $this->fuente;
    }

    /** Última corrida (cualquiera sea su estado). */
    public static function ultima(): ?object
    {
        return DB::table('ocs_sincronizaciones')->orderByDesc('id_sincronizacion')->first();
    }

    /**
     * Corrida completa o incremental. Devuelve el registro de ocs_sincronizaciones.
     *
     * @throws RuntimeException si ya hay otra corrida en curso o la fuente falla.
     */
    public function ejecutar(?int $idUsuario = null, bool $completa = false): object
    {
        $lock = Cache::lock(self::LOCK, 1800);
        if (! $lock->get()) {
            throw new RuntimeException('Ya hay otra sincronización con OCS en curso.');
        }

        $inicio = now();
        $id     = DB::table('ocs_sincronizaciones')->insertGetId([
            'fecha_sincronizacion' => $inicio,
            'desde'                => $inicio,
            'estado'               => 'INICIADO',
            'ejecutado_por'        => $idUsuario,
        ]);

        try {
            $anterior = $completa ? null : DB::table('ocs_sincronizaciones')
                ->where('id_sincronizacion', '<', $id)
                ->whereIn('estado', ['COMPLETADO', 'COMPLETADO_CON_OBSERVACIONES'])
                ->orderByDesc('id_sincronizacion')
                ->value('desde');

            $desdeUnix = $anterior ? strtotime($anterior) - self::MARGEN_SEGUNDOS : null;
            $ids       = $this->fuente->idsDesde($desdeUnix);

            $this->totales = ['detectados' => count($ids), 'vinculados' => 0, 'actualizados' => 0,
                'serie_distinta' => 0, 'sin_vincular' => 0, 'errores' => 0];
            $errores = [];

            foreach ($ids as $ocsId) {
                try {
                    $this->sincronizarEquipo($ocsId);
                } catch (Throwable $e) {
                    $this->totales['errores']++;
                    $errores[] = "Equipo OCS {$ocsId}: " . $e->getMessage();
                    report($e);
                }
            }

            $estado = $errores ? 'COMPLETADO_CON_OBSERVACIONES' : 'COMPLETADO';
            $this->cerrar($id, $estado, implode("\n", array_slice($errores, 0, 20)) ?: null);
        } catch (Throwable $e) {
            $this->cerrar($id, 'ERROR', $e->getMessage());
            throw $e instanceof RuntimeException ? $e : new RuntimeException($e->getMessage(), previous: $e);
        } finally {
            $lock->release();
        }

        return DB::table('ocs_sincronizaciones')->where('id_sincronizacion', $id)->first();
    }

    private function cerrar(int $id, string $estado, ?string $observaciones): void
    {
        $t = $this->totales + ['detectados' => 0, 'vinculados' => 0, 'actualizados' => 0, 'serie_distinta' => 0, 'sin_vincular' => 0, 'errores' => 0];

        DB::table('ocs_sincronizaciones')->where('id_sincronizacion', $id)->update([
            'estado'                => $estado,
            'total_detectados'      => $t['detectados'],
            'total_vinculados'      => $t['vinculados'],
            'total_actualizados'    => $t['actualizados'],
            'total_con_diferencias' => $t['serie_distinta'],
            'total_sin_vincular'    => $t['sin_vincular'],
            'total_errores'         => $t['errores'],
            'observaciones'         => $observaciones,
        ]);
    }

    /**
     * Trae un equipo de OCS, decide su vínculo y, si está vinculado, actualiza
     * la ficha del activo. Null si el equipo ya no existe en OCS.
     */
    public function sincronizarEquipo(int $ocsId): ?OcsEquipo
    {
        $datos = $this->fuente->equipo($ocsId);
        if ($datos === null) {
            OcsEquipo::where('ocs_id', $ocsId)->update(['motivo' => 'Ya no existe en OCS.']);

            return null;
        }

        $inventario = InventarioOcs::desde($datos, $this->campoCodigo);

        return DB::transaction(function () use ($inventario, $ocsId) {
            $equipo = OcsEquipo::firstOrNew(['ocs_id' => $ocsId]);
            $equipo->fill($inventario->equipo());
            $equipo->sincronizado_en = now();

            $this->decidirVinculo($equipo);
            $equipo->save();

            $clave = ['VINCULADO' => 'vinculados', 'SERIE_DISTINTA' => 'serie_distinta', 'SIN_VINCULAR' => 'sin_vincular'][$equipo->estado] ?? 'ignorados';
            $this->totales[$clave] = ($this->totales[$clave] ?? 0) + 1;

            if ($equipo->estado === 'VINCULADO' && $equipo->id_activo) {
                if ($this->aplicarFicha($equipo, $inventario)) {
                    $this->totales['actualizados'] = ($this->totales['actualizados'] ?? 0) + 1;
                }
            }

            return $equipo;
        });
    }

    /** Decide estado, activo y sugerencia. Respeta vínculos manuales e ignorados. */
    private function decidirVinculo(OcsEquipo $equipo): void
    {
        // Una decisión a mano (vincular, desvincular, ignorar) manda sobre las reglas.
        if ($equipo->manual) {
            return;
        }

        $anterior = $equipo->getOriginal('id_activo');
        $codigo   = self::codigo($equipo->codigo_patrimonial);
        $activo   = $codigo ? Activo::where('codigo_patrimonial', $codigo)->first(['id_activo', 'codigo_patrimonial', 'numero_serie']) : null;

        $equipo->id_activo          = null;
        $equipo->id_activo_sugerido = null;
        $equipo->vinculado_por      = null;

        if ($activo) {
            $otro = OcsEquipo::where('id_activo', $activo->id_activo)->where('ocs_id', '!=', $equipo->ocs_id)->first();

            if ($otro) {
                $equipo->estado             = 'SIN_VINCULAR';
                $equipo->id_activo_sugerido = $activo->id_activo;
                $equipo->motivo             = "El código {$codigo} ya está vinculado al equipo «{$otro->nombre}» (OCS {$otro->ocs_id}).";
            } elseif (! self::mismaSerie($equipo->serie, $activo->numero_serie)) {
                $equipo->estado             = 'SERIE_DISTINTA';
                $equipo->id_activo_sugerido = $activo->id_activo;
                $equipo->motivo             = 'La serie de la BIOS (' . $equipo->serie . ') no coincide con la del activo (' . ($activo->numero_serie ?: 'sin serie') . ').';
            } else {
                $equipo->estado        = 'VINCULADO';
                $equipo->id_activo     = $activo->id_activo;
                $equipo->vinculado_por = 'CODIGO_PATRIMONIAL';
                $equipo->motivo        = null;
            }
        } else {
            $porSerie = $this->activoPorSerie($equipo->serie);
            $equipo->estado             = 'SIN_VINCULAR';
            $equipo->id_activo_sugerido = $porSerie?->id_activo;
            $equipo->motivo             = match (true) {
                $codigo === null && $porSerie !== null => 'Sin código patrimonial en OCS; la serie coincide con un activo.',
                $codigo === null                       => 'Sin código patrimonial en OCS.',
                $porSerie !== null                     => "El código {$codigo} no existe en GAPTI; la serie coincide con otro activo.",
                default                                => "El código {$codigo} no existe en GAPTI.",
            };
        }

        if ($anterior && $anterior !== $equipo->id_activo) {
            self::soltarFicha($anterior);
        }
    }

    /** Código patrimonial de OCS normalizado (sin espacios); null si está vacío. */
    public static function codigo(?string $codigo): ?string
    {
        $codigo = preg_replace('/\s+/', '', (string) $codigo);

        return $codigo === '' ? null : $codigo;
    }

    /**
     * ¿Es la misma serie? Si alguna de las dos no sirve para comparar
     * (vacía, S/N…), no hay evidencia en contra y se acepta el código.
     */
    public static function mismaSerie(?string $serieOcs, ?string $serieActivo): bool
    {
        if (! NumeroSerie::esValida($serieOcs) || ! NumeroSerie::esValida($serieActivo)) {
            return true;
        }

        return self::claveSerie($serieOcs) === self::claveSerie($serieActivo);
    }

    /** Para comparar series se ignora todo lo que no sea letra o número ("ABC123." = "ABC-123"). */
    private static function claveSerie(?string $serie): string
    {
        return (string) preg_replace('/[^A-Z0-9]/', '', mb_strtoupper((string) $serie));
    }

    private function activoPorSerie(?string $serie): ?Activo
    {
        if (! NumeroSerie::esValida($serie)) {
            return null;
        }

        $clave = self::claveSerie($serie);
        $candidatos = NumeroSerie::otrosActivosConLaMisma($serie);
        if ($candidatos->isEmpty()) {
            // Segunda vuelta tolerante a puntos u otros signos al final.
            $candidatos = Activo::whereRaw("REPLACE(REPLACE(REPLACE(UPPER(numero_serie), ' ', ''), '-', ''), '.', '') = ?", [$clave])
                ->get(['id_activo']);
        }

        $libres = $candidatos->filter(fn ($a) => ! OcsEquipo::where('id_activo', $a->id_activo)->exists());

        return $libres->count() === 1 ? $libres->first() : null;
    }

    // ── Ficha técnica ────────────────────────────────────────────────

    /** Escribe en la ficha lo que detectó OCS. True si algo cambió. */
    private function aplicarFicha(OcsEquipo $equipo, InventarioOcs $inventario): bool
    {
        $activo  = Activo::with(['categoria', 'activoTecnico'])->findOrFail($equipo->id_activo);
        $perfil  = $activo->perfilTecnico() ?? 'COMPUTO';
        $tecnico = $activo->activoTecnico ?? new ActivoTecnico([
            'id_activo'        => $activo->id_activo,
            'estado_operativo' => ActivoTecnico::estadoOperativoPara($activo->situacion_actual),
        ]);

        $permitidos = PerfilTecnico::camposDelPerfil($perfil);
        $detectado  = [];
        foreach ($inventario->ficha() as $campo => $valor) {
            $def = $permitidos[$campo] ?? null;
            if (! $def || ($def['tipo'] === 'opcion' && ! array_key_exists($valor, $def['opciones']))) {
                continue;
            }
            $detectado[$campo] = isset($def['max']) ? mb_substr((string) $valor, 0, $def['max']) : $valor;
        }

        $antes = $despues = [];
        // Lo que OCS llenaba antes y ya no informa se vacía (p. ej. un disco retirado).
        $previos = (array) $tecnico->campos_ocs;
        foreach (array_unique([...array_keys($detectado), ...$previos]) as $campo) {
            $nuevo  = $detectado[$campo] ?? null;
            $actual = $tecnico->valor($campo);
            if (PerfilTecnico::distinto($actual, $nuevo)) {
                $antes[$campo]   = $actual;
                $despues[$campo] = $nuevo;
                $tecnico->asignar($campo, $nuevo);
            }
        }

        $camposOcs = array_keys($detectado);
        sort($camposOcs);
        $tecnico->campos_ocs = $camposOcs ?: null;

        $tecnico->forceFill($inventario->detectado() + [
            'ocs_id'                    => $equipo->ocs_id,
            'ocs_ultimo_contacto'       => $equipo->ultimo_contacto,
            'ocs_ultima_sincronizacion' => now(),
            'estado_sincronizacion_ocs' => 'VINCULADO',
        ]);
        $tecnico->save();

        $componentesCambiaron = $this->guardarComponentes($activo->id_activo, $inventario->componentes());

        if ($despues) {
            AuditoriaCambio::registrar(FichaTecnica::ENTIDAD_AUDITORIA, $activo->id_activo, 'ACTUALIZAR', $antes, $despues, self::MOTIVO_AUDITORIA);
        }

        return (bool) $despues || $componentesCambiaron;
    }

    /** Reemplaza los componentes OCS del activo. True si cambiaron. */
    private function guardarComponentes(int $idActivo, array $componentes): bool
    {
        $actuales = TecnicoComponente::where('id_activo', $idActivo)->where('origen', 'OCS')
            ->orderBy('id_componente')->get(['tipo', 'datos'])
            ->map(fn ($c) => ['tipo' => $c->tipo, 'datos' => $c->datos])->all();

        // MySQL reordena las claves del JSON: se compara sin importar el orden.
        $huella = fn (array $lista) => json_encode(array_map(function ($c) {
            ksort($c['datos']);

            return [$c['tipo'], $c['datos']];
        }, $lista));
        if ($huella($actuales) === $huella($componentes)) {
            return false;
        }

        TecnicoComponente::where('id_activo', $idActivo)->where('origen', 'OCS')->delete();
        $orden = [];
        foreach ($componentes as $c) {
            $orden[$c['tipo']] = ($orden[$c['tipo']] ?? 0) + 1;
            TecnicoComponente::create([
                'id_activo' => $idActivo,
                'tipo'      => $c['tipo'],
                'orden'     => $orden[$c['tipo']],
                'datos'     => $c['datos'],
                'origen'    => 'OCS',
            ]);
        }

        return true;
    }

    /**
     * El activo deja de estar vinculado: sus datos quedan como registro
     * manual (editables) y se quitan los componentes y metadatos de OCS.
     */
    public static function soltarFicha(int $idActivo): void
    {
        $tecnico = ActivoTecnico::where('id_activo', $idActivo)->first();
        if ($tecnico) {
            $tecnico->forceFill([
                'campos_ocs'                => null,
                'ocs_id'                    => null,
                'estado_sincronizacion_ocs' => 'SIN_VINCULAR',
            ])->save();
        }

        TecnicoComponente::where('id_activo', $idActivo)->where('origen', 'OCS')->delete();
    }

    // ── Acciones de la bandeja ───────────────────────────────────────

    /** Vínculo manual con un activo (desde la bandeja o confirmando una sugerencia). */
    public function vincularManual(OcsEquipo $equipo, Activo $activo): OcsEquipo
    {
        $otro = OcsEquipo::where('id_activo', $activo->id_activo)->where('id_ocs_equipo', '!=', $equipo->id_ocs_equipo)->first();
        if ($otro) {
            throw new RuntimeException("Ese activo ya está vinculado al equipo «{$otro->nombre}» (OCS {$otro->ocs_id}).");
        }

        if ($equipo->id_activo && $equipo->id_activo !== $activo->id_activo) {
            self::soltarFicha($equipo->id_activo);
        }

        $equipo->forceFill([
            'id_activo' => $activo->id_activo, 'id_activo_sugerido' => null,
            'estado' => 'VINCULADO', 'vinculado_por' => 'MANUAL', 'manual' => true, 'motivo' => null,
        ])->save();

        return $this->sincronizarEquipo($equipo->ocs_id) ?? $equipo;
    }

    public function desvincular(OcsEquipo $equipo): void
    {
        if ($equipo->id_activo) {
            self::soltarFicha($equipo->id_activo);
        }

        $equipo->forceFill([
            'id_activo' => null, 'estado' => 'SIN_VINCULAR', 'vinculado_por' => null, 'manual' => true,
            'motivo' => 'Desvinculado a mano: la sincronización no lo vuelve a vincular.',
        ])->save();
    }

    public function ignorar(OcsEquipo $equipo): void
    {
        $this->desvincular($equipo);
        $equipo->forceFill(['estado' => 'IGNORADO', 'id_activo_sugerido' => null, 'motivo' => 'Ignorado a mano.'])->save();
    }

    /** Devuelve el equipo a las reglas automáticas (deshace vincular/desvincular/ignorar a mano). */
    public function reevaluar(OcsEquipo $equipo): ?OcsEquipo
    {
        $equipo->forceFill(['manual' => false])->save();

        return $this->sincronizarEquipo($equipo->ocs_id);
    }
}
