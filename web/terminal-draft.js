// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

(() => {
    const sheet = $('#sessionDetails'), panel = $('#draftView');
    if (!sheet || !panel) return;
    const show = $('#showDraft'), copy = $('#recoverDraft'), erase = $('#eraseDraft');
    const display = panel.querySelector('pre'), status = panel.querySelector('p');
    const eligible = chat => chat && !blocked && !chat.point.archived_at &&
        chat.point.capabilities?.includes('terminal.draft.v1');
    const exchange = (id,body) => terminalExchange('draft',id,body);
    let visit, timer;
    function forget(message='') {
        clearTimeout(timer);
        visit = null;
        display.textContent = '';
        copy.hidden = erase.hidden = display.hidden = true;
        status.textContent = message;
    }
    function close() {
        forget();
        panel.close();
    }
    function current(token) {
        if (!token || token !== visit) return false;
        if (!panel.open || document.hidden || !eligible(active) || active !== token.chat ||
            active.point.id !== token.id || scope !== token.scope || active.visit !== token.visit) {
            close();
            return false;
        }
        return true;
    }
    async function perform(token,clearing) {
        if (!current(token) || token.busy) return;
        token.busy = true;
        status.textContent = t.loading;
        copy.hidden = erase.hidden = display.hidden = true;
        clearTimeout(timer);
        try {
            const body = clearing ? {action:'clear',preview:token.ticket} : {action:'read'};
            const {ticket} = await exchange(token.id,body);
            if (!/^[a-f0-9-]{36}$/.test(ticket)) throw Error();
            const end = Date.now()+10000;
            // Slow empty reads when the host is itself polling at a reduced rate.
            let delay = 400;
            while (Date.now()<end) {
                await new Promise(resolve=>setTimeout(resolve,delay));
                delay = Math.min(2000,delay*2);
                if (!current(token)) return;
                const {state,text} = await exchange(ticket);
                if (!current(token)) return;
                if (state==='pending') continue;
                if (clearing && state==='cleared') return forget(t.draftCleared);
                if (state==='failed') return forget(t.draftExpired);
                if (clearing || state!=='ready' || typeof text!=='string' || !text) break;
                display.textContent = text;
                status.textContent = '';
                token.ticket = ticket;
                token.busy = false;
                display.hidden = erase.hidden = copy.hidden = copy.disabled = false;
                timer = setTimeout(()=>forget(t.draftExpired),20000);
                return;
            }
        } catch { /* No automatic replay, even when a result was lost. */ }
        if (current(token)) forget(clearing ? t.draftUncertain : t.draftExpired);
    }
    $('#details').addEventListener('click',()=>{ show.hidden = !eligible(active); });
    show.onclick = () => {
        if (!sheet.open || !eligible(active) || panel.open) return;
        forget();
        visit = {chat:active,id:active.point.id,visit:active.visit,scope};
        sheet.close();
        panel.showModal();
        void perform(visit,false);
    };
    copy.onclick = () => {
        if (!current(visit) || !visit.ticket || visit.busy || copy.disabled) return;
        const field = $('#draft');
        if (field.disabled || field.readOnly || !canWrite(active.point) || recovery.pending(active)) return;
        const value = (field.value ? field.value+' ' : '') + display.textContent;
        if (value.length > field.maxLength) {
            status.textContent = t.draftTooLong;
            return;
        }
        field.value = value;
        field.dispatchEvent(new Event('input',{bubbles:true}));
        copy.disabled = true;
        status.textContent = t.draftCopied;
    };
    erase.onclick = () => { if (visit?.ticket) void perform(visit,true); };
    $('#closeDraft').onclick = close;
    panel.addEventListener('close',()=>{ if (!panel.open) forget(); });
    document.addEventListener('sohub-suspending',close);
    document.addEventListener('visibilitychange',()=>{ if (document.hidden) close(); });
})();
