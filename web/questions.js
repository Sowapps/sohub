// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// Browser answers to incoming structured questions (item.form).
// No <form> element (the shell owns global form selectors), no HTML parsing, no imports.
// Cards are cached per chat object and message id so drafts survive every renderChat().
const questionBoard = (() => {
    const serverNow = () => Date.now() + (typeof clockOffset === 'number' ? clockOffset : 0);
    const CAP = 850;                // Terminal payload cap, encoded bytes.
    const SHELL_QUOTE = '\\u0027'; // JSON_HEX_APOS on the terminal adapter.
    const FIELD_ID = /^[a-z][a-z0-9_]{0,31}$/;
    const CONTROLS = /[\u0000-\u001f\u007f-\u009f\u2028\u2029\p{Cf}]/u;
    const ANSWERABLE = ['received', 'read', 'transmitted'];
    const encoder = new TextEncoder();
    const registry = new WeakMap();
    let serial = 0;
    let pressedAt = -Infinity;

    // The pointer is recorded so a deliberate click-away is told apart from a re-render that removed the field.
    document.addEventListener('pointerdown', () => { pressedAt = performance.now(); }, true);

    const copy = key => (typeof t === 'object' && t && t[key]) || key;
    const fill = (template, ...values) => { let i = 0; return template.replace(/%s/g, () => values[i++] ?? ''); };
    const size = value => Array.from(value).length;
    const oneLine = value => typeof value === 'string' && !CONTROLS.test(value);
    const bytes = value => encoder.encode(JSON.stringify(value).replaceAll("'", SHELL_QUOTE)).length;

    function validForm(form) {
        if (!Array.isArray(form) || form.length < 1 || form.length > 8) return false;
        const ids = new Set();
        return form.every(q => {
            if (!q || typeof q !== 'object' || Array.isArray(q)) return false;
            if (Object.keys(q).some(key => !['id', 'label', 'kind', 'required', 'options', 'plan', 'action'].includes(key))) return false;
            if ('action' in q && (q !== form[0] || !validAction(q))) return false;
            if ('plan' in q && (form.length !== 1 || !validPlan(q))) return false;
            if (typeof q.id !== 'string' || !FIELD_ID.test(q.id) || ids.has(q.id)) return false;
            ids.add(q.id);
            if (!oneLine(q.label) || size(q.label) < 1 || size(q.label) > 200) return false;
            if (typeof q.required !== 'boolean' || !['text', 'single', 'multiple'].includes(q.kind)) return false;
            if (q.kind === 'text') return !('options' in q);
            return Array.isArray(q.options) && q.options.length >= (q.plan || q.action ? 1 : 2) && q.options.length <= 20
                && new Set(q.options).size === q.options.length
                && q.options.every(option => oneLine(option) && size(option) >= 1 && size(option) <= 100);
        });
    }

    function validAction(q) {
        const {action,options} = q;
        return q.id === 'action' && !('plan' in q) && q.kind === 'single' && q.required === true
            && action && typeof action === 'object' && Object.keys(action).length === 2
            && typeof action.key === 'string' && /^[a-z][a-z0-9_-]{0,31}$/.test(action.key)
            && Number.isInteger(action.version) && action.version >= 1 && action.version <= 9999
            && oneLine(q.label) && !!q.label.trim() && !/^[!\/#?@]/u.test(q.label.trim())
            && Array.isArray(options) && options.length === 1 && oneLine(options[0])
            && size(options[0]) <= 80 && !!options[0].trim() && options[0].trim().toUpperCase() !== 'GO';
    }

    // Same shape as src/Protocol/Plan.php. Anything else falls back to the plain text.
    function validPlan(q) {
        const { plan } = q, line = (value, max) => oneLine(value) && size(value) >= 1 && size(value) <= max;
        return q.id === 'decision' && q.kind === 'single' && q.required === true && q.options?.[0] === 'GO'
            && plan && typeof plan === 'object' && line(plan.key, 32) && Number.isSafeInteger(plan.version) && line(plan.title, 120)
            && q.label === 'Plan '+plan.key+' · version '+plan.version
            && line(plan.duration, 40) && line(plan.progress, 60) && (plan.objective === undefined || line(plan.objective, 300))
            && Array.isArray(plan.lots) && plan.lots.length >= 1 && plan.lots.length <= 12
            && plan.lots.every(lot => lot && line(lot.name, 80) && line(lot.result, 240) && line(lot.duration, 40));
    }

    function title(plan) {
        return plan.version === 1 ? plan.title : plan.title + ' · ' + fill(copy('planVersion'), plan.version);
    }

    // Keep wire labels intact. Only summarize a structured reply to its exact, readable proposal.
    function summary(item, history) {
        if (item.form?.[0]?.plan && !item.caption && validForm(item.form)) return title(item.form[0].plan);
        if (!item.decision || !item.replyTo) return null;
        const source = history.find(row => row.id === item.replyTo && row.earlier === item.earlier);
        const question = source?.form?.[0];
        if (!question?.plan || source.direction !== 'incoming' || typeof source.text !== 'string'
            || (source.answeredBy && source.answeredBy !== item.id)
            || !validForm(source.form) || !question.options.includes(item.decision)
            || item.text !== question.label + ': ' + JSON.stringify(item.decision)) return null;
        return item.decision + ' · ' + title(question.plan);
    }

    function decision(answers) {
        const answer = answers?.[0];
        if (answers?.length === 1 && answer?.id === 'decision' && answer.values?.length === 1)
            return answer.values[0];
    }

    // Display the latest proposal at the original position. Keep the actual envelopes,
    // reply IDs and article indices intact for receipts, quotations and scrolling.
    function revisions(chat) {
        const slots = new Map(), pending = new Map(), cards = registry.get(chat);
        for (const row of chat.history) {
            const plan = row.form?.[0]?.plan;
            if (!plan || row.direction !== 'incoming' || row.observed === 'local' || row.earlier
                || !row.id || typeof row.text !== 'string' || !validForm(row.form)) continue;
            const state = cards?.get(row.id);
            // A superseded caption or reference still belongs in the conversation.
            if (row.parts) {
                pending.delete(plan.key);
                continue;
            }
            const first = pending.get(plan.key);
            if (first) {
                slots.set(first, row);
                slots.set(row, first);
            }
            // Never fold an approved proposal or lose the means of verifying an uncertain GO.
            if (row.resolution || state?.resolution || row.answeredBy || state?.answeredId || state?.intent || state?.sending || state?.checking)
                pending.delete(plan.key);
            else if (!first) pending.set(plan.key, row);
        }
        return slots;
    }

    // The server applies the same rule. History is in order, so only later rows count.
    function setAside(state) {
        const action = state.item.form?.[0]?.action;
        if (action) return state.chat.history.some(row => row.direction === 'incoming'
            && row.earlier === state.item.earlier && row.form?.[0]?.action?.key === action.key
            && row.form[0].action.version > action.version);
        const plan = state.item.form?.[0]?.plan;
        if (!plan) return false;
        const rows = state.chat.history, place = rows.findIndex(row => row.id === state.id);
        return rows.slice(place + 1).some(row => row.direction === 'incoming' && row.earlier === state.item.earlier
            && row.form?.[0]?.plan?.key === plan.key && (place >= 0 || row.form[0].plan.version > plan.version));
    }

    function until(item) {
        const time = Date.parse(item.questionUntil);
        return Number.isNaN(time) ? null : time;
    }

    function mode(state) {
        const { chat, item } = state;
        if (item.answeredBy || state.answeredId) return 'answered';
        if (state.resolution) return state.resolution;
        if (state.intent) return 'unconfirmed';
        if (item.earlier || chat.point?.archived_at) return 'archived';
        // The newer version can be on another device of the same person: only the server knows it.
        if (item.superseded || state.replaced || setAside(state)) return 'aside';
        const limit = until(item);
        if (limit !== null && serverNow() >= limit) return 'expired';
        if (blocked || !canWrite(chat.point) || !ANSWERABLE.includes(item.state)) return 'unavailable';
        return 'open';
    }

    function set(node, name, value) {
        if (node.getAttribute(name) !== value) node.setAttribute(name, value);
    }

    function mark(q) {
        return q.required ? element('span', '(' + copy('questionRequired') + ')', 'questionMark') : '';
    }

    function build(chat, item) {
        const state = { chat, item, id: item.id, key: JSON.stringify(item.form), fields: new Map(), focus: null,
            sending: false, checking: false, intent: null, answeredId: null, notice: '', timer: 0 };
        const node = element('fieldset', '', 'questionCard');
        const [head] = item.form;
        const {plan,action} = head;
        node.append(element('legend', copy(plan ? 'planTitle' : 'questionTitle')));
        if (plan) describe(node, plan);
        if (action) node.append(element('strong', head.label));
        for (const q of plan || action ? item.form.slice(1) : item.form) {
            const base = 'question' + (++serial);
            const error = element('div', '', 'questionError');
            error.id = base + '-error';
            let wrap, nodes;
            if (q.kind === 'multiple') {
                wrap = element('fieldset', '', 'questionField questionGroup');
                const legend = element('legend', q.label + (q.required ? ' ' : ''));
                legend.append(mark(q));
                wrap.append(legend);
                nodes = q.options.map(option => {
                    const box = document.createElement('input');
                    box.type = 'checkbox';
                    const row = element('label', '', 'questionChoice');
                    row.append(box, element('span', option));
                    wrap.append(row);
                    return box;
                });
                wrap.setAttribute('aria-describedby', error.id);
            } else {
                wrap = element('div', '', 'questionField');
                const label = element('label', q.label + (q.required ? ' ' : ''), 'questionLabel');
                label.htmlFor = base;
                label.append(mark(q));
                let control;
                if (q.kind === 'single') {
                    control = document.createElement('select');
                    control.append(new Option(copy('questionChoose'), ''));
                    q.options.forEach((option, index) => control.append(new Option(option, String(index))));
                } else {
                    control = document.createElement('input');
                    control.type = 'text';
                    control.autocomplete = 'off';
                }
                control.id = base;
                control.required = q.required;
                control.setAttribute('aria-describedby', error.id);
                nodes = [control];
                wrap.append(label, control);
            }
            wrap.append(error);
            node.append(wrap);
            state.fields.set(q.id, { q, nodes, error });
        }
        state.count = element('div', '', 'questionCount');
        state.alert = element('div', '', 'questionError');
        state.alert.setAttribute('role', 'alert');
        state.send = element('button', action ? head.options[0] : plan ? 'GO' : copy('questionSend'), 'questionSend');
        state.check = element('button', copy('check'), 'questionCheck');
        state.send.type = state.check.type = 'button';
        state.meta = element('span', '', 'questionMeta');
        state.status = element('span', '', 'questionStatus');
        state.status.setAttribute('role', 'status');
        state.status.tabIndex = -1;
        const foot = element('div', '', 'questionFoot');
        foot.append(state.meta, state.status);
        node.append(state.count, state.alert, state.send);
        node.append(state.check, foot);
        state.node = node;
        wire(state);
        return state;
    }

    function describe(node, plan) {
        node.classList.add('planCard');
        const facts = element('dl', '', 'planFacts');
        for (const [label, value] of [['planDuration', plan.duration], ['planProgress', plan.progress]]) {
            const box = element('div', '');
            box.append(element('dt', copy(label)), element('dd', value));
            facts.append(box);
        }
        const lots = element('ol', '', 'planLots');
        for (const lot of plan.lots) {
            const row = element('li', '');
            row.append(element('strong', lot.name), element('span', lot.duration, 'questionMeta'), element('p', lot.result));
            lots.append(row);
        }
        node.append(element('h3', title(plan)));
        if (plan.objective) node.append(element('p', plan.objective));
        node.append(facts, lots);
    }

    function wire(state) {
        const { node } = state;
        state.send.addEventListener('click', () => submit(state));
        state.check.addEventListener('click', () => verify(state));
        node.addEventListener('input', event => edited(state, event));
        node.addEventListener('change', event => edited(state, event));
        node.addEventListener('keydown', event => {
            if (event.key === 'Enter' && !event.isComposing && !event.shiftKey && !event.ctrlKey && !event.altKey
                && !event.metaKey && event.target.type === 'text') {
                event.preventDefault();
                if (!state.item.form[0].action) submit(state);
            }
        });
        // Keep long-press, swipe-to-reply and the message menu of the enclosing bubble away from the fields.
        node.addEventListener('pointerdown', event => { if (!event.target.closest('button')) event.stopPropagation(); });
        node.addEventListener('contextmenu', event => event.stopPropagation());
        node.addEventListener('focusin', event => { state.focus = event.target; });
        node.addEventListener('focusout', event => {
            // A null related target is either a removal by renderChat() or a click on empty space.
            if (event.relatedTarget || performance.now() - pressedAt < 400) state.focus = null;
        });
    }

    function collect(state) {
        const answers = [], lines = [], raw = new Map();
        const [approval] = state.item.form;
        if (approval.plan) return { answers: [{ id: approval.id, values: ['GO'] }],
            text: approval.label + ': ' + JSON.stringify('GO'), raw };
        if (approval.action) {
            answers.push({ id: approval.id, values: [approval.options[0]] });
            lines.push(approval.label + ': ' + JSON.stringify(approval.options[0]));
        }
        for (const { q, nodes } of state.fields.values()) {
            let values = [];
            if (q.kind === 'text') {
                const value = nodes[0].value.trim();
                raw.set(q.id, value);
                if (value) values = [value];
            } else if (q.kind === 'single') {
                if (nodes[0].value !== '') values = [q.options[Number(nodes[0].value)]];
            } else {
                values = q.options.filter((option, index) => nodes[index].checked);
            }
            if (values.length) answers.push({ id: q.id, values });
            lines.push(q.label + ': ' + (values.length ? values.map(value => JSON.stringify(value)).join(', ') : '(no answer)'));
        }
        return { answers, text: lines.join('\n'), raw };
    }

    function problem(field, message) {
        field.error.textContent = message;
        for (const control of field.nodes) {
            if (message) control.setAttribute('aria-invalid', 'true');
            else control.removeAttribute('aria-invalid');
        }
    }

    function counter(state) {
        const used = bytes(collect(state).text);
        const label = used > CAP ? fill(copy('questionTooLong'), used, CAP) : fill(copy('questionBytes'), used, CAP);
        if (state.count.textContent !== label) state.count.textContent = label;
        state.count.classList.toggle('over', used > CAP);
        return used;
    }

    function edited(state, event) {
        for (const field of state.fields.values()) {
            if (field.nodes.includes(event.target)) problem(field, '');
        }
        state.alert.textContent = '';
        state.notice = '';
        apply(state);
    }

    function validate(state) {
        const out = collect(state);
        let first = null;
        for (const field of state.fields.values()) {
            const { q } = field;
            const present = out.answers.some(answer => answer.id === q.id);
            let message = '';
            if (q.required && !present) message = copy('questionMissing');
            else if (q.kind === 'text' && present) {
                const value = out.raw.get(q.id);
                if (!oneLine(value)) message = copy('questionLine');
                else if (size(value) > 1000) message = fill(copy('questionLong'), 1000);
            }
            problem(field, message);
            if (message && !first) first = field.nodes[0];
        }
        let alert = '';
        const used = bytes(out.text);
        if (!out.answers.length && !first) alert = copy('questionNone');
        else if (used > CAP) alert = fill(copy('questionTooLong'), used, CAP);
        state.alert.textContent = alert;
        if (first || alert) {
            (first || [...state.fields.values()][0]?.nodes[0] || state.send).focus({ preventScroll: true });
            return null;
        }
        return out;
    }

    function text(state, m) {
        if (m === 'answered') {
            const answer = state.item.answeredBy || state.answeredId;
            const known = typeof answer === 'string' && ((answer === state.answeredId && state.approved)
                || state.chat.history.some(row => row.id === answer && row.replyTo === state.id && row.approval));
            return copy(state.item.form[0].plan && known ? 'planApproved' : 'questionAnswered');
        }
        if (m === 'archived') return copy('archived');
        if (m === 'handled') return copy('interactionHandled');
        if (m === 'closed') return copy('interactionClosed');
        if (m === 'aside') return copy(state.item.form[0].action ? 'actionAside' : 'planAside');
        if (m === 'expired') return copy('questionExpired');
        if (m === 'unavailable') return copy('questionUnavailable');
        if (m === 'unconfirmed') return state.checking ? copy('pending') : state.notice || copy('questionUnconfirmed');
        if (state.sending) return copy('pending');
        return navigator.onLine ? state.notice : copy('offlineMessage');
    }

    // Idempotent: only changes what differs, so polling never disturbs typing, focus or the live region.
    function apply(state) {
        const { node, chat } = state;
        if ((state.item.answeredBy || state.resolution) && chat.formPending === state) {
            chat.formPending = null;
            queueMicrotask(()=>outbox.drain(chat));
        }
        const hadFocus = node.contains(document.activeElement);
        const m = mode(state);
        const locked = m !== 'open' || state.sending;
        node.dataset.state = m;
        for (const field of state.fields.values()) {
            for (const control of field.nodes) if (control.disabled !== locked) control.disabled = locked;
        }
        state.send.hidden = m !== 'open';
        if (state.send.hidden) state.jump?.remove();
        set(state.send, 'aria-disabled', String(state.sending || !navigator.onLine));
        state.check.hidden = !(m === 'unconfirmed' && rights.includes('messages.get'));
        set(state.check, 'aria-disabled', String(state.checking || !navigator.onLine));
        state.count.hidden = m !== 'open' || !state.fields.size;
        if (!state.count.hidden) counter(state);
        const limit = until(state.item);
        const meta = limit !== null && m === 'open' ? fill(copy(state.item.form[0].plan ? 'planUntil' : 'questionUntil'),
            new Date(limit).toLocaleString(document.documentElement.lang, { dateStyle: 'short', timeStyle: 'short' })) : '';
        if (state.meta.textContent !== meta) state.meta.textContent = meta;
        const status = text(state, m);
        if (state.status.textContent !== status) state.status.textContent = status;
        if (m !== 'open' && state.alert.textContent) state.alert.textContent = '';
        if (m === 'open' && limit !== null && !state.timer && limit > serverNow()) {
            state.timer = setTimeout(() => { state.timer = 0; apply(state); }, Math.min(limit - serverNow() + 50, 2 ** 31 - 1));
        } else if (m !== 'open' && state.timer) {
            clearTimeout(state.timer);
            state.timer = 0;
        }
        // Only when the control that held focus was just removed from use, never because of a poll.
        if (hadFocus && node.isConnected && !node.contains(document.activeElement)) {
            state.status.focus({ preventScroll: true });
        }
    }

    function restoreFocus(state) {
        queueMicrotask(() => {
            const target = state.focus;
            if (!target || !state.node.isConnected || !state.node.contains(target) || target.disabled
                || target.closest('[hidden]') || (document.activeElement && document.activeElement !== document.body)) return;
            target.focus({ preventScroll: true });
        });
    }

    function accept(state, intent, result) {
        const { chat, item } = state;
        const content = intent.input.content;
        if (!result?.id || !result.deliveries?.[0]) throw new Error('unavailable');
        if (result.in_reply_to !== item.id) throw new Error('request_conflict');
        if (result.content && (result.content.text !== content.text
            || (result.content.answers !== undefined && JSON.stringify(result.content.answers) !== JSON.stringify(content.answers)))) {
            throw new Error('request_conflict');
        }
        chat.change = (chat.change || 0) + 1;
        if (!chat.history.some(row => row.id === result.id)) {
            chat.history.push({ id: result.id, acceptedAt:result.created_at, text: content.text, replyTo: item.id,
                earlier:item.earlier, decision:decision(content.answers), state: result.deliveries[0].state });
        }
        const held = state.node.contains(document.activeElement);
        if (chat.formPending === state) chat.formPending = null;
        queueMicrotask(()=>outbox.drain(chat));
        state.answeredId = result.id;
        state.approved = content.answers[0]?.values[0] === 'GO';
        state.intent = null;
        state.notice = '';
        apply(state);
        if (active === chat) {
            renderChat();
            syncHistory(false, true);
        }
        // The action was replaced by a status: hand focus to it only if the user was on this card.
        if (held && state.node.isConnected && !state.node.contains(document.activeElement)) {
            state.status.focus({ preventScroll: true });
        }
    }

    function refuse(state, intent, error) {
        const code = error?.message;
        if (blocked || code === 'denied') return;
        let reread = false;
        if (code === 'interaction_closed') {
            state.intent = null;
            state.resolution = 'closed';
            reread = true;
        } else if (code === 'already_answered') {
            state.intent = null;
            state.answeredId = true;
            reread = true;
        } else if (code === 'plan_set_aside' || code === 'action_set_aside') { state.replaced = true; reread = true; }
        else if (code === 'offline') state.notice = copy('offlineMessage');
        else if (code === 'rate_limited') state.notice = copy('throttled');
        else if (code === 'invalid_input') { state.notice = copy('invalid'); reread = true; }
        else if (['not_found', 'unsupported_capability'].includes(code)) { state.notice = copy('missing'); reread = true; }
        else if (code === 'expired') { state.notice = copy('expired'); reread = true; }
        else {
            // Possible effect: never replay. Only a lookup or the next history read may settle it.
            state.intent = intent;
            state.notice = code === 'request_conflict' ? copy('conflict') : '';
        }
        apply(state);
        if (!state.intent) {
            state.chat.formPending = null;
            queueMicrotask(()=>outbox.drain(state.chat));
        }
        // The server decides whether the question is answered, expired or archived.
        if (reread && active === state.chat) syncHistory(false, true);
    }

    async function submit(state) {
        if (state.sending || state.checking || mode(state) !== 'open' || !navigator.onLine) return;
        if ((recovery.eligible() && !state.chat.initialized) || state.chat.queue.length || state.chat.formPending) {
            state.notice = copy('waitForMessages');
            return apply(state);
        }
        const answer = validate(state);
        if (!answer) return;
        const intent = {
            request_id: crypto.randomUUID(),
            expires_at: new Date(serverNow() + 15 * 60 * 1000).toISOString().replace(/\.\d+Z$/, 'Z'),
            input: {
                in_reply_to: state.item.id,
                content: { type: 'text', version: 1, text: answer.text, answers: answer.answers },
            },
        };
        state.chat.formPending = state;
        state.sending = true;
        state.notice = '';
        if (state.node.contains(document.activeElement) && document.activeElement !== state.send) {
            state.send.focus({ preventScroll: true });
        }
        apply(state);
        let result, failure;
        try { result = await request('messages.send.v1', intent); } catch (error) { failure = error; }
        state.sending = false;
        try {
            if (failure) throw failure;
            accept(state, intent, result);
        } catch (error) {
            refuse(state, intent, error);
        }
    }

    async function verify(state) {
        const intent = state.intent;
        if (!intent || state.checking || state.sending || !navigator.onLine) return;
        state.checking = true;
        apply(state);
        try {
            const result = await request('messages.get.v1?original_request_id=' + encodeURIComponent(intent.request_id));
            state.checking = false;
            accept(state, intent, result);
        } catch (error) {
            state.checking = false;
            if (blocked || error.message === 'denied') return;
            state.notice = error.message === 'not_found' ? copy('noProof') : error.message === 'request_conflict'
                ? copy('conflict') : copy('uncertain');
            apply(state);
        }
    }

    function observe(state, item) {
        if (item.resolution) {
            state.resolution = item.resolution;
            state.intent = null;
        }
        if (item.answeredBy) state.answeredId = item.answeredBy;
        if (item.superseded) state.replaced = true;
    }

    function card(chat, item) {
        if (!item || item.direction !== 'incoming' || item.observed === 'local' || !item.id
            || typeof item.text !== 'string' || !validForm(item.form)) return null;
        if (!registry.has(chat)) registry.set(chat, new Map());
        const cards = registry.get(chat);
        let state = cards.get(item.id);
        if (state && state.key !== JSON.stringify(item.form)) {
            clearTimeout(state.timer);
            state = null;
        }
        if (!state) {
            state = build(chat, item);
            cards.set(item.id, state);
        }
        state.item = item;
        observe(state, item);
        apply(state);
        restoreFocus(state);
        return state.placeholder || state.node;
    }

    // Lend the live card, including its draft, pending intent and timer, to the drawer.
    // The inert snapshot holds the same space in the conversation across redraws.
    function review(chat,item,detail) {
        const node = card(chat,item);
        if (!node) return;
        const state = registry.get(chat).get(item.id);
        const placeholder = node.cloneNode(true);
        placeholder.inert = true;
        for (const field of placeholder.querySelectorAll('[id]')) field.removeAttribute('id');
        state.placeholder = placeholder;
        node.replaceWith(placeholder);
        detail.append(node);
        return () => {
            delete state.placeholder;
            placeholder.replaceWith(node);
        };
    }

    function refresh(chat) {
        for (const state of registry.get(chat)?.values() ?? []) {
            const row = chat.history.find(entry => entry.id === state.id);
            if (row && validForm(row.form) && JSON.stringify(row.form) === state.key) {
                state.item = row;
                observe(state, row);
            }
            apply(state);
        }
    }

    // A closure can arrive while a different part of the thread is visible.
    // Revalidate the open detail and shortcut only. Never fetch the missing history.
    async function revalidate() {
        const chat = active;
        if (!chat?.authorized || blocked || !rights.includes('messages.list') || document.hidden || !navigator.onLine || Date.now()<retryAt) return;
        const visit = chat.visit, epoch = startRead();
        for (const state of registry.get(chat)?.values() ?? []) {
            if (state.revalidating === epoch || !state.node.isConnected && !state.jump?.isConnected
                || !['open','unconfirmed'].includes(mode(state))) continue;
            if (!state.placeholder && !state.jump?.isConnected) continue;
            state.revalidating = epoch;
            try {
                // A receipt alone omits supersession. An exact history read
                // also covers a replacement delivered to another device.
                const query = new URLSearchParams({contact_point_id:chat.point.id, sessions:'continuous',
                    message_id:state.id, limit:1});
                const page = await request('messages.list.v1?'+query);
                if (active!==chat || blocked || visit!==chat.visit || lateRead(epoch)) return;
                if (chat.historyScope!==page.history_scope || page.archived_at) continue;
                const item = page.items.find(row=>row.id===state.id && row.contact_point_id===chat.point.id);
                if (!item || (!item.resolution && !item.answered_by && !item.superseded)) continue;
                observe(state,{resolution:item.resolution,answeredBy:item.answered_by,superseded:item.superseded});
                apply(state);
            } catch { /* A failed lookup grants no extra action. The server rechecks every answer. */ }
            finally { if (state.revalidating === epoch) delete state.revalidating; }
        }
    }
    for (const event of ['sohub-change','visibilitychange','resume']) document.addEventListener(event,revalidate);
    window.addEventListener('online',revalidate);

    function forget(chat) {
        for (const state of registry.get(chat)?.values() ?? []) clearTimeout(state.timer);
        registry.delete(chat);
    }

    for (const name of ['online', 'offline']) {
        window.addEventListener(name, () => {
            try { if (active) refresh(active); } catch { /* The shell is not ready yet. */ }
        });
    }

    function showShortcut(state, history, page) {
        const jump = element('button',fill(copy('reviewPlan'),title(state.item.form[0].plan)),'reviewPlan');
        jump.type = 'button';
        jump.setAttribute('aria-haspopup','dialog');
        jump.onclick = () => {
            if (page && (page!==state.chat.planPage || !currentPage(state.chat,page))) return;
            if (history.contains(jump) && mode(state) === 'open') threadDrawer.review(state.chat,state.item);
        };
        state.jump = jump;
        if (page) page.jump = jump;
        history.append(jump);
    }

    function shortcut(chat, history) {
        const cards = registry.get(chat);
        if (!cards) return;
        for (let index = chat.history.length - 1; index >= 0; index--) {
            const state = cards.get(chat.history[index].id);
            const plan = state?.item.form[0].plan;
            const slot = state?.placeholder || state?.node;
            if (!plan || !history.contains(slot) || mode(state) !== 'open') continue;
            const article = slot.closest('article');
            if (!article.matches(':has(~ article:not([hidden]))')) return;
            return showShortcut(state,history);
        }
        const page = chat.planPage;
        if (page?.states && currentPage(chat,page) && history.querySelector('article:not([hidden])')) {
            const next = page.states.find(state=>mode(state)==='open' && !chat.history.some(item=>item.id===state.id));
            if (next) showShortcut(next,history,page);
        }
    }

    function currentPage(chat,page) {
        return active===chat && !blocked && chat.authorized && !page.dirty && chat.visit===page.visit && !lateRead(page.epoch)
            && chat.historyScope===page.scope && chat.cursor && canWrite(chat.point);
    }

    // Read the drawer's first page once per authorized window, without adding a row,
    // moving the history cursor or treating a preview as a message receipt.
    async function discover(chat) {
        const previous = chat.planPage;
        if (previous && currentPage(chat,previous) && chat.history.some(row=>row.id===previous.anchor)) return;
        if (previous) {
            previous.jump?.remove();
            delete chat.planPage;
        }
        if (!chat.cursor || !canWrite(chat.point) || !chat.history.length) return;
        const page = chat.planPage = {visit:chat.visit,epoch:startRead(),scope:chat.historyScope,anchor:chat.history.at(-1).id};
        const query = new URLSearchParams({contact_point_id:chat.point.id,sessions:'continuous',category:'interactions',limit:12});
        try {
            const result = await request('messages.list.v1?'+query);
            if (page!==chat.planPage || !currentPage(chat,page)) return;
            if (result.archived_at || result.history_scope!==page.scope) return;
            const rows = historyRows(chat,result).reverse();
            page.states = [];
            for (const item of rows) {
                if (!item.form?.[0]?.plan || item.earlier || chat.history.some(row=>row.id===item.id)) continue;
                if (!card(chat,item)) continue;
                const state = registry.get(chat).get(item.id);
                if (mode(state)!=='open') continue;
                page.states.push(state);
            }
            if (page.states.length && !$('#history .reviewPlan')) shortcut(chat,$('#history'));
        } catch {
            // Retry on the next authorized history refresh. Never delay the editor.
            if (chat.planPage===page) delete chat.planPage;
        }
    }

    return { card, review, refresh, forget, revisions, shortcut, discover, title, summary, decision };
})();

function questionCard(chat, item) { return questionBoard.card(chat, item); }
function questionRefresh(chat) { questionBoard.refresh(chat); }
function questionForget(chat) { questionBoard.forget(chat); }
