// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// Filing is a personal way to tidy the list. Closing ends the connection. The two never imply each other.
const sessions = (() => {
    const find = selector => document.querySelector(selector);
    const bar = find('#sessionFilter');
    let filed = false, checked = 0, counting = 0;

    async function post(path, body, join = false) {
        const response = await fetch(path, {method: 'POST', headers: {'X-SoHub-View': scope, 'Content-Type': 'text/plain'},
            body, cache: 'no-store', redirect: 'error', signal: AbortSignal.timeout(6000)});
        if (join && response.status === 200) return (await response.json()).contact;
        if (join || response.status !== 204) throw Object.assign(new Error('refused'), {status: response.status});
        // Any list known so far can hold a row that has just moved.
        if (path === '/app/session') { knownLists.clear(); reading = null; }
    }
    function show(value) {
        filed = value;
        for (const button of bar.querySelectorAll('button')) button.setAttribute('aria-pressed', String(button.value === String(filed)));
        void load();
        void count(true);
    }
    // Unopened messages of filed sessions, so that tidying never hides new activity.
    async function count(now = false) {
        if (!bar || blocked || document.hidden || !navigator.onLine || (!now && Date.now() - checked < 20000)) return;
        const serial = ++counting, epoch = startRead();
        checked = Date.now();
        try {
            const query = new URLSearchParams({sessions: 'continuous', filed: 'true', limit: '100'});
            const contacts = new Map(), cursors = new Set();
            for (;;) {
                const page = await request('contacts.list.v1?' + query);
                if (serial !== counting || blocked || lateRead(epoch)) return;
                for (const point of page.items) contacts.set(point.id, point.unread || 0);
                if (!page.next_cursor) break;
                if (cursors.has(page.next_cursor)) return;
                cursors.add(page.next_cursor);
                query.set('cursor',page.next_cursor);
            }
            const total = [...contacts.values()].reduce((sum, unread) => sum + unread, 0);
            const badge = bar.querySelector('.filedCount');
            badge.hidden = !total;
            if (badge.textContent !== String(total)) badge.textContent = String(total);
            bar.hidden = !contacts.size && !filed;
        } catch { if (serial === counting) checked = 0; }
    }
    // A search covers both lists. Otherwise the server returns the selected one, page by page.
    function filter(params) {
        if (bar && !params.get('query')) params.set('filed', String(filed));
    }

    if (bar) {
        for (const button of bar.querySelectorAll('button')) button.addEventListener('click', () => show(button.value === 'true'));
        document.addEventListener('DOMContentLoaded', () => void count(true));
        document.addEventListener('sohub-rows', () => void count());
        let postponed = false;
        function recount() {
            // A read receipt changes badges, not directory membership.
            postponed = blocked || document.hidden || !navigator.onLine;
            if (postponed) { checked = 0; return; }
            void count(true);
            if (view === 'contacts') void reload(directoryPages,true);
        }
        document.addEventListener('sohub-local-read', recount);
        document.addEventListener('sohub-other-read', recount);
        const resume = () => postponed ? recount() : void count(true);
        document.addEventListener('visibilitychange', resume);
        document.addEventListener('resume', resume);
        window.addEventListener('online', resume);
        window.setInterval(() => void count(), 20000);
        find('#search').addEventListener('input', () => { bar.classList.toggle('searching', !!find('#search').value.trim()); });
    }

    // Narrows the loaded rows by server, then project folder. Rows are only hidden: the list itself is not touched.
    const place = find('#placeFilter'), agents = find('#folderAgents');
    let runs;
    document.addEventListener('DOMContentLoaded', () => {
        if (place && rights.includes('launches.list')) {
            runs = folderRuns(place, () => places());
            places();
        }
    });
    let catalogue = [], catalogueSerial = 0, catalogueTime = 0, drawn = '', submitting = null, uncertain = false;
    let catalogueUntil = Infinity, expiryTimer;
    function drawAgents(server, project) {
        if (!agents) return;
        const selected = catalogue.filter(row => row.server === server && row.project === project);
        const choose = !server || !project;
        agents.hidden = !uncertain && (!catalogue.length || (!choose && !selected.length));
        // A directory refresh during contact pagination must not replace the pressed button.
        // Its busy state is managed in place until the read finishes.
        const signature = JSON.stringify([server, project, selected, uncertain]);
        if (signature === drawn) return;
        drawn = signature;
        const notice = agents.querySelector('p');
        notice.classList.toggle('unreachable', uncertain);
        notice.textContent = uncertain ? t.folderUnreachable : choose ? t.folderChoose : '';
        const list = agents.querySelector('div');
        const controls = {
            connected: [t.folderConnected, t.folderOpen], running: [t.folderRunning, t.folderCheck],
            stopped: [t.folderStopped, t.folderStart], pending: [t.folderPending, t.folderWait],
            failed: [t.folderFailed, t.folderCheck], unavailable: [t.folderMissing, t.folderCheck]
        };
        list.replaceChildren(...selected.map(row => {
            const state = uncertain ? 'unavailable' : row.state === 'running' && row.contact ? 'connected' : row.state;
            const line = document.createElement('article'), text = document.createElement('div');
            const name = document.createElement('strong'), label = document.createElement('small');
            name.textContent = row.label;
            label.dataset.state = state;
            label.textContent = controls[state][0];
            text.append(name, label);
            line.append(text);
            const managed = Object.hasOwn(row, 'actions');
            const action = managed && !uncertain && Array.isArray(row.actions) && row.actions.length === 1
                ? row.actions[0] : null;
            const button = document.createElement('button');
            if (managed) {
                if (state === 'pending') label.textContent = t.folderChanging;
                if (state === 'running') label.textContent = t.folderActive;
                if (state === 'running' && action === 'join') button.textContent = t.folderJoin;
                else if (state === 'running' && action === 'stop') button.textContent = t.folderEnd;
                else if (state === 'stopped' && action === 'restart') button.textContent = t.folderRestart;
                else if (state === 'stopped' && action === 'background') button.textContent = t.folderBackground;
                else return line;
            } else button.textContent = controls[state][1];
            button.type = 'button';
            button.setAttribute('aria-label', button.textContent + ' · ' + row.label);
            button.disabled = state === 'pending' || submitting === row.id;
            button.addEventListener('click', () => {
                if (!button.isConnected || button.disabled || blocked) return;
                if (!managed && state !== 'stopped' && state !== 'connected') return void refreshAgents(true);
                void useAgent(row, button, action);
            });
            line.append(button);
            return line;
        }));
    }
    async function readAgents() {
        const started = Date.now();
        const response = await fetch('/app/agents', {cache:'no-store', redirect:'error',
            headers:{'X-SoHub-View':scope}, signal:AbortSignal.timeout(6000)});
        if ([401,403,404].includes(response.status)) return {items:[], until:Infinity};
        if (!response.ok) throw Error();
        const {items, fresh, expires_in: seconds} = await response.json();
        if (!Array.isArray(items)) throw Error();
        // The guard lease starts on the host. Deduct travel time and the rounding of whole seconds.
        const until = fresh === true && !items.length ? Infinity
            : fresh === true && Number.isInteger(seconds) && seconds > 0 && seconds <= 60
                ? started + (seconds - 1) * 1000 : 0;
        return {items, until};
    }
    async function refreshAgents(force = false) {
        if (!agents || blocked || active || view !== 'contacts' || document.hidden || submitting
            || (!force && Date.now() - catalogueTime < (place.open ? 4000 : 60000))) return;
        const mark = ++catalogueSerial, epoch = startRead();
        catalogueTime = Date.now();
        const snapshot = navigator.onLine ? await readAgents().catch(() => null) : null;
        if (mark !== catalogueSerial || blocked || lateRead(epoch)) return;
        if (snapshot) catalogue = snapshot.items;
        watchAgents(snapshot?.until ?? 0);
    }
    function watchAgents(until) {
        clearTimeout(expiryTimer);
        catalogueUntil = until;
        const left = until - Date.now();
        uncertain = left <= 0;
        if (!uncertain && Number.isFinite(left)) expiryTimer = setTimeout(() => watchAgents(until), left);
        places();
    }
    async function useAgent(row, button, action) {
        if (submitting || document.hidden || !place.open) return;
        if (uncertain || !navigator.onLine || Date.now() >= catalogueUntil) {
            watchAgents(0);
            return void refreshAgents(true);
        }
        const epoch = startRead();
        ++catalogueSerial;
        submitting = row.id;
        button.disabled = true;
        try {
            if (action === 'join' || (!action && row.contact)) {
                const current = () => button.isConnected && !active && view === 'contacts' && !blocked
                    && !lateRead(epoch) && place.open && !document.hidden;
                const contact = action ? await post('/app/agents', row.id + ' join', true) : row.contact;
                if (!current() || !contact) return;
                const point = await currentSession(contact, current);
                if (!current()) return;
                const snapshot = await readAgents();
                if (point && snapshot.until > Date.now() && snapshot.items.some(item =>
                    item.id === row.id && item.state === 'running' && (action
                        ? item.actions?.includes('join') : item.contact === point.id))) {
                    if (current()) select(point);
                    return;
                }
                throw Error();
            }
            if (!action && row.state !== 'stopped') return;
            await post('/app/agents', row.id + (action ? ' ' + action : ''));
            row.state = 'pending';
        } catch {
            if (!blocked) touch.say(t.folderMissing);
        } finally {
            submitting = null;
            button.disabled = false;
            places();
            void refreshAgents(true);
        }
    }
    if (agents) {
        document.addEventListener('DOMContentLoaded', () => void refreshAgents(true));
        document.addEventListener('sohub-rows', () => void refreshAgents());
        document.addEventListener('visibilitychange', () => void refreshAgents(true));
        window.addEventListener('offline', () => { ++catalogueSerial; watchAgents(0); });
        window.addEventListener('online', () => void refreshAgents(true));
        window.setInterval(() => { if (place.open) void refreshAgents(); }, 5000);
    }
    let contactsShown = false, morePages = false;
    function places(contacts = contactsShown, more = morePages) {
        if (!place) return;
        contactsShown = contacts;
        morePages = more;
        const server = find('#placeServer'), project = find('#placeProject');
        const rows = contacts ? [...document.querySelectorAll('#rows .row:not(.leaving)')] : [];
        const known = rows.map(row => row.point.activity || {}).concat(catalogue, runs?.locations() || []);
        // Options never change under a select in use. They catch up when it loses focus.
        if (contacts && (known.length || agents) && document.activeElement !== server && document.activeElement !== project) {
            offer(server, known.map(item => item.server));
            offer(project, known.filter(item => !server.value || item.server === server.value).map(item => item.project));
        }
        const chosen = [server.value, project.value].filter(Boolean);
        let matches = 0;
        for (const row of rows) {
            const at = row.point.activity || {};
            row.hidden = (!!server.value && at.server !== server.value) || (!!project.value && at.project !== project.value);
            if (!row.hidden) matches++;
        }
        for (const group of document.querySelectorAll('#rows section')) {
            group.hidden = contacts && !group.querySelector('.row:not([hidden])');
        }
        // A list still being read keeps the control as it was.
        if (!contacts) place.hidden = true;
        else if (runs) place.hidden = false;
        else if (known.length || agents) place.hidden = !uncertain && !chosen.length && server.options.length < 2 && project.options.length < 2;
        drawAgents(server.value, project.value);
        runs?.show(server.value, project.value);
        find('#placeChosen').textContent = chosen.length ? '· ' + chosen.join(' / ') : '';
        find('#placeReset').disabled = !chosen.length;
        const status = !rows.length || (!chosen.length && !(more && place.open)) ? ''
            : !matches ? (more ? t.placeMore : t.placeNone) : more ? t.placePartial : '';
        if (find('#placeStatus').textContent !== status) find('#placeStatus').textContent = status;
    }
    // A chosen value stays listed even when no loaded session has it any more.
    function offer(select, values) {
        const chosen = select.value;
        const list = [...new Set([...values, chosen].filter(Boolean))].sort((a, b) => a.localeCompare(b));
        if (JSON.stringify(list) === JSON.stringify([...select.options].slice(1).map(option => option.value))) return;
        select.replaceChildren(select.options[0], ...list.map(value => new Option(value, value)));
        select.value = chosen;
    }
    if (place) {
        const server = find('#placeServer'), project = find('#placeProject');
        server.addEventListener('change', () => {
            // A project that the new server does not have goes back to All.
            const known = [...document.querySelectorAll('#rows .row:not(.leaving)')].map(row => row.point.activity || {})
                .concat(catalogue, runs?.locations() || []);
            const options = known.filter(item => !server.value || item.server === server.value).map(item => item.project);
            if (!options.includes(project.value)) project.value = '';
            offer(project, options);
            places();
        });
        project.addEventListener('change', () => places());
        for (const select of [server, project]) select.addEventListener('blur', () => setTimeout(() => places(), 0));
        place.addEventListener('toggle', () => {
            places();
            if (place.open) void refreshAgents(true);
        });
        find('#placeReset').addEventListener('click', () => {
            server.value = project.value = '';
            places();
            place.querySelector('summary').focus();
        });
    }

    const mine = point => point?.capabilities && (point.archived_at || point.capabilities.includes('sync.session.v1'));
    // The same actions everywhere: long press, swipe and details.
    async function act(point, action, done) {
        if (blocked) return;
        try {
            await post('/app/session', point.id + ' ' + action);
            for (const chat of [chats.get(point.id)]) if (chat) chat.point = {...chat.point,
                ...(action === 'close' ? {capabilities: [], archived_at: new Date().toISOString()} : {filed: action === 'file' ? true : undefined})};
            touch.say(done);
            // The row leaves its list at once. The read that follows only confirms it.
            if (action !== 'close' && !find('#search').value.trim()) {
                for (const row of document.querySelectorAll('#rows .row:not(.leaving)')) if (row.point?.id === point.id) row.remove();
            }
        } catch (error) {
            touch.say(error.status === 404 ? t.missing : t.actionFailed);
            // A swiped row is already gone. Draw the list again, even if nothing changed on the server.
            directorySnapshot = null;
        }
        void reload();
        void count(true);
    }
    function entries(point) {
        if (!rights.includes('messages.list')) return [];
        const first = point.first_unread_id ? [{icon:'firstUnread', label:t.firstUnread,
            run:()=>select(point,null,false,point.first_unread_id)}] : [];
        if (!mine(point)) return first;
        const list = [point.filed ? {side: 'left', leaves: true, icon: 'unfile', label: t.unfileSession, run: () => act(point, 'unfile', t.sessionUnfiled)}
            : {side: 'left', leaves: true, icon: 'file', label: t.fileSession, run: () => act(point, 'file', t.sessionFiled)}];
        if (!point.archived_at) list.push({side: 'right', icon: 'close', danger: true, label: t.closeSession, run: () => touch.menu(t.closeQuestion, [
            {icon: 'close', danger: true, label: t.closeSession, run: () => act(point, 'close', t.sessionClosed)},
            {icon: 'dismiss', label: t.cancel}], t.closeHelp)});
        else if (rights.includes('services.enroll')) list.push({side: 'right', icon: 'reopen', label: t.reopenSession, run: () => reopen(point)});
        return [...first, ...list];
    }

    // Asking for it is the approval: the person who owned this session opens the same one again, and nothing else.
    let reopening = null;
    async function reopen(point) {
        if (blocked || reopening) return;
        const mark = reopening = {};
        touch.say(t.reopening);
        try {
            await post('/app/session', point.id + ' reopen');
            for (let i = 0; i < 24 && reopening === mark && !blocked; i++) {
                await new Promise(resolve => setTimeout(resolve, 1500));
                const reply = await fetch('/app/connect', {cache: 'no-store', redirect: 'error', headers: {'X-SoHub-View': scope}, signal: AbortSignal.timeout(5000)}).catch(() => null);
                const offer = reply?.ok && (await reply.json()).offers?.find(item => item.renewal && item.contact === point.id);
                if (!offer) continue;
                await fetch('/app/connect', {method: 'POST', cache: 'no-store', redirect: 'error', headers: {'X-SoHub-View': scope, 'Content-Type': 'text/plain'},
                    body: offer.id + ' default', signal: AbortSignal.timeout(6000)}).then(answer => { if (answer.status !== 204) throw new Error('refused'); });
                touch.say(t.sessionReopened);
                for (const pause of [1500, 3000, 6000]) setTimeout(() => void reload(), pause);
                return;
            }
            touch.say(t.reopenFailed);
        } catch { touch.say(t.actionFailed); }
        finally { if (reopening === mark) reopening = null; }
    }

    const sheet = find('#sessionDetails'), actions = find('#sessionActions');
    if (actions) {
        const file = find('#fileSession'), shut = find('#closeSession'), ask = find('#closeConfirm'), status = find('#sessionStatus');
        const draw = () => {
            const chat = active;
            actions.hidden = !mine(chat?.point);
            if (actions.hidden) return;
            file.textContent = chat.point.filed ? t.unfileSession : t.fileSession;
            shut.hidden = !!chat.point.archived_at;
            ask.hidden = true;
            status.textContent = '';
        };
        find('#details').addEventListener('click', draw);
        const press = async (button, action, done) => {
            const chat = active;
            if (!chat || blocked || button.disabled) return;
            if (!navigator.onLine) { status.textContent = t.offlineMessage; return; }
            button.disabled = true;
            try {
                await post('/app/session', chat.point.id + ' ' + action);
                if (active === chat) done(chat);
                void count(true);
            } catch (error) {
                status.textContent = error.status === 404 ? t.missing : t.actionFailed;
            } finally { button.disabled = false; }
        };
        file.addEventListener('click', () => press(file, active?.point.filed ? 'unfile' : 'file', chat => {
            chat.point = {...chat.point, filed: chat.point.filed ? undefined : true};
            draw();
            status.textContent = chat.point.filed ? t.sessionFiled : t.sessionUnfiled;
        }));
        shut.addEventListener('click', () => { ask.hidden = false; find('#cancelClose').focus(); });
        find('#cancelClose').addEventListener('click', () => { ask.hidden = true; shut.focus(); });
        find('#confirmClose').addEventListener('click', event => press(event.currentTarget, 'close', chat => {
            chat.point = {...chat.point, capabilities: [], archived_at: new Date().toISOString()};
            sheet.close();
            renderChat();
            controls();
            syncHistory(false, true);
        }));
    }

    // Only the author's own waiting message. The server decides if a terminal may already have it.
    async function withdraw(chat, item) {
        try {
            await post('/app/withdraw', item.id);
            Object.assign(item, {state: 'expired', withdrawnAt: new Date().toISOString()});
            if (active === chat) renderChat();
            return true;
        } catch (error) {
            if (active === chat) syncHistory(false, true);
            return error.status === 409 ? t.alreadySent : t.actionFailed;
        }
    }
    // Hand it over now with every earlier one still waiting. The server decides what can still leave.
    async function force(chat, item) {
        try {
            await post('/app/force', item.id);
            const now = new Date().toISOString();
            for (const row of chat.history.slice(0, chat.history.findIndex(other => other.id === item.id) + 1)) if (canForce(row)) row.forcedAt ??= now;
            if (active === chat) renderChat();
            return true;
        } catch (error) {
            if (active === chat) syncHistory(false, true);
            return error.status === 409 ? t.alreadySent : t.actionFailed;
        }
    }
    const waiting = item => item.direction !== 'incoming' && !item.observed && item.state === 'recorded' && !item.withdrawnAt
        && !item.earlier && item.id && !item.answers;
    // An answer may be expedited but cannot be withdrawn as a plain message.
    const canForce = item => item.direction === 'outgoing' && item.id && !item.observed && !item.withdrawnAt
        && !item.earlier && !item.startedAt && !item.withheldAt && !item.answered
        && !(Date.parse(item.messageExpiresAt ?? (item.answers ? item.expiresAt : undefined))<=(Date.now()+clockOffset))
        && (item.state === 'recorded' || (item.state === 'transmitted' && !!item.queuedAt));
    // A delayed receipt can appear in the gap before an unchanged last
    // message. Deduplicate only within this visit to the conversation.
    async function seen(chat) {
        const last = chat.history.findLast(item => item.id && typeof item.text === 'string'
            && (item.direction === 'incoming' || chat.point.first_unread_id || chat.deferredRead));
        if (!last || chat.seen === last.id || chat.pendingJump || chat.seeking || chat.syncing) return false;
        const {point,visit} = chat;
        await post('/app/opened', chat.point.id + ' ' + last.id);
        if (visit === chat.visit) {
            chat.seen = last.id;
            chat.deferredRead = false;
            if (point === chat.point) chat.point = {...point, first_unread_id:undefined};
        }
        return true;
    }
    return {filter, places,filed: () => !!bar && filed, withdraw, force, seen, waiting, canForce, entries};
})();
