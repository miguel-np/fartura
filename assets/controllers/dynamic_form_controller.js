import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    add(event) {
        const button = event.currentTarget;
        const listName = button.dataset.dynamicAdd;
        const list = this.element.querySelector('[data-dynamic-list="' + listName + '"]');

        if (!list) {
            return;
        }

        const rows = list.querySelectorAll('[data-dynamic-row]');
        const lastRow = rows[rows.length - 1];

        if (!lastRow) {
            return;
        }

        const clone = lastRow.cloneNode(true);
        clone.querySelectorAll('input, textarea, select').forEach((field) => {
            if (field.type === 'checkbox') {
                field.checked = false;
            } else {
                field.value = '';
            }
        });

        this.clearRowErrors(clone);
        list.appendChild(clone);
        this.reindexRows(list);

        const firstField = clone.querySelector('input:not([type="checkbox"]), textarea, select');
        if (firstField) {
            firstField.focus();
        }
    }

    remove(event) {
        const row = event.currentTarget.closest('[data-dynamic-row]');
        const list = row ? row.parentElement : null;

        if (!row || !list) {
            return;
        }

        const rows = list.querySelectorAll('[data-dynamic-row]');
        if (rows.length <= 1) {
            row.querySelectorAll('input, textarea, select').forEach((field) => {
                if (field.type === 'checkbox') {
                    field.checked = false;
                } else {
                    field.value = '';
                }
            });
            this.clearRowErrors(row);
            const firstField = row.querySelector('input:not([type="checkbox"]), textarea, select');
            if (firstField) {
                firstField.focus();
            }
            return;
        }

        const next = row.nextElementSibling || row.previousElementSibling;
        row.remove();
        next?.querySelector('input, textarea, select')?.focus();
        this.reindexRows(list);
    }

    clearRowErrors(row) {
        row.querySelectorAll('[data-dynamic-row-error]').forEach((error) => error.remove());
        row.querySelectorAll('[data-dynamic-error-id]').forEach((field) => {
            const errorId = field.dataset.dynamicErrorId;
            const description = (field.getAttribute('aria-describedby') || '').split(/\s+/).filter((id) => id && id !== errorId).join(' ');
            if (description) {
                field.setAttribute('aria-describedby', description);
            } else {
                field.removeAttribute('aria-describedby');
            }
            field.removeAttribute('aria-invalid');
            field.removeAttribute('autofocus');
            delete field.dataset.dynamicErrorId;
        });
    }

    reindexRows(list) {
        list.querySelectorAll('[data-dynamic-row]').forEach((row, index) => {
            row.querySelectorAll('input, textarea, select').forEach((field) => {
                field.name = field.name.replace(/\[\d+\]/, '[' + index + ']');
            });
        });
    }
}
