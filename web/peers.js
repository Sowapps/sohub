// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// Supporting a dialogue never implies a grant for a particular pair.
const dialogueRights = () => ['contacts.list', 'messages.list', 'sessions.configure'].every(name => rights.includes(name));
const dialogueEndpoint = point => !!point && !point.archived_at && Date.parse(point.session_until) > Date.now()+clockOffset
    && ['sync.session.v1','text.receive.v1','send.device.v1'].every(name => point.capabilities?.includes(name));

// The owner lets two of their sessions write to each other, reads that exchange only, and can withdraw it.
// Nothing here is evidence of authority: the server decides every read and change. Nothing is stored.
(() => {
    const dialog = $('#sessionDetails'), panel = $('#peers');
    if (!dialog || !panel || !dialogueRights()) return;
    const entryButton = $('#openPeers'), thread = $('#peerThread'), exchange = thread.querySelector('.peerExchange');
    const list = $('#peerList'), status = $('#peerStatus'), form = $('#peerForm');
    const choice = $('#peerChoice'), allow = $('#allowPeer'), none = $('#peerNone');
    const shared = $('#peerShared');
    // Held from the start: ending access removes the page, and a later cleanup must still reach these.
    const heading = $('#peerHeading'), owner = $('#peerOwner'), warning = $('#peerWarning');
    let assistants = new Map(), selectedRevision;
    const uuid = /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/;
    function connections(result) {
        const found = new Map();
        for (const entry of result.assistants ?? []) {
            if (!uuid.test(entry.id) || !uuid.test(entry.revision) || typeof entry.name!=='string'
                || !entry.name.trim() || found.has(entry.id)) throw new Error('dialogue');
            found.set(entry.id,entry);
        }
        return found;
    }

    // A short suffix distinguishes connections even when the declared names match.
    function identify(id,label) {
        const all = new Map([...points,...assistants]);
        if (!assistants.has(id) && ![...all.values()].some(p=>p.id!==id && p.name===label)) return label;
        let length = 6;
        while (length<id.length && [...all.keys()].some(other=>other!==id && other.endsWith(id.slice(-length)))) ++length;
        return id.slice(-length)+' · '+label;
    }

    // Everything below belongs to one opening of the sheet. A new epoch makes every older reply worthless.
    let epoch = 0, chat = null, items = null, messages = null, opened = null, unreadable = false;
    let points = new Map(), named = 0, loading = false, busy = false, failures = 0, trouble = '', outcome = '';
    let timer, expiry, drawn = '', offered = '';

    let hasMore = false, rendered = '';
    const current = n => n === epoch && !blocked && dialog.open && panel.open && !!chat && active === chat;
    const involves = (item, id) => item.first === id || item.second === id;

    async function call(input) {
        const headers = {'X-SoHub-View': scope};
        if (input) headers['Content-Type'] = 'application/json';
        const response = await fetch('/app/dialogues', {
            method: input ? 'POST' : 'GET', headers, body: input && JSON.stringify(input),
            cache: 'no-store', credentials: 'same-origin', redirect: 'error', signal: AbortSignal.timeout(6000),
        });
        if (response.status === 401) endAccess();
        if (!response.ok) throw Object.assign(new Error('dialogue'), {
            status: response.status, delay: Number(response.headers.get('Retry-After')),
        });
        const result = await response.json();
        if (!Array.isArray(result?.items) || !Array.isArray(result?.messages)) throw new Error('dialogue');
        return result;
    }

    function reset() {
        ++epoch;
        clearTimeout(timer);
        clearTimeout(expiry);
        chat = items = messages = opened = null;
        unreadable = loading = busy = false;
        points = new Map();
        assistants.clear();
        selectedRevision = undefined;
        shared.hidden = true;
        named = failures = 0;
        trouble = outcome = drawn = offered = '';
        list.replaceChildren();
        choice.replaceChildren();
        status.textContent = '';
        form.hidden = true;
        entryButton.hidden = true;
        if (thread.open) thread.close();
        if (panel.open) panel.close();
        exchange.replaceChildren();
        rendered = '';
        hasMore = false;
        heading.textContent = owner.textContent = warning.textContent = '';
    }

    function name(item,id) {
        const key = id === item.first ? 'first_name' : 'second_name';
        // Explicitly withheld names override even the last successful directory read.
        if (key in item) return item[key] ? identify(id,item[key]) : t.peerGone;
        if (assistants.has(id)) return identify(id,assistants.get(id).name);
        // Older servers only supplied IDs. Never borrow a replacement's name.
        if (id === chat.point.id) return chat.point.name;
        return points.get(id)?.name ?? (named ? t.peerGone : t.peerLoading);
    }

    function peer(item) {
        const id = chat.point.id;
        const side = id === item.first || (id !== item.second && id === item.first_head) ? 'second' : 'first';
        const label = name(item,item[side]);
        if (item[side+'_ended'] === true) return {label,state:t.peerEnded};
        const until = Date.parse(item[side+'_available_until']) - clockOffset;
        if (item[side+'_name'] && item[side+'_ended'] === false && navigator.onLine && !document.hidden
            && until > Date.now()) return {label,state:t.peerAvailable,until};
        return {label,state:t.peerUnavailable};
    }

    function message(item, entry) {
        const sender = entry.source_id ?? entry.sender;
        // An unknown author is left unnamed rather than guessed.
        const known = involves(item, sender);
        const head = sender === item.first ? item.first_head : item.second_head;
        const other = known && sender !== chat.point.id && head !== chat.point.id;
        const bubble = element('div', '', 'peerMessage' + (other ? ' other' : ''));
        if (known) bubble.append(element('small', name(item,sender)));
        const words = messageView.passive(entry.content?.text ?? entry.text ?? t.archiveUnavailable);
        words.dir = 'auto';
        const date = stamp => new Date(stamp).toLocaleString(document.documentElement.lang,
            {dateStyle:'short',timeStyle:'medium'});
        const receipt = entry.requested_at ? t.peerRetrieved + ' · ' + date(entry.requested_at) : t.peerPending;
        bubble.append(words,element('footer',[entry.created_at && date(entry.created_at),receipt].filter(Boolean).join(' · ')));
        return bubble;
    }

    function selectDialogue(id) {
        ++epoch;
        opened = id;
        messages = null;
        hasMore = unreadable = loading = false;
        rendered = '';
        exchange.replaceChildren();
        draw();
        if (opened) thread.showModal();
        void refresh();
    }

    function card(item,{label,state}) {
        const node = element('div', '', 'peerDialogue');
        const show = element('button', '', 'peerShow');
        show.append(element('strong',label),element('small',state),touch.icon('details'));
        show.setAttribute('aria-label', [t.peerShow,label,state].join(' · '));
        show.setAttribute('aria-haspopup','dialog');
        show.type = 'button';
        show.dataset.key = 'show ' + item.id;
        show.disabled = busy;
        show.onclick = () => selectDialogue(item.id);

        const revoke = element('button','','peerRevoke');
        revoke.append(touch.icon('dismiss'));
        revoke.setAttribute('aria-label',t.peerRevoke+' · '+label);
        revoke.type = 'button';
        revoke.dataset.key = 'revoke ' + item.id;
        revoke.disabled = busy;
        revoke.onclick = () => {
            const ticket = epoch;
            touch.menu(t.peerConfirm.replace('%s',()=>label),[
                {icon:'close', label:t.peerRevoke, danger:true, run:()=>{
                    if (!current(ticket) || !items?.some(row=>row.id===item.id)) return;
                    void change({action:'revoke',dialogue_id:item.id},()=>{
                        items = items.filter(other=>other.id!==item.id);
                        outcome = t.peerRevoked;
                    });
                }},
                {icon:'dismiss',label:t.cancel}
            ]);
        };
        node.append(show,revoke);
        return node;
    }

    function showHistory() {
        const item = items?.find(row=>row.id===opened);
        if (!item) {
            if (thread.open) thread.close();
            rendered = '';
            exchange.replaceChildren();
            return;
        }
        const title = chat.point.name+' / '+peer(item).label;
        heading.textContent = title;
        warning.textContent = trouble;
        const key = JSON.stringify([messages,hasMore,unreadable,title]);
        if (rendered===key) return;
        const atEnd = !rendered || exchange.scrollHeight-exchange.scrollTop-exchange.clientHeight < 10;
        const top = exchange.scrollTop;
        rendered = key;
        const nodes = [];
        if (hasMore && messages?.length) {
            const older = element('button',t.older);
            older.type = 'button';
            older.onclick = () => void earlier(older);
            nodes.push(older);
        }
        if (messages?.length) nodes.push(...messages.map(row=>message(item,row)));
        else nodes.push(element('p',unreadable ? t.peerDenied : messages ? t.peerEmpty : t.peerLoading));
        exchange.replaceChildren(...nodes);
        exchange.scrollTop = atEnd ? exchange.scrollHeight : top;
    }

    async function earlier(button) {
        if (loading || !opened || !messages?.length) return;
        const n = epoch;
        loading = button.disabled = true;
        clearTimeout(timer);
        try {
            const page = await call({action:'read',dialogue_id:opened,paged:true,before_id:messages[0].id});
            if (!current(n)) return;
            const bottom = exchange.scrollHeight-exchange.scrollTop;
            messages = page.messages.concat(messages);
            hasMore = !!page.has_more;
            trouble = '';
            draw();
            exchange.scrollTop = exchange.scrollHeight-bottom;
        } catch (error) {
            if (!current(n)) return;
            if ([403,404].includes(error.status)) {
                unreadable = true;
                messages = null;
            }
            trouble = unreadable ? t.peerDenied : t.peerSlow;
            draw();
        } finally {
            if (n===epoch) {
                loading = button.disabled = false;
                schedule(10000);
            }
        }
    }

    function draw() {
        if (!chat) return;
        const own = assistants.get(chat.point.id);
        const creatable = dialogueEndpoint(chat.point) || !!own;
        // An ended session cannot start a dialogue. What it was allowed can still be withdrawn.
        owner.textContent = identify(chat.point.id,own?.name ?? chat.point.name);
        showHistory();
        const text = trouble || outcome || (items ? '' : t.peerLoading);
        if (status.textContent !== text) status.textContent = text;

        // Rewrite only real changes: a redraw would move the reader and the focus.
        const peers = (items || []).map(peer);
        clearTimeout(expiry);
        const nextExpiry = peers.reduce((next,entry)=>Math.min(next,entry.until ?? Infinity),Infinity);
        if (Number.isFinite(nextExpiry)) expiry = setTimeout(draw,Math.max(0,nextExpiry-Date.now()));
        const next = JSON.stringify([items, busy, peers]);
        if (next !== drawn) {
            drawn = next;
            const focus = document.activeElement?.closest('#peerList')
                ? document.activeElement.dataset.key : null;
            list.replaceChildren(...(items || []).map((item,index)=>card(item,peers[index])));
            if (focus) [...list.querySelectorAll('button')].find(node => node.dataset.key === focus)?.focus({preventScroll: true});
        }

        form.hidden = !creatable || !items || !named;
        const free = point=>point.id!==chat.point.id
            && !items?.some(item=>involves(item,chat.point.id) && involves(item,point.id));
        const sessions = [...points.values()].filter(point=>free(point) && !assistants.has(point.id) && dialogueEndpoint(point));
        const connections = own ? [] : [...assistants.values()].filter(free);
        const others = [...sessions,...connections];
        const options = JSON.stringify([own?.revision,others.map(point=>[point.id,identify(point.id,point.name),point.revision])]);
        if (options !== offered) {
            offered = options;
            const chosen = choice.value;
            choice.replaceChildren(new Option(t.questionChoose, ''));
            for (const [label,entries] of [[t.peerSessions,sessions],[t.peerAssistants,connections]]) {
                if (!entries.length) continue;
                const group = document.createElement('optgroup');
                group.label = label;
                group.append(...entries.map(point=>new Option(identify(point.id,point.name),point.id)));
                choice.append(group);
            }
            // A session that left is never replaced by another one behind the person's back.
            const revision = (own || assistants.get(chosen))?.revision;
            choice.value = revision===selectedRevision && others.some(point=>point.id===chosen) ? chosen : '';
        }
        choice.closest('label').hidden = allow.hidden = !others.length;
        none.hidden = !!others.length;
        choice.disabled = busy;
        shared.hidden = !(own || assistants.has(choice.value));
        allow.disabled = busy || !choice.value || !!trouble;
    }

    // Every valid session of the owner, page by page.
    async function names(n) {
        const found = new Map();
        let cursor;
        do {
            const query = new URLSearchParams({limit: '100', sessions: 'continuous'});
            if (cursor) query.set('cursor', cursor);
            const page = await request('contacts.list.v1?' + query);
            if (!current(n)) return;
            for (const point of page.items) found.set(point.id, point);
            cursor = page.next_cursor;
        } while (cursor);
        await touch.still();
        if (!current(n)) return;
        points = found;
        named = Date.now();
        draw();
    }

    function schedule(delay) {
        clearTimeout(timer);
        if (chat && dialog.open) timer = setTimeout(refresh, delay);
    }

    async function refresh() {
        const n = epoch;
        if (!current(n) || loading || busy) return;
        clearTimeout(timer);
        if (!navigator.onLine) {
            trouble = t.offlineMessage;
            return draw();
        }
        if (document.hidden) return schedule(10000);
        loading = true;
        let delay = 10000;
        try {
            const naming = Date.now() - named > 30000 ? names(n) : null;
            naming?.catch(() => {});
            const result = await call();
            await touch.still();
            if (!current(n)) return;
            assistants = connections(result);
            items = result.items.filter(item => involves(item, chat.point.id)
                || item.first_head === chat.point.id || item.second_head === chat.point.id);
            if (!items.some(item => item.id === opened)) {
                opened = null;
                messages = null;
            }
            trouble = '';
            draw();
            if (opened) {
                let exchange = null;
                try {
                    exchange = await call({action:'read',dialogue_id:opened,paged:true});
                } catch (error) {
                    // An unreadable exchange must still be withdrawable.
                    if (![403, 404].includes(error.status)) throw error;
                }
                await touch.still();
                if (!current(n)) return;
                // Retain a contiguous older prefix only when the two pages overlap.
                const rows = exchange?.messages;
                const index = rows?.[0]?.id && messages ? messages.findIndex(row=>row.id===rows[0].id) : -1;
                if (index>0 && exchange.has_more) messages = messages.slice(0,index).concat(rows);
                else {
                    messages = rows ?? null;
                    hasMore = !!exchange?.has_more;
                }
                unreadable = !exchange;
                draw();
            }
            await naming;
            failures = 0;
        } catch (error) {
            if (!current(n)) return;
            ++failures;
            assistants.clear();
            choice.value = '';
            delay = error.status === 429 ? 1000 * Math.min(60, error.delay || 30) : Math.min(30000, 2000 * 2 ** failures);
            if (error.message === 'dialogue' && [403, 404].includes(error.status)) {
                items = messages = opened = null;
                trouble = t.peerDenied;
            } else if (failures > 2) {
                trouble = error.status === 503 ? t.peerUpdating : t.peerSlow;
            }
            draw();
        } finally {
            if (n === epoch) {
                loading = false;
                schedule(delay);
            }
        }
    }

    async function change(input, done) {
        if (!current(epoch) || busy) return;
        if (!navigator.onLine) {
            outcome = t.offlineMessage;
            return draw();
        }
        // A read begun before this change must not bring the former list back.
        const n = ++epoch;
        clearTimeout(timer);
        loading = false;
        busy = true;
        choice.value = '';
        selectedRevision = undefined;
        outcome = '';
        draw();
        try {
            await call(input);
            if (current(n)) done();
        } catch (error) {
            if (!current(n)) return;
            outcome = [403, 404].includes(error.status) ? t.peerDenied
                : error.status === 503 ? t.peerUpdating
                // Without an answer the change may have been made. The next read tells.
                : error.status ? t.peerFailed : t.peerUnconfirmed;
        } finally {
            if (n === epoch) {
                busy = false;
                draw();
                void refresh();
            }
        }
    }

    function available() {
        return !blocked && dialog.open && active &&
            (active.point.archived_at || active.point.capabilities.includes('sync.session.v1') || assistants.has(active.point.id));
    }
    function offer() {
        reset();
        entryButton.hidden = !available();
    }
    $('#details').addEventListener('click',async ()=>{
        offer();
        const n = epoch, contact = active;
        if (available() || !contact || blocked || !navigator.onLine) return;
        try {
            const offered = connections(await call());
            if (n!==epoch || active!==contact || blocked || !dialog.open || !offered.has(contact.point.id)) return;
            assistants = offered;
            entryButton.hidden = false;
        } catch { /* No verified assistant on this contact. */ }
    });
    entryButton.onclick = () => {
        if (!available() || panel.open) return;
        chat = active;
        panel.showModal();
        draw();
        void refresh();
    };
    $('#leavePeers').onclick = () => panel.close();
    $('#leaveThread').onclick = () => thread.close();
    panel.addEventListener('close',()=>{ if (!panel.open) offer(); });
    thread.addEventListener('close',()=>{
        if (thread.open || !panel.open || !opened) return;
        selectDialogue(null);
    });
    choice.addEventListener('change', () => {
        selectedRevision = (assistants.get(chat?.point.id) || assistants.get(choice.value))?.revision;
        outcome = '';
        draw();
    });
    allow.addEventListener('click', () => {
        if (!chat || busy || allow.disabled || !items || !choice.value || trouble) return;
        const own = assistants.get(chat.point.id);
        const connection = own || assistants.get(choice.value);
        if (connection) {
            const session = own ? points.get(choice.value) : chat.point;
            if (!dialogueEndpoint(session) || assistants.has(session.id) || connection.revision!==selectedRevision
                || items.some(item=>involves(item,session.id) && involves(item,connection.id))) return draw();
            void change({action:'allow_assistant',first:connection.id,second:session.id,revision:selectedRevision},
                ()=>{outcome=t.peerAllowed;});
            return;
        }
        if (!chat || !dialogueEndpoint(chat.point) || !dialogueEndpoint(points.get(choice.value))) return draw();
        void change({action: 'allow', first: chat.point.id, second: choice.value}, () => {
            outcome = t.peerAllowed;
        });
    });
    dialog.addEventListener('close', () => { if (!dialog.open) reset(); });
    document.addEventListener('sohub-contact', () => {
        if (chat && active !== chat) offer();
        else if (chat) draw();
        else entryButton.hidden = !available();
    });
    // The sheet belongs to the conversation being left.
    window.addEventListener('popstate', () => {
        reset();
        if (dialog.open) dialog.close();
    });
    for (const event of ['sohub-ended', 'sohub-suspending']) document.addEventListener(event, reset);
    window.addEventListener('offline', () => {
        if (!chat) return;
        trouble = t.offlineMessage;
        draw();
    });
    window.addEventListener('online', () => {
        if (outcome === t.offlineMessage) outcome = '';
        void refresh();
    });
    document.addEventListener('visibilitychange', () => { if (!document.hidden) void refresh(); });
})();
