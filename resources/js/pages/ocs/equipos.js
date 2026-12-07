import $ from 'jquery';
import Swal from 'sweetalert2';

// Bandeja de equipos OCS: confirmación de acciones y modal "Vincular a otro
// activo" con buscador. Las acciones son formularios normales (POST + recarga).
$(function () {
  // Confirmar antes de vincular, desvincular o ignorar.
  $(document).on('submit', 'form.js-confirmar', function (e) {
    const form = this;
    if (form.dataset.confirmado) return;
    e.preventDefault();
    Swal.fire({
      title: form.dataset.titulo,
      text: form.dataset.texto,
      icon: 'question',
      showCancelButton: true,
      confirmButtonText: 'Sí, continuar',
      cancelButtonText: 'Cancelar',
      customClass: { confirmButton: 'btn btn-primary me-2', cancelButton: 'btn btn-outline-secondary' },
      buttonsStyling: false
    }).then(r => {
      if (r.isConfirmed) {
        form.dataset.confirmado = '1';
        form.requestSubmit();
      }
    });
  });

  // Evitar doble envío y mostrar que la sincronización está en curso.
  $(document).on('submit', 'form', function (e) {
    if (e.isDefaultPrevented()) return;
    const boton = e.originalEvent?.submitter ?? $(this).find('[type=submit]').get(0);
    if (!boton) return;
    $(this).find('[type=submit]').prop('disabled', true);
    if ($(this).hasClass('js-form-sync')) {
      $(this).find('button[type=submit]').first().html('<span class="spinner-border spinner-border-sm me-1"></span> Sincronizando…');
    }
    // El valor del botón (completa=1) se pierde al deshabilitarlo: se pasa como campo oculto.
    if (boton.name) {
      $('<input type="hidden">').attr({ name: boton.name, value: boton.value }).appendTo(this);
    }
  });

  const modal = $('#modalVincular');
  const select = $('#vincularActivo');

  select.select2({
    width: '100%',
    dropdownParent: modal,
    placeholder: 'Buscar activo…',
    minimumInputLength: 2,
    language: {
      inputTooShort: () => 'Escribe al menos 2 caracteres',
      noResults: () => 'Sin resultados',
      searching: () => 'Buscando…'
    },
    ajax: {
      url: window.routes.buscarActivos,
      delay: 250,
      data: params => ({ q: params.term ?? '' }),
      processResults: data => data
    },
    templateResult: item => {
      if (!item.id) return item.text;
      const fila = $('<div>').text(item.text);
      if (item.aviso) fila.append($('<div class="small text-muted">').text(item.aviso));
      return fila;
    }
  });

  $(document).on('click', '.js-vincular', function () {
    const tr = $(this).closest('tr');
    modal.find('.js-nombre').text(tr.data('nombre') || 'equipo');
    $('#formVincular').attr('action', window.routes.vincular.replace('__ID__', tr.data('id')));
    select.val(null).trigger('change');
    modal.modal('show');
  });
});
