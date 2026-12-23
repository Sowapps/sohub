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
        control.disabled = true;
        try {
            const result = await fetch('/app/connect', {method:'POST', cache:'no-store', redirect:'error',
                headers:{'X-SoHub-View':document.body.dataset.scope}, body:control.value});
            if (result.status === 204) {
                card.remove();
                if (document.querySelector('#access')) location.assign('/app/');
                else document.querySelector('#refresh').click();
                return;
            }
        } catch { /* Leave ambiguous outcomes for the owner to check. */ }
        card.querySelector('[role=status]').textContent = JSON.parse(document.body.dataset.copy).linkFailed;
    }, {once:true});
})();
