(function () {
  'use strict';

  function setStatus(form, message, role) {
    var status = form.querySelector('[data-form-status]');
    if (!status) {
      status = document.createElement('p');
      status.className = 'form-status';
      status.dataset.formStatus = 'true';
      status.setAttribute('aria-live', role === 'alert' ? 'assertive' : 'polite');
      form.insertBefore(status, form.firstChild);
    }
    status.setAttribute('role', role || 'status');
    status.textContent = message;
  }

  function markPending(form) {
    if (form.dataset.submitting === 'true') {
      return false;
    }
    form.dataset.submitting = 'true';
    form.setAttribute('aria-busy', 'true');
    setStatus(form, 'Enviando…', 'status');

    form.querySelectorAll('button[type="submit"], input[type="submit"]').forEach(function (control) {
      control.disabled = true;
      if (control.tagName === 'BUTTON') {
        control.dataset.originalLabel = control.textContent;
        control.textContent = 'Enviando…';
      }
    });
    return true;
  }

  document.querySelectorAll('form[method="post"], form[data-form-feedback]').forEach(function (form) {
    form.addEventListener('submit', function (event) {
      if (!markPending(form)) {
        event.preventDefault();
      }
    });
  });

  var networkStatus = document.createElement('div');
  networkStatus.className = 'network-status';
  networkStatus.setAttribute('role', 'status');
  networkStatus.setAttribute('aria-live', 'assertive');
  networkStatus.hidden = true;
  document.body.prepend(networkStatus);

  function updateNetworkStatus() {
    if (navigator.onLine) {
      if (!networkStatus.hidden) {
        networkStatus.textContent = 'Conexión restaurada.';
        window.setTimeout(function () {
          networkStatus.hidden = true;
        }, 3000);
      }
      return;
    }
    networkStatus.hidden = false;
    networkStatus.textContent = 'Sin conexión. Comprueba tu red antes de volver a enviar el formulario.';
  }

  window.addEventListener('online', updateNetworkStatus);
  window.addEventListener('offline', updateNetworkStatus);
  updateNetworkStatus();
}());
