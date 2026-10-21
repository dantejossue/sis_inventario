<?php

namespace App\Services\Siga;

use App\Models\CategoriaActivo;
use App\Models\Colaborador;
use App\Models\Marca;
use App\Models\Modelo;
use App\Models\Sede_Dependencia;
use App\Models\Ubicacion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Resuelve cada dimensión de una fila de SIGA (categoría según SigaReglas,
 * marca_nombre, modelo, empleado_final, sede/pliego/ubicac_fisica, centro de costo)
 * contra las tablas de correspondencia (categoria_activo, marca, modelo,
 * colaboradores, sedes, ubicaciones, dependencias). Nunca lanza una excepción
 * por un valor no encontrado: cuando no hay match devuelve null y registra el
 * caso en siga_pendientes para revisión manual, sin bloquear el resto del sync.
 *
 * Orden de búsqueda por dimensión: 1) coincidencia directa por nombre/código en
 * el catálogo; 2) alias resuelto a mano desde la pantalla de pendientes
 * (siga_pendientes RESUELTO -> id_destino_resuelto).
 */
class SigaCorrespondenceResolver
{
    /** Nombre del modelo genérico que conserva la marca cuando SIGA no trae un modelo utilizable. */
    public const MODELO_GENERICO = 'SIN MODELO';

    /** Valores que SIGA usa en marca/modelo para decir "sin dato" (ya normalizados). */
    private const VALORES_SIN_DATO = ['S/M', 'SIN MARCA', 'S/MARCA', 'SIN MODELO', 'S/MODELO', 'NO PRECISA', 'N/A', 'NA', '-', '--'];

    /** Caches en memoria para no golpear la BD por cada fila del query. */
    private array $categoriaByNombre = [];
    private array $marcaByNombre = [];
    private array $modeloByMarcaYNombre = [];
    /** id_marca => id_modelo del modelo genérico (se crea al primer uso). */
    private array $modeloGenericoByMarca = [];
    private array $colaboradorByDocumento = [];
    private array $sedeByCodigoSiga = [];
    private array $ubicacionByClave = [];
    private array $dependenciaByNombre = [];

    /** Alias manuales: "TIPO|valor_origen|contexto" => id_destino_resuelto. */
    private array $aliasResueltos = [];

    public function __construct()
    {
        $this->precargarCaches();
    }

    private function precargarCaches(): void
    {
        foreach (CategoriaActivo::query()->select('id_categoria', 'nombre')->get() as $c) {
            $this->categoriaByNombre[$this->normalizar($c->nombre)] = $c->id_categoria;
        }

        foreach (Marca::query()->select('id_marca', 'nombre')->get() as $m) {
            $this->marcaByNombre[$this->normalizar($m->nombre)] = $m->id_marca;
        }

        foreach (Modelo::query()->select('id_modelo', 'id_marca', 'nombre')->get() as $m) {
            $this->modeloByMarcaYNombre[$m->id_marca . '|' . $this->normalizar($m->nombre)] = $m->id_modelo;

            if ($this->normalizar($m->nombre) === self::MODELO_GENERICO) {
                $this->modeloGenericoByMarca[$m->id_marca] = $m->id_modelo;
            }
        }

        foreach (Colaborador::query()->select('id_colaborador', 'nro_documento')->get() as $c) {
            $this->colaboradorByDocumento[self::claveDocumento($c->nro_documento)] = $c->id_colaborador;
        }

        foreach (DB::table('sedes')->select('id_sede', 'codigo_siga_sede')->whereNotNull('codigo_siga_sede')->get() as $s) {
            $this->sedeByCodigoSiga[$s->codigo_siga_sede] = $s->id_sede;
        }

        // El texto completo de SIG_UBICAC_FISICA.UBICAC_FISICA vive en ubicaciones.nombre.
        foreach (Ubicacion::query()->select('id_ubicacion', 'id_sede', 'nombre')->get() as $u) {
            $this->ubicacionByClave[$u->id_sede . '|' . $this->normalizar($u->nombre)] = $u->id_ubicacion;
        }

        foreach (DB::table('dependencias')->select('id_dependencia', 'nombre_dependencia')->get() as $d) {
            $this->dependenciaByNombre[$this->normalizar($d->nombre_dependencia)] = $d->id_dependencia;
        }

        $resueltos = DB::table('siga_pendientes')
            ->where('estado', 'RESUELTO')
            ->whereNotNull('id_destino_resuelto')
            ->get(['tipo', 'valor_origen', 'contexto', 'id_destino_resuelto']);

        foreach ($resueltos as $p) {
            $this->aliasResueltos[$this->claveAlias($p->tipo, $p->valor_origen, $p->contexto)] = (int) $p->id_destino_resuelto;
        }
    }

    public static function normalizar(?string $texto): string
    {
        if ($texto === null) {
            return '';
        }

        // Mismo criterio usado al construir las tablas de correspondencia:
        // mayúsculas, sin tildes, espacios colapsados, sin espacios al borde.
        // Sin tildes porque los catálogos de GAPTI se cargaron sin ellas
        // ("Telefonia") y la consulta de SIGA las trae ("Telefonía").
        return trim(preg_replace('/\s+/u', ' ', mb_strtoupper(Str::ascii($texto))));
    }

    /**
     * Clave de búsqueda de un documento de identidad: sin ceros a la izquierda.
     * SIGA guarda el DNI con sus 8 dígitos ("00515158"), pero una carga que lo
     * trató como número lo deja en "515158"; ambos deben encontrar al mismo
     * colaborador.
     */
    public static function claveDocumento(?string $documento): string
    {
        $documento = trim((string) $documento);

        return ctype_digit($documento) ? (ltrim($documento, '0') ?: '0') : $documento;
    }

    private function esSinDato(?string $valor): bool
    {
        return blank($valor) || in_array(self::normalizar($valor), self::VALORES_SIN_DATO, true);
    }

    public function esModeloGenerico(?int $idModelo): bool
    {
        return $idModelo !== null && in_array($idModelo, $this->modeloGenericoByMarca, true);
    }

    private function claveAlias(string $tipo, string $valorOrigen, ?string $contexto): string
    {
        return $tipo . '|' . self::normalizar($valorOrigen) . '|' . ($contexto ?? '');
    }

    private function alias(string $tipo, string $valorOrigen, ?string $contexto = null): ?int
    {
        return $this->aliasResueltos[$this->claveAlias($tipo, $valorOrigen, $contexto)] ?? null;
    }

    /** Las 3 variantes de "Oficina/Unidad de Tecnologías de la Información" se tratan como una sola dependencia. */
    private function normalizarDependencia(?string $texto): string
    {
        $t = self::normalizar($texto);
        // Literales ya normalizados (sin tildes), igual que las claves de dependenciaByNombre.
        if (in_array($t, ['OTI', 'OFICINA DE TECNOLOGIA DE LA INFORMACION', 'UNIDAD DE TECNOLOGIAS DE LA INFORMACION'], true)) {
            return 'OFICINA DE TECNOLOGIAS DE LA INFORMACION (OTI)';
        }

        return $t;
    }

    public function resolverCategoria(?string $categoriaTi, string $codigoSigaActivo): ?int
    {
        if (blank($categoriaTi) || $categoriaTi === 'Sin clasificar') {
            return null;
        }

        $id = $this->categoriaByNombre[self::normalizar($categoriaTi)]
            ?? $this->alias('CATEGORIA', $categoriaTi);
        if ($id === null) {
            $this->registrarPendiente('CATEGORIA', $categoriaTi, null, $codigoSigaActivo);
        }

        return $id;
    }

    public function resolverMarca(?string $marcaSiga, string $codigoSigaActivo): ?int
    {
        if ($this->esSinDato($marcaSiga)) {
            return null;
        }

        $id = $this->marcaByNombre[self::normalizar($marcaSiga)]
            ?? $this->alias('MARCA', $marcaSiga);
        if ($id === null) {
            $this->registrarPendiente('MARCA', $marcaSiga, null, $codigoSigaActivo);
        }

        return $id;
    }

    /**
     * Con marca resuelta pero sin modelo utilizable (vacío, "S/M" o aún sin
     * correspondencia) el activo apunta al modelo genérico de su marca para
     * no perder la marca, que en GAPTI solo se guarda a través del modelo.
     * Un modelo no encontrado igual queda como pendiente.
     */
    public function resolverModelo(?int $idMarca, ?string $modeloSiga, string $codigoSigaActivo): ?int
    {
        if ($idMarca === null) {
            return null;
        }

        if ($this->esSinDato($modeloSiga)) {
            return $this->modeloGenerico($idMarca);
        }

        $id = $this->modeloByMarcaYNombre[$idMarca . '|' . self::normalizar($modeloSiga)]
            ?? $this->alias('MODELO', $modeloSiga, (string) $idMarca);
        if ($id === null) {
            $this->registrarPendiente('MODELO', $modeloSiga, (string) $idMarca, $codigoSigaActivo);

            return $this->modeloGenerico($idMarca);
        }

        return $id;
    }

    private function modeloGenerico(int $idMarca): int
    {
        // Sin categoría: la del activo es la que manda (Activo::categoriaEfectiva).
        return $this->modeloGenericoByMarca[$idMarca] ??= Modelo::firstOrCreate(
            ['id_marca' => $idMarca, 'nombre' => self::MODELO_GENERICO],
            ['descripcion' => 'Modelo no informado en SIGA', 'estado' => 'ACTIVO'],
        )->id_modelo;
    }

    public function resolverColaborador(?string $empleadoFinal, string $codigoSigaActivo): ?int
    {
        if (blank($empleadoFinal)) {
            return null;
        }

        $id = $this->colaboradorByDocumento[self::claveDocumento($empleadoFinal)]
            ?? $this->alias('COLABORADOR', trim($empleadoFinal));
        if ($id === null) {
            $this->registrarPendiente('COLABORADOR', trim($empleadoFinal), null, $codigoSigaActivo);
        }

        return $id;
    }

    public function resolverSede(mixed $sede, mixed $pliego): ?int
    {
        if (blank($sede) || blank($pliego)) {
            return null;
        }

        return $this->sedeByCodigoSiga[(int) $sede . '-' . (int) $pliego] ?? null;
    }

    /**
     * La ubicación se matchea por (id_sede resuelto + texto completo de
     * ubicacion_siga contra ubicaciones.nombre), que es la clave usada al
     * construir ubicaciones_insert_full.sql — TIPO_UBICAC/COD_UBICAC por sí
     * solos no son únicos entre sedes ni siempre entre tipos.
     */
    public function resolverUbicacion(?int $idSede, ?string $ubicacionSiga, string $codigoSigaActivo): ?int
    {
        if ($idSede === null || blank($ubicacionSiga)) {
            return null;
        }

        $id = $this->ubicacionByClave[$idSede . '|' . self::normalizar($ubicacionSiga)]
            ?? $this->alias('UBICACION', $ubicacionSiga, (string) $idSede);
        if ($id === null) {
            $this->registrarPendiente('UBICACION', $ubicacionSiga, (string) $idSede, $codigoSigaActivo);
        }

        return $id;
    }

    /**
     * No se usa en el sync de `activo` (ese no toca colaboradores). Queda
     * disponible para cuando se resuelva un pendiente tipo COLABORADOR a
     * mano y haya que darle de alta su id_sede_dependencia correspondiente.
     */
    public function resolverIdSedeDependencia(?int $idSede, ?string $centroCostoDesc, string $codigoSigaActivo): ?int
    {
        if ($idSede === null || blank($centroCostoDesc)) {
            return null;
        }

        $idDependencia = $this->dependenciaByNombre[$this->normalizarDependencia($centroCostoDesc)]
            ?? $this->alias('DEPENDENCIA', $centroCostoDesc);
        if ($idDependencia === null) {
            $this->registrarPendiente('DEPENDENCIA', $centroCostoDesc, null, $codigoSigaActivo);

            return null;
        }

        return Sede_Dependencia::query()
            ->where('id_sede', $idSede)
            ->where('id_dependencia', $idDependencia)
            ->value('id_sede_dependencia');
    }

    private function registrarPendiente(string $tipo, string $valorOrigen, ?string $contexto, string $codigoSigaActivo): void
    {
        // updateOrInsert no sirve aquí: en el caso INSERT, DB::raw('veces_visto + 1')
        // referenciaría una columna que todavía no existe en esa fila. Se hace
        // el incremento aparte y solo se inserta si no había fila previa.
        $query = DB::table('siga_pendientes')
            ->where('tipo', $tipo)
            ->where('valor_origen', $valorOrigen);
        $contexto === null ? $query->whereNull('contexto') : $query->where('contexto', $contexto);

        $actualizadas = $query->update([
            'codigo_siga_activo' => $codigoSigaActivo,
            'veces_visto' => DB::raw('veces_visto + 1'),
            'ultima_vez_en' => now(),
        ]);

        if ($actualizadas === 0) {
            DB::table('siga_pendientes')->insert([
                'tipo' => $tipo,
                'valor_origen' => $valorOrigen,
                'contexto' => $contexto,
                'codigo_siga_activo' => $codigoSigaActivo,
                'veces_visto' => 1,
                'estado' => 'PENDIENTE',
                'primera_vez_en' => now(),
                'ultima_vez_en' => now(),
            ]);
        }
    }
}
