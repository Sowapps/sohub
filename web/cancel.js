// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

(() => {
    const sheet = $('#sessionDetails');
    if (!sheet) return;
    const manual = $('#terminalCancel'), toggle = $('#autoCancel'), label = $('#autoCancelLabel');
    const status = $('#cancelResult');
    const valid = value=>typeof value==='string' && /^[a-f0-9-]{36}$/i.test(value);
    const busy = new Set();
    let visit=0;
    async function exchange(path,body) {
        const response = await fetch('/app/terminal-cancel/'+path,{
            method:body?'POST':'GET', body:body && JSON.stringify(body),
            headers:{'X-SoHub-View':scope,...(body?{'Content-Type':'application/json'}:{})},
            signal:AbortSignal.timeout(4500), redirect:'error',cache:'no-store'
        });
        if (!response.ok) throw Object.assign(new Error(),{status:response.status});
        return response.json();
    }
    function preferences(data) {
        label.hidden=!data.auto_supported;
        if (label.hidden) return;
        label.querySelector('strong').textContent=t.autoCancel.replace('{client}',data.client);
        toggle.indeterminate=false;
        toggle.checked=data.automatic;
        toggle.dataset.client=data.client;
        toggle.disabled=manual.disabled;
    }
    function reflect(id) {
        manual.disabled=busy.has(id);
        toggle.disabled=manual.disabled || toggle.indeterminate;
    }
    $('#details').addEventListener('click',async ()=>{
        const token=++visit, chat=active;
        label.hidden=true;
        status.textContent='';
        if (!chat) return;
        reflect(chat.point.id);
        if (manual.disabled || blocked || !navigator.onLine || chat.point.archived_at) return;
        try {
            const data=await exchange(chat.point.id);
            if (visit===token && active===chat && !blocked && sheet.open) preferences(data);
        } catch { /* The manual control stays available in every state. */ }
    });
    async function perform(configure) {
        const chat=active, id=chat?.point.id;
        if (!id || busy.has(id)) return;
        const token=++visit, epoch=startRead();
        const here=()=>token===visit && active===chat && sheet.open && !blocked;
        const enabled=toggle.checked;
        busy.add(id);
        reflect(id);
        status.textContent=configure?'':t.cancelPending;
        let submitted=false;
        try {
            if (!here() || !navigator.onLine || chat.point.archived_at) throw Error();
            const {live,client,auto_supported}=await exchange(id);
            if (!valid(live) || !here() || lateRead(epoch)) throw Error();
            if (configure) {
                if (!auto_supported || toggle.dataset.client!==client) throw Error();
                const data=await exchange(id,{live,action:'configure',automatic:enabled});
                if (here()) preferences(data);
                return;
            }
            // Never put this intent in the text outbox, including after a lost response.
            submitted=true;
            const {ticket}=await exchange(id,{live,action:'cancel'});
            if (!valid(ticket)) throw Error();
            const deadline=Date.now()+12000;
            while (here() && Date.now()<deadline) {
                await new Promise(resolve=>setTimeout(resolve,650));
                if (!here()) return;
                const {state}=await exchange('result/'+ticket);
                if (state==='pending') continue;
                if (here()) status.textContent={sent:t.cancelSent,dismissed:t.cancelDismissed,
                    failed:t.cancelFailed}[state] || t.cancelUnknown;
                if (here()) refreshVisible();
                return;
            }
            throw Error();
        } catch (error) {
            if (!here()) return;
            if (configure) {
                toggle.indeterminate=true;
                status.textContent=t.actionFailed;
                try {
                    const data=await exchange(id);
                    if (here() && !lateRead(epoch)) preferences(data);
                } catch { /* Reopen the sheet to verify. Never retry a configuration write. */ }
            }
            else status.textContent=error.status===429?t.cancelBusy:submitted?t.cancelUnknown:t.cancelFailed;
        } finally {
            busy.delete(id);
            if (active?.point.id===id) reflect(id);
        }
    }
    manual.onclick=()=>perform(false);
    toggle.onchange=()=>perform(true);
    sheet.addEventListener('close',()=>{ if (!sheet.open) visit++; });
    document.addEventListener('sohub-suspending',()=>visit++);
})();
