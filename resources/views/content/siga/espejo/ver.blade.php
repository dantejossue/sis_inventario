@extends('layouts/contentNavbarLayout')

@section('title', 'Espejo SIGA ' . $fila->codigo_activo . ' - OTI')

@php
  use App\Support\EstadoSiga;

  // Misma normalización que siga:sync (mayúsculas, sin tildes ni espacios de más).
  $normalizar = [\App\Services\Siga\SigaCorrespondenceResolver::class, 'normalizar'];
  $igual = fn($a, $b) => $a !== null && $b !== null && $normalizar($a) === $normalizar($b);
@endphp

@section('content')

  <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4">
    <div>
      <h4 class="fw-bold mb-1">
        <span class="text-muted fw-light">Integración SIGA / <a href="{{ route('siga.espejo.index') }}">Espejo SIGA</a> /</span>
        {{ $fila->codigo_activo }}
      </h4>
      <p class="text-muted mb-0">{{ $fila->descripcion ?: $fila->nombre_item }}</p>
    </div>
    <a href="{{ url()->previous() !== url()->current() ? url()->previous() : route('siga.espejo.index') }}" class="btn btn-outline-secondary btn-sm">
      <i class="bx bx-arrow-back me-1"></i> Volver
    </a>
  </div>

  <div class="row g-4">
    {{-- Lo que dice SIGA --}}
    <div class="col-xl-8">
      <div class="row g-4">
        @foreach ($grupos as $titulo => $campos)
          <div class="col-md-6">
            <div class="card h-100">
              <div class="card-header border-bottom py-3">
                <h6 class="mb-0 fw-bold">{{ $titulo }}</h6>
              </div>
              <div class="card-body pt-3">
                <dl class="row mb-0 small">
                  @foreach ($campos as [$etiqueta, $valor])
                    <dt class="col-sm-5 fw-normal text-muted">{{ $etiqueta }}</dt>
                    <dd class="col-sm-7 mb-2 {{ $valor === '—' ? 'text-muted' : '' }}">{{ $valor }}</dd>
                  @endforeach
                </dl>
              </div>
            </div>
          </div>
        @endforeach
      </div>
    </div>

    {{-- Cómo lo ve GAPTI --}}
    <div class="col-xl-4">
      <div class="card mb-4">
        <div class="card-header border-bottom py-3">
          <h6 class="mb-0 fw-bold">Cómo lo interpretan las reglas de GAPTI</h6>
        </div>
        <div class="card-body pt-3 small">
          <dl class="row mb-0">
            <dt class="col-5 fw-normal text-muted">Categoría</dt>
            <dd class="col-7 mb-2">
              {{ $interpretacion['categoria'] }}
              <small class="text-muted d-block">por la familia {{ $fila->grupo_bien }}-{{ $fila->familia_bien }}</small>
            </dd>
            <dt class="col-5 fw-normal text-muted">Condición</dt>
            <dd class="col-7 mb-2">{{ $interpretacion['condicion'] }}</dd>
            <dt class="col-5 fw-normal text-muted">Situación</dt>
            <dd class="col-7 mb-0">{{ $interpretacion['situacion'] }}</dd>
          </dl>
        </div>
      </div>

      <div class="card">
        <div class="card-header border-bottom py-3 d-flex justify-content-between align-items-center">
          <h6 class="mb-0 fw-bold">El activo en GAPTI</h6>
          @if ($activo && ! $activo->trashed())
            <a href="{{ route('activos.ver', $activo->id_activo) }}" class="btn btn-sm btn-outline-primary">Ver ficha</a>
          @endif
        </div>
        <div class="card-body pt-3 small">
          @if (! $activo)
            <p class="text-muted mb-0">
              No está registrado en GAPTI. La próxima corrida de <code>siga:sync</code> lo creará si el bien sigue en la copia.
            </p>
          @else
            @if ($activo->trashed())
              <div class="alert alert-secondary py-2 small">Eliminado en GAPTI: la sincronización solo actualiza su snapshot.</div>
            @endif
            <dl class="row mb-0">
              <dt class="col-5 fw-normal text-muted">Código interno</dt>
              <dd class="col-7 mb-2">{{ $activo->codigo_interno }}</dd>

              <dt class="col-5 fw-normal text-muted">Estado SIGA</dt>
              <dd class="col-7 mb-2">
                <span class="badge bg-label-{{ EstadoSiga::COLORES[$activo->estado_siga] ?? 'secondary' }}">{{ EstadoSiga::etiqueta($activo->estado_siga) }}</span>
                @if ($motivoEstado)
                  <small class="text-muted d-block mt-1">{{ $motivoEstado }}</small>
                @endif
              </dd>

              <dt class="col-5 fw-normal text-muted">Categoría</dt>
              <dd class="col-7 mb-2">
                {{ $activo->categoria?->nombre ?? 'Sin categoría' }}
                @if ($activo->categoria && ! $igual($activo->categoria->nombre, $interpretacion['categoria']))
                  <small class="text-warning d-block">La regla diría: {{ $interpretacion['categoria'] }}</small>
                @endif
              </dd>

              <dt class="col-5 fw-normal text-muted">Marca · Modelo</dt>
              <dd class="col-7 mb-2">{{ $activo->marcaModelo() ?: 'Sin marca' }}</dd>

              <dt class="col-5 fw-normal text-muted">Serie</dt>
              <dd class="col-7 mb-2">
                {{ $activo->numero_serie ?: '—' }}
                @if ($activo->numero_serie && $fila->nro_serie && ! $igual($activo->numero_serie, $fila->nro_serie))
                  <small class="text-warning d-block">En SIGA: {{ $fila->nro_serie }}</small>
                @endif
              </dd>

              <dt class="col-5 fw-normal text-muted">Condición · Situación</dt>
              <dd class="col-7 mb-2">{{ $activo->condicionLabel() }} · {{ $activo->situacionLabel() }}</dd>

              <dt class="col-5 fw-normal text-muted">Ubicación</dt>
              <dd class="col-7 mb-2">
                {{ $activo->ubicacion?->nombre ?? 'Sin ubicación' }}
                @if ($activo->ubicacion?->sede)
                  <small class="text-muted d-block">{{ $activo->ubicacion->sede->nombre_sede }}</small>
                @endif
              </dd>

              <dt class="col-5 fw-normal text-muted">Responsable</dt>
              <dd class="col-7 mb-0">{{ $activo->responsable?->nombre_completo ?? 'Sin responsable' }}</dd>
            </dl>
          @endif
        </div>
      </div>
    </div>
  </div>

@endsection
