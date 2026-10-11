import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    submit(event) {
        if (this.element.dataset.submitting === 'true') {
            event.preventDefault();
            return;
        }

        this.element.dataset.submitting = 'true';
        this.element.setAttribute('aria-busy', 'true');

        const submitter = event.submitter;
        if (submitter instanceof HTMLButtonElement && submitter.name) {
            const intent = document.createElement('input');
            intent.type = 'hidden';
            intent.name = submitter.name;
            intent.value = submitter.value;
            this.element.appendChild(intent);
        }

        this.element.querySelectorAll('button[type="submit"], input[type="submit"]').forEach((control) => {
            control.disabled = true;

            const loadingLabel = control.dataset.loadingLabel;
            if (loadingLabel && control instanceof HTMLButtonElement) {
                control.textContent = loadingLabel;
            } else if (loadingLabel && control instanceof HTMLInputElement) {
                control.value = loadingLabel;
            }
        });
    }
}
