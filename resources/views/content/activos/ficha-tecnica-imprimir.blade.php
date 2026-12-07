@php
  use App\Support\FichaTecnica\PerfilTecnico;
  $secciones = $ficha->secciones();
  $marcaModelo = $activo->marcaModelo();
  $estadoOperativo = $ficha->tecnico?->estado_operativo ?? \App\Models\ActivoTecnico::estadoOperativoPara($activo->situacion_actual);
  $legible = fn($v) => $v ? ucfirst(mb_strtolower(str_replace('_', ' ', (string) $v))) : null;
  $usuario = auth()->user();
  $identificacion = [
      'Código patrimonial' => $activo->codigo_patrimonial,
      'Código interno' => $activo->codigo_interno,
      'Categoría' => $activo->categoria?->nombre,
      'Marca y modelo' => $marcaModelo ?: null,
      'Número de serie' => $activo->numero_serie,
      'Situación' => $activo->situacionLabel(),
      'Condición' => $activo->condicionLabel(),
      'Estado operativo' => $legible($estadoOperativo),
      'Ubicación' => $rutaUbicacion,
      'Responsable' => $activo->responsable?->nombre_completo,
  ];
@endphp
<!DOCTYPE html>
<html lang="es">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Ficha técnica {{ $activo->codigo_patrimonial ?: $activo->codigo_interno }} — OTI UNDC</title>
  <style>
    * { box-sizing: border-box; }

    @page { size: A4; margin: 14mm 14mm 16mm; }

    body {
      margin: 0;
      background: #eceef1;
      font-family: 'Segoe UI', Roboto, Arial, sans-serif;
      font-size: 10.5pt;
      color: #2b2c40;
    }

    .toolbar {
      position: sticky;
      top: 0;
      display: flex;
      align-items: center;
      gap: .75rem;
      padding: .8rem 1.25rem;
      background: #fff;
      border-bottom: 1px solid #e0e0e6;
    }

    .toolbar .titulo { flex: 1; font-weight: 600; }

    .toolbar button {
      font: inherit;
      padding: .5rem 1rem;
      border-radius: .375rem;
      border: 1px solid #c9ced4;
      background: #fff;
      cursor: pointer;
    }

    .toolbar button.primario { background: #696cff; border-color: #696cff; color: #fff; }

    .hoja {
      width: 210mm;
      min-height: 297mm;
      margin: 1.5rem auto;
      padding: 14mm;
      background: #fff;
      box-shadow: 0 2px 10px rgba(0, 0, 0, .08);
    }

    header {
      display: flex;
      align-items: center;
      gap: 12px;
      padding-bottom: 10px;
      border-bottom: 2px solid #2b2c40;
      margin-bottom: 14px;
    }

    header img { height: 52px; }
    header .org { flex: 1; }
    header .org strong { display: block; font-size: 12pt; }
    header .org span { color: #555; font-size: 9pt; }
    header .doc { text-align: right; }
    header .doc strong { display: block; font-size: 13pt; }
    header .doc span { font-size: 9pt; color: #555; }

    h2 {
      font-size: 10.5pt;
      text-transform: uppercase;
      letter-spacing: .04em;
      margin: 16px 0 6px;
      padding: 4px 8px;
      background: #f0f1f4;
      border-left: 0;
    }

    table { width: 100%; border-collapse: collapse; }
    td { padding: 5px 8px; border-bottom: 1px solid #e3e5e9; vertical-align: top; }
    td.l { width: 22%; color: #555; }
    td.v { width: 28%; font-weight: 600; }
    td.vacio { color: #999; font-weight: 400; }

    .firmas {
      display: flex;
      gap: 40px;
      margin-top: 48px;
      page-break-inside: avoid;
    }

    .firmas div {
      flex: 1;
      padding-top: 6px;
      border-top: 1px solid #2b2c40;
      text-align: center;
      font-size: 9pt;
    }

    footer {
      margin-top: 24px;
      font-size: 8.5pt;
      color: #666;
      text-align: right;
    }

    section { page-break-inside: avoid; }

    @media print {
      body { background: #fff; }
      .toolbar { display: none; }
      .hoja { width: auto; min-height: 0; margin: 0; padding: 0; box-shadow: none; }
    }
  </style>
</head>

<body>
  <div class="toolbar">
    <span class="titulo">Ficha técnica · vista de impresión</span>
    <button type="button" onclick="window.close()">Cerrar</button>
    <button type="button" class="primario" onclick="window.print()">Imprimir / Guardar PDF</button>
  </div>

  <main class="hoja">
    <header>
      <img src="{{ asset('assets/img/undc/escudo-undc.png') }}" alt="Escudo UNDC">
      <div class="org">
        <strong>Universidad Nacional de Cañete</strong>
        <span>Oficina de Tecnologías de la Información · OTI</span>
      </div>
      <div class="doc">
        <strong>Ficha técnica</strong>
        <span>Perfil {{ $ficha->nombrePerfil() }}</span>
      </div>
    </header>

    <section>
      <h2>Identificación del activo</h2>
      <table>
        @foreach (array_chunk($identificacion, 2, true) as $par)
          <tr>
            @foreach ($par as $label => $valor)
              <td class="l">{{ $label }}</td>
              <td class="v {{ $valor ? '' : 'vacio' }}">{{ $valor ?: '—' }}</td>
            @endforeach
            @if (count($par) === 1)
              <td class="l"></td><td class="v"></td>
            @endif
          </tr>
        @endforeach
      </table>
    </section>

    @foreach ($secciones as $s)
      <section>
        <h2>{{ $s['titulo'] }}</h2>
        <table>
          @foreach (array_chunk($s['campos'], 2) as $par)
            <tr>
              @foreach ($par as $campo)
                <td class="l">{{ $campo['label'] }}</td>
                <td class="v {{ $campo['texto'] === null ? 'vacio' : '' }}" @if ($campo['tipo'] === 'texto_largo' && count($par) === 1) colspan="3" @endif>{{ $campo['texto'] ?? '—' }}</td>
              @endforeach
              @if (count($par) === 1 && $par[0]['tipo'] !== 'texto_largo')
                <td class="l"></td><td class="v"></td>
              @endif
            </tr>
          @endforeach
        </table>
      </section>
    @endforeach

    <div class="firmas">
      <div>Técnico de TI</div>
      <div>Responsable del activo</div>
    </div>

    <footer>
      Generado en GAPTI el {{ now()->format('d/m/Y H:i') }}
      @if ($usuario)
        por {{ $usuario->colaborador?->nombre_completo ?: $usuario->nombre_usuario }}
      @endif
      @if ($ultimoCambio)
        · Último cambio en la ficha: {{ $ultimoCambio['fecha']->format('d/m/Y H:i') }}
      @endif
    </footer>
  </main>
</body>

</html>
