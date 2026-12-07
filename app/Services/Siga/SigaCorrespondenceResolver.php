<?php

namespace App\Services\Siga;

use App\Models\CategoriaActivo;
use App\Models\Colaborador;
use App\Models\Marca;
use App\Models\Modelo;
use App\Models\SigaFamiliaCategoria;
use App\Models\SigaMarca;
use App\Models\SigaModelo;
use App\Models\Sede_Dependencia;
use App\Models\Ubicacion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Resuelve cada dimensión de una fila de SIGA (categoría por el código de familia,
 * marca_nombre, modelo, empleado_final, sede/pliego/ubicac_fisica, centro de costo)
 * contra las tablas de correspondencia (siga_familia_categoria, marca, modelo,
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
    /** Valores que SIGA usa en marca/modelo para decir "sin dato" (ya normalizados). */
    private const VALORES_SIN_DATO = ['S/M', 'SIN MARCA', 'S/MARCA', 'SIN MODELO', 'S/MODELO', 'NO PRECISA', 'N/A', 'NA', '-', '--'];

    /** Caches en memoria para no golpear la BD por cada fila del query. */
    /** "GRUPO-FAMILIA" => id_categoria (null: familia conocida pero sin categoría). */
    private array $categoriaByFamilia = [];
    private array $marcaByNombre = [];
    /** "TIPO_MARCA-MARCA" => id_marca (null: código conocido pero sin marca). */
    private array $marcaByCodigo = [];
    /** Nombre con que se enlazó cada código (familia / marca), para avisar si el SIGA lo cambia. */
    private array $nombreFamiliaSiga = [];
    private array $nombreMarcaSiga = [];
    /** Códigos que el SIGA usa para "sin marca" (S/M, SIN MARCA). */
    private array $codigosSinMarca = [];
    private array $modeloByMarcaYNombre = [];
    /** "id_marca|texto del SIGA normalizado" => id_modelo (equivalencias de siga_modelo). */
    private array $modeloBySigaTexto = [];
    /** id_modelo => id_marca: un modelo solo vale para un activo de su marca. */
    private array $marcaByModelo = [];
    private array $colaboradorByDocumento = [];
    private array $sedeByCodigoSiga = [];
    /** ubicaciones.codigo_siga ("TIPO-COD") => [id_ubicacion, ...]: un ambiente puede estar en varias sedes. */
    private array $ubicacionesByCodigo = [];
    private array $dependenciaByNombre = [];

    /** Alias manuales: "TIPO|valor_origen|contexto" => id_destino_resuelto. */
    private array $aliasResueltos = [];

    /** Alias manuales de ubicación por código SIGA (contexto "TIPO-COD") => id_ubicacion. */
    private array $aliasUbicacionByCodigo = [];

    /**
     * Filas desactivadas en Catálogos: 'CATEGORIA' / 'MARCA' / 'MODELO' => [id => true].
     * Igual que en el formulario de activos, no se asignan a bienes; el código
     * del SIGA que apunta a una queda pendiente hasta asociarlo a otra o reactivarla.
     */
    private array $inactivos = ['CATEGORIA' => [], 'MARCA' => [], 'MODELO' => []];

    /** Claves (claveAlias) de los pendientes que se vieron en esta corrida. */
    private array $pendientesVistos = [];

    public function __construct()
    {
        $this->precargarCaches();
    }

    private function precargarCaches(): void
    {
        foreach ([
            'CATEGORIA' => CategoriaActivo::query()->select('id_categoria as id'),
            'MARCA'     => Marca::query()->select('id_marca as id'),
            'MODELO'    => Modelo::query()->select('id_modelo as id'),
        ] as $tipo => $query) {
            foreach ($query->where('estado', '<>', 'ACTIVO')->pluck('id') as $id) {
                $this->inactivos[$tipo][$id] = true;
            }
        }

        foreach (SigaFamiliaCategoria::query()->select('codigo_familia', 'id_categoria', 'nombre_familia_siga')->get() as $f) {
            $this->categoriaByFamilia[$f->codigo_familia] = $f->id_categoria;
            $this->nombreFamiliaSiga[$f->codigo_familia] = $f->nombre_familia_siga;
        }

        foreach (Marca::query()->select('id_marca', 'nombre')->get() as $m) {
            $this->marcaByNombre[$this->normalizar($m->nombre)] = $m->id_marca;
        }

        foreach (SigaModelo::query()->whereNotNull('id_modelo')->select('id_marca', 'clave', 'id_modelo')->get() as $e) {
            $this->modeloBySigaTexto[$e->id_marca . '|' . $e->clave] = $e->id_modelo;
        }

        foreach (SigaMarca::query()->select('codigo_marca', 'id_marca', 'sin_dato', 'nombre_marca_siga')->get() as $m) {
            if ($m->sin_dato) {
                $this->codigosSinMarca[$m->codigo_marca] = true;
            } else {
                $this->marcaByCodigo[$m->codigo_marca] = $m->id_marca;
                $this->nombreMarcaSiga[$m->codigo_marca] = $m->nombre_marca_siga;
            }
        }

        foreach (Modelo::query()->select('id_modelo', 'id_marca', 'nombre')->get() as $m) {
            $this->modeloByMarcaYNombre[$m->id_marca . '|' . $this->normalizar($m->nombre)] = $m->id_modelo;
            $this->marcaByModelo[$m->id_modelo] = $m->id_marca;
        }

        foreach (Colaborador::query()->select('id_colaborador', 'nro_documento')->get() as $c) {
            $this->colaboradorByDocumento[self::claveDocumento($c->nro_documento)] = $c->id_colaborador;
        }

        foreach (DB::table('sedes')->select('id_sede', 'codigo_siga_sede')->whereNotNull('codigo_siga_sede')->get() as $s) {
            $this->sedeByCodigoSiga[$s->codigo_siga_sede] = $s->id_sede;
        }

        $ubicaciones = Ubicacion::query()
            ->where('estado', 'ACTIVO')
            ->whereNotNull('codigo_siga')
            ->orderBy('id_ubicacion')
            ->get(['id_ubicacion', 'codigo_siga']);
        foreach ($ubicaciones as $u) {
            $this->ubicacionesByCodigo[$u->codigo_siga][] = $u->id_ubicacion;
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

            // Los de ubicación por código valen para el ambiente aunque SIGA cambie su texto.
            if ($p->tipo === 'UBICACION' && self::esCodigoUbicacion($p->contexto)) {
                $this->aliasUbicacionByCodigo[$p->contexto] = (int) $p->id_destino_resuelto;
            }
        }
    }

    /**
     * Código SIGA de un ambiente: "TIPO_UBICAC-COD_UBICAC", la PK de
     * SIG_UBICAC_FISICA (única en todo el SIGA; el catálogo no tiene sede).
     */
    public static function codigoUbicacion(mixed $tipoUbicac, mixed $codUbicac): ?string
    {
        if ($tipoUbicac === null || trim((string) $tipoUbicac) === '' || blank($codUbicac)) {
            return null;
        }

        return (int) $tipoUbicac . '-' . trim((string) $codUbicac);
    }

    /** Distingue el contexto nuevo de un pendiente de ubicación ("TIPO-COD") del antiguo (id_sede). */
    public static function esCodigoUbicacion(?string $valor): bool
    {
        return $valor !== null && preg_match('/^\d+-\S+$/', $valor) === 1;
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

    /** Marca del modelo (de la precarga), o null si el modelo no existe. */
    public function marcaDelModelo(int $idModelo): ?int
    {
        return $this->marcaByModelo[$idModelo] ?? null;
    }

    /**
     * Una fila desactivada no se asigna: queda pendiente (el mismo que se usó
     * para enlazarla, si existía, se reabre) y el bien entra sin ese dato.
     */
    private function descartarInactivo(string $tipo, ?int $id, string $valor, ?string $contexto, string $codigoSigaActivo): ?int
    {
        if ($id === null || ! isset($this->inactivos[$tipo][$id])) {
            return $id;
        }

        $this->registrarPendiente($tipo, $valor, $contexto, $codigoSigaActivo);

        return null;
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

    /**
     * Categoría por el código de familia del SIGA ("GRUPO-FAMILIA"), según
     * siga_familia_categoria. Una familia sin categoría queda como pendiente
     * CATEGORIA (valor: nombre de la familia; contexto: su código); al
     * resolverla en la pantalla de pendientes se enlaza en esa tabla.
     */
    public function resolverCategoria(?string $grupoBien, ?string $familiaBien, ?string $nombreFamilia, string $codigoSigaActivo): ?int
    {
        $codigo = SigaFamiliaCategoria::codigo($grupoBien, $familiaBien);
        if ($codigo === null) {
            return null;
        }

        $valor = blank($nombreFamilia) ? $codigo : trim($nombreFamilia);
        $id = $this->categoriaByFamilia[$codigo] ?? null;
        if ($id !== null) {
            if (isset($this->inactivos['CATEGORIA'][$id])) {
                return $this->descartarInactivo('CATEGORIA', $id, $valor, $codigo, $codigoSigaActivo);
            }
            $this->avisarCambioDeNombre('CATEGORIA', $valor, $this->nombreFamiliaSiga[$codigo] ?? null, $codigo, $codigoSigaActivo);

            return $id;
        }

        $id = $this->alias('CATEGORIA', $valor, $codigo);
        if ($id === null) {
            $this->registrarPendiente('CATEGORIA', $valor, $codigo, $codigoSigaActivo);
        }

        return $this->descartarInactivo('CATEGORIA', $id, $valor, $codigo, $codigoSigaActivo);
    }

    /**
     * Marca por el código de marca del SIGA ("TIPO_MARCA-MARCA"), según
     * siga_marca. Un código nuevo queda como pendiente MARCA (valor: nombre de
     * la marca; contexto: su código); al resolverlo se enlaza en esa tabla.
     * Sin código (no debería pasar) se busca por nombre, como antes.
     */
    public function resolverMarca(mixed $tipoMarca, mixed $marca, ?string $marcaSiga, string $codigoSigaActivo): ?int
    {
        $codigo = SigaMarca::codigo($tipoMarca, $marca);
        if ($this->esSinDato($marcaSiga) || ($codigo !== null && isset($this->codigosSinMarca[$codigo]))) {
            return null;
        }

        if ($codigo === null) {
            $id = $this->marcaByNombre[self::normalizar($marcaSiga)] ?? $this->alias('MARCA', $marcaSiga);
            if ($id === null) {
                $this->registrarPendiente('MARCA', $marcaSiga, null, $codigoSigaActivo);
            }

            return $this->descartarInactivo('MARCA', $id, $marcaSiga, null, $codigoSigaActivo);
        }

        $valor = blank($marcaSiga) ? $codigo : trim($marcaSiga);
        $id = $this->marcaByCodigo[$codigo] ?? null;
        if ($id !== null) {
            if (isset($this->inactivos['MARCA'][$id])) {
                return $this->descartarInactivo('MARCA', $id, $valor, $codigo, $codigoSigaActivo);
            }
            $this->avisarCambioDeNombre('MARCA', $valor, $this->nombreMarcaSiga[$codigo] ?? null, $codigo, $codigoSigaActivo);

            return $id;
        }

        $id = $this->alias('MARCA', $valor, $codigo);
        if ($id === null) {
            $this->registrarPendiente('MARCA', $valor, $codigo, $codigoSigaActivo);
        }

        return $this->descartarInactivo('MARCA', $id, $valor, $codigo, $codigoSigaActivo);
    }

    /**
     * El código ya está enlazado, así que el bien recibe su categoría / marca
     * igual; pero si el SIGA ahora lo nombra distinto, queda un pendiente con
     * el nombre nuevo para que TI lo vea y lo acepte ("cambió de nombre").
     */
    private function avisarCambioDeNombre(string $tipo, string $valor, ?string $nombreEnlazado, string $codigo, string $codigoSigaActivo): void
    {
        if ($nombreEnlazado !== null && $valor !== $codigo && self::normalizar($valor) !== self::normalizar($nombreEnlazado)) {
            $this->registrarPendiente($tipo, $valor, $codigo, $codigoSigaActivo);
        }
    }

    /**
     * El modelo es opcional y la marca es un dato propio del activo: sin
     * marca, o con un modelo vacío / "S/M", no hay modelo. Se busca primero la
     * equivalencia del texto del SIGA (siga_modelo), luego un modelo de la marca
     * con ese mismo nombre y luego un alias. Un modelo que no se
     * encuentra queda como pendiente (contexto = id_marca) y el activo, sin
     * modelo. Solo se devuelve un modelo de esa marca: un alias resuelto a
     * mano hacia un modelo de otra marca no se aplica.
     */
    public function resolverModelo(?int $idMarca, ?string $modeloSiga, string $codigoSigaActivo): ?int
    {
        if ($idMarca === null || $this->esSinDato($modeloSiga)) {
            return null;
        }

        $clave = $idMarca . '|' . self::normalizar($modeloSiga);
        $id = $this->modeloBySigaTexto[$clave]
            ?? $this->modeloByMarcaYNombre[$clave]
            ?? $this->alias('MODELO', $modeloSiga, (string) $idMarca);
        if ($id === null) {
            $this->registrarPendiente('MODELO', $modeloSiga, (string) $idMarca, $codigoSigaActivo);

            return null;
        }

        if ($this->marcaDelModelo($id) !== $idMarca) {
            return null;
        }

        return $this->descartarInactivo('MODELO', $id, $modeloSiga, (string) $idMarca, $codigoSigaActivo);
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
     * La ubicación se resuelve por el código SIGA del ambiente
     * (TIPO_UBICAC-COD_UBICAC contra ubicaciones.codigo_siga), sin usar la
     * sede: en SIGA el ambiente no pertenece a ninguna sede y el campo SEDE
     * del bien a veces contradice el propio ambiente (diagnóstico 2026-11-30, §3).
     *
     * 1. Un solo candidato con ese código: ese.
     * 2. Varios (el ambiente está repetido en varias sedes de GAPTI): la
     *    ubicación actual del activo, si es uno de ellos.
     * 3. Un alias resuelto a mano para ese código.
     * 4. Si no: sin ubicación SIGA. Ya no se crea pendiente (F4 2026-12-06):
     *    la ubicación del SIGA es solo referencia y la real la registra TI.
     */
    public function resolverUbicacion(?string $codigoUbicacion, ?string $ubicacionSiga, ?int $idUbicacionActual, string $codigoSigaActivo): ?int
    {
        if ($codigoUbicacion === null) {
            return null;
        }

        $candidatos = $this->ubicacionesByCodigo[$codigoUbicacion] ?? [];

        if (count($candidatos) === 1) {
            return $candidatos[0];
        }

        if ($idUbicacionActual !== null && in_array($idUbicacionActual, $candidatos, true)) {
            return $idUbicacionActual;
        }

        return $this->aliasUbicacionByCodigo[$codigoUbicacion] ?? null;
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
        $this->pendientesVistos[$this->claveAlias($tipo, $valorOrigen, $contexto)] = true;

        // Un valor que se había cerrado (a mano o porque dejó de aparecer) y
        // vuelve a no resolverse se reabre; uno IGNORADO se queda así.
        $reabrir = DB::table('siga_pendientes')
            ->where('tipo', $tipo)
            ->where('valor_origen', $valorOrigen)
            ->where('estado', 'RESUELTO');
        $contexto === null ? $reabrir->whereNull('contexto') : $reabrir->where('contexto', $contexto);
        $reabrir->update([
            'estado' => 'PENDIENTE',
            'id_destino_resuelto' => null,
            'resuelto_por' => null,
            'resuelto_en' => null,
        ]);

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

    /**
     * Cierra los pendientes abiertos que no aparecieron en esta corrida: el
     * valor ya se resuelve (p. ej. por código de ubicación o porque se creó en
     * el catálogo) o ningún bien lo trae ya. Solo debe llamarse al terminar
     * una corrida COMPLETA y SIN filas con error: una fila que falla deshace su
     * savepoint, y su pendiente no quedaría registrado aunque siga abierto.
     *
     * @return list<object> los pendientes cerrados (id_pendiente, tipo, valor_origen, contexto)
     */
    public function cerrarPendientesNoVistos(): array
    {
        $noVistos = DB::table('siga_pendientes')
            ->where('estado', 'PENDIENTE')
            ->get(['id_pendiente', 'tipo', 'valor_origen', 'contexto'])
            ->reject(fn (object $p) => isset($this->pendientesVistos[$this->claveAlias($p->tipo, $p->valor_origen, $p->contexto)]))
            ->values();

        if ($noVistos->isNotEmpty()) {
            DB::table('siga_pendientes')
                ->whereIn('id_pendiente', $noVistos->pluck('id_pendiente'))
                ->update([
                    'estado' => 'RESUELTO',
                    'id_destino_resuelto' => null,
                    'resuelto_por' => null,
                    'resuelto_en' => now(),
                ]);
        }

        return $noVistos->all();
    }
}
