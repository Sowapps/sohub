// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// Words while speaking: one personal choice, the same on every device. Hidden when the installation has no dictation.
(() => {
    const card = document.querySelector('#liveDictation'), button = document.querySelector('#liveSwitch');
    if (!card) return;
    const call = (path, options = {}) => fetch('/app/dictation'+path,{headers:{'X-SoHub-View':scope},cache:'no-store',redirect:'error',
        signal:AbortSignal.timeout(6000),...options});
    const show = live => { button.setAttribute('aria-checked',String(live)); card.hidden = false; };
    async function read() {
        const [ready,choice] = await Promise.all([call(''),call('/live')]);
        if (ready.status === 204 && choice.ok) show((await choice.json()).live);
    }
    button.addEventListener('click',async () => {
        const before = button.getAttribute('aria-checked') === 'true';
        show(!before);
        button.disabled = true;
        try {
            const answer = await call('/live',{method:'POST',body:before ? '0' : '1'});
            if (!answer.ok) throw new Error('refused');
            show((await answer.json()).live);
        } catch { show(before); }
        button.disabled = false;
    });
    document.addEventListener('DOMContentLoaded',() => void read().catch(() => {}));
})();
