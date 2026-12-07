@extends('layouts/contentNavbarLayout')

@section('title', 'Pendientes de conciliación SIGA - OTI')

@php
  $tipoBadge = [
      'CATEGORIA' => 'primary', 'MARCA' => 'info', 'MODELO' => 'secondary',
      'COLABORADOR' => 'success', 'DEPENDENCIA' => 'dark',
  ];
  $estadoBadge = ['PENDIENTE' => 'warning', 'RESUELTO' => 'success', 'IGNORADO' => 'secondary'];
  $nombreUsuario = fn($u) => $u?->colaborador?->nombre_completo ?: ($u?->nombre_usuario ?? '—');
  $contextoLabel = function ($p) use ($marcasContexto) {
      return match ($p->tipo) {
          'CATEGORIA' => 'Familia SIGA: ' . ($p->contexto ?? '—'),
          'MARCA' => $p->contexto === null ? '—' : 'Código SIGA: ' . $p->contexto,
          'MODELO' => 'Marca: ' . ($marcasContexto[$p->contexto] ?? "#{$p->contexto}"),
          default => $p->contexto,
      };
  };
  $urlEstado = fn($e) => route('siga.pendientes.index', array_filter(['estado' => $e ?? 'TODOS', 'tipo' => $tipo, 'q' => $buscar]));
@endphp

@section('content')

  <div class="row g-4 mb-4 align-items-start">
    <div class="col-xl-8">
      <h4 class="fw-bold mb-1">
        <span class="text-muted fw-light">Administración del Sistema / Integración SIGA /</span>
        Pendientes de conciliación
      </h4>
      <p class="text-muted mb-1">
        Datos del SIGA que GAPTI todavía no reconoce, o que el SIGA cambió. Lo que resuelvas aquí se aplica a los
        bienes en la próxima sincronización.
      </p>
      <a class="small" data-bs-toggle="collapse" href="#ayudaPendientes" role="button" aria-expanded="false" aria-controls="ayudaPendientes">
        <i class="bx bx-help-circle"></i> ¿Cómo funciona?
      </a>
      <div class="collapse" id="ayudaPendientes">
        <ul class="small text-muted mt-2 mb-0 ps-3">
          <li><strong>Categoría y marca</strong> se reconocen por el <em>código</em> del SIGA (familia y marca). Si aparece un código nuevo, elige a qué categoría o marca de GAPTI corresponde, o créala.</li>
          <li><strong>Cambió de nombre en el SIGA:</strong> el código ya estaba enlazado y el bien sigue recibiendo la misma categoría o marca; solo te avisamos. Al aceptar, se guarda el nombre nuevo del SIGA. El nombre en GAPTI no cambia: si quieres cambiarlo, hazlo en Catálogos.</li>
          <li><strong>Su destino está desactivado:</strong> el valor estaba enlazado a una categoría, marca o modelo que luego se desactivó en Catálogos. Como en el formulario de activos, no se asigna a los bienes que lleguen; asócialo a otra fila o reactiva esa. Los bienes que ya la tienen no cambian.</li>
          <li><strong>Modelo:</strong> el SIGA no tiene código de modelo, solo texto. Un texto nuevo se asocia a un modelo existente de esa marca (queda como otra forma de escribirlo) o se crea.</li>
          <li><strong>Colaborador:</strong> se busca por DNI.</li>
          <li><strong>Ignorar:</strong> deja de pedirlo y los bienes quedan sin ese dato. <strong>Reabrir:</strong> vuelve a pedir un valor ignorado.</li>
          <li><strong>Cambiar asociación:</strong> si un valor se asoció por error, elige la fila correcta. Puedes corregir también los bienes que ya recibieron la anterior; los que se cambiaron a mano no se tocan.</li>
          <li>La ubicación del SIGA es solo referencia: la ubicación real la registra TI, así que no genera pendientes.</li>
        </ul>
      </div>
    </div>
    <div class="col-xl-4">
      <div class="card shadow-none border">
        <div class="card-body small" id="sigaSyncPanel">
          <div class="d-flex justify-content-between gap-2 mb-2">
            <span class="text-muted">Última sincronización</span>
            <span class="text-end">
              <span class="fw-semibold js-sync-fecha">{{ $ultimaSync ? \Illuminate\Support\Carbon::parse($ultimaSync->iniciado_en)->format('d/m/Y H:i') : '—' }}</span>
              <span class="badge ms-1 js-sync-badge {{ $ultimaSync ? '' : 'd-none' }}"></span>
            </span>
          </div>
          <div class="mb-3">
            <div class="d-flex justify-content-between gap-2">
              <span class="text-muted">Copia de SIGA del</span>
              <span class="fw-semibold text-end {{ $espejoDesactualizado ? 'text-warning' : '' }}">{{ $espejoExtraidoEn ? \Illuminate\Support\Carbon::parse($espejoExtraidoEn)->format('d/m/Y H:i') : 'aún no extraída' }}</span>
            </div>
            @if ($rechazoEspejo)
              <div class="text-danger mt-1" title="{{ $rechazoEspejo['resumen'] }}">
                <i class="bx bx-error"></i> La copia de SIGA del {{ \Illuminate\Support\Carbon::parse($rechazoEspejo['fecha'])->format('d/m/Y H:i') }}
                se rechazó ({{ implode(', ', $rechazoEspejo['reglas']) }}); el espejo quedó como estaba. Detalle en storage/logs/laravel.log.
              </div>
            @endif
            @if ($familiasFuera)
              <div class="text-warning mt-1" id="avisoFamiliasFuera">
                <i class="bx bx-error-circle"></i> SIGA tiene {{ count($familiasFuera['familias']) === 1 ? 'una familia nueva' : count($familiasFuera['familias']) . ' familias nuevas' }}
                que no se copia{{ count($familiasFuera['familias']) === 1 ? '' : 'n' }} porque no está{{ count($familiasFuera['familias']) === 1 ? '' : 'n' }} en el filtro TI.
                Si es de TI, pide que se agregue al filtro:
                <ul class="mb-0 ps-3">
                  @foreach ($familiasFuera['familias'] as $f)
                    <li>{{ $f['codigo'] }} · {{ $f['ejemplo_item'] ?? 'sin nombre' }} ({{ $f['bienes'] }} {{ $f['bienes'] === 1 ? 'bien' : 'bienes' }})</li>
                  @endforeach
                </ul>
              </div>
            @endif
            @if ($espejoDesactualizado)
              <div class="text-warning mt-1">
                <i class="bx bx-error-circle"></i> La copia no se actualiza hace más de un día: revisa la tarea programada.
              </div>
            @endif
          </div>
          <button type="button" class="btn btn-sm btn-primary w-100" id="btnSincronizarSiga">
            <i class="bx bx-sync me-1"></i><span class="js-sync-texto">Sincronizar ahora</span>
          </button>
          <div class="text-muted mt-2 js-sync-detalle"></div>
        </div>
      </div>
    </div>
  </div>

  {{-- Filtros --}}
  <div class="card mb-4">
    <div class="card-body">
      <form method="GET" class="row g-3 align-items-end">
        <input type="hidden" name="estado" value="{{ $estado ?? 'TODOS' }}">
        <div class="col-lg-4 col-md-6">
          <label class="form-label">Tipo</label>
          <select class="form-select" name="tipo">
            <option value="">Todos</option>
            @foreach (collect(\App\Models\SigaPendiente::TIPO_LABELS)->except('UBICACION') as $t => $label)
              <option value="{{ $t }}" @selected($tipo === $t)>
                {{ $label }}{{ ($pendientesPorTipo[$t] ?? 0) ? ' (' . $pendientesPorTipo[$t] . ' pendientes)' : '' }}
              </option>
            @endforeach
          </select>
        </div>
        <div class="col-lg-5 col-md-6">
          <label class="form-label">Valor en SIGA</label>
          <input type="text" class="form-control" name="q" value="{{ $buscar }}" placeholder="Buscar texto…">
        </div>
        <div class="col-lg-3 col-md-12 d-flex gap-2">
          <button class="btn btn-primary w-100"><i class="bx bx-filter-alt me-1"></i> Filtrar</button>
          <a href="{{ route('siga.pendientes.index') }}" class="btn btn-outline-secondary" title="Limpiar filtros"><i class="bx bx-reset"></i></a>
        </div>
      </form>
    </div>
  </div>

  <div class="card">
    <div class="card-header border-bottom d-flex flex-wrap justify-content-between align-items-center gap-3">
      <h5 class="mb-0">Valores ({{ $pendientes->total() }})</h5>
      <ul class="nav nav-pills flex-wrap gap-1">
        @foreach (\App\Models\SigaPendiente::ESTADOS as $e)
          <li class="nav-item">
            <a class="nav-link {{ $estado === $e ? 'active' : '' }}" href="{{ $urlEstado($e) }}">
              {{ ucfirst(strtolower($e)) }}s
              <span class="badge rounded-pill {{ $estado === $e ? 'bg-white text-primary' : 'bg-label-' . $estadoBadge[$e] }} ms-1">{{ $conteos[$e] ?? 0 }}</span>
            </a>
          </li>
        @endforeach
        <li class="nav-item">
          <a class="nav-link {{ $estado === null ? 'active' : '' }}" href="{{ $urlEstado(null) }}">Todos</a>
        </li>
      </ul>
    </div>
    <div class="table-responsive">
      <table class="table table-hover mb-0 small" id="tablaPendientesSiga">
        <thead>
          <tr>
            <th>Tipo</th>
            <th>Valor en SIGA</th>
            <th>Contexto</th>
            <th class="text-end">Veces visto</th>
            <th>Último activo</th>
            <th>Última vez</th>
            <th>Estado</th>
            <th class="text-end">Acciones</th>
          </tr>
        </thead>
        <tbody>
          @forelse ($pendientes as $p)
            @php $ctx = $contextoLabel($p); @endphp
            <tr data-id="{{ $p->id_pendiente }}" data-tipo="{{ $p->tipo }}" data-tipo-label="{{ $p->tipoLabel() }}"
              data-valor="{{ $p->valor_origen }}" data-contexto="{{ $ctx }}">
              <td><span class="badge bg-label-{{ $tipoBadge[$p->tipo] ?? 'secondary' }}">{{ $p->tipoLabel() }}</span></td>
              <td style="max-width: 320px">
                <span class="fw-semibold">{{ $p->valor_origen }}</span>
                @isset($inactivos[$p->id_pendiente])
                  <span class="badge bg-label-danger d-block mt-1 text-wrap text-start">Su destino está desactivado</span>
                  <small class="text-muted d-block">
                    «{{ $inactivos[$p->id_pendiente] }}» se desactivó en Catálogos. Asocia este valor a otra fila o reactiva esa.
                  </small>
                @endisset
                @isset($renombres[$p->id_pendiente])
                  <span class="badge bg-label-warning d-block mt-1 text-wrap text-start">Cambió de nombre en el SIGA</span>
                  <small class="text-muted d-block">
                    Antes: {{ $renombres[$p->id_pendiente]['antes'] }} · En GAPTI: {{ $renombres[$p->id_pendiente]['destino'] ?? '—' }}
                  </small>
                @endisset
              </td>
              <td class="text-muted">{{ $ctx ?: '—' }}</td>
              <td class="text-end">{{ number_format($p->veces_visto) }}</td>
              <td class="text-nowrap">
                @if ($p->codigo_siga_activo && isset($activosPorCodigo[$p->codigo_siga_activo]))
                  <a href="{{ route('activos.ver', $activosPorCodigo[$p->codigo_siga_activo]) }}">{{ $p->codigo_siga_activo }}</a>
                @else
                  {{ $p->codigo_siga_activo ?? '—' }}
                @endif
              </td>
              <td class="text-nowrap">{{ $p->ultima_vez_en?->format('d/m/Y H:i') }}</td>
              <td>
                <span class="badge bg-label-{{ $estadoBadge[$p->estado] }}">{{ ucfirst(strtolower($p->estado)) }}</span>
                @if ($p->estado === 'RESUELTO' && $p->id_destino_resuelto === null)
                  {{-- Cerrado por siga:sync: el valor dejó de aparecer en una corrida completa. --}}
                  {{-- Pasa si el valor ya se reconoce (p. ej. se agregó al catálogo de GAPTI) o si ningún bien del SIGA lo trae. --}}
                  <small class="text-muted d-block mt-1">Se cerró solo: la sincronización ya no lo pide · {{ $p->resuelto_en?->format('d/m/Y') }}</small>
                @else
                  @if ($p->estado === 'RESUELTO')
                    <small class="d-block mt-1">
                      → {{ $destinos[$p->tipo][$p->id_destino_resuelto] ?? "#{$p->id_destino_resuelto}" }}
                    </small>
                  @endif
                  @if ($p->estado !== 'PENDIENTE')
                    <small class="text-muted d-block">{{ $nombreUsuario($p->resueltoPor) }} · {{ $p->resuelto_en?->format('d/m/Y') }}</small>
                  @endif
                @endif
              </td>
              <td>
                <div class="d-flex gap-2 justify-content-end">
                  @isset($renombres[$p->id_pendiente])
                    <button type="button" class="btn-action-icon action-activate btn-aceptar-nombre" data-bs-toggle="tooltip"
                      title="Aceptar el nombre nuevo del SIGA">
                      <i class="bx bx-check"></i>
                    </button>
                  @endisset
                  @if ($p->estado !== 'RESUELTO' && ! isset($renombres[$p->id_pendiente]))
                    <button type="button" class="btn-action-icon action-edit btn-asociar" data-bs-toggle="tooltip"
                      title="Asociar a una fila existente">
                      <i class="bx bx-link"></i>
                    </button>
                    <button type="button" class="btn-action-icon action-activate btn-crear" data-bs-toggle="tooltip"
                      title="Crear como nuevo">
                      <i class="bx bx-plus"></i>
                    </button>
                  @endif
                  @if ($p->estado === 'PENDIENTE')
                    <button type="button" class="btn-action-icon action-deactivate btn-ignorar" data-bs-toggle="tooltip"
                      title="Ignorar">
                      <i class="bx bx-block"></i>
                    </button>
                  @elseif ($p->estado === 'RESUELTO' && $p->id_destino_resuelto !== null)
                    <button type="button" class="btn-action-icon action-edit btn-cambiar" data-bs-toggle="tooltip"
                      title="Cambiar asociación">
                      <i class="bx bx-transfer-alt"></i>
                    </button>
                  @else
                    <button type="button" class="btn-action-icon action-password btn-reabrir" data-bs-toggle="tooltip"
                      title="Reabrir como pendiente">
                      <i class="bx bx-undo"></i>
                    </button>
                  @endif
                </div>
              </td>
            </tr>
          @empty
            <tr>
              <td colspan="8" class="text-center text-muted py-4">
                {{ $estado === 'PENDIENTE' ? 'No hay valores pendientes de conciliar.' : 'Sin registros para este filtro.' }}
              </td>
            </tr>
          @endforelse
        </tbody>
      </table>
    </div>
    @if ($pendientes->hasPages())
      <div class="card-footer">{{ $pendientes->links('pagination::bootstrap-5') }}</div>
    @endif
  </div>

  {{-- ═══════════════════════════════════════════
       MODAL — ASOCIAR A FILA EXISTENTE
  ═══════════════════════════════════════════ --}}
  <div class="modal fade" id="modalAsociar" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog" role="document">
      <div class="modal-content">
        <div class="modal-header border-bottom py-5">
          <h5 class="modal-title fw-bold d-flex align-items-center">
            <i class="bx bx-link me-2"></i><span class="js-titulo-asociar">Asociar a <span class="js-tipo-label ms-1"></span> existente</span>
            <span class="js-titulo-cambiar d-none">Cambiar asociación</span>
          </h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>

        <form id="formAsociar" method="POST">
          @csrf
          <div class="modal-body py-5">
            <div class="alert alert-secondary small mb-4">
              <div>Valor en SIGA: <strong class="js-valor"></strong></div>
              <div class="js-contexto-wrap">Contexto: <span class="js-contexto"></span></div>
              <div class="js-cambiar d-none">Asociado hoy a: <strong class="js-destino-actual"></strong></div>
            </div>

            <label class="form-label" for="asociar_id_destino">
              <span class="js-tipo-label"></span> en GAPTI <span class="text-danger">*</span>
            </label>
            <select class="form-select" id="asociar_id_destino" name="id_destino"></select>
            <div class="invalid-feedback d-block js-error" data-campo="id_destino"></div>
            <small class="text-muted d-block mt-2 js-hint-contexto"></small>

            <div class="form-check mt-4 js-cambiar js-aplicar-wrap d-none">
              <input class="form-check-input" type="checkbox" id="cambiar_aplicar" checked>
              <label class="form-check-label" for="cambiar_aplicar">
                Corregir también los <strong class="js-total"></strong> bienes que ya la recibieron por este valor
              </label>
              <small class="text-muted d-block js-hint-marca d-none">Al cambiar la marca, su modelo se vuelve a buscar en la próxima sincronización.</small>
            </div>
          </div>

          <div class="modal-footer border-top py-5">
            <button type="button" class="btn btn-label-danger" data-bs-dismiss="modal">Cancelar</button>
            <button type="submit" class="btn btn-primary" id="btnAsociar">
              <span class="spinner-border spinner-border-sm d-none me-1" role="status"></span>
              <span class="js-boton-texto">Asociar</span>
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>

  {{-- ═══════════════════════════════════════════
       MODAL — CREAR FILA NUEVA
  ═══════════════════════════════════════════ --}}
  <div class="modal fade" id="modalCrear" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog" role="document">
      <div class="modal-content">
        <div class="modal-header border-bottom py-5">
          <h5 class="modal-title fw-bold d-flex align-items-center">
            <i class="bx bx-plus-circle me-2"></i>Crear en catálogo: <span class="js-tipo-label ms-1"></span>
          </h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>

        <form id="formCrear" method="POST">
          @csrf
          <div class="modal-body py-5">
            <div class="alert alert-secondary small mb-4">
              <div>Valor en SIGA: <strong class="js-valor"></strong></div>
              <div class="js-contexto-wrap">Contexto: <span class="js-contexto"></span></div>
            </div>

            {{-- Nombre (todos menos colaborador) --}}
            <div class="campos-tipo" data-tipos="CATEGORIA,MARCA,MODELO,DEPENDENCIA">
              <div class="form-floating form-floating-outline mb-4">
                <input type="text" class="form-control" id="crear_nombre" name="nombre" placeholder="Nombre">
                <label>Nombre <span class="text-danger">*</span></label>
                <div class="invalid-feedback"></div>
              </div>
            </div>

            {{-- Categoría --}}
            <div class="campos-tipo" data-tipos="CATEGORIA">
              <div class="form-floating form-floating-outline mb-4">
                <select class="form-select" name="icono">
                  <option value="">Genérico (bx-package)</option>
                  @foreach ($iconosCategoria as $icono)
                    <option value="{{ $icono }}">{{ $icono }}</option>
                  @endforeach
                </select>
                <label>Ícono</label>
                <div class="invalid-feedback"></div>
              </div>
              <div class="form-floating form-floating-outline mb-2">
                <select class="form-select" id="crear_perfil_tecnico" name="perfil_tecnico">
                  <option value="">Sin ficha técnica</option>
                  @foreach (\App\Support\FichaTecnica\PerfilTecnico::PERFILES as $clave => $perfil)
                    <option value="{{ $clave }}">{{ $perfil['nombre'] }} · {{ $perfil['descripcion'] }}</option>
                  @endforeach
                </select>
                <label for="crear_perfil_tecnico">Perfil técnico</label>
                <div class="invalid-feedback"></div>
              </div>
            </div>

            {{-- Modelo --}}
            <div class="campos-tipo" data-tipos="MODELO">
              <div class="form-floating form-floating-outline mb-4">
                <select class="form-select" name="id_categoria">
                  <option value="">Sin categoría</option>
                  @foreach ($categorias as $cat)
                    <option value="{{ $cat->id_categoria }}">{{ $cat->nombre }}</option>
                  @endforeach
                </select>
                <label>Categoría</label>
                <div class="invalid-feedback"></div>
              </div>
              <div class="form-floating form-floating-outline mb-2">
                <input type="text" class="form-control" name="descripcion" placeholder="Descripción breve">
                <label>Descripción</label>
                <div class="invalid-feedback"></div>
              </div>
            </div>

            {{-- Colaborador --}}
            <div class="campos-tipo" data-tipos="COLABORADOR">
              <div class="form-floating form-floating-outline mb-4">
                <input type="text" class="form-control" id="crear_nro_documento" name="nro_documento" placeholder="Documento">
                <label>N° de documento <span class="text-danger">*</span></label>
                <div class="invalid-feedback"></div>
              </div>
              <div class="form-floating form-floating-outline mb-4">
                <input type="text" class="form-control text-uppercase" name="per_nombre" placeholder="Nombres">
                <label>Nombres <span class="text-danger">*</span></label>
                <div class="invalid-feedback"></div>
              </div>
              <div class="row g-3 mb-4">
                <div class="col-sm-6">
                  <div class="form-floating form-floating-outline">
                    <input type="text" class="form-control text-uppercase" name="per_apepat" placeholder="Apellido paterno">
                    <label>Apellido paterno <span class="text-danger">*</span></label>
                    <div class="invalid-feedback"></div>
                  </div>
                </div>
                <div class="col-sm-6">
                  <div class="form-floating form-floating-outline">
                    <input type="text" class="form-control text-uppercase" name="per_apemat" placeholder="Apellido materno">
                    <label>Apellido materno</label>
                    <div class="invalid-feedback"></div>
                  </div>
                </div>
              </div>
              <div class="row g-3">
                <div class="col-sm-6">
                  <div class="form-floating form-floating-outline">
                    <select class="form-select" name="tipo_colaborador">
                      @foreach ($tiposColaborador as $t)
                        <option value="{{ $t }}" @selected($t === \App\Models\Colaborador::TIPO_DEFAULT)>{{ $t }}</option>
                      @endforeach
                    </select>
                    <label>Condición laboral <span class="text-danger">*</span></label>
                    <div class="invalid-feedback"></div>
                  </div>
                </div>
                <div class="col-sm-6">
                  <div class="form-floating form-floating-outline">
                    <input type="text" class="form-control" name="cargo" placeholder="Cargo">
                    <label>Cargo</label>
                    <div class="invalid-feedback"></div>
                  </div>
                </div>
              </div>
              <small class="text-muted d-block mt-3">
                Sede/dependencia y el resto de datos se completan después desde Colaboradores.
              </small>
            </div>
          </div>

          <div class="modal-footer border-top py-5">
            <button type="button" class="btn btn-label-danger" data-bs-dismiss="modal">Cancelar</button>
            <button type="submit" class="btn btn-primary" id="btnCrear">
              <span class="spinner-border spinner-border-sm d-none me-1" role="status"></span>
              Crear y asociar
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>

@endsection

@section('page-script')
  <script>
    window.routes = {
      opciones: '{{ route('siga.pendientes.opciones', '__ID__') }}',
      asociar: '{{ route('siga.pendientes.asociar', '__ID__') }}',
      crear: '{{ route('siga.pendientes.crear', '__ID__') }}',
      ignorar: '{{ route('siga.pendientes.ignorar', '__ID__') }}',
      reabrir: '{{ route('siga.pendientes.reabrir', '__ID__') }}',
      afectados: '{{ route('siga.pendientes.afectados', '__ID__') }}',
      cambiar: '{{ route('siga.pendientes.cambiar', '__ID__') }}',
      aceptarNombre: '{{ route('siga.pendientes.aceptarNombre', '__ID__') }}',
      syncEjecutar: '{{ route('siga.sync.ejecutar') }}',
      syncEstado: '{{ route('siga.sync.estado') }}',
    };
  </script>
  @vite(['resources/js/vendors/index.js', 'resources/js/pages/siga/pendientes.js'])
@endsection
