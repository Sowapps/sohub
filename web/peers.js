// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// The owner lets two of their sessions write to each other, reads that exchange only, and can withdraw it.
// Nothing here is evidence of authority: the server decides every read and change. Nothing is stored.
(() => {
    const dialog = $('#sessionDetails'), panel = $('#peers');
    if (!dialog || !panel || !['contacts.list', 'messages.list', 'sessions.configure'].every(name => rights.includes(name))) return;
    const list = $('#peerList'), status = $('#peerStatus'), form = $('#peerForm');
    const choice = $('#peerChoice'), allow = $('#allowPeer'), none = $('#peerNone');

    // Everything below belongs to one opening of the sheet. A new epoch makes every older reply worthless.
    let epoch = 0, chat = null, items = null, messages = null, opened = null, folded = false, unreadable = false;
    let points = new Map(), named = 0, loading = false, busy = false, failures = 0, trouble = '', outcome = '';
    let timer, drawn = '', offered = '';

    const session = point => !!point && !point.archived_at && !!point.capabilities?.includes('sync.session.v1')
        && Date.parse(point.session_until) > Date.now();
    const reachable = point => session(point) && point.capabilities.includes('text.receive.v1')
        && point.capabilities.includes('send.device.v1');
    const current = n => n === epoch && !blocked && dialog.open && !!chat && active === chat;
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
        chat = items = messages = opened = null;
        folded = unreadable = loading = busy = false;
        points = new Map();
        named = failures = 0;
        trouble = outcome = drawn = offered = '';
        list.replaceChildren();
        choice.replaceChildren();
        status.textContent = '';
        panel.hidden = form.hidden = true;
    }

    // Not loaded yet is not missing.
    function name(id) {
        if (id === chat.point.id) return chat.point.name;
        return points.get(id)?.name ?? (named ? t.peerGone + ' · ' + id.slice(0, 8) : t.peerLoading);
    }

    function message(item, entry) {
        const sender = entry.source_id ?? entry.sender;
        // An unknown author is left unnamed rather than guessed.
        const known = involves(item, sender);
        const head = sender === item.first ? item.first_head : item.second_head;
        const other = known && sender !== chat.point.id && head !== chat.point.id;
        const bubble = element('div', '', 'peerMessage' + (other ? ' other' : ''));
        if (known) bubble.append(element('small', name(sender)));
        const words = element('p', entry.content?.text ?? entry.text ?? t.archiveUnavailable);
        words.dir = 'auto';
        bubble.append(words);
        return bubble;
    }

    function card(item) {
        const node = element('div', '', 'peerDialogue'), title = element('strong', '');
        title.append(element('bdi', name(item.first)), ' ↔ ', element('bdi', name(item.second)));
        const show = element('button', opened === item.id ? t.peerHide : t.peerShow, 'peerShow');
        show.type = 'button';
        show.dataset.key = 'show ' + item.id;
        // A new epoch during a change would leave that change without its end.
        show.disabled = busy;
        show.setAttribute('aria-expanded', String(opened === item.id));
        show.addEventListener('click', () => {
            folded = opened === item.id;
            opened = folded ? null : item.id;
            messages = null;
            unreadable = false;
            // The read already running is for the former choice.
            ++epoch;
            loading = false;
            draw();
            void refresh();
        });
        const revoke = element('button', t.peerRevoke, 'peerRevoke');
        revoke.type = 'button';
        revoke.dataset.key = 'revoke ' + item.id;
        revoke.disabled = busy;
        revoke.addEventListener('click', () => void change({action: 'revoke', dialogue_id: item.id}, () => {
            items = items.filter(other => other.id !== item.id);
            if (opened === item.id) opened = messages = null;
            outcome = t.peerRevoked;
        }));
        node.append(title, show);
        if (opened === item.id) {
            const exchange = element('div', '', 'peerExchange');
            if (messages?.length) exchange.append(...messages.map(entry => message(item, entry)));
            else exchange.append(element('p', unreadable ? t.peerDenied : messages ? t.peerEmpty : t.peerLoading));
            node.append(exchange);
        }
        node.append(revoke);
        return node;
    }

    function draw() {
        if (!chat) return;
        const creatable = reachable(chat.point);
        // An ended session cannot start a dialogue. What it was allowed can still be withdrawn.
        panel.hidden = !creatable && !items?.length && !trouble && !outcome;
        const text = trouble || outcome || (items ? '' : t.peerLoading);
        if (status.textContent !== text) status.textContent = text;

        // Rewrite only real changes: a redraw would move the reader and the focus.
        const next = JSON.stringify([items, opened, messages, unreadable, busy, chat.point.name,
            (items || []).map(item => [name(item.first), name(item.second)])]);
        if (next !== drawn) {
            drawn = next;
            const focus = document.activeElement?.closest('#peerList')
                ? document.activeElement.dataset.key : null;
            const scrolled = list.querySelector('.peerExchange')?.scrollTop;
            list.replaceChildren(...(items || []).map(card));
            const exchange = list.querySelector('.peerExchange');
            if (exchange && scrolled) exchange.scrollTop = scrolled;
            if (focus) [...list.querySelectorAll('button')].find(node => node.dataset.key === focus)?.focus({preventScroll: true});
        }

        form.hidden = !creatable || !items || !named;
        const others = [...points.values()].filter(point => point.id !== chat.point.id && reachable(point)
            && !items?.some(item => involves(item, chat.point.id) && involves(item, point.id)));
        const options = JSON.stringify(others.map(point => [point.id, point.name]));
        if (options !== offered) {
            offered = options;
            const chosen = choice.value;
            choice.replaceChildren(new Option(t.questionChoose, ''), ...others.map(point => new Option(point.name, point.id)));
            // A session that left is never replaced by another one behind the person's back.
            choice.value = others.some(point => point.id === chosen) ? chosen : '';
        }
        choice.closest('label').hidden = allow.hidden = !others.length;
        none.hidden = !!others.length;
        choice.disabled = busy;
        allow.disabled = busy || !choice.value;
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
            items = result.items.filter(item => involves(item, chat.point.id)
                || item.first_head === chat.point.id || item.second_head === chat.point.id);
            if (!items.some(item => item.id === opened)) {
                opened = items.length === 1 && !folded ? items[0].id : null;
                messages = null;
            }
            trouble = '';
            draw();
            if (opened) {
                let exchange = null;
                try {
                    exchange = (await call({action: 'read', dialogue_id: opened})).messages;
                } catch (error) {
                    // An unreadable exchange must still be withdrawable.
                    if (![403, 404].includes(error.status)) throw error;
                }
                await touch.still();
                if (!current(n)) return;
                messages = exchange;
                unreadable = !exchange;
                draw();
            }
            await naming;
            failures = 0;
        } catch (error) {
            if (!current(n)) return;
            ++failures;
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

    function open() {
        reset();
        if (blocked || !dialog.open || !active
            || !(active.point.archived_at || active.point.capabilities.includes('sync.session.v1'))) return;
        chat = active;
        draw();
        void refresh();
    }

    // conversation.js has opened the sheet when this runs.
    $('#details').addEventListener('click', open);
    choice.addEventListener('change', () => { outcome = ''; draw(); });
    allow.addEventListener('click', () => {
        if (!chat || !reachable(chat.point) || !reachable(points.get(choice.value))) return draw();
        void change({action: 'allow', first: chat.point.id, second: choice.value}, () => {
            outcome = t.peerAllowed;
            folded = false;
        });
    });
    dialog.addEventListener('close', () => { if (!dialog.open) reset(); });
    document.addEventListener('sohub-contact', () => {
        if (chat && active !== chat) open();
        else draw();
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
