// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

(() => {
    const copy = JSON.parse(document.body.dataset.copy);
    const slot = document.querySelector('#offerSlot');
    if (!slot) return;
    const management = !!document.querySelector('#access');
    const headers = {'X-SoHub-View':document.body.dataset.scope};
    let fetching = false, approving = false, revision = 0, timer;
    let uncertain;
    function remember(value) {
        const started = value ? Date.now() : 0;
        try {
            const prefix = 'sohub-connecting-'+scope;
            const key = 'sohub-offer-'+scope;
            if (value) {
                sessionStorage.setItem(prefix,String(started));
                sessionStorage.setItem(key,value);
            } else {
                sessionStorage.removeItem(prefix);
                sessionStorage.removeItem(key);
            }
        } catch {}
        if (!management) {
            connectingOffer = value;
            connectionStarted = started;
        }
    }
    function schedule(delay) {
        clearTimeout(timer);
        timer = setTimeout(discover,delay);
    }
    async function discover() {
        if (fetching || approving || document.hidden || !navigator.onLine || !slot.isConnected || slot.closest('[hidden]')) return;
        const version = revision;
        if (!management && connectingOffer && Date.now()-connectionStarted > 600000) remember(null);
        const check = uncertain || (management ? null : connectingOffer);
        fetching = true;
        try {
            const response = await fetch('/app/connect',{cache:'no-store',redirect:'error',
                headers:check ? {...headers,'X-SoHub-Offer':check} : headers,signal:AbortSignal.timeout(5000)});
            if (!response.ok) return;
            const {offer,connection} = await response.json();
            if (!slot.isConnected || version !== revision || approving) return;
            const existing = document.querySelector('#connection');
            if (uncertain && check === uncertain) {
                uncertain = null;
                if (connection) {
                    existing?.remove();
                    remember(check);
                    if (management) return location.assign('/app/');
                } else if (offer?.id === check && existing) {
                    existing.querySelector('button').disabled = false;
                    existing.querySelector('[role=status]').textContent = copy.linkFailed;
                    return;
                }
            }
            if (!management && check && connection === 'linked' && check === connectingOffer) {
                remember(null);
                if (view === 'contacts' && !active) void load();
            } else if (!management && check && connectingOffer === check && !active && view === 'contacts') {
                $('#feedback').textContent = connectionNotice();
            }
            if (existing?.isConnected && existing.querySelector('button').value === offer?.id) return;
            existing?.remove();
            if (!offer || (connection && offer.id === check) || Date.parse(offer.until) <= Date.now()+60000) return;
            const card = slot.content.firstElementChild.cloneNode(true);
            card.querySelector('strong').textContent = offer.name;
            card.querySelector('p').textContent = offer.renewal ? copy.renewHelp : copy.linkHelp;
            card.querySelector('time').dateTime = offer.until;
            card.querySelector('button').value = offer.id;
            card.querySelector('button').textContent = offer.renewal ? copy.renewSession : copy.linkSession;
            slot.after(card);
            bind(card);
        } catch { /* A later visible check can repeat discovery only. */ }
        finally {
            fetching = false;
            if (!management && connectingOffer && Date.now()-connectionStarted < 12000) schedule(1000);
        }
    }

    function bind(card) {
        const time = card.querySelector('time');
        const until = new Date(time.dateTime);
        time.textContent = until.toLocaleString(document.documentElement.lang, {dateStyle:'short', timeStyle:'short'});
        const expires = until.getTime()-60000;
        setTimeout(() => { card.remove(); void discover(); }, Math.max(0,expires-Date.now()));
        const control = card.querySelector('button');
        const feedback = card.querySelector('[role=status]');
        control.addEventListener('click', async () => {
            if (approving || !card.isConnected || Date.now() >= expires || !navigator.onLine) return;
            ++revision;
            approving = true;
            const previous = control.textContent;
            control.disabled = true;
            control.textContent = copy.linkWaiting;
            control.setAttribute('aria-busy','true');
            feedback.textContent = copy.serverWaiting;
            try {
                const result = await fetch('/app/connect', {method:'POST',cache:'no-store',redirect:'error',
                    signal:AbortSignal.timeout(12000),headers,body:control.value});
                if (!slot.isConnected) return;
                if (result.status === 204) {
                    remember(control.value);
                    card.remove();
                    if (management) location.assign('/app/');
                    else {
                        if (view === 'contacts' && !active) $('#feedback').textContent = connectionNotice();
                        schedule(250);
                    }
                    return;
                }
                // Retry a definite refusal only on another tap, after its delay.
                if (result.status === 429) {
                    const delay = Number(result.headers.get('Retry-After')) || 30;
                    setTimeout(()=>{control.disabled = false;},Math.min(60,Math.max(1,delay))*1000);
                } else {
                    uncertain = control.value;
                    schedule(500);
                }
            } catch {
                // A lost response might already have enrolled the host. Read
                // the original receipt instead of repeating an approval.
                if (slot.isConnected) uncertain = control.value;
                schedule(500);
            } finally {
                approving = false;
                control.textContent = previous;
                control.removeAttribute('aria-busy');
                feedback.textContent = uncertain ? copy.checkingApproval : copy.linkFailed;
            }
        });
    }

    const initial = document.querySelector('#connection');
    if (initial) bind(initial);
    if (!management && connectingOffer) schedule(250);
    window.setInterval(discover, 10000);
    document.addEventListener('visibilitychange',discover);
    window.addEventListener('online',discover);
    const directory = slot.closest('#directory');
    if (directory) new MutationObserver(discover).observe(directory,{attributes:true,attributeFilter:['hidden']});
})();
