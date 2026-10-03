import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    add(event) {
        const button = event.currentTarget;
        const listName = button.dataset.dynamicAdd;
        const list = this.element.querySelector(`[data-dynamic-list="${listName}"]`);

        if (!list) {
            return;
        }

        const rows = list.querySelectorAll('[data-dynamic-row]');
        const lastRow = rows[rows.length - 1];

        if (!lastRow) {
            return;
        }

        const clone = lastRow.cloneNode(true);
        const nextIndex = rows.length;

        clone.querySelectorAll('input, textarea, select').forEach((field) => {
            field.name = field.name.replace(/\\[\\d+\\]/, `[${nextIndex}]`);

            if (field.type === 'checkbox') {
                field.checked = false;
            } else {
                field.value = '';
            }
        });

        list.appendChild(clone);
    }
}
