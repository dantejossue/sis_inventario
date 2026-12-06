@extends('layouts/contentNavbarLayout')

@section('title', 'Espejo SIGA - OTI')

@php
  use App\Http\Controllers\SigaEspejoController;
  use App\Support\EstadoSiga;

  $urlVista = fn($v) => route('siga.espejo.index', array_filter(['vista' => $v, 'q' => $buscar]));
@endphp

@section('content')

  <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4">
    <div>
      <h4 class="fw-bold mb-1">
        <span class="text-muted fw-light">Administración del Sistema / Integración SIGA /</span>
        Espejo SIGA
      </h4>
      <p class="text-muted mb-0">
        Los bienes TI tal como están registrados en SIGA, con el nombre de cada código. Es solo consulta: nada de
        aquí cambia un activo de GAPTI.
      </p>
    </div>
    <div class="text-end small">
      <span class="text-muted">Copia de SIGA del:</span>
      <span
        class="fw-semibold">{{ $extraidoEn ? \Illuminate\Support\Carbon::parse($extraidoEn)->format('d/m/Y H:i') : 'aún no extraída' }}</span>
    </div>
  </div>

  <ul class="nav nav-pills flex-wrap gap-2 mb-4">
    @foreach (SigaEspejoController::VISTAS as $v => $etiqueta)
      <li class="nav-item">
        <a class="nav-link {{ $vista === $v ? 'active' : '' }}" href="{{ $urlVista($v) }}">
          {{ $etiqueta }}
          <span
            class="badge rounded-pill {{ $vista === $v ? 'bg-white text-primary' : 'bg-label-secondary' }} ms-1">{{ number_format($conteos[$v]) }}</span>
        </a>
      </li>
    @endforeach
  </ul>

  @if ($vista === 'no_ubicados')
    <div class="alert alert-warning small">
      <i class="bx bx-info-circle me-1"></i>
      Bienes vigentes que SIGA marca como no ubicados (<code>FLAG_UBICA = 0</code>). Probablemente no se encontraron en
      el último inventario físico; está por confirmar con Control Patrimonial.
    </div>
  @endif

  <div class="card mb-4">
    <div class="card-body">
      <form method="GET" class="row g-3 align-items-end">
        <input type="hidden" name="vista" value="{{ $vista }}">
        <div class="col-lg-9 col-md-8">
          <label class="form-label">Buscar</label>
          <input type="text" class="form-control" name="q" value="{{ $buscar }}"
            placeholder="SBN, código SIGA, serie, marca o modelo, ambiente, usuario final (nombre o DNI), centro de costo…">
        </div>
        <div class="col-lg-3 col-md-4 d-flex gap-2">
          <button class="btn btn-primary w-100"><i class="bx bx-search me-1"></i> Buscar</button>
          <a href="{{ route('siga.espejo.index', ['vista' => $vista]) }}" class="btn btn-outline-secondary"
            title="Limpiar búsqueda"><i class="bx bx-reset"></i></a>
        </div>
      </form>
    </div>
  </div>

  <div class="card">
    <div class="card-header border-bottom">
      <h5 class="mb-0">Bienes ({{ number_format($filas->total()) }})</h5>
    </div>
    <div class="table-responsive">
      <table class="table table-hover mb-0 small" id="tablaEspejoSiga">
        <thead>
          <tr>
            <th>SBN</th>
            <th>Bien</th>
            <th>Marca · Modelo</th>
            <th>Serie</th>
            <th>Estado en SIGA</th>
            <th>Ambiente</th>
            <th>Usuario final</th>
            <th>Centro de costo</th>
            <th>En GAPTI</th>
          </tr>
        </thead>
        <tbody>
          @forelse ($filas as $f)
            <tr>
              <td class="text-nowrap">
                <a href="{{ route('siga.espejo.ver', $f->codigo_siga) }}"
                  class="fw-semibold">{{ $f->codigo_activo }}</a>
                <small class="text-muted d-block">{{ $f->codigo_siga }}</small>
              </td>
              <td style="min-width: 180px">
                {{-- {{ $f->familia_nombre ?? '—' }} --}}
                <small class="text-muted d-block">{{ \Illuminate\Support\Str::limit($f->nombre_item, 60) }}</small>
              </td>
              <td>{{ trim(($f->marca_nombre ?? '') . ' · ' . ($f->modelo ?? ''), ' ·') ?: '—' }}</td>
              <td class="text-nowrap">{{ $f->nro_serie ?: '—' }}</td>
              <td class="text-nowrap">
                @if ($f->estado === '2')
                  <span class="badge bg-label-danger">Dado de baja</span>
                @else
                  <span class="badge bg-label-success">Vigente</span>
                @endif
                <small class="d-block text-muted mt-1">
                  {{ $f->estado_actual === 'S' ? 'En uso' : 'Sin uso' }} · {{ $f->estado_conserv_nombre ?? '—' }}
                </small>
                @if ($f->estado === '1' && $f->flag_ubica === '0')
                  <small class="d-block text-warning">No ubicado en inventario</small>
                @endif
                @if ($f->flag_salida === 'S')
                  <small class="d-block text-info">Fuera de la entidad</small>
                @endif
              </td>
              <td style="min-width: 200px">{{ $f->ubicac_fisica ?? '—' }}</td>
              <td style="min-width: 160px">
                {{ $f->empleado_final_nombre ?? '—' }}
                <small class="text-muted d-block">{{ $f->empleado_final }}</small>
              </td>
              <td style="min-width: 160px">{{ $f->centro_costo_nombre ?? '—' }}</td>
              <td class="text-nowrap">
                @if ($f->id_activo && $f->activo_eliminado)
                  <span class="text-muted">Eliminado en GAPTI</span>
                @elseif ($f->id_activo)
                  <a href="{{ route('activos.ver', $f->id_activo) }}">Ver activo</a>
                  <span
                    class="badge bg-label-{{ EstadoSiga::COLORES[$f->estado_siga] ?? 'secondary' }} d-block mt-1">{{ EstadoSiga::etiqueta($f->estado_siga) }}</span>
                @else
                  <span class="text-muted">No registrado</span>
                @endif
              </td>
            </tr>
          @empty
            <tr>
              <td colspan="9" class="text-center text-muted py-4">
                {{ $extraidoEn ? 'Sin bienes para este filtro.' : 'Aún no hay copia de SIGA: ejecuta php artisan siga:extraer.' }}
              </td>
            </tr>
          @endforelse
        </tbody>
      </table>
    </div>
    @if ($filas->hasPages())
      <div class="card-footer">{{ $filas->links('pagination::bootstrap-5') }}</div>
    @endif
  </div>

@endsection
