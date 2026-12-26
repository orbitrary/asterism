'use strict';

// Keep the full navigation visible on wide screens and when JavaScript is unavailable.
const menu = document.querySelector('.portal .menu');
if (menu) {
    const mobile = window.matchMedia('(max-width: 46rem)');
    const rail = document.getElementById(menu.getAttribute('aria-controls'));
    const toggle = open => {
        menu.hidden = !mobile.matches;
        menu.setAttribute('aria-expanded', String(open));
        rail.hidden = !open;
    };
    const resize = () => toggle(!mobile.matches);
    menu.addEventListener('click', () => {
        toggle(rail.hidden);
        if (!rail.hidden) rail.querySelector('a').focus({preventScroll: true});
    });
    rail.addEventListener('keydown', event => {
        if (mobile.matches && event.key === 'Escape') {
            toggle(false);
            menu.focus();
        }
    });
    mobile.addEventListener('change', resize);
    resize();
}

for (const form of document.querySelectorAll('form[data-confirm]')) {
    form.addEventListener('submit', event => {
        if (!window.confirm(form.dataset.confirm)) event.preventDefault();
    });
}

for (const form of document.querySelectorAll('form[data-connection]')) {
    const type = form.elements.namedItem('type');
    const auth = form.elements.namedItem('authentication');
    const showFields = () => {
        for (const field of form.querySelectorAll('[data-types]')) {
            field.hidden = !field.dataset.types.split(' ').includes(type.value)
                || (field.dataset.auth && !field.dataset.auth.split(' ').includes(auth.value));
            for (const input of field.querySelectorAll('input, textarea, select')) {
                input.disabled = field.hidden || input.hasAttribute('data-locked');
                if (input.name === 'server' || input.name === 'header') input.required = !input.disabled;
            }
        }
    };
    type.addEventListener('change', showFields);
    auth.addEventListener('change', () => {
        if (auth.value === 'advanced') form.querySelector('details').open = true;
        showFields();
    });
    showFields();
}

const provider = document.getElementById('ASTERISM_LOGIN');
if (provider) {
    const updateProvider = () => {
        for (const field of provider.form.querySelectorAll('[data-provider]')) {
            field.hidden = field.dataset.provider !== provider.value;
            for (const control of field.querySelectorAll('input, select')) {
                if (control.disabled && !control.hasAttribute('data-inactive')) continue;
                control.toggleAttribute('data-inactive', field.hidden);
                control.disabled = field.hidden;
            }
        }
    };
    provider.addEventListener('change', updateProvider);
    updateProvider();
}

const steps = document.getElementById('steps');
if (steps) {
    const add = document.querySelector('[data-add]');
    const connection = steps.closest('form').elements.namedItem('connection');
    const prefix = document.querySelector('[data-prefix]');
    const updatePrefix = () => {
        prefix.hidden = Boolean(connection.value);
        prefix.querySelector('input').required = !prefix.hidden;
    };
    connection.addEventListener('change', updatePrefix);
    updatePrefix();
    const updateButtons = () => {
        const length = steps.children.length;
        add.disabled = length >= 16;
        Array.from(steps.children).forEach((step, index) => {
            step.querySelector('[data-number]').textContent = String(index + 1);
            step.querySelector('[data-up]').disabled = index === 0;
            step.querySelector('[data-down]').disabled = index === length - 1;
            step.querySelector('[data-remove]').disabled = length === 1;
            for (const field of step.querySelectorAll('[name]')) {
                field.name = field.name.replace(/^steps\[\w+\]/, 'steps[' + index + ']');
            }
        });
    };
    add.addEventListener('click', () => {
        const part = document.getElementById('new-step').content.cloneNode(true);
        steps.append(part);
        updateButtons();
        steps.lastElementChild.querySelector('input').focus();
    });
    steps.addEventListener('click', event => {
        const button = event.target.closest('[data-remove], [data-up], [data-down]');
        if (!button || button.disabled) return;
        const step = button.closest('fieldset');
        let focus = step;
        if (button.hasAttribute('data-remove')) {
            focus = step.nextElementSibling || step.previousElementSibling;
            step.remove();
        } else if (button.hasAttribute('data-up')) {
            step.previousElementSibling.before(step);
        } else if (button.hasAttribute('data-down')) {
            step.nextElementSibling.after(step);
        }
        updateButtons();
        focus.querySelector('input').focus();
    });
    updateButtons();
}
