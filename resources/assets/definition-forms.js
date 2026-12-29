(() => {
    'use strict';
    document.querySelectorAll('[data-bank-definition]').forEach((editor) => {
        const type = editor.querySelector('[data-bank-type]');
        if (!type) return;
        const update = () => {
            [
                ['[data-bank-choice-options]', ['select', 'radio', 'multiselect']],
                ['[data-bank-number-limits]', ['number', 'money']],
                ['[data-bank-text-limits]', ['text', 'textarea']],
            ].forEach(([selector, types]) => {
                editor.querySelectorAll(selector).forEach((section) => {
                    const applicable = types.includes(type.value);
                    section.hidden = !applicable;
                    section.querySelectorAll('input, textarea').forEach((input) => {
                        input.disabled = !applicable || type.disabled;
                    });
                });
            });
        };
        type.addEventListener('change', update);
        update();
    });
    let pendingRemoval = null;
    document.addEventListener('click', (event) => {
        const remove = event.target.closest('[data-definition-remove]');
        if (remove) pendingRemoval = remove.closest('[data-definition-row]');
        if (!event.target.closest('[data-definition-confirm-remove]') || !pendingRemoval) return;
        const row = pendingRemoval;
        const editor = row.closest('[data-definition-editor]');
        row.remove();
        editor?.querySelector('[data-definition-add]')?.focus();
        pendingRemoval = null;
    });
    document.querySelectorAll('[data-definition-editor]').forEach((form) => {
        const rows = form.querySelector('[data-definition-rows]');
        const template = form.querySelector('[data-definition-template]');
        const add = form.querySelector('[data-definition-add]');
        if (!rows || !template || !add) return;
        let next = Math.max(-1, ...Array.from(rows.querySelectorAll('[name]')).map((input) => {
            const match = input.name.match(/^fields\[(\d+)\]/);
            return match ? Number(match[1]) : -1;
        })) + 1;
        add.addEventListener('click', () => {
            if (rows.querySelectorAll('[data-definition-row]:not([hidden])').length >= 100) return;
            const fragment = template.content.cloneNode(true);
            fragment.querySelectorAll('*').forEach((element) => {
                ['name', 'id', 'for', 'aria-describedby'].forEach((attribute) => {
                    const value = element.getAttribute(attribute);
                    if (value) element.setAttribute(attribute, value.replaceAll('__ROW__', String(next)));
                });
            });
            rows.append(fragment);
            next += 1;
            rows.lastElementChild?.querySelector('select')?.focus();
        });
    });
})();
