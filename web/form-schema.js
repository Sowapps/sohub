// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// Transport-independent rules shared by question cards and action parameters.
// The service validates the answers again against the original schema.
window.SoHubFormSchema = (() => {
    const kinds = ['text', 'textarea', 'email', 'url', 'tel', 'number', 'date', 'time',
        'boolean', 'single', 'multiple', 'slider', 'file'];
    const keys = ['id', 'kind', 'label', 'labels', 'required', 'help', 'placeholder', 'defaults',
        'min', 'max', 'step', 'options', 'choices', 'searchable', 'cards', 'visible_if', 'enabled_if',
        'required_if', 'page', 'review', 'blocks'];
    const shape = (item, allowed) => !!item && typeof item === 'object' && !Array.isArray(item)
        && Object.keys(item).every(key => allowed.includes(key));
    const list = (items, max) => Array.isArray(items) && items.length >= 1 && items.length <= max;
    const size = value => Array.from(value).length;
    const control = /[\p{Cc}\p{Cf}\u2028\u2029]/u;
    const safe = (value, multiline) => !control.test(multiline ? value.replace(/[\n\t]/g, '') : value);
    const line = (value, max, multiline = false) => typeof value === 'string' && value.trim() !== ''
        && size(value) <= max && safe(value, multiline);
    const labels = item => !('labels' in item) || (shape(item.labels, ['en', 'fr'])
        && line(item.labels.en, 200) && line(item.labels.fr, 200));
    const options = field => field.choices || (field.options || []).map(value => ({value, label: value}));
    const limit = kind => ({multiple: 20, file: 4, textarea: 4096})[kind] || 1000;
    const decimal = value => typeof value === 'string' && /^-?(?:0|[1-9][0-9]{0,8})(?:\.[0-9]{1,6})?$/.test(value);
    // At most nine integral and six fractional digits. Work in millionths so
    // e.g. (0.3 - 0.1) / 0.1 is an exact integral number of steps.
    const scaled = value => Math.round(Number(value) * 1e6);
    const date = value => /^\d{4}-\d\d-\d\d$/.test(value) && !value.startsWith('0000-')
        && Number.isFinite(Date.parse(value)) && new Date(value).toISOString().slice(0, 10) === value;
    const time = value => /^(?:[01]\d|2[0-3]):[0-5]\d$/.test(value);
    const file = value => /^[\da-f]{8}-(?:[\da-f]{4}-){3}[\da-f]{12}$/.test(value);

    function validRule(rule, previous) {
        function simple(item) {
            if (!shape(item, ['id', 'op', 'value']) || !previous.has(item.id)) return false;
            if (item.op === 'set') return !('value' in item);
            const kind = previous.get(item.id);
            return (kind === 'multiple' ? item.op === 'contains' : kind !== 'file' && ['eq', 'ne'].includes(item.op))
                && line(item.value, 4096, true);
        }
        if (simple(rule)) return true;
        if (!shape(rule, ['any', 'all', 'not']) || Object.keys(rule).length !== 1) return false;
        if ('not' in rule) return simple(rule.not);
        const group = rule.any ?? rule.all;
        return list(group, 8) && group.every(simple);
    }

    function matches(rule, answers) {
        if (!rule) return true;
        const simple = item => {
            const values = answers.get(item.id);
            if (!values?.length) return false;
            if (item.op === 'set') return true;
            if (item.op === 'contains') return values.includes(item.value);
            const equal = values.length === 1 && values[0] === item.value;
            return item.op === 'eq' ? equal : !equal;
        };
        if (rule.any) return rule.any.some(simple);
        if (rule.all) return rule.all.every(simple);
        if (rule.not) return !simple(rule.not);
        return simple(rule);
    }

    function bounds(q) {
        const {kind, min, max, step} = q;
        const numeric = ['number', 'slider'].includes(kind);
        if (step !== undefined && (!numeric || !decimal(step) || scaled(step) <= 0)) return false;
        if (kind === 'slider' && (min === undefined || max === undefined)) return false;
        if (min === undefined && max === undefined) return true;
        if (kind === 'single' || kind === 'boolean') return false;
        const calendar = kind === 'date' || kind === 'time';
        const valid = numeric ? decimal : calendar ? (kind === 'date' ? date : time)
            : value => /^[1-9]\d*$/.test(value) && Number(value) <= limit(kind);
        return [min, max].every(value => value === undefined || typeof value === 'string' && valid(value))
            && (kind !== 'slider' || scaled(max) - scaled(min) >= scaled(step || '1'))
            && (min === undefined || max === undefined || (calendar ? min <= max : Number(min) <= Number(max)));
    }

    function validChoices(q, previous) {
        if (!['single', 'multiple'].includes(q.kind)) return !('options' in q || 'choices' in q || 'searchable' in q || 'cards' in q);
        if ('cards' in q && typeof q.cards !== 'boolean') return false;
        if (('options' in q) === ('choices' in q)) return false;
        if ('searchable' in q && typeof q.searchable !== 'boolean') return false;
        if (!list('choices' in q ? q.choices : q.options, 100)) return false;
        const items = options(q);
        return items.length >= 2 && new Set(items.map(item => item?.value)).size === items.length
            && items.every(item => shape(item, ['value', 'label', 'labels', 'visible_if'])
                && line(item.value, 100) && line(item.label, 200) && labels(item)
                && (!('visible_if' in item) || validRule(item.visible_if, previous)))
            && ['en', 'fr'].every(locale =>
                new Set(items.map(item => item.labels?.[locale] || item.label)).size === items.length);
    }

    function validBlock(block) {
        return shape(block, ['kind', 'text', 'title'])
            && ['markdown', 'callout', 'card', 'slide'].includes(block.kind)
            && (!('title' in block) || line(block.title, 200))
            && line(block.text, 4096, true) && !/<\/?[a-z][^>]*>/i.test(block.text)
            && !/!\[[^\]]*\]\(|\[[^\]]*\]\((?!https:\/\/)/i.test(block.text);
    }

    // An optional named-action button is verified by questionBoard. It does
    // not participate in the controls, choice filtering or review answers.
    function valid(fields, action = false) {
        if (!list(fields, action ? 31 : 32)) return false;
        const previous = new Map();
        let last = action ? 1 : 0;
        for (const q of fields) {
            if (!shape(q, keys) || typeof q.id !== 'string' || !/^[a-z][a-z0-9_]{0,31}$/.test(q.id)
                || previous.has(q.id) || action && q.id === 'action' || !kinds.includes(q.kind)
                || typeof q.required !== 'boolean' || !line(q.label, 200) || /^[!\/#?@]/.test(q.label.trim())
                || !labels(q) || Object.values(q.labels || {}).some(value => /^[!\/#?@]/.test(value.trim()))
                || !bounds(q) || !validChoices(q, previous)) return false;
            const page = 'page' in q ? q.page : 1;
            if (!Number.isInteger(page) || page < 1 || page > 16 || page < last || page > last + 1) return false;
            last = page;
            if ('review' in q && (q !== fields[0] || action || typeof q.review !== 'boolean')) return false;
            if ('help' in q && !line(q.help, 500) || 'placeholder' in q && !line(q.placeholder, 200)) return false;
            if ('blocks' in q && (!list(q.blocks, 8) || !q.blocks.every(validBlock))) return false;
            for (const key of ['visible_if', 'enabled_if', 'required_if']) {
                if (key in q && !validRule(q[key], previous)) return false;
            }
            if ('defaults' in q && (q.kind === 'file' || !list(q.defaults, 20)
                || q.defaults.some(item => typeof item !== 'string') || issue(q, q.defaults, true))) return false;
            previous.set(q.id, q.kind);
        }
        return true;
    }

    function webAddress(value) {
        if (!/^https?:\/\/[^/?#]/i.test(value) || /[\s\\]/.test(value) || /^https?:\/\/[^/?#]*@/i.test(value)) return false;
        try {
            const url = new URL(value);
            return url.hostname && !url.username && !url.password;
        } catch { return false; }
    }

    // Return a translation key and its parameters, or null for a valid answer.
    function issue(q, values, required, files = new Set()) {
        if (!values.length) return required ? ['questionMissing'] : null;
        const {kind, min, max, step} = q, [value] = values;
        const many = kind === 'multiple' || kind === 'file';
        if (many) {
            if (values.length < Number(min || 1)) return ['formMinCount', min];
            if (values.length > Number(max || limit(kind))) return ['formMaxCount', max || limit(kind)];
        } else if (values.length !== 1) return ['invalid'];
        if (new Set(values).size !== values.length) return ['invalid'];
        if (kind === 'file') {
            for (const id of values) {
                if (!file(id) || files.has(id)) return ['formFileInvalid'];
                files.add(id);
            }
            return null;
        }
        if (kind === 'single' || kind === 'multiple') {
            const allowed = new Set(options(q).map(item => item.value));
            return values.every(v => allowed.has(v)) ? null : ['invalid'];
        }
        if (kind === 'boolean') return ['true', 'false'].includes(value) ? null : ['invalid'];
        if (!value.trim()) return ['questionMissing'];
        if (!safe(value, kind === 'textarea')) return [kind === 'textarea' ? 'invalid' : 'questionLine'];
        if (kind === 'number' || kind === 'slider') {
            if (!decimal(value)) return ['formNumber'];
            if (min !== undefined && scaled(value) < scaled(min)) return ['formMin', min];
            if (max !== undefined && scaled(value) > scaled(max)) return ['formMax', max];
            const increment = step || (kind === 'slider' ? '1' : null);
            if (increment && (scaled(value) - scaled(min || '0')) % scaled(increment)) return ['formIncrement', increment, min || '0'];
            return null;
        }
        if (kind === 'date' || kind === 'time') {
            if (!(kind === 'date' ? date(value) : time(value))) return ['invalid'];
            if (min && value < min) return ['formMin', min];
            if (max && value > max) return ['formMax', max];
            return null;
        }
        if (size(value) < Number(min || 1)) return ['formShort', min];
        if (size(value) > Number(max || limit(kind))) return ['questionLong', max || limit(kind)];
        if (kind === 'email' && (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value) || value.includes('..'))) return ['formEmail'];
        if (kind === 'url' && !webAddress(value)) return ['formUrl'];
        if (kind === 'tel' && (!/^\+?[0-9(). -]{3,32}$/.test(value) || value.replace(/\D/g, '').length < 3)) return ['formTel'];
        return null;
    }

    // A single forward pass. Disabled and hidden answers never feed later
    // conditions. Filtered choices disappear in schema order, independently
    // of any temporary search in the browser.
    function resolve(schema, raw) {
        const answers = new Map();
        return schema.map(q => {
            const visible = matches(q.visible_if, answers);
            const enabled = visible && matches(q.enabled_if, answers);
            const required = enabled && (q.required || !!q.required_if && matches(q.required_if, answers));
            const choices = options(q).filter(item => matches(item.visible_if, answers));
            const input = Array.isArray(raw[q.id]) ? raw[q.id] : [];
            let selected;
            if (q.options || q.choices) selected = choices.map(item => item.value).filter(value => input.includes(value));
            else if (q.kind === 'file') selected = input.slice();
            else if (q.kind === 'textarea') selected = input.filter(value => value.trim());
            else selected = input.map(value => value.trim()).filter(Boolean);
            const values = enabled ? selected : [];
            if (values.length) answers.set(q.id, values);
            return {q, visible, enabled, required, choices, selected, values};
        });
    }

    function payload(rows) {
        const answers = [], lines = [];
        for (const {q, enabled, values} of rows) {
            if (!enabled) continue;
            if (values.length) answers.push({id: q.id, values: values.slice()});
            lines.push(q.label + ': ' + (values.length ? values.map(value => JSON.stringify(value)).join(', ') : '(no answer)'));
        }
        return {answers, text: lines.join('\n')};
    }

    return {valid, limit, options, resolve, issue, payload, file};
})();
