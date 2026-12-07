<?php

namespace Tests\Concerns;

use App\Models\Activo;
use App\Models\User;
use App\Services\Siga\SigaSyncService;
use Illuminate\Support\Facades\DB;

/**
 * Arma en gapti_test un escenario mínimo para probar la integración SIGA:
 * catálogos de GAPTI, filas en la tabla espejo y corridas de siga:sync.
 * Usar junto con RefreshDatabase.
 */
trait EscenarioSiga
{
    /** codigo_siga_sede de la sede creada por crearCatalogosSiga(): SEDE 1, PLIEGO 547. */
    protected int $idSedePrincipal;

    protected int $idUbicacionA;

    protected int $idUbicacionB;

    protected int $idColaborador;

    private int $siguienteSecuencia = 1;

    /**
     * Sede (SEDE 1 / PLIEGO 547), dos ubicaciones (OFICINA A = 100-1 y
     * OFICINA B = 100-2 en SIGA), la categoría CPU, la marca HP
     * con un modelo real y un colaborador con DNI 00012345.
     */
    protected function crearCatalogosSiga(): void
    {
        $this->idSedePrincipal = $this->crearSede('SEDE PRINCIPAL', '1-547');
        $this->idUbicacionA = $this->crearUbicacion($this->idSedePrincipal, 'OFICINA A', ['codigo_siga' => '100-1']);
        $this->idUbicacionB = $this->crearUbicacion($this->idSedePrincipal, 'OFICINA B', ['codigo_siga' => '100-2']);

        // Las migraciones ya siembran algunas categorías y marcas.
        $this->idCategoria('CPU');
        DB::table('modelo')->insert(['id_marca' => $this->idMarca('HP'), 'nombre' => 'PRODESK 400']);

        $this->idColaborador = $this->crearColaborador('00012345');
    }

    /** id de la categoría; la crea si las migraciones no la sembraron. */
    protected function idCategoria(string $nombre, bool $requiereFicha = true): int
    {
        return DB::table('categoria_activo')->where('nombre', $nombre)->value('id_categoria')
            ?? DB::table('categoria_activo')->insertGetId(['nombre' => $nombre, 'perfil_tecnico' => $requiereFicha ? 'COMPUTO' : null]);
    }

    /** id de la marca; la crea si las migraciones no la sembraron. */
    protected function idMarca(string $nombre): int
    {
        return DB::table('marca')->where('nombre', $nombre)->value('id_marca')
            ?? DB::table('marca')->insertGetId(['nombre' => $nombre]);
    }

    protected function crearSede(string $nombre, string $codigoSigaSede): int
    {
        return DB::table('sedes')->insertGetId(['nombre_sede' => $nombre, 'codigo_siga_sede' => $codigoSigaSede]);
    }

    protected function crearUbicacion(int $idSede, string $nombre, array $extra = []): int
    {
        return DB::table('ubicaciones')->insertGetId(['id_sede' => $idSede, 'nombre' => $nombre] + $extra);
    }

    protected function crearColaborador(string $dni): int
    {
        return DB::table('colaboradores')->insertGetId([
            'nro_documento' => $dni,
            'per_nombre' => 'PERSONA',
            'per_apepat' => 'DE PRUEBA',
        ]);
    }

    /**
     * Fila del espejo con valores que resuelven todo contra crearCatalogosSiga():
     * CPU HP PRODESK 400, en uso, bueno, en OFICINA A (100-1), a cargo del DNI 00012345.
     */
    protected function filaEspejo(array $valores = []): array
    {
        $secuencia = $valores['secuencia'] ?? $this->siguienteSecuencia++;

        // Como en el SIGA real, la marca viaja con su código: el de siga_marca para ese nombre.
        if (! array_key_exists('marca', $valores)) {
            $codigo = DB::table('siga_marca')->where('nombre_marca_siga', $valores['marca_nombre'] ?? 'HP')->first();
            $valores += ['tipo_marca' => $codigo?->tipo_marca, 'marca' => $codigo?->marca];
        }

        return $valores + [
            'sec_ejec' => 1372,
            'tipo_modalidad' => 1,
            'secuencia' => $secuencia,
            'codigo_activo' => sprintf('74089950%04d', $secuencia),
            'nro_serie' => 'SERIE-' . $secuencia,
            'caracteristicas' => 'CPU DE PRUEBA',
            'grupo_bien' => '74',
            'clase_bien' => '08',
            'familia_bien' => '9950',
            'item_bien' => '0001',
            'nombre_item' => 'UNIDAD CENTRAL DE PROCESO - CPU',
            'marca_nombre' => 'HP',
            'modelo' => 'PRODESK 400',
            'estado' => '1',
            'estado_actual' => 'S',
            'estado_conserv' => '1',
            'empleado_final' => '00012345',
            'tipo_ubicac' => 100,
            'cod_ubicac' => '1',
            'ubicac_fisica' => 'OFICINA A',
            'sede' => 1,
            'pliego' => '547',
            'extraido_en' => now(),
        ];
    }

    /** Usuario activo con el rol indicado (para probar pantallas con actingAs). */
    protected function usuarioConRol(string $rol = 'ADMINISTRADOR'): User
    {
        $idRol = DB::table('roles')->where('nombre', $rol)->value('id_rol')
            ?? DB::table('roles')->insertGetId(['nombre' => $rol, 'estado' => 'ACTIVO']);

        $usuario = new User();
        $usuario->forceFill([
            'id_rol' => $idRol,
            'id_colaborador' => $this->crearColaborador((string) random_int(10000000, 99999999)),
            'nombre_usuario' => 'prueba_' . strtolower($rol) . '_' . uniqid(),
            'contrasena' => bcrypt('secreto'),
            'estado' => 'ACTIVO',
        ])->save();

        return $usuario;
    }

    /** Columnas del espejo para un ambiente de SIGA: código "TIPO-COD" y su texto. */
    protected function ambiente(string $codigo, string $texto): array
    {
        [$tipo, $cod] = explode('-', $codigo, 2);

        return ['tipo_ubicac' => (int) $tipo, 'cod_ubicac' => $cod, 'ubicac_fisica' => $texto];
    }

    /**
     * Fila como la entrega quien lee SIGA (siga:extraer o un extractor
     * externo): todas las columnas del espejo salvo codigo_siga y extraido_en.
     */
    protected function filaSigaCompleta(array $valores = []): array
    {
        $columnas = array_fill_keys((new \App\Services\Siga\SigaEspejoValidador())->columnasEsperadas(), null);
        $fila = $this->filaEspejo($valores);
        unset($fila['extraido_en']);

        return array_replace($columnas, $fila);
    }

    /** Reemplaza el espejo completo, como hace siga:extraer. */
    protected function cargarEspejo(array ...$filas): void
    {
        DB::table('siga_patrimonio_ti')->delete();
        DB::table('siga_patrimonio_ti')->insert($filas);
    }

    protected function sincronizar(): array
    {
        return (new SigaSyncService())->ejecutar();
    }

    protected function activoSiga(array $fila): Activo
    {
        return Activo::withTrashed()
            ->where('codigo_siga', "{$fila['sec_ejec']}-{$fila['tipo_modalidad']}-{$fila['secuencia']}")
            ->firstOrFail();
    }

    protected function snapshotDe(Activo $activo): object
    {
        return DB::table('siga_asset_snapshots')->where('id_activo', $activo->id_activo)->first();
    }
}
