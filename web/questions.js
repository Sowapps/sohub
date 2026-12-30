// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// Browser answers to incoming structured questions (item.form).
// No <form> element (the shell owns global form selectors), no HTML parsing, no imports.
// Cards are cached per chat object and message id so drafts survive every renderChat().
const questionBoard = (() => {
    const serverNow = () => Date.now() + (typeof clockOffset === 'number' ? clockOffset : 0);
    const CAP = 8192;
    const CONTROLS = /[\u0000-\u001f\u007f-\u009f\u2028\u2029\p{Cf}]/u;
    const ANSWERABLE = ['received', 'read', 'transmitted'];
    const encoder = new TextEncoder();
    const registry = new WeakMap();
    let pressedAt = -Infinity;

    // The pointer is recorded so a deliberate click-away is told apart from a re-render that removed the field.
    document.addEventListener('pointerdown', () => { pressedAt = performance.now(); }, true);

    const copy = key => (typeof t === 'object' && t && t[key]) || key;
    const fill = (template, ...values) => { let i = 0; return template.replace(/%s/g, () => values[i++] ?? ''); };
    const size = value => Array.from(value).length;
    const oneLine = value => typeof value === 'string' && !CONTROLS.test(value);
    const bytes = value => encoder.encode(value).length;

    function validForm(form) {
        if (!Array.isArray(form) || !form.length || form.length > 32) return false;
        const [head] = form;
        if (!head || typeof head !== 'object') return false;
        if ('plan' in head || 'action' in head) {
            const plan = 'plan' in head;
            const allowed = ['id','label','kind','required','options', ...(plan ? ['plan'] : ['action','review'])];
            if (Object.keys(head).some(key => !allowed.includes(key)) || !Array.isArray(head.options)
                || !head.options.length || new Set(head.options).size !== head.options.length
                || !head.options.every(item => oneLine(item) && size(item) >= 1 && size(item) <= 100)) return false;
            if (plan) return form.length === 1 && head.options.length <= 20 && validPlan(head);
            return validAction(head) && size(head.label) <= 200 && (!('review' in head) || typeof head.review === 'boolean')
                && (form.length === 1 || window.SoHubFormSchema.valid(form.slice(1), true));
        }
        return window.SoHubFormSchema.valid(form);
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
        const disabled = q.plan?.schedule_unavailable;
        const { plan } = q, line = (value, max) => oneLine(value) && size(value) >= 1 && size(value) <= max;
        return q.id === 'decision' && q.kind === 'single' && q.required === true && q.options?.[0] === 'GO'
            && plan && typeof plan === 'object' && line(plan.key, 32) && Number.isSafeInteger(plan.version) && line(plan.title, 120)
            && q.label === 'Plan '+plan.key+' · version '+plan.version
            && line(plan.duration, 40) && line(plan.progress, 60) && (plan.objective === undefined || line(plan.objective, 300))
            && (plan.preview === undefined || line(plan.preview,240) && !!plan.preview.trim())
            && (plan.night_start === undefined || plan.night_start === '23:00' && plan.preview === undefined
                && q.options.length===2 && q.options[1]==='GON')
            && (disabled === undefined || plan.preview && disabled && line(disabled.time,5)
                && /^([01][0-9]|2[0-3]):[0-5][0-9]$/.test(disabled.time)
                && line(disabled.reason,160) && !!disabled.reason.trim())
            && Array.isArray(plan.lots) && plan.lots.length >= 1 && plan.lots.length <= 12
            && plan.lots.every(lot => lot && (lot.style === undefined || ['regular','opening'].includes(lot.style)) && line(lot.name, 80) && line(lot.result, 240) && line(lot.duration, 40));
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
        const label = question.plan.night_start && item.decision==='GON' ? copy('planNight') : item.decision;
        return label + ' · ' + title(question.plan);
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
        // Preview is a property of the original plan. It remains inert even
        // before a client has synchronized the compatibility resolution.
        if (item.form?.[0]?.plan?.preview) return 'closed';
        if (item.answeredBy || state.answeredId) return 'answered';
        if (state.resolution) return state.resolution;
        if (state.intent && !item.superseded && !state.replaced) return 'unconfirmed';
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

    function build(chat, item) {
        const state = { chat, item, id: item.id, key: JSON.stringify(item.form), focus: null,
            sending: false, checking: false, intent: null, answeredId: null, notice: '', timer: 0 };
        const node = element('fieldset', '', 'questionCard');
        const [head] = item.form;
        const {plan,action} = head;
        node.append(element('legend', copy(plan?.preview ? 'planPreview' : plan ? 'planTitle' : 'questionTitle')));
        if (plan) describe(node, plan);
        if (action) node.append(element('strong', head.label));
        const schema = plan || action ? item.form.slice(1) : item.form;
        if (schema.length) {
            state.form = window.SoHubForms.mount(node, {
                schema, action: !!action, review: head.review, chat, messageId: item.id,
                disabled: mode(state) !== 'open',
                onChange() {
                    state.alert.textContent = '';
                    state.notice = '';
                    apply(state);
                    if (mode(state) === 'open' && !state.sending)
                        window.SoHubDrafts?.save(state.id, state.form.snapshot());
                }
            });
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
        if (plan?.night_start) {
            state.night = element('button', copy('planNight'), 'questionSend nightDecision');
            state.night.type = 'button';
            node.append(state.night);
        }
        node.append(state.check, foot);
        showUnavailable(node,plan);
        state.draftStatus = element('small','','questionDraft');
        state.draftStatus.hidden = true;
        state.draftStatus.setAttribute('role','status');
        if (state.form) {
            node.append(state.draftStatus);
            state.sharing = window.SoHubContinuations?.offer(node, state.id, state.form, () => {
                state.alert.textContent = '';
                apply(state);
            });
        }
        state.node = node;
        wire(state);
        return state;
    }

    // Tracking embeds an inert projection. Never move a live decision out of
    // history or register a second set of handlers for the same message.
    function preview(form) {
        if (!validForm(form) || !form[0].plan?.preview) return null;
        const plan = form[0].plan;
        const node = element('fieldset','','questionCard');
        node.disabled = true;
        node.dataset.state = 'closed';
        node.append(element('legend',copy('planPreview')));
        describe(node,plan);
        const go = element('button','GO','questionSend');
        go.type = 'button';
        go.disabled = true;
        node.append(go,element('span',plan.preview,'questionStatus'));
        showUnavailable(node,plan);
        return node;
    }

    // This is a capability explanation. No event handler or scheduling intent.
    function showUnavailable(node,plan) {
        const disabled=plan?.schedule_unavailable;
        if (!disabled) return;
        const [hours,minutes]=disabled.time.split(':');
        const time=minutes==='00'?fill(copy('planHour'),hours):disabled.time;
        const label=element('button',fill(copy('planSchedule'),time),'questionSend scheduleDisabled');
        label.disabled=true;
        label.type='button';
        node.append(label,element('small',disabled.reason,'scheduleReason'));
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
            if (lot.style === 'opening') row.classList.add('openingLot');
            row.append(element('strong', lot.name), element('span', lot.duration, 'questionMeta'), element('p', lot.result));
            lots.append(row);
        }
        node.append(element('h3', title(plan)));
        if (plan.objective) node.append(element('p', plan.objective));
        node.append(facts, lots);
    }

    function wire(state) {
        const { node } = state;
        if (state.item.form[0].plan) {
            function decisionTap(button, value) {
                touch.tap(button, () => {
                    if (active === state.chat && !document.hidden && button.isConnected
                        && registry.get(active)?.get(state.id) === state) void submit(state,value);
                });
            }
            decisionTap(state.send,'GO');
            if (state.night) decisionTap(state.night,'GON');
        } else state.send.addEventListener('click', () => submit(state));
        state.check.addEventListener('click', () => verify(state));
        node.addEventListener('keydown', event => {
            if (event.key === 'Enter' && !event.isComposing && !event.shiftKey && !event.ctrlKey && !event.altKey
                && !event.metaKey && event.target.type === 'text') {
                event.preventDefault();
                if (!state.item.form[0].action && state.form?.ready()) submit(state);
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

    function collect(state,choice) {
        const [head] = state.item.form;
        const out = state.form?.payload() || {answers: [], text: ''};
        if (head.plan || head.action) {
            const value = head.plan ? choice : head.options[0];
            out.answers.unshift({id: head.id, values: [value]});
            out.text = head.label + ': ' + JSON.stringify(value) + (out.text ? '\n' + out.text : '');
        }
        return out;
    }

    function counter(state) {
        const used = bytes(collect(state).text);
        const label = used > CAP ? fill(copy('questionTooLong'), used, CAP) : fill(copy('questionBytes'), used, CAP);
        if (state.count.textContent !== label) state.count.textContent = label;
        state.count.classList.toggle('over', used > CAP);
        return used;
    }

    function validate(state,choice) {
        if (state.form && !state.form.validate()) return null;
        const out = collect(state,choice);
        const used = bytes(out.text);
        state.alert.textContent = !out.answers.length ? copy('questionNone')
            : used > CAP ? fill(copy('questionTooLong'), used, CAP) : '';
        if (!state.alert.textContent) return out;
        state.alert.tabIndex = -1;
        state.alert.focus();
        return null;
    }

    function text(state, m) {
        if (m === 'answered') {
            const answer = state.item.answeredBy || state.answeredId;
            if (state.night && typeof answer==='string' && ((answer===state.answeredId && state.accepted==='GON')
                || state.chat.history.some(row=>row.id===answer && row.replyTo===state.id && row.decision==='GON'))) {
                return copy('planNightSent');
            }
            const known = typeof answer === 'string' && ((answer === state.answeredId && state.accepted==='GO')
                || state.chat.history.some(row => row.id === answer && row.replyTo === state.id && row.approval));
            return copy(state.item.form[0].plan && known ? 'planApproved' : 'questionAnswered');
        }
        if (m === 'archived') return copy('archived');
        if (m === 'handled') return copy('interactionHandled');
        if (m === 'closed') return state.item.form?.[0]?.plan?.preview || copy('interactionClosed');
        if (m === 'aside') return copy(state.item.form[0].action ? 'actionAside' : 'planAside');
        if (m === 'expired') return copy('questionExpired');
        if (m === 'unavailable') return copy('questionUnavailable');
        if (m === 'unconfirmed') return state.checking ? copy('pending') : state.notice || copy('questionUnconfirmed');
        if (state.sending) return copy(state.sendingNight ? 'planNightPending' : 'pending');
        return navigator.onLine ? state.notice : copy('offlineMessage');
    }

    // Idempotent: only changes what differs, so polling never disturbs typing, focus or the live region.
    function apply(state) {
        const { node, chat } = state;
        if ((state.item.answeredBy || state.resolution || state.replaced) && chat.formPending === state) {
            chat.formPending = null;
            queueMicrotask(()=>outbox.drain(chat));
        }
        const hadFocus = node.contains(document.activeElement);
        const m = mode(state);
        const locked = m !== 'open' || state.sending;
        node.dataset.state = m;
        const closed = ['answered','expired','handled','closed','archived','aside'].includes(m);
        state.form?.setDisabled(locked, closed);
        state.sharing?.update();
        if (state.form && !state.cleared && closed) {
            state.cleared = true;
            state.sharing?.destroy();
            window.SoHubDrafts?.clear(state.id);
        }
        // A completed decision stays legible, with every native control inert.
        if (node.disabled !== closed) node.disabled = closed;
        state.send.hidden = !closed && (m !== 'open' || !!state.form && !state.form.ready());
        const approving = !!state.item.form[0].plan && state.sending && !closed;
        if (state.send.disabled !== (closed || approving)) state.send.disabled = closed || approving;
        if (state.item.form[0].plan) {
            const label = approving && !state.sendingNight ? copy('pending') : state.night ? copy('planNow') : 'GO';
            if (state.send.textContent !== label) state.send.textContent = label;
            if (state.night) {
                state.night.hidden = state.send.hidden;
                state.night.disabled = state.send.disabled;
                set(state.night, 'aria-disabled', String(locked || !navigator.onLine));
            }
        }
        if (state.send.hidden || closed) state.jump?.remove();
        set(state.send, 'aria-disabled', String(locked || !navigator.onLine));
        state.check.hidden = !(m === 'unconfirmed' && rights.includes('messages.get'));
        set(state.check, 'aria-disabled', String(state.checking || !navigator.onLine));
        state.count.hidden = m !== 'open' || !state.form;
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
        const plan=item.form?.[0]?.plan;
        if (plan && decision(content.answers)==='GO' && !item.earlier) {
            chat.ongoing={id:result.id,plan_id:item.id,title:plan.title,state:'approved',pending:result.deliveries?.[0]?.state==='recorded'};
        }
        if (!chat.history.some(row => row.id === result.id)) {
            chat.history.push({ id: result.id, acceptedAt:result.created_at, text: content.text, replyTo: item.id,
                earlier:item.earlier, decision:decision(content.answers), state: result.deliveries[0].state });
        }
        const held = state.node.contains(document.activeElement);
        if (chat.formPending === state) chat.formPending = null;
        queueMicrotask(()=>outbox.drain(chat));
        state.answeredId = result.id;
        state.accepted = decision(content.answers);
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
        // A refresh can retire this card and let the next answer start
        // before the older request returns.
        if (!state.intent && state.chat.formPending === state) {
            state.chat.formPending = null;
            queueMicrotask(()=>outbox.drain(state.chat));
        }
        // The server decides whether the question is answered, expired or archived.
        if (reread && active === state.chat) syncHistory(false, true);
    }

    async function submit(state,choice) {
        if (state.sending || state.checking || mode(state) !== 'open' || !navigator.onLine) return;
        if (state.item.form[0].plan && choice!=='GO' && !(choice==='GON' && state.night)) return;
        if ((recovery.eligible() && !state.chat.initialized) || state.chat.queue.length || state.chat.formPending) {
            state.notice = copy('waitForMessages');
            return apply(state);
        }
        const answer = validate(state,choice);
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
        state.sendingNight = choice==='GON';
        state.notice = '';
        const target = state.sendingNight ? state.night : state.send;
        if (state.node.contains(document.activeElement) && document.activeElement !== target) {
            target.focus({ preventScroll: true });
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
        if (item.superseded) {
            state.replaced = true;
            state.intent = null;
        }
    }

    async function loadDraft(state) {
        const draft = await window.SoHubDrafts.load(state.id,state.draftStatus);
        // The card may have closed, been replaced, or acquired a local edit
        // while storage was opening. Never displace a living control.
        if (draft && registry.get(state.chat)?.get(state.id) === state && mode(state) === 'open'
            && !state.sending && state.form.restore(draft)) apply(state);
    }

    function card(chat, item) {
        if (!item || item.direction !== 'incoming' || item.observed === 'local' || !item.id
            || typeof item.text !== 'string' || !validForm(item.form)) return null;
        if (!registry.has(chat)) registry.set(chat, new Map());
        const cards = registry.get(chat);
        let state = cards.get(item.id);
        if (state && state.key !== JSON.stringify(item.form)) {
            clearTimeout(state.timer);
            state.sharing?.destroy();
            state.form?.destroy();
            state = null;
        }
        if (!state) {
            state = build(chat, item);
            cards.set(item.id, state);
        }
        state.item = item;
        observe(state, item);
        apply(state);
        if (state.form && !state.draftRead && window.SoHubDrafts && mode(state) === 'open') {
            state.draftRead = true;
            void loadDraft(state);
        }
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
        for (const state of registry.get(chat)?.values() ?? []) {
            clearTimeout(state.timer);
            state.sharing?.destroy();
            state.form?.destroy();
        }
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

    // A field name is only a navigation hint. Only the originating client
    // can bind an answer to a live native prompt and interpret its values.
    function pendingChoice(chat, item) {
        const [field] = item.form || [];
        if (item.earlier || item.form?.length !== 1 || field?.kind !== 'single' || !field.required || field.plan || field.action
            || field.defaults?.length || !/^sohub_(read_once|choice)_[a-f0-9]{16}$/.test(field.id)
            || !Number.isFinite(until(item)) || !card(chat,item)) return false;
        const state = registry.get(chat).get(item.id);
        return mode(state)==='open' && !state.sending;
    }

    return { card, preview, review, refresh, forget, revisions, shortcut, discover, title, summary, decision, pendingChoice };
})();

function questionCard(chat, item) { return questionBoard.card(chat, item); }
function questionRefresh(chat) { questionBoard.refresh(chat); }
function questionForget(chat) { questionBoard.forget(chat); }
