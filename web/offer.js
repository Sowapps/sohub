// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

(() => {
    const slot = document.querySelector('#offerSlot');
    if (!slot) return;
    const management = !!document.querySelector('#access');
    const copy = JSON.parse(document.body.dataset.copy);
    const headers = {'X-SoHub-View':scope};
    const outcome = document.querySelector('#connectionOutcome');
    const cards = new Map(), requests = new Map(), posting = new Set();
    const key = 'sohub-receipts-'+scope;
    const reopen = 'sohub-reopen-'+scope;
    let group = document.querySelector('#connection');
    let returnToMessages = false;
    let revision = 0, discovery, timer, renewal, cursor = 0;
    const now = () => Date.now();
    const valid = id => typeof id === 'string' && /^[a-f0-9-]{36}$/i.test(id);

    // Keep approval receipts per offer. Only the latest renewal gesture can navigate.
    try {
        const saved = JSON.parse(sessionStorage.getItem(key) || '[]');
        for (const entry of Array.isArray(saved) ? saved : []) {
            if (!Array.isArray(entry)) continue;
            const [id, info] = entry;
            if (valid(id) && Number.isFinite(info?.started) && now()-info.started < 600000) requests.set(id,info);
        }
        const [old, started] = JSON.parse(sessionStorage.getItem('sohub-check-approval-'+scope) || '[]');
        if (valid(old) && now()-started < 120000) requests.set(old,{started,approved:false});
        sessionStorage.removeItem('sohub-check-approval-'+scope);
        renewal = sessionStorage.getItem(reopen);
    } catch {}
    if (!management && valid(connectingOffer) && connectionStarted && !requests.has(connectingOffer)
        && now()-connectionStarted < 600000) {
        requests.set(connectingOffer,{started:connectionStarted,approved:true});
    }

    function save() {
        const last = [...requests].reverse().find(([,info])=>info.approved);
        if (!management) {
            connectingOffer = last?.[0] ?? null;
            connectionStarted = last?.[1].started ?? 0;
        }
        try {
            if (requests.size) sessionStorage.setItem(key,JSON.stringify([...requests]));
            else sessionStorage.removeItem(key);
            if (renewal) sessionStorage.setItem(reopen,renewal);
            else sessionStorage.removeItem(reopen);
            for (const [prefix,value] of [['sohub-offer-',last?.[0]],['sohub-connecting-',last?.[1].started]]) {
                if (value) sessionStorage.setItem(prefix+scope,String(value));
                else sessionStorage.removeItem(prefix+scope);
            }
        } catch {}
    }

    function notice() {
        if (!management && view === 'contacts' && !active && !blocked) $('#feedback').textContent = connectionNotice();
    }
    function finish(id, contact) {
        const open = renewal === id && contact && now()-requests.get(id).started < 120000;
        requests.delete(id);
        if (renewal === id) renewal = null;
        save();
        if (management || view !== 'contacts' || active || blocked) return;
        notice();
        if (open && !$('#search').value && !document.hidden) {
            // The approved session is back in Messages, also when the filed list was on screen.
            document.querySelector('#sessionFilter button[value="false"][aria-pressed="false"]')?.click();
            history.pushState({scope,contact},'');
            void restoreThread(history.state);
        }
        void reload();
    }
    // A connected session without recent messages says so, instead of showing a blank thread.
    function explainEmpty() {
        const log = document.querySelector('#history');
        if (!log) return;
        const note = document.createElement('p');
        note.id = 'emptySession';
        note.className = 'meta';
        note.setAttribute('role','status');
        note.textContent = copy.sessionEmpty;
        note.hidden = true;
        log.before(note);
        new MutationObserver(()=>{
            const point = active?.point;
            note.hidden = !(active?.authorized && point.session_until && !point.archived_at && !point.activity?.workstation
                && !active.cursor && !log.querySelector(':scope > article'));
        }).observe(log,{childList:true,subtree:true,attributes:true,attributeFilter:['hidden','disabled']});
    }
    function schedule(delay) {
        clearTimeout(timer);
        timer = setTimeout(discover,delay);
    }
    function remove(id) {
        const card = cards.get(id);
        if (!card) return;
        card.remove();
        cards.delete(id);
        references();
        if (!cards.size) {
            group.remove();
            group = null;
        }
    }
    function references() {
        distinguish([...cards].map(([id,card])=>({
            id, name:card.querySelector('strong').textContent, node:card.querySelector('.reference')
        })));
    }
    function reconcile(offers) {
        const current = new Set(offers.map(o=>o.id));
        for (const [id] of cards) {
            if (!posting.has(id) && (!current.has(id) || requests.get(id)?.approved)) remove(id);
        }
        for (const offer of offers) {
            if (cards.has(offer.id) || requests.get(offer.id)?.approved || !valid(offer.id)
                || !(Date.parse(offer.until)>now()+60000)) continue;
            if (!group) {
                group = document.createElement('div');
                group.id = 'connection';
                group.append(slot.content.querySelector('h2').cloneNode(true));
                slot.after(group);
            }
            const card = slot.content.querySelector('section').cloneNode(true);
            card.querySelector('strong').textContent = offer.name;
            card.querySelector('p').textContent = offer.renewal ? copy.renewHelp : copy.linkHelp;
            card.querySelector('time').dateTime = offer.until;
            const button = card.querySelector('button');
            button.value = offer.id;
            button.dataset.renewal = String(offer.renewal);
            button.textContent = offer.renewal ? copy.renewSession : copy.linkSession;
            if (offer.renewal) {
                // A renewed session keeps its current choice unless the person changes it here.
                const choice = card.querySelector('.offerSharing select');
                choice.options[0].textContent = copy.shareKeep;
                choice.options[0].after(new Option(copy.shareDefault,'continuous'));
            }
            group.append(card);
            bind(card);
        }
        references();
    }
    function failure(id) {
        requests.delete(id);
        if (renewal === id) renewal = null;
        save();
        const card = cards.get(id);
        if (card && Date.parse(card.querySelector('time').dateTime)>now()+60000) {
            const button = card.querySelector('button');
            button.disabled = false;
            button.removeAttribute('aria-busy');
            card.querySelector('[role=status]').textContent = copy.linkFailed;
        } else {
            outcome.hidden = false;
            outcome.textContent = copy.linkFailed;
        }
        notice();
    }

    async function discover() {
        if (discovery || document.hidden || !navigator.onLine || !slot.isConnected) return;
        if (slot.closest('[hidden]') && !requests.size) return;
        for (const [id,info] of requests) {
            if (now()-info.started < 600000 || posting.has(id)) continue;
            if (management && info.approved) {
                requests.delete(id);
                if (renewal === id) renewal = null;
                save();
            } else failure(id);
        }
        const queue = [...requests.keys()].filter(id=>!posting.has(id)
            && (!management || !requests.get(id).approved));
        const check = queue.length ? queue[cursor++ % queue.length] : null;
        const version = revision;
        discovery = new AbortController();
        try {
            const response = await fetch('/app/connect',{cache:'no-store',redirect:'error',
                headers:check ? {...headers,'X-SoHub-Offer':check} : headers,
                signal:AbortSignal.any([discovery.signal,AbortSignal.timeout(check ? 2800 : 5000)])});
            if ([401,403].includes(response.status)) return management ? disconnect() : endAccess();
            if (!response.ok) return;
            const data = await response.json();
            if (!slot.isConnected || version !== revision) return;
            const offers = data.offers ?? (data.offer ? [data.offer] : []);
            reconcile(offers);
            if (!check || !requests.has(check)) return;
            if (data.connection) {
                requests.get(check).approved = true;
                remove(check);
                save();
                if (management) {
                    returnToMessages = true;
                    if (!posting.size) location.assign('/app/');
                    return;
                }
                if (data.connection === 'linked') finish(check,data.contact);
                else notice();
            } else if (!requests.get(check).approved) {
                // A disconnected POST may still be committing. A single negative read proves nothing.
                const info = requests.get(check);
                const grace = offers.some(offer => offer.id === check) ? 4500 : 12000;
                if (info.refused || now()-info.started >= grace) failure(check);
            } else notice();
        } catch { /* Repeat discovery only. No implicit approval on a lost response. */ }
        finally {
            discovery = null;
            if (requests.size && (!management || [...requests.values()].some(info=>!info.approved))) {
                const age = now()-[...requests.values()].at(-1).started;
                if (age < 120000) schedule(age < 3000 ? 400 : age < 12000 ? 900 : 2000);
            }
        }
    }

    function bind(card) {
        const control = card.querySelector('button'), id = control.value;
        const feedback = card.querySelector('[role=status]');
        const time = card.querySelector('time');
        const until = new Date(time.dateTime);
        time.textContent = until.toLocaleString(document.documentElement.lang,{dateStyle:'short',timeStyle:'short'});
        const expires = until.getTime()-60000;
        cards.set(id,card);
        function expire() {
            if (!card.isConnected) return;
            if (requests.has(id)) return setTimeout(expire,750);
            remove(id);
            void discover();
        }
        setTimeout(expire,Math.max(0,expires-now()));
        if (requests.has(id)) {
            control.disabled = true;
            control.setAttribute('aria-busy','true');
            feedback.textContent = copy.checkingApproval;
        }
        control.addEventListener('click',async ()=>{
            if (requests.has(id) || !card.isConnected || now()>=expires || !navigator.onLine) return;
            ++revision;
            discovery?.abort();
            renewal = control.dataset.renewal === 'true' ? id : null;
            outcome.hidden = true;
            outcome.textContent = '';
            posting.add(id);
            requests.set(id,{started:now(),approved:false});
            save();
            const previous = control.textContent;
            control.disabled = true;
            control.textContent = copy.linkWaiting;
            control.setAttribute('aria-busy','true');
            feedback.textContent = copy.serverWaiting;
            try {
                const result = await fetch('/app/connect',{method:'POST',cache:'no-store',redirect:'error',
                    signal:AbortSignal.timeout(4000),headers,body:id+' '+card.querySelector('.offerSharing select').value});
                if (!slot.isConnected) return;
                if (result.status === 204) {
                    requests.get(id).approved = true;
                    save();
                    remove(id);
                    if (management) returnToMessages = true;
                    else notice();
                } else if (result.status === 429) {
                    requests.delete(id);
                    if (renewal === id) renewal = null;
                    save();
                    const delay = Number(result.headers.get('Retry-After')) || 30;
                    setTimeout(()=>{control.disabled = false;},Math.min(60,Math.max(1,delay))*1000);
                } else if (result.status >= 400 && result.status < 500) {
                    requests.get(id).refused = true;
                }
            } catch { /* The server may have accepted the offer. Read its exact receipt. */ }
            finally {
                posting.delete(id);
                if (returnToMessages && !posting.size && slot.isConnected) location.assign('/app/');
                ++revision;
                control.textContent = previous;
                control.removeAttribute('aria-busy');
                feedback.textContent = requests.has(id) ? copy.checkingApproval : copy.linkFailed;
                schedule(requests.get(id)?.approved ? 100 : 500);
            }
        });
    }
    group?.querySelectorAll('section.card').forEach(bind);
    references();
    if (requests.size || (!management && connectingOffer)) save();
    if (requests.size) schedule(0);
    if (!management) {
        explainEmpty();
        const cancel = ()=>{ renewal = null; save(); };
        document.addEventListener('sohub-contact',cancel);
        document.querySelector('#search')?.addEventListener('input',cancel);
    }
    window.setInterval(discover,10000);
    document.addEventListener('visibilitychange',discover);
    window.addEventListener('online',discover);
    const directory = slot.closest('#directory');
    if (directory) new MutationObserver(discover).observe(directory,{attributes:true,attributeFilter:['hidden']});
})();
