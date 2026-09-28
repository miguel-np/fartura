/*
 * Añade filas dinámicas a los listados de ingredientes y pasos del
 * formulario editorial. Mejora progresiva: sin JS el formulario
 * funciona con las filas renderizadas por el servidor.
 */
(function () {
  'use strict';

  document.querySelectorAll('[data-dynamic-add]').forEach(function (button) {
    button.addEventListener('click', function () {
      var list = document.querySelector('[data-dynamic-list="' + button.dataset.dynamicAdd + '"]');
      if (!list) {
        return;
      }

      var rows = list.querySelectorAll('[data-dynamic-row]');
      var lastRow = rows[rows.length - 1];
      if (!lastRow) {
        return;
      }

      var clone = lastRow.cloneNode(true);
      var nextIndex = rows.length;

      clone.querySelectorAll('input, textarea, select').forEach(function (field) {
        field.name = field.name.replace(/\[\d+\]/, '[' + nextIndex + ']');
        if (field.type === 'checkbox') {
          field.checked = false;
        } else {
          field.value = '';
        }
      });

      list.appendChild(clone);
    });
  });
})();
