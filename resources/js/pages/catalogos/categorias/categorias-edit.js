import $ from 'jquery';
import Swal from 'sweetalert2';

$(function () {
  const modal   = $('#modalEditarCategoria');
  const form    = $('#formEditarCategoria');
  const btn     = $('#btnActualizarCategoria');
  const spinner = btn.find('.spinner-border');

  $('#miTablaCategorias').on('click', '.btn-editar', function () {
    const b = $(this);

    limpiarErrores();
    $('#edit-nombre-categoria').val(b.data('nombre'));
    $('#edit-descripcion-categoria').val(b.data('descripcion'));
    const icono = b.data('icono') || 'bx-package';
    $('#edit-icono-categoria').val(icono);
    document.getElementById('edit-icono-preview').className = 'bx ' + icono + ' icono-preview';
    $('#edit-perfil-tecnico').val(b.data('perfil') || '');

    const url = window.routes.update.replace('{id}', b.data('id'));
    form.attr('action', url);
    form.data('row-id', b.data('id'));

    modal.modal('show');
  });

  modal.on('hidden.bs.modal', limpiarErrores);

  form.on('input', 'input', function () {
    $(this).removeClass('is-invalid');
    $(this).closest('.form-floating').find('.invalid-feedback').text('');
  });

  form.on('submit', function (e) {
    e.preventDefault();
    limpiarErrores();

    btn.prop('disabled', true);
    spinner.removeClass('d-none');

    $.ajax({
      url:  form.attr('action'),
      type: 'POST',
      data: form.serialize() + '&_method=PUT',

      success: function (res) {
        btn.prop('disabled', false);
        spinner.addClass('d-none');
        modal.modal('hide');

        const row = encontrarFila(form.data('row-id'));
        if (row) {
          const data          = row.data();
          data.nombre         = res.data.nombre;
          data.descripcion    = res.data.descripcion;
          data.icono          = res.data.icono;
          data.modelos_count  = res.data.modelos_count;
          data.perfil_tecnico = res.data.perfil_tecnico;
          data.perfil_tecnico_nombre = res.data.perfil_tecnico_nombre;
          row.data(data).draw(false);
        }

        Swal.mixin({ toast: true, position: 'top-end', showConfirmButton: false, timer: 2200, timerProgressBar: true })
          .fire({ icon: 'success', title: res.message });
      },

      error: function (xhr) {
        btn.prop('disabled', false);
        spinner.addClass('d-none');

        if (xhr.status === 422) {
          const errors = xhr.responseJSON.errors;
          Object.keys(errors).forEach(campo => {
            const input = form.find(`[name="${campo}"]`);
            input.addClass('is-invalid');
            input.closest('.form-floating').find('.invalid-feedback').text(errors[campo][0]);
          });
          return;
        }

        Swal.fire({ icon: 'error', title: 'Error', text: 'No se pudo actualizar la categoría.' });
      }
    });
  });

  function encontrarFila(id) {
    let found = null;
    window.tablaCategorias.rows().every(function () {
      if (this.data().id_categoria == id) found = this;
    });
    return found;
  }

  function limpiarErrores() {
    form.find('.is-invalid').removeClass('is-invalid');
    form.find('.invalid-feedback').text('');
  }
});
