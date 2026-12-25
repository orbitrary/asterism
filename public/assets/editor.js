'use strict';

// The submitted textarea is authoritative. Advanced schemas remain editable without a lossy conversion.
for (const editor of document.querySelectorAll('[data-contract]')) {
    const form = editor.closest('form');
    const schema = editor.querySelector('textarea');
    const rows = editor.querySelector('[data-properties]');
    const add = editor.querySelector('[data-property-add]');
    const advanced = editor.querySelector('details');
    const steps = form.querySelector('#steps');
    const parse = text => {
        if (!text.trim()) return {};
        try {
            const value = JSON.parse(text);
            return value && typeof value === 'object' && !Array.isArray(value) ? value : null;
        } catch {
            return null;
        }
    };
    const simple = value => {
        if (!value || value.type !== 'object') return false;
        if (!Object.keys(value).every(key => ['type','properties','required','additionalProperties'].includes(key))) return false;
        if (value.additionalProperties !== undefined && typeof value.additionalProperties !== 'boolean') return false;
        const properties = value.properties ?? {};
        if (typeof properties !== 'object' || Array.isArray(properties) || Object.keys(properties).length > 128) return false;
        const required = value.required ?? [];
        if (!Array.isArray(required) || !required.every(key => Object.hasOwn(properties, key))) return false;
        return Object.values(properties).every(item => item && ['string','number','integer','boolean'].includes(item.type)
            && Object.keys(item).every(key => key === 'type' || (key === 'description' && typeof item[key] === 'string')));
    };
    const append = (name = '', property = {}, required = false) => {
        const part = editor.querySelector('template').content.cloneNode(true);
        part.querySelector('[data-name]').value = name;
        part.querySelector('[data-type]').value = property.type ?? 'string';
        part.querySelector('[data-description]').value = property.description ?? '';
        part.querySelector('[data-required]').checked = required;
        rows.append(part);
        add.disabled = rows.childElementCount >= 128;
    };
    const populate = () => {
        const value = schema.value.trim() ? parse(schema.value) : {type: 'object'};
        const supported = simple(value);
        rows.replaceChildren();
        editor.querySelector('[data-simple]').hidden = !supported;
        editor.querySelector('[data-complex]').hidden = supported;
        if (!supported) {
            advanced.open = true;
            return;
        }
        add.disabled = false;
        for (const [name, field] of Object.entries(value.properties ?? {})) {
            append(name, field, (value.required ?? []).includes(name));
        }
    };
    const update = () => {
        const existing = parse(schema.value);
        const value = {type: 'object', properties: Object.create(null)};
        const required = [];
        for (const row of rows.children) {
            const name = row.querySelector('[data-name]');
            name.setCustomValidity(Object.hasOwn(value.properties, name.value) ? name.dataset.duplicate : '');
            if (!name.validity.valid) continue;
            const field = {type: row.querySelector('[data-type]').value};
            const description = row.querySelector('[data-description]').value;
            if (description) field.description = description;
            value.properties[name.value] = field;
            if (row.querySelector('[data-required]').checked) required.push(name.value);
        }
        if (required.length) value.required = required;
        if (!schema.value.trim()) value.additionalProperties = false;
        else if (existing?.additionalProperties !== undefined) value.additionalProperties = existing.additionalProperties;
        schema.value = JSON.stringify(value, null, 2);
        mapSteps();
    };
    add.addEventListener('click', () => {
        append();
        rows.lastElementChild.querySelector('[data-name]').focus();
    });
    rows.addEventListener('input', update);
    rows.addEventListener('click', event => {
        const button = event.target.closest('[data-property-remove]');
        if (!button) return;
        button.closest('.property').remove();
        add.disabled = false;
        add.focus();
        update();
    });
    const options = new Map(Array.from(form.querySelectorAll('#tool-options option'),
        option => [option.value, JSON.parse(option.dataset.parameters)]));
    const choices = (select, values) => {
        const old = select.value;
        select.replaceChildren(...values.map(value => new Option(value, value)));
        if (values.includes(old)) select.value = old;
    };
    const mapSteps = () => {
        if (!steps) return;
        const inputs = parse(schema.value)?.properties ?? {};
        const sources = Object.keys(inputs).filter(key => /^[A-Za-z0-9_-]+$/.test(key)).map(key => '{input.' + key + '}');
        for (const step of steps.children) {
            const selected = step.querySelector('input[name$="[tool]"]').value;
            const current = parse(step.querySelector('textarea[name$="[arguments]"]').value);
            const available = (options.get(selected) ?? []).filter(key => current && !Object.hasOwn(current, key));
            const controls = step.querySelector('[data-mapping]');
            controls.hidden = !available.length || !sources.length;
            choices(controls.querySelector('[data-key]'), available);
            choices(controls.querySelector('[data-source]'), sources);
            const id = step.querySelector('input[name$="[id]"]').value;
            if (id !== 'input' && /^[A-Za-z][A-Za-z0-9_]{0,31}$/.test(id)) sources.push('{' + id + '.result}');
        }
    };
    // Preserve existing literals verbatim when appending one new reference to a JSON object.
    steps?.addEventListener('click', event => {
        const button = event.target.closest('[data-map]');
        if (!button) return;
        const controls = button.closest('[data-mapping]');
        const target = button.closest('.step').querySelector('textarea[name$="[arguments]"]');
        const key = controls.querySelector('[data-key]').value;
        const source = controls.querySelector('[data-source]').value;
        const current = parse(target.value);
        if (!current || Object.hasOwn(current, key) || !key || !source) return;
        const start = Object.keys(current).length ? target.value.trim().slice(0, -1).trimEnd() + ',' : '{';
        target.value = start + '\n  ' + JSON.stringify(key) + ': ' + JSON.stringify(source) + '\n}';
        mapSteps();
        target.focus();
    });
    if (steps) {
        new MutationObserver(mapSteps).observe(steps, {childList: true});
        steps.addEventListener('input', event => {
            if (event.target.name) mapSteps();
        });
    }
    schema.addEventListener('input', () => {
        populate();
        mapSteps();
    });
    advanced.open = false;
    populate();
    mapSteps();
}
