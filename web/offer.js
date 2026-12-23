// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

(() => {
    const card = document.querySelector('#connection');
    if (!card) return;
    const time = card.querySelector('time');
    const until = new Date(time.dateTime);
    time.textContent = until.toLocaleString(document.documentElement.lang, {dateStyle:'short', timeStyle:'short'});
    setTimeout(() => card.remove(), Math.max(0, until.getTime() - Date.now() - 60000));
    const control = card.querySelector('button');
    control.addEventListener('click', async () => {
        const copy = JSON.parse(document.body.dataset.copy);
        const previous = control.textContent;
        const feedback = card.querySelector('[role=status]');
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
})();
