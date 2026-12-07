{{--
  Pestaña Técnico de la ficha del activo. Las secciones y campos salen del
  perfil técnico de la categoría (App\Support\FichaTecnica\PerfilTecnico).
  Cada sección se edita en su propio panel lateral; el historial muestra lo
  que cambió, quién y cuándo.
  Si el activo está vinculado a un equipo de OCS Inventory, los campos que
  OCS detecta se muestran marcados y no se editan a mano, y aparece la
  sección Componentes (memorias, discos, red…).
  Recibe: $activo, $ficha (FichaTecnica).
--}}
@php
  $secciones = $ficha->secciones();
  $resumen = $ficha->resumen();
  $avance = $ficha->avance();
  $historial = $ficha->historial();
  $ultimoCambio = $historial->first();
  $porcentaje = $avance['total'] ? (int) round(($avance['llenos'] / $avance['total']) * 100) : 0;
  $estadoOperativo = $ficha->tecnico?->estado_operativo ?? \App\Models\ActivoTecnico::estadoOperativoPara($activo->situacion_actual);
  $colorEstado = match ($estadoOperativo) {
      'OPERATIVO' => 'success',
      'DADO_DE_BAJA' => 'secondary',
      'INOPERATIVO', 'PENDIENTE_BAJA' => 'danger',
      default => 'warning',
  };
  $seccionConErrores = session('editar_seccion_tecnica');
  $errores = $errors->getBag('ficha');
  $valorForm = fn($seccion, $campo) => $seccionConErrores === $seccion ? old($campo['clave'], $campo['valor']) : $campo['valor'];
  $ocs = $ficha->ocs();
  $vinculadoOcs = $ocs && $ocs->estado === 'VINCULADO';
  $componentes = $vinculadoOcs ? $ficha->componentes() : [];
  $totalComponentes = array_sum(array_map(fn($g) => count($g['items']), $componentes));
  $detectadoOcs = $vinculadoOcs ? array_filter([
      'Usuario en sesión' => $ficha->tecnico?->usuario_detectado,
      'Fabricante' => $ficha->tecnico?->fabricante_detectado,
      'Modelo' => $ocs->modelo,
      'Placa madre' => $ficha->tecnico?->placa_madre,
      'Serie de la BIOS' => $ficha->tecnico?->serial_bios,
      'Último contacto' => $ocs->ultimo_contacto?->format('d/m/Y H:i'),
  ]) : [];
@endphp

<div class="tab-pane fade" id="tab-tecnico" role="tabpanel">

  {{-- Origen de los datos --}}
  <div class="ficha-origen mb-4">
    @if ($vinculadoOcs)
      <span class="avatar flex-shrink-0">
        <span class="avatar-initial rounded bg-label-info"><i class="bx bx-server"></i></span>
      </span>
      <div class="flex-grow-1 min-w-0">
        <div class="fw-semibold text-heading">Datos de OCS Inventory · equipo «{{ $ocs->nombre }}»</div>
        <small class="text-muted">
          Último inventario: {{ $ocs->ultimo_inventario?->format('d/m/Y H:i') ?? '—' }}.
          Lo marcado con <span class="badge bg-label-info ficha-ocs">OCS</span> se actualiza solo; el resto lo completa TI.
        </small>
      </div>
    @else
      <span class="avatar flex-shrink-0">
        <span class="avatar-initial rounded bg-label-secondary"><i class="bx bx-edit-alt"></i></span>
      </span>
      <div class="flex-grow-1 min-w-0">
        <div class="fw-semibold text-heading">Registro manual</div>
        <small class="text-muted">
          @if ($ultimoCambio)
            Último cambio: {{ $ultimoCambio['fecha']->format('d/m/Y H:i') }} por {{ $ultimoCambio['usuario'] }}.
          @else
            Aún no se registran datos técnicos.
          @endif
          TI completa cada sección.
          @if ($ocs)
            Hay un equipo de OCS asociado sin vincular («{{ $ocs->nombre }}»): revísalo en la bandeja de OCS.
          @endif
        </small>
      </div>
    @endif
    <div class="d-flex flex-wrap align-items-center gap-2">
      <span class="badge bg-label-primary d-inline-flex align-items-center gap-1">
        <i class="bx {{ \App\Support\FichaTecnica\PerfilTecnico::icono($ficha->perfil) }}"></i>
        Perfil {{ $ficha->nombrePerfil() }}
      </span>
      @if ($vinculadoOcs)
        <form method="POST" action="{{ route('activos.ocs.actualizar', $activo->id_activo) }}" class="js-ocs-actualizar">
          @csrf
          <button type="submit" class="btn btn-sm btn-outline-info" title="Volver a leer este equipo en OCS">
            <i class="bx bx-sync me-1"></i> Actualizar ahora
          </button>
        </form>
      @endif
      <a href="{{ route('activos.ficha-tecnica.imprimir', $activo->id_activo) }}" target="_blank" rel="noopener"
        class="btn btn-sm btn-outline-secondary">
        <i class="bx bx-printer me-1"></i> Imprimir / PDF
      </a>
    </div>
  </div>

  @if ($ficha->sinPerfil)
    <div class="alert alert-warning small d-flex gap-2" role="alert">
      <i class="bx bx-info-circle mt-1"></i>
      <span>La categoría de este activo ya no tiene perfil técnico. Se muestran los datos registrados con el perfil de cómputo;
        puedes asignarle un perfil en Catálogos › Categorías.</span>
    </div>
  @endif

  <div class="row g-4">

    {{-- Menú de secciones --}}
    <div class="col-lg-3">
      <div class="nav nav-pills ficha-subnav" role="tablist" aria-label="Secciones de la ficha técnica">
        <button type="button" class="nav-link active" data-bs-toggle="pill" data-bs-target="#tec-resumen"
          data-seccion="resumen" role="tab">
          <i class="bx bx-grid-alt"></i>
          <span class="ficha-subnav-texto">Resumen</span>
        </button>
        @foreach ($secciones as $s)
          <button type="button" class="nav-link" data-bs-toggle="pill" data-bs-target="#tec-{{ $s['clave'] }}"
            data-seccion="{{ $s['clave'] }}" role="tab">
            <i class="bx {{ $s['icono'] }}"></i>
            <span class="ficha-subnav-texto">{{ $s['titulo'] }}</span>
            @if ($s['llenos'] === $s['total'])
              <i class="bx bx-check-circle text-success ficha-subnav-estado" title="Completa"></i>
            @else
              <span class="ficha-subnav-estado" title="{{ $s['llenos'] }} de {{ $s['total'] }} datos">{{ $s['llenos'] }}/{{ $s['total'] }}</span>
            @endif
          </button>
        @endforeach
        @if ($componentes)
          <button type="button" class="nav-link" data-bs-toggle="pill" data-bs-target="#tec-componentes"
            data-seccion="componentes" role="tab">
            <i class="bx bx-memory-card"></i>
            <span class="ficha-subnav-texto">Componentes</span>
            <span class="ficha-subnav-estado" title="Detectados por OCS">{{ $totalComponentes }}</span>
          </button>
        @endif
        <button type="button" class="nav-link" data-bs-toggle="pill" data-bs-target="#tec-historial"
          data-seccion="historial" role="tab">
          <i class="bx bx-history"></i>
          <span class="ficha-subnav-texto">Historial</span>
          @if ($historial->isNotEmpty())
            <span class="ficha-subnav-estado">{{ $historial->count() }}</span>
          @endif
        </button>
      </div>
    </div>

    {{-- Contenido --}}
    <div class="col-lg-9">
      <div class="tab-content p-0 shadow-none bg-transparent">

        {{-- Resumen --}}
        <div class="tab-pane fade show active" id="tec-resumen" role="tabpanel">
          <div class="row g-3 mb-4">
            @foreach ($resumen as $dato)
              <div class="col-sm-6 col-xl-3">
                <div class="ficha-kpi">
                  <span class="ficha-kpi-label">{{ $dato['label'] }}</span>
                  @if ($dato['texto'])
                    <strong class="ficha-kpi-valor">{{ $dato['texto'] }}</strong>
                  @else
                    <span class="ficha-kpi-vacio">Sin registrar</span>
                  @endif
                </div>
              </div>
            @endforeach
          </div>

          <div class="row g-4">
            <div class="col-md-7">
              <div class="section-card">
                <div class="section-card-header d-flex justify-content-between align-items-center">
                  <h6 class="mb-0 fw-bold">Avance de la ficha</h6>
                  <small class="text-muted">{{ $avance['llenos'] }} de {{ $avance['total'] }} datos</small>
                </div>
                <div class="section-card-body">
                  <div class="progress mb-4" style="height: 8px" role="progressbar" aria-label="Avance de la ficha técnica"
                    aria-valuenow="{{ $porcentaje }}" aria-valuemin="0" aria-valuemax="100">
                    <div class="progress-bar" style="width: {{ $porcentaje }}%"></div>
                  </div>
                  <div class="data-list">
                    @foreach ($secciones as $s)
                      <div class="data-list-item">
                        <span class="d-flex align-items-center gap-2">
                          <i class="bx {{ $s['icono'] }}"></i>{{ $s['titulo'] }}
                        </span>
                        @if ($s['llenos'] === $s['total'])
                          <span class="badge bg-label-success">Completa</span>
                        @elseif ($s['editables'] === 0)
                          <span class="badge bg-label-info" title="La llena OCS Inventory">{{ $s['llenos'] }} de {{ $s['total'] }} · OCS</span>
                        @elseif ($s['llenos'] === 0)
                          <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="offcanvas"
                            data-bs-target="#editar-{{ $s['clave'] }}">Registrar</button>
                        @else
                          <button type="button" class="btn btn-sm btn-text-primary" data-bs-toggle="offcanvas"
                            data-bs-target="#editar-{{ $s['clave'] }}">{{ $s['llenos'] }} de {{ $s['total'] }} · Completar</button>
                        @endif
                      </div>
                    @endforeach
                  </div>
                </div>
              </div>
            </div>
            <div class="col-md-5 d-flex flex-column gap-4">
              <div class="section-card {{ $detectadoOcs ? 'h-auto' : '' }}">
                <div class="section-card-header">
                  <h6 class="mb-0 fw-bold">Estado operativo</h6>
                </div>
                <div class="section-card-body">
                  <span class="badge bg-label-{{ $colorEstado }} fs-6 mb-2">{{ ucfirst(mb_strtolower(str_replace('_', ' ', $estadoOperativo))) }}</span>
                  <p class="text-muted small mb-0">Se actualiza solo con la situación del activo y sus mantenimientos.</p>
                </div>
              </div>
              @if ($detectadoOcs)
                <div class="section-card h-auto">
                  <div class="section-card-header">
                    <h6 class="mb-0 fw-bold"><i class="bx bx-server me-1"></i> Detectado por OCS</h6>
                  </div>
                  <div class="section-card-body py-2">
                    <div class="data-list">
                      @foreach ($detectadoOcs as $label => $texto)
                        <div class="data-list-item">
                          <span>{{ $label }}</span>
                          <strong class="text-break">{{ $texto }}</strong>
                        </div>
                      @endforeach
                    </div>
                  </div>
                </div>
              @endif
            </div>
          </div>
        </div>

        {{-- Secciones --}}
        @foreach ($secciones as $s)
          <div class="tab-pane fade" id="tec-{{ $s['clave'] }}" role="tabpanel">
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
              <div>
                <h5 class="mb-1">{{ $s['titulo'] }}</h5>
                <p class="text-muted small mb-0">{{ $s['ayuda'] }}</p>
              </div>
              @if ($s['editables'] === 0)
                <span class="badge bg-label-info"><i class="bx bx-lock-alt me-1"></i> La llena OCS Inventory</span>
              @elseif ($s['llenos'] > 0)
                <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="offcanvas"
                  data-bs-target="#editar-{{ $s['clave'] }}">
                  <i class="bx bx-edit-alt me-1"></i> Editar sección
                </button>
              @endif
            </div>

            @if ($s['llenos'] === 0)
              <div class="ficha-vacia">
                <span class="avatar avatar-lg mb-3">
                  <span class="avatar-initial rounded-circle bg-label-secondary"><i class="bx {{ $s['icono'] }} fs-3"></i></span>
                </span>
                <h6 class="mb-1">Sin datos de {{ mb_strtolower($s['titulo']) }}</h6>
                @if ($s['editables'] === 0)
                  <p class="text-muted small mb-0">OCS Inventory aún no informa estos datos.</p>
                @else
                  <p class="text-muted small mb-3">{{ $s['ayuda'] }}</p>
                  <button type="button" class="btn btn-primary" data-bs-toggle="offcanvas" data-bs-target="#editar-{{ $s['clave'] }}">
                    <i class="bx bx-plus me-1"></i> Registrar {{ mb_strtolower($s['titulo']) }}
                  </button>
                @endif
              </div>
            @else
              <div class="section-card">
                <div class="section-card-body py-2">
                  <div class="data-list">
                    @foreach ($s['campos'] as $campo)
                      <div class="data-list-item">
                        <span>{{ $campo['label'] }}</span>
                        <span class="d-inline-flex align-items-center gap-2 text-end">
                          @if ($campo['texto'] !== null)
                            <strong class="{{ $campo['tipo'] === 'texto_largo' ? 'text-wrap fw-normal' : '' }}">{{ $campo['texto'] }}</strong>
                          @else
                            <span class="text-muted">—</span>
                          @endif
                          @if ($campo['ocs'])
                            <span class="badge bg-label-info ficha-ocs" title="Detectado por OCS Inventory">OCS</span>
                          @endif
                        </span>
                      </div>
                    @endforeach
                  </div>
                </div>
              </div>
            @endif
          </div>
        @endforeach

        {{-- Componentes (OCS) --}}
        @if ($componentes)
          <div class="tab-pane fade" id="tec-componentes" role="tabpanel">
            <h5 class="mb-1">Componentes</h5>
            <p class="text-muted small mb-3">Detectados por OCS Inventory en el último inventario del equipo.</p>
            @foreach ($componentes as $tipo => $grupo)
              @php $columnas = \App\Services\Ocs\InventarioOcs::ordenarColumnas($tipo, collect($grupo['items'])->flatMap(fn($d) => array_keys($d))->unique()->values()->all()); @endphp
              <div class="section-card mb-4">
                <div class="section-card-header d-flex justify-content-between align-items-center">
                  <h6 class="mb-0 fw-bold">{{ $grupo['titulo'] }}</h6>
                  <span class="badge bg-label-secondary">{{ count($grupo['items']) }}</span>
                </div>
                <div class="table-responsive">
                  <table class="table table-sm mb-0 ficha-componentes">
                    <thead>
                      <tr>
                        @foreach ($columnas as $col)
                          <th>{{ $col }}</th>
                        @endforeach
                      </tr>
                    </thead>
                    <tbody>
                      @foreach ($grupo['items'] as $item)
                        <tr>
                          @foreach ($columnas as $col)
                            <td class="{{ in_array($col, ['Serie', 'MAC', 'IP', 'Firmware'], true) ? 'font-monospace' : '' }}">{{ $item[$col] ?? '—' }}</td>
                          @endforeach
                        </tr>
                      @endforeach
                    </tbody>
                  </table>
                </div>
              </div>
            @endforeach
          </div>
        @endif

        {{-- Historial --}}
        <div class="tab-pane fade" id="tec-historial" role="tabpanel">
          <h5 class="mb-1">Historial técnico</h5>
          <p class="text-muted small mb-3">Cada cambio en la ficha: qué dato, valor anterior y nuevo, quién y cuándo.</p>
          @forelse ($historial as $h)
            <div class="ficha-historial-item">
              <div class="d-flex flex-wrap justify-content-between gap-2 mb-2">
                <span class="fw-semibold text-heading">
                  @if ($h['ocs'])
                    <i class="bx bx-server text-info me-1"></i>Actualizado por OCS Inventory
                  @else
                    {{ $h['seccion'] }}
                  @endif
                </span>
                <small class="text-muted">{{ $h['fecha']->format('d/m/Y H:i') }} · {{ $h['usuario'] }}</small>
              </div>
              <ul class="list-unstyled mb-0 small">
                @foreach ($h['cambios'] as $c)
                  <li class="mb-1">
                    <span class="text-muted">{{ $c['label'] }}:</span>
                    <span class="{{ $c['antes'] === null ? 'text-muted' : 'text-decoration-line-through text-muted' }}">{{ $c['antes'] ?? 'vacío' }}</span>
                    <i class="bx bx-right-arrow-alt align-middle"></i>
                    <span class="{{ $c['despues'] === null ? 'text-muted' : 'fw-semibold' }}">{{ $c['despues'] ?? 'vacío' }}</span>
                  </li>
                @endforeach
              </ul>
            </div>
          @empty
            <div class="ficha-vacia">
              <span class="avatar avatar-lg mb-3">
                <span class="avatar-initial rounded-circle bg-label-secondary"><i class="bx bx-history fs-3"></i></span>
              </span>
              <h6 class="mb-1">Sin cambios registrados</h6>
              <p class="text-muted small mb-0">Aquí aparecerá cada dato que se registre o corrija en la ficha.</p>
            </div>
          @endforelse
        </div>

      </div>
    </div>
  </div>

  {{-- Paneles de edición, uno por sección --}}
  @foreach (array_filter($secciones, fn($s) => $s['editables'] > 0) as $s)
    <div class="offcanvas offcanvas-end ficha-editor" tabindex="-1" id="editar-{{ $s['clave'] }}"
      aria-labelledby="editar-{{ $s['clave'] }}-titulo">
      <div class="offcanvas-header border-bottom">
        <div>
          <h5 class="offcanvas-title mb-1" id="editar-{{ $s['clave'] }}-titulo">{{ $s['titulo'] }}</h5>
          <small class="text-muted">{{ $s['ayuda'] }}</small>
        </div>
        <button type="button" class="btn-close text-reset" data-bs-dismiss="offcanvas" aria-label="Cerrar"></button>
      </div>
      <form method="POST" action="{{ route('activos.ficha-tecnica.update', [$activo->id_activo, $s['clave']]) }}"
        class="d-flex flex-column flex-grow-1 overflow-hidden" novalidate>
        @csrf
        @method('PUT')
        <div class="offcanvas-body d-flex flex-column gap-4">
          @foreach ($s['campos'] as $campo)
            @php
              $id = "tec-{$s['clave']}-{$campo['clave']}";
              $valor = $valorForm($s['clave'], $campo);
              $def = $campo['def'];
              $invalido = $seccionConErrores === $s['clave'] && $errores->has($campo['clave']);
            @endphp
            <div>
              <label class="form-label" for="{{ $id }}">{{ $campo['label'] }}</label>
              @if ($campo['ocs'])
                <input type="text" class="form-control" id="{{ $id }}" value="{{ $campo['texto'] ?? '' }}" placeholder="Sin dato en OCS" disabled>
                <div class="form-text"><i class="bx bx-lock-alt"></i> Lo llena OCS Inventory; no se edita a mano.</div>
              @else
              @switch($campo['tipo'])
                @case('opcion')
                  <select class="form-select {{ $invalido ? 'is-invalid' : '' }}" id="{{ $id }}" name="{{ $campo['clave'] }}">
                    <option value="">Sin especificar</option>
                    @foreach ($def['opciones'] as $clave => $texto)
                      <option value="{{ $clave }}" @selected((string) $valor === (string) $clave)>{{ $texto }}</option>
                    @endforeach
                  </select>
                @break

                @case('si_no')
                  @php $actual = $valor === null || $valor === '' ? '' : ((bool) $valor ? '1' : '0'); @endphp
                  <div class="btn-group w-100" role="group" aria-label="{{ $campo['label'] }}">
                    @foreach (['1' => 'Sí', '0' => 'No', '' => 'Sin especificar'] as $opcion => $texto)
                      <input type="radio" class="btn-check" name="{{ $campo['clave'] }}" id="{{ $id }}-{{ $opcion === '' ? 'nd' : $opcion }}"
                        value="{{ $opcion }}" autocomplete="off" @checked($actual === (string) $opcion)>
                      <label class="btn btn-outline-secondary" for="{{ $id }}-{{ $opcion === '' ? 'nd' : $opcion }}">{{ $texto }}</label>
                    @endforeach
                  </div>
                @break

                @case('numero')
                  <div class="input-group {{ $invalido ? 'has-validation' : '' }}">
                    <input type="number" class="form-control {{ $invalido ? 'is-invalid' : '' }}" id="{{ $id }}"
                      name="{{ $campo['clave'] }}" value="{{ $valor }}" min="{{ $def['min'] ?? 0 }}" max="{{ $def['max'] ?? '' }}" step="1" inputmode="numeric">
                    @isset($def['unidad'])
                      <span class="input-group-text">{{ $def['unidad'] }}</span>
                    @endisset
                  </div>
                @break

                @case('fecha')
                  <input type="date" class="form-control {{ $invalido ? 'is-invalid' : '' }}" id="{{ $id }}"
                    name="{{ $campo['clave'] }}" value="{{ $valor }}" max="{{ now()->toDateString() }}">
                @break

                @case('texto_largo')
                  <textarea class="form-control {{ $invalido ? 'is-invalid' : '' }}" id="{{ $id }}" name="{{ $campo['clave'] }}"
                    rows="4" maxlength="{{ $def['max'] ?? 1000 }}">{{ $valor }}</textarea>
                @break

                @default
                  <input type="text" class="form-control {{ $invalido ? 'is-invalid' : '' }}" id="{{ $id }}"
                    name="{{ $campo['clave'] }}" value="{{ $valor }}" maxlength="{{ $def['max'] ?? 255 }}"
                    @isset($def['ejemplo']) placeholder="Ej. {{ $def['ejemplo'] }}" @endisset>
              @endswitch
              @endif
              @if ($invalido)
                <div class="invalid-feedback d-block">{{ $errores->first($campo['clave']) }}</div>
              @endif
            </div>
          @endforeach
        </div>
        <div class="border-top p-4 d-flex justify-content-end gap-2">
          <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="offcanvas">Cancelar</button>
          <button type="submit" class="btn btn-primary"><i class="bx bx-save me-1"></i> Guardar</button>
        </div>
      </form>
    </div>
  @endforeach

</div>
