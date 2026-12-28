(function () {
  'use strict';

  const body = document.body;

  function label(key, fallback) {
    return body && body.dataset && body.dataset[key] ? body.dataset[key] : fallback;
  }

  function setStatus(form, message, role) {
    let status = form.querySelector('[data-form-status]');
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

  function markPending(form, submitter) {
    if (form.dataset.submitting === 'true') {
      return false;
    }

    if (submitter && submitter.name && !submitter.disabled) {
      const intent = document.createElement('input');
      intent.type = 'hidden';
      intent.name = submitter.name;
      intent.value = submitter.value;
      intent.dataset.submittingIntent = 'true';
      form.appendChild(intent);
    }

    form.dataset.submitting = 'true';
    form.setAttribute('aria-busy', 'true');
    setStatus(form, label('formSubmittingLabel', 'Enviando…'), 'status');

    form.querySelectorAll('button[type="submit"], input[type="submit"]').forEach(function (control) {
      if (control.disabled) return;
      control.dataset.disabledByFeedback = 'true';
      control.disabled = true;
      if (control.tagName === 'BUTTON') {
        control.dataset.originalLabel = control.textContent;
        control.textContent = label('formSubmittingLabel', 'Enviando…');
      }
    });
    return true;
  }

  function resetPendingForm(form) {
    form.dataset.submitting = 'false';
    form.removeAttribute('aria-busy');

    form.querySelectorAll('[data-disabled-by-feedback="true"]').forEach(function (control) {
      control.disabled = false;
      delete control.dataset.disabledByFeedback;
      if (control.tagName === 'BUTTON' && control.dataset.originalLabel) {
        control.textContent = control.dataset.originalLabel;
        delete control.dataset.originalLabel;
      }
    });

    form.querySelectorAll('[data-submitting-intent="true"]').forEach((input) => input.remove());
    const status = form.querySelector('[data-form-status]');
    if (status && status.textContent === label('formSubmittingLabel', 'Enviando…')) {
      status.remove();
    }
  }

  document.querySelectorAll('form[method="post"], form[data-form-feedback]').forEach(function (form) {
    form.addEventListener('submit', function (event) {
      if (!markPending(form, event.submitter)) {
        event.preventDefault();
      }
    });
  });

  window.addEventListener('pageshow', function () {
    document.querySelectorAll('form[data-submitting="true"]').forEach(resetPendingForm);
  });


}());
