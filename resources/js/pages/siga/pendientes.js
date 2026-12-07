import $ from 'jquery';
import Swal from 'sweetalert2';
import { initTooltips } from '../../plugins/bootstrap-tooltips';

// Pendientes de conciliación SIGA: asociar a fila existente, crear nueva,
// ignorar o reabrir. La tabla es paginada en el servidor, así que tras cada
// acción se recarga la página para reflejar el nuevo estado.
$(function () {
  $.ajaxSetup({
    headers: { 'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content') }
  });

  initTooltips();

  const HINTS = {
    MODELO: 'Solo se listan modelos de la marca indicada en el contexto.',
    COLABORADOR: 'Busca por número de documento o por nombre.'
  };

  const url = (ruta, id) => window.routes[ruta].replace('__ID__', id);

  let actual = null; // { id, tipo, tipoLabel, valor, contexto }

  function leerFila(btn) {
    const tr = $(btn).closest('tr');
    return {
      id: tr.data('id'),
      tipo: tr.data('tipo'),
      tipoLabel: tr.data('tipo-label'),
      // attr() y no data(): data() convierte "04512" o "1-547" en números.
      valor: tr.attr('data-valor') ?? '',
      contexto: tr.attr('data-contexto') ?? ''
    };
  }

  function pintarCabecera(modal) {
    modal.find('.js-tipo-label').text(actual.tipoLabel);
    modal.find('.js-valor').text(actual.valor);
    modal.find('.js-contexto').text(actual.contexto);
    modal.find('.js-contexto-wrap').toggleClass('d-none', !actual.contexto);
  }

  function toastYRecargar(mensaje) {
    Swal.mixin({ toast: true, position: 'top-end', showConfirmButton: false, timer: 1800, timerProgressBar: true })
      .fire({ icon: 'success', title: mensaje })
      .then(() => window.location.reload());
  }

  function errorGenerico(xhr, texto) {
    Swal.fire({ icon: 'error', title: 'Oops...', text: xhr.responseJSON?.message ?? texto });
  }

  function cargando(btn, activo) {
    btn.prop('disabled', activo);
    btn.find('.spinner-border').toggleClass('d-none', !activo);
  }

  // ─── Asociar a fila existente ──────────────────────────────────────────────
  const modalAsociar = $('#modalAsociar');
  const formAsociar = $('#formAsociar');
  const selDestino = $('#asociar_id_destino');
  const btnAsociar = $('#btnAsociar');

  // El mismo modal sirve para asociar un pendiente y para cambiar una asociación hecha por error.
  let cambiando = false;

  function abrirModalAsociar(btn, modoCambiar) {
    actual = leerFila(btn);
    cambiando = modoCambiar;
    pintarCabecera(modalAsociar);
    modalAsociar.find('.js-titulo-asociar').toggleClass('d-none', modoCambiar);
    modalAsociar.find('.js-titulo-cambiar').toggleClass('d-none', !modoCambiar);
    modalAsociar.find('.js-cambiar').addClass('d-none');
    modalAsociar.find('.js-boton-texto').text(modoCambiar ? 'Cambiar' : 'Asociar');
    $('#cambiar_aplicar').prop('checked', true);
    modalAsociar.find('.js-hint-contexto').text(HINTS[actual.tipo] ?? '');
    modalAsociar.find('.js-error').text('');

    if (selDestino.hasClass('select2-hidden-accessible')) {
      selDestino.select2('destroy');
    }
    selDestino.empty();
    selDestino.select2({
      width: '100%',
      dropdownParent: modalAsociar,
      placeholder: 'Buscar…',
      language: { noResults: () => 'Sin resultados', searching: () => 'Buscando…' },
      ajax: {
        url: url('opciones', actual.id),
        delay: 250,
        data: params => ({ q: params.term ?? '' }),
        processResults: data => data
      }
    });

    if (modoCambiar) {
      $.get(url('afectados', actual.id)).done(res => {
        modalAsociar.find('.js-destino-actual').text(res.destino ?? '—');
        modalAsociar.find('.js-cambiar').not('.js-aplicar-wrap').removeClass('d-none');
        modalAsociar.find('.js-total').text(res.total);
        modalAsociar.find('.js-aplicar-wrap').toggleClass('d-none', res.total === 0);
        modalAsociar.find('.js-hint-marca').toggleClass('d-none', actual.tipo !== 'MARCA');
      });
    }

    modalAsociar.modal('show');
  }

  $('#tablaPendientesSiga').on('click', '.btn-asociar', function () {
    abrirModalAsociar(this, false);
  });

  $('#tablaPendientesSiga').on('click', '.btn-cambiar', function () {
    abrirModalAsociar(this, true);
  });

  formAsociar.on('submit', function (e) {
    e.preventDefault();
    modalAsociar.find('.js-error').text('');
    cargando(btnAsociar, true);

    const aplicar = cambiando && !modalAsociar.find('.js-aplicar-wrap').hasClass('d-none') && $('#cambiar_aplicar').is(':checked');

    $.ajax({
      url: url(cambiando ? 'cambiar' : 'asociar', actual.id),
      type: 'POST',
      data: cambiando ? { id_destino: selDestino.val(), aplicar: aplicar ? 1 : 0 } : { id_destino: selDestino.val() },
      success(res) {
        cargando(btnAsociar, false);
        modalAsociar.modal('hide');
        toastYRecargar(res.message);
      },
      error(xhr) {
        cargando(btnAsociar, false);
        const errors = xhr.responseJSON?.errors;
        if (xhr.status === 422 && errors) {
          modalAsociar.find('.js-error[data-campo="id_destino"]').text(errors.id_destino?.[0] ?? '');
          return;
        }
        errorGenerico(xhr, 'No se pudo asociar el valor.');
      }
    });
  });

  // ─── Crear fila nueva ──────────────────────────────────────────────────────
  const modalCrear = $('#modalCrear');
  const formCrear = $('#formCrear');
  const btnCrear = $('#btnCrear');

  function limpiarErroresCrear() {
    formCrear.find('.is-invalid').removeClass('is-invalid');
    formCrear.find('.invalid-feedback').text('');
  }

  $('#tablaPendientesSiga').on('click', '.btn-crear', function () {
    actual = leerFila(this);
    formCrear.trigger('reset');
    limpiarErroresCrear();
    pintarCabecera(modalCrear);

    // Solo se muestran (y envían) los campos del tipo actual.
    formCrear.find('.campos-tipo').each(function () {
      const aplica = String($(this).data('tipos')).split(',').includes(actual.tipo);
      $(this).toggleClass('d-none', !aplica).find('input, select').prop('disabled', !aplica);
    });

    if (actual.tipo === 'COLABORADOR') {
      $('#crear_nro_documento').val(actual.valor);
    } else {
      $('#crear_nombre').val(actual.valor);
    }

    modalCrear.modal('show');
  });

  formCrear.on('input change', 'input, select', function () {
    $(this).removeClass('is-invalid');
    $(this).closest('.form-floating').find('.invalid-feedback').text('');
  });

  formCrear.on('submit', function (e) {
    e.preventDefault();
    limpiarErroresCrear();
    cargando(btnCrear, true);

    $.ajax({
      url: url('crear', actual.id),
      type: 'POST',
      data: formCrear.serialize(),
      success(res) {
        cargando(btnCrear, false);
        modalCrear.modal('hide');
        toastYRecargar(res.message);
      },
      error(xhr) {
        cargando(btnCrear, false);
        const errors = xhr.responseJSON?.errors;
        if (xhr.status === 422 && errors) {
          Object.keys(errors).forEach(campo => {
            const input = formCrear.find(`[name="${campo}"]:not(:disabled)`);
            input.addClass('is-invalid');
            input.closest('.form-floating').find('.invalid-feedback').text(errors[campo][0]);
          });
          return;
        }
        errorGenerico(xhr, 'No se pudo crear el registro.');
      }
    });
  });

  // ─── Ignorar / Reabrir ─────────────────────────────────────────────────────
  function confirmarYEnviar(btn, ruta, opciones) {
    actual = leerFila(btn);

    Swal.fire({
      title: opciones.titulo,
      html: `${opciones.texto}<br><strong>${$('<div>').text(actual.valor).html()}</strong>`,
      icon: 'warning',
      showCancelButton: true,
      confirmButtonColor: opciones.color,
      cancelButtonColor: '#8592a3',
      confirmButtonText: opciones.boton,
      cancelButtonText: 'Cancelar'
    }).then(result => {
      if (!result.isConfirmed) return;

      $(btn).prop('disabled', true);
      $.ajax({
        url: url(ruta, actual.id),
        type: 'POST',
        success: res => toastYRecargar(res.message),
        error(xhr) {
          $(btn).prop('disabled', false);
          errorGenerico(xhr, 'No se pudo completar la acción.');
        }
      });
    });
  }

  $('#tablaPendientesSiga').on('click', '.btn-ignorar', function () {
    confirmarYEnviar(this, 'ignorar', {
      titulo: '¿Ignorar este valor?',
      texto: 'Dejará de aparecer como pendiente y los activos quedarán sin este dato.',
      color: '#d33',
      boton: 'Sí, ignorar'
    });
  });

  $('#tablaPendientesSiga').on('click', '.btn-aceptar-nombre', function () {
    confirmarYEnviar(this, 'aceptarNombre', {
      titulo: '¿Aceptar el nombre nuevo del SIGA?',
      texto: 'Los bienes siguen con la misma categoría o marca de GAPTI; solo se guarda el nombre nuevo como referencia.',
      color: '#71dd37',
      boton: 'Sí, aceptar'
    });
  });

  $('#tablaPendientesSiga').on('click', '.btn-reabrir', function () {
    confirmarYEnviar(this, 'reabrir', {
      titulo: '¿Reabrir este valor?',
      texto: 'Volverá a quedar pendiente y su asociación dejará de aplicarse en la próxima sincronización.',
      color: '#696cff',
      boton: 'Sí, reabrir'
    });
  });
  // ─── Sincronizar ahora ─────────────────────────────────────────────────────
  // Concilia la copia de SIGA (tabla espejo) con GAPTI en la misma petición:
  // tarda segundos. Al cargar se consulta el estado por si hay una corrida
  // programada en curso; mientras dure, el botón queda deshabilitado.
  const $panel = $('#sigaSyncPanel');
  const $btnSync = $('#btnSincronizarSiga');
  const SYNC_ESTADOS = {
    EN_CURSO: { badge: 'info', texto: 'En curso' },
    COMPLETADO: { badge: 'success', texto: 'Completado' },
    FALLIDO: { badge: 'danger', texto: 'Fallido' }
  };

  function pintarSync(enCurso, sync) {
    $btnSync.prop('disabled', enCurso);
    $btnSync.find('i').toggleClass('bx-spin', enCurso);
    $btnSync.find('.js-sync-texto').text(enCurso ? 'Sincronizando…' : 'Sincronizar ahora');
    if (!sync) return;

    const est = SYNC_ESTADOS[sync.estado] ?? { badge: 'secondary', texto: sync.estado };
    $panel.find('.js-sync-fecha').text(sync.iniciado_en);
    $panel
      .find('.js-sync-badge')
      .removeClass('d-none')
      .attr('class', `badge ms-1 js-sync-badge bg-label-${est.badge}`)
      .text(sync.origen === 'MANUAL' ? `${est.texto} · manual` : est.texto);

    let detalle = '';
    if (sync.estado === 'COMPLETADO') {
      detalle = `${sync.filas_leidas} leídos · ${sync.activos_nuevos} nuevos · ${sync.activos_actualizados} actualizados · ${sync.valores_pendientes_nuevos} pendientes nuevos`;
      if (sync.activos_baja_en_siga > 0) {
        detalle += ` · ${sync.activos_baja_en_siga} dados de baja en SIGA sin registrar`;
      }
      if (sync.activos_no_encontrados > 0) {
        detalle += ` · ${sync.activos_no_encontrados} ya no están en SIGA`;
      }
    } else if (sync.estado === 'FALLIDO') {
      detalle = sync.error ?? '';
    }
    $panel.find('.js-sync-detalle').text(detalle);
  }

  function consultarSync() {
    $.get(window.routes.syncEstado).done(res => {
      pintarSync(res.en_curso, res.sync);
      if (res.en_curso) setTimeout(consultarSync, 5000);
    });
  }

  $btnSync.on('click', function () {
    Swal.fire({
      title: '¿Sincronizar con SIGA ahora?',
      html: 'Se conciliará con GAPTI la última copia de SIGA. Tarda unos segundos.',
      icon: 'question',
      showCancelButton: true,
      confirmButtonColor: '#696cff',
      cancelButtonColor: '#8592a3',
      confirmButtonText: 'Sí, sincronizar',
      cancelButtonText: 'Cancelar'
    }).then(result => {
      if (!result.isConfirmed) return;

      pintarSync(true, null);
      $.post(window.routes.syncEjecutar)
        .done(res => {
          pintarSync(false, res.sync);
          toastYRecargar(res.message);
        })
        .fail(xhr => {
          errorGenerico(xhr, 'No se pudo completar la sincronización.');
          consultarSync();
        });
    });
  });

  consultarSync();
});
