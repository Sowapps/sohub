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
    // On the phone itself, from the Android application only. The model is large: the person asks for it.
    const local = document.querySelector('#phoneSpeech'), pick = document.querySelector('#phoneSwitch');
    const note = document.querySelector('#phoneState'), act = document.querySelector('#phoneModel');
    const words = JSON.parse(document.body.dataset.copy);
    let timer;
    async function follow(request) {
        clearTimeout(timer);
        let state;
        try { state = await request; } catch { local.hidden = true; return; }
        local.hidden = false;
        const ready = state.state === 'ready', moving = ['loading','checking'].includes(state.state);
        pick.disabled = !ready;
        pick.setAttribute('aria-checked',String(ready && phone.wanted()));
        note.textContent = words['phone'+state.state[0].toUpperCase()+state.state.slice(1)].replace('%d',state.percent);
        act.hidden = state.state === 'unfit';
        act.textContent = ready ? words.phoneRemove : moving ? words.cancel : words.phoneInstall;
        act.onclick = () => {
            if (ready) phone.choose(false);
            void follow(ready || moving ? phone.remove() : phone.install());
        };
        if (moving) timer = setTimeout(() => void follow(phone.state()),2000);
    }
    pick.addEventListener('click',() => {
        const on = pick.getAttribute('aria-checked') !== 'true';
        phone.choose(on);
        pick.setAttribute('aria-checked',String(on));
    });
    if (phone.present()) void follow(phone.state());
    document.addEventListener('DOMContentLoaded',() => void read().catch(() => {}));
})();
