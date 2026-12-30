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

    reindexRows(list) {
        list.querySelectorAll('[data-dynamic-row]').forEach((row, index) => {
            row.querySelectorAll('input, textarea, select').forEach((field) => {
                field.name = field.name.replace(/\[\d+\]/, '[' + index + ']');
            });
        });
    }
}
