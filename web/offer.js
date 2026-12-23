// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

(() => {
    const copy = JSON.parse(document.body.dataset.copy);
    const slot = document.querySelector('#offerSlot');
    const initial = document.querySelector('#connection');
    if (!initial && !slot) return;
    let fetching = false;
    let consumed;
    async function discover() {
        if (!slot || fetching || document.hidden || !navigator.onLine || !slot.isConnected
            || slot.closest('[hidden]') || document.querySelector('#connection')) return;
        fetching = true;
        try {
            const response = await fetch('/app/connect',{cache:'no-store',redirect:'error',
                headers:{'X-SoHub-View':document.body.dataset.scope},signal:AbortSignal.timeout(5000)});
            if (!response.ok) return;
            const {offer} = await response.json();
            if (!offer || consumed === offer.id || !slot.isConnected) return;
            const card = slot.content.firstElementChild.cloneNode(true);
            card.querySelector('strong').textContent = offer.name;
            card.querySelector('p').textContent = offer.renewal ? copy.renewHelp : copy.linkHelp;
            card.querySelector('time').dateTime = offer.until;
            card.querySelector('button').value = offer.id;
            card.querySelector('button').textContent = offer.renewal ? copy.renewSession : copy.linkSession;
            slot.after(card);
            bind(card);
        } catch { /* The next visible directory update can retry discovery only. */ }
        finally { fetching = false; }
    }

    function bind(card) {
        const time = card.querySelector('time');
        const until = new Date(time.dateTime);
        time.textContent = until.toLocaleString(document.documentElement.lang, {dateStyle:'short', timeStyle:'short'});
        setTimeout(() => card.remove(), Math.max(0, until.getTime() - Date.now() - 60000));
        const control = card.querySelector('button');
        control.addEventListener('click', async () => {
            const previous = control.textContent;
            const feedback = card.querySelector('[role=status]');
            consumed = control.value;
            control.disabled = true;
            control.textContent = copy.linkWaiting;
            control.setAttribute('aria-busy','true');
            feedback.textContent = copy.serverWaiting;
            try {
                const result = await fetch('/app/connect', {method:'POST', cache:'no-store', redirect:'error',
                    signal: AbortSignal.timeout(12000),
                    headers:{'X-SoHub-View':document.body.dataset.scope}, body:control.value});
                if (result.status === 204) {
                    const started = Date.now();
                    try { sessionStorage.setItem('sohub-connecting-'+document.body.dataset.scope, String(started)); } catch {}
                    card.remove();
                    if (document.querySelector('#access')) location.assign('/app/');
                    else {
                        connectionStarted = started;
                        const deadline = started+12000;
                        do {
                            if (blocked || active || view !== 'contacts' || $('#search').value || !navigator.onLine) break;
                            await load();
                            if (blocked || active || view !== 'contacts' || $('#search').value
                                || $('#rows .row:not([data-archived])') || Date.now() >= deadline || Date.now() < retryAt) break;
                            if ($('#feedback').textContent === t.unavailable) break;
                            await new Promise(resolve => setTimeout(resolve, 1000));
                        } while (true);
                    }
                    return;
                }
            } catch { /* Leave ambiguous outcomes for the owner to check. */ }
            control.textContent = previous;
            control.removeAttribute('aria-busy');
            feedback.textContent = copy.linkFailed;
        }, {once:true});
    }

    if (initial) bind(initial);
    if (slot) {
        window.setInterval(discover, 10000);
        document.addEventListener('visibilitychange',discover);
        window.addEventListener('online',discover);
        const directory = slot.closest('#directory');
        if (directory) new MutationObserver(discover).observe(directory,{attributes:true,attributeFilter:['hidden']});
    }
})();
