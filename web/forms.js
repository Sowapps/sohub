// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// One set of native controls for questions and action parameters. The owner
// handles submission, permissions and persistence, including any late receipt.
window.SoHubForms = (() => {
    const rules = window.SoHubFormSchema;
    let serial = 0;
    const copy = (key, ...parameters) => {
        let index = 0;
        return (t[key] || key).replace(/%s/g, () => parameters[index++] ?? '');
    };
    const label = (item, locale) => item.labels?.[locale] || item.label;
    const normalize = value => value.toLowerCase().normalize('NFD').replace(/\p{M}/gu, '');
    const updateText = (node, value) => { if (node.textContent !== value) node.textContent = value; };
    function button(text, className, action) {
        const node = element('button', text, className);
        node.type = 'button';
        node.addEventListener('click', action);
        return node;
    }

    function block(item) {
        const node = element('div', '', 'formBlock');
        node.dataset.kind = item.kind;
        if (item.title) node.append(element('strong', item.title));
        const body = messageView.formatted({text: item.text});
        for (const link of body.querySelectorAll('a')) {
            if (link.protocol !== 'https:') link.replaceWith(link.textContent);
        }
        node.append(body);
        return node;
    }

    function slides(items) {
        const group = element('div', '', 'formSlides');
        group.tabIndex = 0;
        group.setAttribute('role', 'group');
        group.setAttribute('aria-label', copy('formSlides'));
        const pages = items.map(block);
        const controls = element('div', '', 'formSlideControls');
        const position = element('span', '', 'questionMeta');
        position.setAttribute('role', 'status');
        const previous = button('‹', '', () => move(-1)), next = button('›', '', () => move(1));
        previous.setAttribute('aria-label', copy('formSlideBack'));
        next.setAttribute('aria-label', copy('formSlideNext'));
        controls.append(previous, position, next);
        group.append(...pages, controls);
        let index = 0, pointer;
        function move(delta) {
            index = Math.max(0, Math.min(pages.length - 1, index + delta));
            pages.forEach((page, n) => { page.hidden = n !== index; });
            const focused = document.activeElement;
            previous.disabled = !index;
            next.disabled = index === pages.length - 1;
            position.textContent = (index + 1) + ' / ' + pages.length;
            position.setAttribute('aria-label', copy('formSlideCount', index + 1, pages.length));
            if (focused === previous && previous.disabled || focused === next && next.disabled)
                group.focus({preventScroll: true});
        }
        group.addEventListener('keydown', event => {
            if (event.altKey || event.ctrlKey || event.metaKey || event.shiftKey
                || event.target.closest('pre, .tableWrap') || !['ArrowLeft','ArrowRight'].includes(event.key)) return;
            event.preventDefault();
            move(event.key === 'ArrowLeft' ? -1 : 1);
        });
        group.addEventListener('pointerdown', event => {
            pointer = null;
            if (!event.isPrimary || event.pointerType === 'mouse' || event.target.closest('a,button,pre,.tableWrap')) return;
            pointer = {id:event.pointerId, x:event.clientX, y:event.clientY};
        });
        group.addEventListener('pointercancel', () => { pointer = null; });
        group.addEventListener('pointerup', event => {
            if (event.pointerId !== pointer?.id) return;
            const dx = event.clientX - pointer.x, dy = Math.abs(event.clientY - pointer.y);
            pointer = null;
            if (Math.abs(dx) >= 48 && Math.abs(dx) > 2 * dy && window.getSelection()?.isCollapsed !== false)
                move(dx < 0 ? 1 : -1);
        });
        move(0);
        return group;
    }

    function describe(wrap, items = []) {
        for (let i = 0; i < items.length;) {
            if (items[i].kind !== 'slide') {
                wrap.append(block(items[i++]));
                continue;
            }
            const start = i;
            while (items[i]?.kind === 'slide') i++;
            wrap.append(i - start > 1 ? slides(items.slice(start, i)) : block(items[start]));
        }
    }

    // Search only changes the list in view. Keep the current selection visible
    // until the person changes it or a dependency removes that alternative.
    function choices(field, context) {
        const {q, wrap, id, inputs, title} = field;
        const multiple = q.kind === 'multiple';
        const items = q.kind === 'boolean'
            ? [{value:'true', label:copy('formYes')}, {value:'false', label:copy('formNo')}]
            : rules.options(q);
        const select = multiple || q.cards ? null : document.createElement('select');
        const empty = new Option(q.placeholder || copy('questionChoose'), '');
        const entries = items.map(item => {
            const text = label(item, context.locale);
            if (select) return {value:item.value, text, node:new Option(text, item.value)};
            const input = document.createElement('input');
            input.type = multiple ? 'checkbox' : 'radio';
            if (!multiple) input.name = id;
            input.value = item.value;
            const node = element('label', '', q.cards ? 'questionChoice formCardChoice' : 'questionChoice');
            node.append(input, element('span', text));
            input.addEventListener('change', () => context.edit(field,
                entries.filter(entry => entry.input.checked).map(entry => entry.value)));
            inputs.push(input);
            return {value:item.value, text, node, input};
        });
        let search;
        const noMatches = element('span', copy('formNoMatches'), 'questionMeta');
        noMatches.setAttribute('role', 'status');
        if (q.searchable || items.length > 12) {
            search = document.createElement('input');
            search.type = 'search';
            search.autocomplete = 'off';
            search.placeholder = copy('formSearch');
            search.setAttribute('aria-label', copy('formSearchField', title));
            search.addEventListener('input', () => filter(field.row));
            wrap.append(window.voiceFields?.wrap(search,search.getAttribute('aria-label')) ?? search);
        }
        if (!select) {
            wrap.append(...entries.map(entry => entry.node));
            if (!multiple && !q.required) {
                const clear = element('button', copy('formClearChoice'));
                clear.type = 'button';
                clear.onclick = () => context.edit(field, []);
                inputs.push(clear);
                wrap.append(clear);
            }
        }
        else {
            select.id = id;
            select.addEventListener('change', () => context.edit(field, select.value ? [select.value] : []));
            inputs.push(select);
            wrap.append(select);
        }
        wrap.append(noMatches);
        function filter(row) {
            const permitted = new Set(row.choices.map(item => item.value));
            const query = normalize(search?.value.trim() || '');
            const shown = [empty];
            let matches = 0;
            for (const entry of entries) {
                const allowed = q.kind === 'boolean' || permitted.has(entry.value);
                const match = allowed && normalize(entry.text).includes(query);
                const selected = row.selected.includes(entry.value);
                if (match) matches++;
                if (!select) {
                    entry.node.hidden = !match && !selected;
                    entry.input.checked = selected;
                } else if (match || selected) shown.push(entry.node);
            }
            noMatches.hidden = matches > 0;
            if (select) {
                if (select.length !== shown.length || shown.some((option, i) => select.options[i] !== option))
                    select.replaceChildren(...shown);
                select.value = row.selected[0] || '';
            }
        }
        field.refresh = (row, disabled, previous) => {
            if (search && search.disabled !== disabled) search.disabled = disabled;
            if (previous && previous.selected.length === row.selected.length
                && previous.selected.every((value, i) => value === row.selected[i])
                && previous.choices.length === row.choices.length
                && previous.choices.every((item, i) => item.value === row.choices[i].value)) return;
            filter(row);
        };
        field.display = values => entries.filter(item => values.includes(item.value)).map(item => item.text);
    }

    function textControl(field, context) {
        const {q, wrap, id, inputs} = field;
        const multiline = q.kind === 'textarea', slider = q.kind === 'slider';
        const control = document.createElement(multiline ? 'textarea' : 'input');
        if (multiline) control.rows = 3;
        else control.type = slider ? 'number' : q.kind;
        control.id = id;
        control.autocomplete = 'off';
        if (q.placeholder) control.placeholder = q.placeholder;
        if (['number','date','time'].includes(control.type)) {
            if (q.min !== undefined) control.min = q.min;
            if (q.max !== undefined) control.max = q.max;
            if (control.type === 'number') {
                control.inputMode = 'decimal';
                control.step = q.step || (slider ? '1' : 'any');
            }
        }
        let range;
        if (slider) {
            // A native range always has a thumb position, even for an omitted
            // answer. Only an explicit edit or a default populates the number.
            range = document.createElement('input');
            range.type = 'range';
            range.min = q.min;
            range.max = q.max;
            range.step = control.step;
            range.setAttribute('aria-label', field.title);
            range.addEventListener('input', () => {
                control.value = range.value;
                context.edit(field, [control.value]);
            });
            wrap.append(range);
        }
        function input() {
            if (range) range.value = control.value;
            context.edit(field, control.value === '' ? [] : [control.value]);
        }
        control.addEventListener('input', input);
        // Calendar pickers and autofill may emit change without input.
        control.addEventListener('change', () => {
            if ((context.raw[q.id][0] || '') !== control.value) input();
        });
        wrap.append(window.voiceFields?.wrap(control,field.title,Number(q.max || rules.limit(q.kind))) ?? control);
        inputs.push(control);
        if (range) inputs.push(range);
        field.write = values => {
            control.value = values[0] || '';
            if (range) range.value = control.value;
            return control.value ? [control.value] : [];
        };
    }

    function files(field, context) {
        const host = element('div', '', 'formFile');
        field.wrap.append(host);
        if (context.continuation) {
            // A paired device gets no file picker, name, link or preview.
            field.write = values => {
                host.textContent = copy('formFileCount', values.length);
                return values.slice();
            };
            field.display = values => [copy('formFileCount', values.length)];
            return;
        }
        field.write = values => {
            field.picker?.destroy();
            host.replaceChildren();
            if (!window.SoHubFilePicker) {
                host.append(element('span', copy('formFileUnavailable'), 'questionError'));
                return [];
            }
            const initial = [...new Set(values.filter(rules.file))].slice(0, Number(field.q.max || 4));
            field.pickerDisabled = context.disabled;
            field.picker = window.SoHubFilePicker.mount(host, {
                field: field.q, value: initial.slice(), disabled: context.disabled, locale: context.locale,
                chat: context.chat, messageId: context.messageId,
                onChange(ids) { context.edit(field, ids.slice()); }
            });
            return initial;
        };
        field.refresh = (row, disabled) => {
            if (field.pickerDisabled === disabled) return;
            field.pickerDisabled = disabled;
            field.picker?.setDisabled(disabled);
        };
        field.display = values => field.picker?.labels?.() || [copy('formFileCount', values.length)];
    }

    function makeField(q, context) {
        const id = 'formField' + (++serial), title = label(q, context.locale);
        const group = q.cards || ['multiple', 'file'].includes(q.kind);
        const container = element('div', '', 'formEntry');
        container.dataset.field = q.id;
        if (!context.continuation) describe(container, q.blocks);
        const wrap = element(group ? 'fieldset' : 'div', '', 'questionField' + (group ? ' questionGroup' : ''));
        const heading = element(group ? 'legend' : 'label', title, 'questionLabel');
        if (!group) heading.htmlFor = id;
        const mark = element('span', ' (' + copy('questionRequired') + ')', 'questionMark');
        heading.append(mark);
        wrap.append(heading);
        const error = element('div', '', 'questionError');
        error.id = id + '-error';
        error.setAttribute('aria-live', 'polite');
        const detail = [error.id];
        if (q.help) {
            const help = element('span', q.help, 'questionMeta');
            help.id = id + '-help';
            detail.unshift(help.id);
            wrap.append(help);
        }
        const field = {q, id, title, container, wrap, mark, error, inputs:[], page:q.page || 1};
        if (['single','multiple','boolean'].includes(q.kind)) choices(field, context);
        else if (q.kind === 'file') files(field, context);
        else textControl(field, context);
        for (const input of group ? [wrap, ...field.inputs] : field.inputs)
            input.setAttribute('aria-describedby', detail.join(' '));
        wrap.append(error);
        container.append(wrap);
        return field;
    }

    function problem(field, issue) {
        updateText(field.error, issue ? copy(...issue) : '');
        for (const control of field.inputs.length ? field.inputs : [field.wrap]) {
            if (issue) control.setAttribute('aria-invalid', 'true');
            else control.removeAttribute('aria-invalid');
        }
    }

    function refresh(field, row, locked) {
        const disabled = locked || !row.enabled, previous = field.row;
        field.row = row;
        if (previous?.required !== row.required || field.disabled !== disabled) {
            field.mark.hidden = !row.required;
            field.disabled = disabled;
            if ((!row.enabled || !row.required && !row.values.length) && field.error.textContent) problem(field, null);
            for (const input of field.inputs) {
                if (input.disabled !== disabled) input.disabled = disabled;
                if (!['checkbox','range'].includes(input.type)) input.required = row.required;
            }
        }
        field.refresh?.(row, disabled, previous);
    }

    function review(node, fields) {
        node.replaceChildren();
        for (const field of fields) {
            const {enabled, values} = field.row;
            if (!enabled) continue;
            const display = values.length ? field.display?.(values) || values : [copy('formOmitted')];
            node.append(element('dt', field.title), element('dd', display.join(', ')));
        }
    }

    function mount(host, options) {
        const {schema, action = false, onChange, chat, messageId} = options;
        if (!rules.valid(schema, action)) throw new TypeError('Invalid question schema');
        const locale = (options.locale || document.documentElement.lang || 'en').split('-')[0];
        const raw = Object.create(null);
        const context = {chat, messageId, locale, raw, edit, disabled: !!options.disabled,
            closed:false, continuation:!!options.continuation};
        const reviewEnabled = action ? !!options.review : !!schema[0].review;
        const fields = schema.map(q => makeField(q, context));
        const root = element('div', '', 'structuredForm');
        const progress = element('strong', '', 'formProgress');
        progress.tabIndex = -1;
        progress.setAttribute('aria-live', 'polite');
        const summary = element('dl', '', 'formReview');
        const controls = element('div', '', 'formNavigation');
        const back = button(copy('formBack'), 'formBack', () => navigate(-1));
        const next = button('', 'formNext', () => navigate(1));
        controls.append(back, next);
        root.append(progress, ...fields.map(field => field.container), summary, controls);
        host.append(root);
        let rows, pages, step, changed = false, destroyed = false, loading = false;
        const ready = () => step === pages.at(-1);
        const values = () => Object.fromEntries(rows.filter(row => row.values.length).map(row => [row.q.id, row.values.slice()]));
        const snapshot = () => ({step, values: Object.fromEntries(fields.map(({q}) => [q.id, raw[q.id].slice()]))});
        const uploading = () => fields.some(field => field.picker?.pending());
        function restore(draft, explicit = false) {
            if (destroyed || changed && !explicit || explicit && (context.disabled || uploading())) return false;
            loading = true;
            for (const field of fields) {
                if (explicit) problem(field, null);
                const {q} = field;
                const saved = draft?.values?.[q.id];
                const items = Array.isArray(saved) && saved.every(item => typeof item === 'string') ? saved : q.defaults || [];
                raw[q.id] = field.write ? field.write(items) : items.slice();
            }
            step = draft?.step;
            loading = false;
            reconcile();
            return true;
        }
        function edit(field, items) {
            if (destroyed || loading || context.disabled || !field.row?.enabled && field.q.kind !== 'file') return;
            changed = true;
            raw[field.q.id] = items;
            problem(field, null);
            reconcile();
            onChange?.(values());
        }
        function reconcile() {
            rows = rules.resolve(schema, raw);
            const visible = new Set();
            fields.forEach((field, index) => {
                const row = rows[index];
                if (row.visible) visible.add(field.page);
                if (field.q.choices || field.q.options) raw[field.q.id] = row.selected;
                refresh(field, row, context.disabled);
            });
            pages = [...visible];
            if (reviewEnabled) pages.push('review');
            if (!pages.includes(step)) step = pages[0];
            show();
        }
        function show() {
            const index = pages.indexOf(step), reviewing = !context.closed && step === 'review';
            progress.hidden = pages.length < 2 || context.closed;
            updateText(progress, reviewing ? copy('formReviewTitle') : copy('formStep', index + 1, pages.length));
            const showAll = context.closed && !reviewing;
            for (const field of fields) {
                const hidden = !field.row.visible || !showAll && field.page !== step;
                if (field.container.hidden !== hidden) field.container.hidden = hidden;
            }
            summary.hidden = !reviewing;
            if (reviewing) review(summary, fields);
            controls.hidden = pages.length < 2 || context.disabled;
            back.hidden = !index;
            next.hidden = ready();
            updateText(next, copy(pages[index + 1] === 'review' ? 'formReview' : 'formNext'));
        }
        function navigate(delta) {
            if (destroyed || context.disabled || delta > 0 && !check(true)) return;
            const target = pages[pages.indexOf(step) + delta];
            if (!target) return;
            changed = true;
            step = target;
            show();
            progress.focus();
            onChange?.(values());
        }
        function check(currentOnly) {
            let first;
            const fileIds = new Set();
            for (const field of fields) {
                if (!field.row.enabled || currentOnly && field.page !== step) continue;
                const {q, row, picker} = field;
                let issue = rules.issue(q, row.values, row.required, fileIds);
                if (q.kind === 'file' && context.continuation) continue;
                if (q.kind === 'file') {
                    if (picker?.pending()) issue = ['formFilePending'];
                    else if (!picker && row.required) issue = ['formFileUnavailable'];
                    else if (picker && !picker.validate()) issue = ['formFileInvalid'];
                } else if (!issue && field.inputs[0]?.validity.badInput) issue = ['invalid'];
                else if (!issue && q.kind === 'email' && field.inputs[0].validity.typeMismatch) issue = ['formEmail'];
                problem(field, issue);
                if (issue && !first) first = field;
            }
            if (!first) return true;
            if (first.page !== step) {
                step = first.page;
                show();
                onChange?.(values());
            }
            const control = [...first.wrap.querySelectorAll('input:not([type=hidden]), textarea, select, button')]
                .find(node => !node.disabled && !node.closest('[hidden]'));
            if (control) control.focus();
            else {
                first.error.tabIndex = -1;
                first.error.focus();
            }
            return false;
        }
        restore({values: options.values, step: options.step});
        return {
            ready, values, snapshot, restore, uploading,
            editable: () => !destroyed && !context.disabled,
            payload: () => rules.payload(rows),
            validate: () => !destroyed && !context.disabled && ready() && check(false),
            setDisabled(disabled, closed = false) {
                if (destroyed || context.disabled === disabled && context.closed === closed) return;
                context.disabled = disabled;
                context.closed = closed;
                reconcile();
            },
            destroy() {
                destroyed = true;
                for (const field of fields) field.picker?.destroy();
                root.remove();
            }
        };
    }
    return {mount};
})();
