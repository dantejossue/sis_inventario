@extends('layouts/contentNavbarLayout')

@section('title', 'OCS Inventory - OTI')

@php
  use App\Models\OcsEquipo;
  $estadoBadge = ['VINCULADO' => 'success', 'SIN_VINCULAR' => 'warning', 'SERIE_DISTINTA' => 'danger', 'IGNORADO' => 'secondary'];
  $pendientes = ($conteos['SIN_VINCULAR'] ?? 0) + ($conteos['SERIE_DISTINTA'] ?? 0);
  $pestanas = [
      'PENDIENTES' => ['Por revisar', $pendientes, 'warning'],
      'VINCULADO' => ['Vinculados', $conteos['VINCULADO'] ?? 0, 'success'],
      'IGNORADO' => ['Ignorados', $conteos['IGNORADO'] ?? 0, 'secondary'],
      'TODOS' => ['Todos', $conteos->sum(), 'primary'],
  ];
  $estadoSync = [
      'COMPLETADO' => ['success', 'Correcta'],
      'COMPLETADO_CON_OBSERVACIONES' => ['warning', 'Con observaciones'],
      'ERROR' => ['danger', 'Falló'],
      'INICIADO' => ['info', 'En curso'],
  ];
  $codigoActivo = fn($a) => $a ? ($a->codigo_patrimonial ?: $a->codigo_interno) : null;
  $fecha = fn($f) => $f ? \Illuminate\Support\Carbon::parse($f)->format('d/m/Y H:i') : '—';
@endphp

@section('content')

  <div class="row g-4 mb-4 align-items-start">
    <div class="col-xl-8">
      <h4 class="fw-bold mb-1">
        <span class="text-muted fw-light">Operaciones y Soporte /</span> OCS Inventory
      </h4>
      <p class="text-muted mb-1">
        Equipos que reportan su inventario a OCS. Los vinculados llenan solos la ficha técnica de su activo
        (hardware, sistema, red y componentes). OCS nunca cambia la ubicación, el responsable ni la situación.
      </p>
      <a class="small" data-bs-toggle="collapse" href="#ayudaOcs" role="button" aria-expanded="false" aria-controls="ayudaOcs">
        <i class="bx bx-help-circle"></i> ¿Cómo se vincula un equipo?
      </a>
      <div class="collapse" id="ayudaOcs">
        <ul class="small text-muted mt-2 mb-0 ps-3">
          <li>Al instalar el agente, el técnico escribe en OCS el <strong>código patrimonial</strong> del equipo (campo CodPatrimonial). Con ese código GAPTI encuentra el activo.</li>
          <li>Además se compara la <strong>serie de la BIOS</strong> con la serie del activo. Si no coinciden, el equipo queda en <strong>Serie distinta</strong> y no se vincula: puede ser una etiqueta cruzada o un dato mal escrito. Corrige el código en OCS o la serie en GAPTI, o vincúlalo a mano si es correcto.</li>
          <li><strong>Sin vincular:</strong> el equipo no tiene código en OCS o el código no existe en GAPTI. Si su serie coincide con un activo, aparece como sugerencia.</li>
          <li>Lo que decidas aquí (vincular, desvincular o ignorar) se respeta en las siguientes sincronizaciones. <strong>Volver a automático</strong> deshace esa decisión.</li>
          <li>Los campos que llena OCS no se editan a mano mientras el equipo esté vinculado; el resto de la ficha (licencias, accesorios, observaciones) sí.</li>
        </ul>
      </div>
    </div>
    <div class="col-xl-4">
      <div class="card shadow-none border">
        <div class="card-body small">
          <div class="d-flex justify-content-between gap-2 mb-1">
            <span class="text-muted">Última sincronización</span>
            <span class="text-end">
              <span class="fw-semibold">{{ $fecha($ultima?->fecha_sincronizacion) }}</span>
              @if ($ultima)
                @php [$color, $texto] = $estadoSync[$ultima->estado] ?? ['secondary', $ultima->estado]; @endphp
                <span class="badge bg-label-{{ $color }} ms-1">{{ $texto }}</span>
              @endif
            </span>
          </div>
          @if ($ultima)
            <div class="text-muted mb-1">
              {{ $ultima->total_detectados }} revisados · {{ $ultima->total_actualizados }} fichas con cambios
            </div>
            @if ($ultima->observaciones)
              <div class="text-{{ $ultima->estado === 'ERROR' ? 'danger' : 'warning' }} mb-1 text-break" style="white-space: pre-line">{{ \Illuminate\Support\Str::limit($ultima->observaciones, 300) }}</div>
            @endif
          @endif
          <div class="d-flex justify-content-between gap-2 mb-3">
            <span class="text-muted">Origen de los datos</span>
            <span class="fw-semibold">{{ $fuente }}</span>
          </div>
          @if ($configurado)
            <form method="POST" action="{{ route('ocs.sincronizar') }}" class="js-form-sync">
              @csrf
              <div class="btn-group w-100">
                <button type="submit" class="btn btn-sm btn-primary">
                  <i class="bx bx-sync me-1"></i> Sincronizar ahora
                </button>
                <button type="button" class="btn btn-sm btn-primary dropdown-toggle dropdown-toggle-split" data-bs-toggle="dropdown" aria-expanded="false">
                  <span class="visually-hidden">Más opciones</span>
                </button>
                <ul class="dropdown-menu dropdown-menu-end">
                  <li>
                    <button type="submit" name="completa" value="1" class="dropdown-item">
                      <i class="bx bx-revision me-1"></i> Revisar todos los equipos
                    </button>
                  </li>
                </ul>
              </div>
              <div class="text-muted mt-2">Solo trae los equipos con inventario nuevo. Se ejecuta sola cada hora cuando está activada en el servidor.</div>
            </form>
          @else
            <div class="alert alert-warning mb-0 py-2">
              Falta configurar la conexión con OCS (OCS_API_URL en el servidor).
            </div>
          @endif
        </div>
      </div>
    </div>
  </div>

  @foreach (['success' => 'success', 'warning' => 'warning', 'error' => 'danger'] as $clave => $color)
    @if (session($clave))
      <div class="alert alert-{{ $color }} alert-dismissible" role="alert">
        {{ session($clave) }}
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Cerrar"></button>
      </div>
    @endif
  @endforeach
  @if ($errors->any())
    <div class="alert alert-danger">{{ $errors->first() }}</div>
  @endif

  <div class="card">
    <div class="card-header border-bottom d-flex flex-wrap justify-content-between align-items-center gap-3">
      <ul class="nav nav-pills flex-wrap gap-1">
        @foreach ($pestanas as $clave => [$label, $total, $color])
          <li class="nav-item">
            <a class="nav-link {{ $estado === $clave ? 'active' : '' }}" style="text-transform: none"
              href="{{ route('ocs.equipos.index', array_filter(['estado' => $clave, 'q' => $buscar])) }}">
              {{ $label }}
              <span class="badge rounded-pill {{ $estado === $clave ? 'bg-white text-primary' : 'bg-label-' . $color }} ms-1">{{ $total }}</span>
            </a>
          </li>
        @endforeach
      </ul>
      <form method="GET" class="d-flex gap-2" style="min-width: 280px">
        <input type="hidden" name="estado" value="{{ $estado }}">
        <input type="search" class="form-control form-control-sm" name="q" value="{{ $buscar }}"
          placeholder="Nombre, código, serie o IP…" aria-label="Buscar equipo">
        <button class="btn btn-sm btn-outline-primary" title="Buscar"><i class="bx bx-search"></i></button>
      </form>
    </div>

    @if ($equipos->isEmpty())
      <div class="card-body text-center text-muted py-6">
        <i class="bx bx-check-circle fs-1 d-block mb-2 text-success"></i>
        @if ($conteos->sum() === 0)
          Aún no se ha sincronizado ningún equipo de OCS.
        @elseif ($estado === 'PENDIENTES')
          No hay equipos por revisar: todos están vinculados o ignorados.
        @else
          No hay equipos en esta lista.
        @endif
      </div>
    @else
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
          <thead>
            <tr>
              <th>Equipo en OCS</th>
              <th>Datos en OCS</th>
              <th>Estado</th>
              <th>Activo en GAPTI</th>
              <th class="text-end">Acciones</th>
            </tr>
          </thead>
          <tbody>
            @foreach ($equipos as $e)
              @php
                $activo = $e->activo ?? $e->activoSugerido;
                $esSugerencia = ! $e->activo && $e->activoSugerido;
              @endphp
              <tr data-id="{{ $e->id_ocs_equipo }}" data-nombre="{{ $e->nombre }}">
                <td>
                  <div class="fw-semibold">{{ $e->nombre ?: 'Sin nombre' }}</div>
                  <small class="text-muted">
                    {{ trim(($e->fabricante ?? '') . ' ' . ($e->modelo ?? '')) ?: 'Modelo no informado' }}
                  </small>
                  <div class="small text-muted">
                    Último inventario: {{ $e->ultimo_inventario?->format('d/m/Y H:i') ?? '—' }}
                  </div>
                </td>
                <td class="small">
                  <div>Código: <strong>{{ $e->codigo_patrimonial ?: '—' }}</strong></div>
                  <div>Serie: <span class="font-monospace">{{ $e->serie ?: '—' }}</span></div>
                  @if ($e->tag)
                    <div class="text-muted">TAG: {{ $e->tag }}</div>
                  @endif
                  @if ($e->ip)
                    <div class="text-muted">IP: {{ $e->ip }}</div>
                  @endif
                </td>
                <td style="max-width: 280px">
                  <span class="badge bg-label-{{ $estadoBadge[$e->estado] ?? 'secondary' }}">{{ OcsEquipo::ESTADOS[$e->estado] ?? $e->estado }}</span>
                  @if ($e->manual)
                    <span class="badge bg-label-dark" title="Decidido a mano: la sincronización no lo cambia">Manual</span>
                  @endif
                  @if ($e->motivo)
                    <div class="small text-muted mt-1">{{ $e->motivo }}</div>
                  @endif
                </td>
                <td class="small">
                  @if ($activo)
                    @if ($esSugerencia)
                      <div class="text-muted"><i class="bx bx-bulb"></i> Sugerido</div>
                    @endif
                    <a href="{{ route('activos.ver', $activo->id_activo) }}#tab-tecnico" class="fw-semibold">{{ $codigoActivo($activo) }}</a>
                    <div class="text-muted">{{ $activo->categoria?->nombre ?? 'Sin categoría' }}</div>
                    <div>Serie: <span class="font-monospace">{{ $activo->numero_serie ?: '—' }}</span></div>
                  @else
                    <span class="text-muted">—</span>
                  @endif
                </td>
                <td class="text-end text-nowrap">
                  @if ($e->estado !== 'VINCULADO' && $esSugerencia)
                    <form method="POST" action="{{ route('ocs.equipos.vincular', $e->id_ocs_equipo) }}" class="d-inline js-confirmar"
                      data-titulo="¿Vincular a {{ $codigoActivo($e->activoSugerido) }}?"
                      data-texto="{{ $e->estado === 'SERIE_DISTINTA' ? 'Las series no coinciden. Vincúlalo solo si comprobaste que es el mismo equipo.' : 'La ficha técnica del activo se llenará con los datos de OCS.' }}">
                      @csrf
                      <input type="hidden" name="id_activo" value="{{ $e->id_activo_sugerido }}">
                      <button class="btn btn-sm {{ $e->estado === 'SERIE_DISTINTA' ? 'btn-outline-danger' : 'btn-success' }}">
                        <i class="bx bx-link me-1"></i> Vincular
                      </button>
                    </form>
                  @endif
                  <div class="dropdown d-inline-block">
                    <button class="btn btn-sm btn-icon btn-text-secondary rounded-pill dropdown-toggle hide-arrow" data-bs-toggle="dropdown" aria-label="Más acciones">
                      <i class="bx bx-dots-vertical-rounded"></i>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end">
                      @if ($e->estado !== 'VINCULADO')
                        <li>
                          <button type="button" class="dropdown-item js-vincular">
                            <i class="bx bx-search me-1"></i> Vincular a otro activo…
                          </button>
                        </li>
                      @else
                        <li>
                          <form method="POST" action="{{ route('ocs.equipos.desvincular', $e->id_ocs_equipo) }}" class="js-confirmar"
                            data-titulo="¿Desvincular «{{ $e->nombre }}»?"
                            data-texto="La ficha conserva los datos, pero deja de actualizarse con OCS y vuelve a ser editable.">
                            @csrf
                            <button class="dropdown-item"><i class="bx bx-unlink me-1"></i> Desvincular</button>
                          </form>
                        </li>
                      @endif
                      @if ($e->estado !== 'IGNORADO')
                        <li>
                          <form method="POST" action="{{ route('ocs.equipos.ignorar', $e->id_ocs_equipo) }}" class="js-confirmar"
                            data-titulo="¿Ignorar «{{ $e->nombre }}»?"
                            data-texto="Úsalo para equipos que no son de la universidad o de prueba. No se volverá a pedir vincularlo.">
                            @csrf
                            <button class="dropdown-item"><i class="bx bx-hide me-1"></i> Ignorar</button>
                          </form>
                        </li>
                      @endif
                      @if ($e->manual)
                        <li>
                          <form method="POST" action="{{ route('ocs.equipos.reevaluar', $e->id_ocs_equipo) }}">
                            @csrf
                            <button class="dropdown-item"><i class="bx bx-reset me-1"></i> Volver a automático</button>
                          </form>
                        </li>
                      @endif
                    </ul>
                  </div>
                </td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
      @if ($equipos->hasPages())
        <div class="card-footer">{{ $equipos->links('pagination::bootstrap-5') }}</div>
      @endif
    @endif
  </div>

  {{-- Vincular a mano --}}
  <div class="modal fade" id="modalVincular" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog" role="document">
      <div class="modal-content">
        <div class="modal-header border-bottom">
          <h5 class="modal-title fw-bold"><i class="bx bx-link me-2"></i>Vincular «<span class="js-nombre"></span>»</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
        </div>
        <form id="formVincular" method="POST">
          @csrf
          <div class="modal-body">
            <label class="form-label" for="vincularActivo">Activo de GAPTI</label>
            <select class="form-select" id="vincularActivo" name="id_activo" required></select>
            <div class="form-text">Busca por código patrimonial, código interno o serie. Los activos ya vinculados a otro equipo aparecen deshabilitados.</div>
          </div>
          <div class="modal-footer border-top">
            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
            <button type="submit" class="btn btn-primary">Vincular</button>
          </div>
        </form>
      </div>
    </div>
  </div>
@endsection

@section('page-script')
  <script>
    window.routes = {
      vincular: '{{ route('ocs.equipos.vincular', '__ID__') }}',
      buscarActivos: '{{ route('ocs.activos.buscar') }}',
    };
  </script>
  @vite(['resources/js/vendors/index.js', 'resources/js/pages/ocs/equipos.js'])
@endsection
