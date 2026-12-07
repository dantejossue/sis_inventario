<?php

namespace App\Support\FichaTecnica;

use App\Models\Activo;
use App\Models\ActivoTecnico;
use App\Models\AuditoriaCambio;
use App\Models\OcsEquipo;
use App\Models\TecnicoComponente;
use App\Services\Ocs\InventarioOcs;
use App\Services\Ocs\OcsSincronizador;
use Illuminate\Support\Collection;

/**
 * La ficha técnica de un activo lista para mostrar: secciones de su perfil con
 * sus valores legibles, avance, resumen e historial. La usan la pestaña
 * Técnico, la impresión y el Excel, para que todos digan lo mismo.
 */
final class FichaTecnica
{
    /** Entidad con la que se registran sus cambios en auditoria_cambios. */
    public const ENTIDAD_AUDITORIA = 'FICHA_TECNICA';

    private OcsEquipo|false|null $ocs = null;

    private function __construct(
        public readonly Activo $activo,
        public readonly string $perfil,
        public readonly ?ActivoTecnico $tecnico,
        /** La categoría ya no tiene perfil: se muestra lo registrado como cómputo. */
        public readonly bool $sinPerfil,
    ) {}

    /**
     * Null si el activo no lleva ficha: su categoría no tiene perfil y no hay
     * datos registrados (una ficha con datos se muestra siempre).
     */
    public static function de(Activo $activo): ?self
    {
        $tecnico = $activo->activoTecnico;
        $perfil  = $activo->perfilTecnico();

        if (PerfilTecnico::existe($perfil)) {
            return new self($activo, $perfil, $tecnico, false);
        }

        return $tecnico?->tieneEspecificaciones() ? new self($activo, 'COMPUTO', $tecnico, true) : null;
    }

    public function nombrePerfil(): string
    {
        return PerfilTecnico::nombre($this->perfil);
    }

    /** Equipo de OCS vinculado a este activo, o null. */
    public function ocs(): ?OcsEquipo
    {
        if ($this->ocs === null) {
            $this->ocs = OcsEquipo::where('id_activo', $this->activo->id_activo)->first() ?? false;
        }

        return $this->ocs ?: null;
    }

    /** ¿El campo lo llena OCS (y no se edita a mano)? */
    public function esDeOcs(string $campo): bool
    {
        return (bool) $this->tecnico?->esDeOcs($campo);
    }

    /**
     * Componentes detectados agrupados por tipo, en el orden de InventarioOcs::TIPOS:
     * [tipo => [titulo, items => [datos]]].
     */
    public function componentes(): array
    {
        $porTipo = TecnicoComponente::where('id_activo', $this->activo->id_activo)
            ->orderBy('tipo')->orderBy('orden')->get()->groupBy('tipo');

        $grupos = [];
        foreach (InventarioOcs::TIPOS as $tipo => $titulo) {
            if ($porTipo->has($tipo)) {
                $grupos[$tipo] = ['titulo' => $titulo, 'items' => $porTipo[$tipo]->pluck('datos')->all()];
            }
        }

        return $grupos;
    }

    public function valor(string $campo): mixed
    {
        return $this->tecnico?->valor($campo);
    }

    public function texto(string $campo): ?string
    {
        $definicion = PerfilTecnico::definicion($campo);

        return $definicion ? PerfilTecnico::mostrar($definicion, $this->valor($campo)) : null;
    }

    /**
     * Secciones del perfil con sus campos y avance:
     * [clave, titulo, icono, ayuda, campos => [clave, label, tipo, def, valor, texto, ocs], llenos, total, ocs, editables].
     */
    public function secciones(): array
    {
        $secciones = [];
        foreach (PerfilTecnico::secciones($this->perfil) as $clave) {
            $def    = PerfilTecnico::seccion($clave);
            $campos = [];
            foreach (PerfilTecnico::campos($this->perfil, $clave) as $campo => $c) {
                $valor    = $this->valor($campo);
                $campos[] = [
                    'clave' => $campo,
                    'label' => $c['label'],
                    'tipo'  => $c['tipo'],
                    'def'   => $c,
                    'valor' => $valor,
                    'texto' => PerfilTecnico::mostrar($c, $valor),
                    'ocs'   => $this->esDeOcs($campo),
                ];
            }
            $deOcs = count(array_filter($campos, fn ($c) => $c['ocs']));

            $secciones[$clave] = [
                'clave'  => $clave,
                'titulo' => $def['titulo'],
                'icono'  => $def['icono'],
                'ayuda'  => $def['ayuda'],
                'campos' => $campos,
                'llenos' => count(array_filter($campos, fn ($c) => $c['texto'] !== null)),
                'total'  => count($campos),
                // Campos que llena OCS y cuántos quedan para registrar a mano.
                'ocs'    => $deOcs,
                'editables' => count($campos) - $deOcs,
            ];
        }

        return $secciones;
    }

    /** Datos clave del perfil para el resumen: [label, texto]. */
    public function resumen(): array
    {
        return array_map(function ($campo) {
            if ($campo === 'almacenamiento') {
                $texto = trim(($this->texto('almacenamiento') ?? '') . ' ' . ($this->texto('tipo_almacenamiento') ?? '')) ?: null;
            } else {
                $texto = $this->texto($campo);
            }

            return ['label' => PerfilTecnico::etiqueta($campo), 'texto' => $texto];
        }, PerfilTecnico::PERFILES[$this->perfil]['resumen']);
    }

    /** Campos llenos y total del perfil. */
    public function avance(): array
    {
        $secciones = $this->secciones();

        return [
            'llenos' => array_sum(array_column($secciones, 'llenos')),
            'total'  => array_sum(array_column($secciones, 'total')),
        ];
    }

    /** [clave => texto] de todos los campos del perfil (Excel). */
    public function textos(): array
    {
        $textos = [];
        foreach (PerfilTecnico::camposDelPerfil($this->perfil) as $campo => $c) {
            $textos[$campo] = PerfilTecnico::mostrar($c, $this->valor($campo));
        }

        return $textos;
    }

    /**
     * Cambios registrados en la ficha, del más reciente al más antiguo:
     * [fecha, usuario, seccion, cambios => [label, antes, despues]].
     */
    public function historial(): Collection
    {
        return AuditoriaCambio::with('usuario.colaborador')
            ->where('entidad_tipo', self::ENTIDAD_AUDITORIA)
            ->where('entidad_id', $this->activo->id_activo)
            ->orderByDesc('id_auditoria')
            ->get()
            ->map(function (AuditoriaCambio $a) {
                $antes   = (array) $a->valores_anteriores;
                $despues = (array) $a->valores_nuevos;
                $cambios = [];
                foreach (array_unique(array_merge(array_keys($antes), array_keys($despues))) as $campo) {
                    $def       = PerfilTecnico::definicion($campo) ?? ['tipo' => 'texto'];
                    $cambios[] = [
                        'label'   => PerfilTecnico::etiqueta($campo),
                        'antes'   => PerfilTecnico::mostrar($def, $antes[$campo] ?? null),
                        'despues' => PerfilTecnico::mostrar($def, $despues[$campo] ?? null),
                    ];
                }

                return [
                    'fecha'   => $a->creado_en,
                    'usuario' => $a->usuario?->colaborador?->nombre_completo
                        ?: ($a->usuario?->nombre_usuario ?? ($a->motivo === OcsSincronizador::MOTIVO_AUDITORIA ? 'Sincronización automática' : 'Sistema')),
                    'ocs'     => $a->motivo === OcsSincronizador::MOTIVO_AUDITORIA,
                    'seccion' => $a->motivo,
                    'cambios' => $cambios,
                ];
            });
    }
}
