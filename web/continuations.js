// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// The original card keeps its normal delivery path. A continuation has only
// an opaque draft identifier and a time limit. It never opens a conversation.
window.SoHubContinuations = (() => {
    const drafts = window.SoHubDrafts;
    const now = () => Date.now() + clockOffset;
    const time = until => new Date(until).toLocaleTimeString(document.documentElement.lang,
        {hour:'2-digit', minute:'2-digit'});
    const deadline = until => t.sharedUntil.replace('%s', time(until));
    const sources = new Set();
    let ended = false;

    function button(text, click, style = '') {
        const node = element('button', text, style);
        node.type = 'button';
        node.onclick = click;
        return node;
    }

    function offer(host, key, form, restored) {
        const box = element('div', '', 'draftSharing');
        const start = button(t.continueDevices, () => { confirm.hidden = false; update(); share.focus(); });
        const confirm = element('div', '');
        confirm.hidden = true;
        const share = button(t.startSharing, () => run(true));
        const cancel = button(t.cancel, () => { confirm.hidden = true; update(); start.focus(); });
        confirm.append(element('p', t.shareDraftHelp), share, cancel);
        const active = element('span', '');
        const check = button(t.checkDraft, () => run(null));
        const stop = button(t.stopSharing, () => run(false));
        const warning = element('div', '');
        const replace = button(t.getDraft, () => {
            if (!form.editable() || busy) return;
            if (drafts.accept(key, displayed, draft => form.restore(draft, true))) {
                restored();
                message.textContent = t.draftRecovered;
            } else message.textContent = form.uploading() ? t.formFilePending : t.checkDraft;
            update();
        });
        const keep = button(t.keepDraft, () => { dismissed = displayed; update(); check.focus(); });
        warning.append(element('p', t.replaceDraftHelp), replace, keep);
        const message = element('span', '');
        message.setAttribute('role','status');
        box.append(start, confirm, active, check, warning, stop, message);
        host.append(box);
        let timer, displayed, dismissed, busy = false, disposed = false;

        function update() {
            clearTimeout(timer);
            if (disposed || ended || !form.editable()) { box.hidden = true; return; }
            const {until, remote, conflict} = drafts.status(key);
            const remaining = Date.parse(until) - now();
            const sharing = remaining > 0;
            displayed = remote;
            box.hidden = !sharing && !conflict && !Object.keys(form.values()).length;
            if (box.hidden) return;
            if (sharing) timer = setTimeout(update, remaining + 10);
            active.textContent = sharing ? deadline(until) : '';
            active.hidden = stop.hidden = !sharing;
            check.hidden = !sharing && !conflict && !until;
            if (sharing || conflict) confirm.hidden = true;
            start.hidden = sharing || conflict || !confirm.hidden;
            warning.hidden = remote == null || dismissed === remote;
            for (const action of box.querySelectorAll('button')) action.disabled = busy;
            share.disabled = busy || form.uploading();
            replace.disabled = busy || form.uploading();
        }

        async function run(enabled, quiet = false) {
            if (busy || ended || disposed || !form.editable()) return;
            if (enabled === null) dismissed = null;
            busy = true;
            if (!quiet) message.textContent = t.loading;
            update();
            try {
                if (enabled === null) await drafts.inspect(key);
                else await drafts.share(key, enabled, form.snapshot());
                if (disposed || ended) return;
                confirm.hidden = true;
                if (!quiet) message.textContent = enabled === false ? t.sharingStopped
                    : enabled || drafts.status(key).conflict ? '' : t.draftCurrent;
            } catch (error) {
                if (!disposed && !ended && !quiet)
                    message.textContent = error === 409 ? t.formDraftConflict : t.draftCheckFailed;
            } finally {
                busy = false;
                update();
            }
        }
        function refresh() {
            if (box.isConnected && !box.hidden && drafts.status(key).until) void run(null,true);
        }
        const unwatch = drafts.watch(key,update);
        sources.add(refresh);
        update();
        return {
            update,
            destroy() {
                disposed = true;
                clearTimeout(timer);
                sources.delete(refresh);
                unwatch();
                box.remove();
            }
        };
    }

    const list = document.querySelector('#continuations');
    const panel = document.querySelector('#continuationEditor');
    let entries = [], current, timer, reading;
    async function requestDraft(id = '', snapshot) {
        const headers = {'X-SoHub-View': document.body.dataset.scope};
        if (snapshot) headers['Content-Type']='application/json';
        const response = await fetch('/app/form-continuations' + (id ? '/' + id : ''), {
            method:snapshot ? 'POST' : 'GET', headers, cache:'no-store', redirect:'error',
            signal:AbortSignal.timeout(6000), body:snapshot ? JSON.stringify(snapshot) : undefined
        });
        if (!response.ok) throw response.status;
        return response.json();
    }

    function close() {
        current?.form?.destroy();
        current = null;
        if (panel?.open) panel.close();
        panel?.replaceChildren();
    }
    function display() {
        clearTimeout(timer);
        entries = entries.filter(entry => Date.parse(entry.until) > now());
        if (current && !entries.some(item => item.id === current.id)) {
            close();
            if (!ended) touch.say(t.draftGone);
        }
        if (entries.length) timer = setTimeout(display, Math.min(...entries.map(item => Date.parse(item.until))) - now() + 10);
        list.hidden = !entries.length;
        const buttons = new Map(Array.from(list.children, node => [node.dataset.id,node]));
        for (const entry of entries) {
            let node = buttons.get(entry.id);
            if (!node) {
                node = button('', () => open(entry.id));
                node.dataset.id = entry.id;
                node.setAttribute('aria-haspopup','dialog');
                list.append(node);
            }
            const text = t.resumeNamed.replace('%s', () => entry.label);
            if (node.textContent !== text) node.textContent = text;
            buttons.delete(entry.id);
        }
        for (const node of buttons.values()) node.remove();
    }
    function unavailable(state, error) {
        if (current !== state || ended) return;
        if ([401,403,404,410].includes(error)) {
            entries = entries.filter(item => item.id !== state.id);
            display();
        } else state.message.textContent = t.draftCheckFailed;
    }

    async function open(id) {
        if (ended || panel.open || !entries.some(item => item.id === id && Date.parse(item.until) > now())) return;
        const state = current = {id, message:element('p', t.loading), edits:0};
        state.message.setAttribute('role','status');
        const heading = element('div','','draftHeading');
        const dismiss = button('×', close);
        dismiss.setAttribute('aria-label', t.close);
        heading.append(element('strong', t.resumeDraft), dismiss);
        const content = element('div','','draftEditor');
        touch.fillSheet(panel, heading, content, state.message);
        panel.showModal();
        try {
            const data = await requestDraft(id);
            if (current !== state || ended) return;
            if (!(Date.parse(data.until) > now())) throw 404;
            const {form:schema, draft, revision} = data;
            // Removing a named button can leave a first input on page two.
            const second = schema?.[0]?.page === 2;
            if (!window.SoHubFormSchema.valid(schema, second) || !draft?.values) throw 404;
            state.revision = revision;
            state.files = schema.filter(field => field.kind === 'file').map(field => field.id);
            content.append(element('small',t.resumeDraftHelp), element('small',deadline(data.until)));
            state.form = window.SoHubForms.mount(content, {
                schema, action:second, continuation:true, values:draft.values, step:draft.step,
                onChange() {
                    state.edits++;
                    state.message.textContent = '';
                }
            });
            state.save = button(t.saveSharedDraft, () => save(state), 'primary');
            state.conflict = element('div','','draftConflict');
            state.conflict.hidden = true;
            state.conflict.append(element('p',t.replaceDraftHelp), button(t.getDraft, () => reload(state)));
            content.append(state.save, state.conflict);
            state.message.textContent = '';
        } catch (error) { unavailable(state, error); }
    }

    async function save(state) {
        if (current !== state || state.save.disabled || ended) return;
        const snapshot = state.form.snapshot(), edits = state.edits;
        // Attachment IDs remain owned by the source. Never post substitutes.
        for (const key of state.files) delete snapshot.values[key];
        state.save.disabled = true;
        state.message.textContent = t.pending;
        try {
            const data = await requestDraft(state.id, {...snapshot, revision:state.revision});
            if (current !== state || ended) return;
            state.revision = data.revision;
            state.message.textContent = state.edits === edits ? t.sharedDraftSaved : t.draftMoreEdits;
        } catch (error) {
            if (error === 409 && current === state) {
                state.message.textContent = t.formDraftConflict;
                state.conflict.hidden = false;
            } else unavailable(state,error);
        } finally {
            if (current === state) state.save.disabled = !state.conflict.hidden;
        }
    }

    async function reload(state) {
        if (current !== state || ended || state.reading) return;
        state.reading = true;
        const edits = state.edits;
        try {
            const data = await requestDraft(state.id);
            if (current !== state || ended) return;
            if (edits !== state.edits || !state.form.restore(data.draft, true)) {
                state.message.textContent = t.formDraftConflict;
                return;
            }
            state.revision = data.revision;
            state.conflict.hidden = true;
            state.save.disabled = false;
            state.message.textContent = t.draftRecovered;
        } catch (error) { unavailable(state,error); }
        finally { state.reading = false; }
    }

    // A redraw after every chat delta is not a change to the shared forms.
    // Keep explicit refresh and resume immediate, and bound passive discovery.
    let lastList = 0;
    async function refreshList(passive = false) {
        if (passive === true && (Date.now() - lastList < 10000 || typeof active !== 'undefined' && active)) return;
        if (!list || ended || reading || document.hidden || !navigator.onLine || view !== 'contacts') return;
        reading = true;
        try {
            lastList = Date.now();
            const data = await requestDraft();
            if (ended || !Array.isArray(data.items)) return;
            entries = data.items.filter(item => typeof item.label === 'string' && window.SoHubFormSchema.file(item.id));
            display();
        } catch (error) {
            if ([401,403,404].includes(error)) { entries = []; display(); }
        } finally { reading = false; }
    }
    function refresh() {
        if (ended || document.hidden || !navigator.onLine) return;
        for (const check of sources) check();
        void refreshList();
    }
    panel?.addEventListener('close', () => { if (!panel.open) close(); });
    document.addEventListener('DOMContentLoaded', refreshList);
    document.querySelector('#refresh')?.addEventListener('click', refresh);
    for (const name of ['focus','online']) window.addEventListener(name,refresh);
    for (const name of ['resume','visibilitychange']) document.addEventListener(name,refresh);
    document.addEventListener('sohub-rows',()=>void refreshList(true));
    document.addEventListener('sohub-ended', () => {
        ended = true;
        clearTimeout(timer);
        sources.clear();
        entries = [];
        close();
        list?.replaceChildren();
    });
    return {offer};
})();
