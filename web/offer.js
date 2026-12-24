// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

(() => {
    const copy = JSON.parse(document.body.dataset.copy);
    const slot = document.querySelector('#offerSlot');
    if (!slot) return;
    const management = !!document.querySelector('#access');
    const headers = {'X-SoHub-View':document.body.dataset.scope};
    let fetching = false, approving = false, revision = 0, timer;
    let uncertain, renewal, discovery;
    const outcome = document.querySelector('#connectionOutcome');
    function reportFailure(failed) {
        if (!outcome) return;
        outcome.textContent = failed ? copy.linkFailed : '';
        outcome.hidden = !failed;
    }
    const pending = 'sohub-check-approval-'+scope;
    function confirm(value) {
        uncertain = value;
        try {
            if (value) sessionStorage.setItem(pending,JSON.stringify([value,Date.now()]));
            else sessionStorage.removeItem(pending);
        } catch {}
    }
    try {
        const [id,started] = JSON.parse(sessionStorage.getItem(pending) || '[]');
        if (id && Date.now()-started < 120000) uncertain = id;
        else confirm(null);
    } catch { confirm(null); }
    const reopen = 'sohub-reopen-'+scope;
    try { renewal = sessionStorage.getItem(reopen); } catch {}
    function intent(id) {
        renewal = id;
        try {
            if (id) sessionStorage.setItem(reopen,id);
            else sessionStorage.removeItem(reopen);
        } catch {}
    }
    function finish(contact, check) {
        const open = renewal === check && contact && Date.now()-connectionStarted < 120000;
        reportFailure(false);
        remember(null);
        intent(null);
        if (view !== 'contacts' || active || blocked) return;
        // Never infer a new destination from a label or an unrelated offer.
        if (open && !$('#search').value && !document.hidden) {
            history.pushState({scope,contact},'');
            void restoreThread(history.state);
        }
        void load();
    }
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
        if (fetching || approving || document.hidden || !navigator.onLine || !slot.isConnected) return;
        if (slot.closest('[hidden]') && !uncertain && (management || !connectingOffer)) return;
        const version = revision;
        if (!management && connectingOffer && Date.now()-connectionStarted > 600000) remember(null);
        const check = uncertain || (management ? null : connectingOffer);
        fetching = true;
        discovery = new AbortController();
        try {
            const response = await fetch('/app/connect',{cache:'no-store',redirect:'error',
                headers:check ? {...headers,'X-SoHub-Offer':check} : headers,signal:AbortSignal.any([discovery.signal,AbortSignal.timeout(check ? 2800 : 5000)])});
            if ([401,403].includes(response.status)) return management ? disconnect() : endAccess();
            if (!response.ok) return;
            const {offer,connection,contact} = await response.json();
            if (!slot.isConnected || version !== revision || approving) return;
            const existing = document.querySelector('#connection');
            if (uncertain && check === uncertain) {
                confirm(null);
                if (connection) {
                    existing?.remove();
                    remember(check);
                    if (management) return location.assign('/app/');
                } else if (offer?.id === check && existing && Date.parse(offer.until) > Date.now()+60000) {
                    existing.querySelector('button').disabled = false;
                    existing.querySelector('button').removeAttribute('aria-busy');
                    existing.querySelector('[role=status]').textContent = copy.linkFailed;
                    return;
                } else {
                    reportFailure(true);
                }
            }
            if (!management && check && connection === 'linked' && check === connectingOffer) {
                finish(contact,check);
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
            card.querySelector('button').dataset.renewal = String(offer.renewal);
            card.querySelector('button').textContent = offer.renewal ? copy.renewSession : copy.linkSession;
            slot.after(card);
            bind(card);
        } catch { /* A later visible check can repeat discovery only. */ }
        finally {
            fetching = false;
            discovery = null;
            if (uncertain) schedule(750);
            else if (!management && connectingOffer) {
                const elapsed = Date.now()-connectionStarted;
                if (elapsed < 120000) schedule(elapsed < 3000 ? 400 : elapsed < 12000 ? 900 : 2000);
            }
        }
    }

    function bind(card) {
        const time = card.querySelector('time');
        const until = new Date(time.dateTime);
        time.textContent = until.toLocaleString(document.documentElement.lang, {dateStyle:'short', timeStyle:'short'});
        const expires = until.getTime()-60000;
        function expire() {
            if (!card.isConnected) return;
            if (approving || uncertain === control.value) return setTimeout(expire,750);
            card.remove();
            void discover();
        }
        setTimeout(expire, Math.max(0,expires-Date.now()));
        const control = card.querySelector('button');
        const feedback = card.querySelector('[role=status]');
        if (uncertain === control.value) {
            control.disabled = true;
            control.setAttribute('aria-busy','true');
            feedback.textContent = copy.checkingApproval;
        }
        control.addEventListener('click', async () => {
            if (approving || !card.isConnected || Date.now() >= expires || !navigator.onLine) return;
            ++revision;
            discovery?.abort();
            intent(control.dataset.renewal === 'true' ? control.value : null);
            reportFailure(false);
            approving = true;
            confirm(control.value);
            const previous = control.textContent;
            control.disabled = true;
            control.textContent = copy.linkWaiting;
            control.setAttribute('aria-busy','true');
            feedback.textContent = copy.serverWaiting;
            try {
                const result = await fetch('/app/connect', {method:'POST',cache:'no-store',redirect:'error',
                    signal:AbortSignal.timeout(4000),headers,body:control.value});
                if (!slot.isConnected) return;
                if (result.status === 204) {
                    confirm(null);
                    remember(control.value);
                    card.remove();
                    if (management) location.assign('/app/');
                    else {
                        if (view === 'contacts' && !active) $('#feedback').textContent = connectionNotice();
                        schedule(100);
                    }
                    return;
                }
                // Retry a definite refusal only on another tap, after its delay.
                if (result.status === 429) {
                    confirm(null);
                    const delay = Number(result.headers.get('Retry-After')) || 30;
                    setTimeout(()=>{control.disabled = false;},Math.min(60,Math.max(1,delay))*1000);
                } else {
                    schedule(500);
                }
            } catch {
                // A lost response might already have enrolled the host. Read
                // the original receipt instead of repeating an approval.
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
    if (uncertain || (!management && connectingOffer)) schedule(0);
    if (!management) {
        document.addEventListener('sohub-contact',()=>intent(null));
        document.querySelector('#search')?.addEventListener('input',()=>intent(null));
    }
    window.setInterval(discover, 10000);
    document.addEventListener('visibilitychange',discover);
    window.addEventListener('online',discover);
    const directory = slot.closest('#directory');
    if (directory) new MutationObserver(discover).observe(directory,{attributes:true,attributeFilter:['hidden']});
})();
