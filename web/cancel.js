// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

async function terminalExchange(control,path,body) {
    const response = await fetch('/app/terminal-'+control+'/'+path,{
        method:body?'POST':'GET', body:body && JSON.stringify(body),
        headers:{'X-SoHub-View':scope,...(body?{'Content-Type':'application/json'}:{})},
        signal:AbortSignal.timeout(4500), redirect:'error',cache:'no-store'
    });
    if (!response.ok) throw Object.assign(new Error(),{status:response.status});
    return response.json();
}

(() => {
    const sheet = $('#sessionDetails');
    if (!sheet) return;
    const manual = $('#terminalCancel'), toggle = $('#autoCancel'), label = $('#autoCancelLabel');
    const resume = $('#terminalResume');
    const status = $('#cancelResult');
    const valid = value=>typeof value==='string' && /^[a-f0-9-]{36}$/i.test(value);
    const busy = new Set();
    // Keep only the last brief result for this view, never an action to retry.
    const results=new WeakMap();
    function show(text='',confirmed=false) {
        status.textContent=text;
        status.classList.toggle('confirmed',confirmed);
    }
    function feedback(chat,text) {
        const confirmed=text===t.cancelDismissed || text===t.resumeDone;
        if (blocked) return;
        results.set(chat,{id:chat.point.id,text,confirmed,until:Date.now()+60000});
        if (sheet.open && active===chat) show(text,confirmed);
    }
    let visit=0;
    const exchange = (path,body) => terminalExchange('cancel',path,body);
    function preferences(data) {
        resume.dataset.linked=data.resume_supported===true ? active.point.id : '';
        reflectResume();
        label.hidden=!data.auto_supported;
        if (label.hidden) return;
        label.querySelector('strong').textContent=t.autoCancel.replace('{client}',data.client);
        toggle.indeterminate=false;
        toggle.checked=data.automatic;
        toggle.dataset.client=data.client;
        toggle.disabled=manual.disabled;
    }
    function reflectResume() {
        resume.hidden=!active || resume.dataset.linked!==active.point.id
            || activityState(active.point)!=='paused' || blocked || !!active.point.archived_at;
    }
    new MutationObserver(reflectResume).observe($('#detailState'),{attributes:true,attributeFilter:['data-state']});
    function reflect(id) {
        resume.disabled=manual.disabled=busy.has(id);
        toggle.disabled=manual.disabled || toggle.indeterminate;
    }
    $('#details').addEventListener('click',async ()=>{
        const token=++visit, chat=active;
        resume.hidden=label.hidden=true;
        delete resume.dataset.linked;
        show();
        if (!chat) return;
        const last=results.get(chat);
        if (last?.id===chat.point.id && Date.now()<last.until) show(last.text,last.confirmed);
        reflect(chat.point.id);
        if (workstationChannel(chat.point) || manual.disabled || blocked || !navigator.onLine || chat.point.archived_at) return;
        try {
            const data=await exchange('preferences/'+chat.point.id);
            if (visit===token && active===chat && !blocked && sheet.open) preferences(data);
        } catch { /* The manual control stays available in every state. */ }
    });
    async function perform(configure,returning=false) {
        const chat=active, id=chat?.point.id;
        if (!id || workstationChannel(chat.point) || busy.has(id)) return;
        const token=++visit, epoch=startRead();
        const here=()=>token===visit && active===chat && sheet.open && !blocked;
        const enabled=toggle.checked;
        busy.add(id);
        reflect(id);
        if (configure) show();
        else feedback(chat,returning ? t.resumeWait : t.cancelPending);
        let submitted=false,accepted=false;
        try {
            if (!here() || !navigator.onLine || chat.point.archived_at) throw Error();
            const {live,client,auto_supported,resume_supported}=await exchange(id);
            if (!valid(live) || blocked || active!==chat || chat.point.id!==id || chat.point.archived_at
                || lateRead(epoch) || (configure && !here())) throw Error();
            if (configure) {
                if (!auto_supported || toggle.dataset.client!==client) throw Error();
                const data=await exchange(id,{live,action:'configure',automatic:enabled});
                if (here()) preferences(data);
                return;
            }
            // Never put this intent in the text outbox, including after a lost response.
            if (returning && (!resume_supported || !here() || resume.hidden)) throw Error();
            submitted=true;
            const {ticket}=await exchange(id,{live,action:returning?'resume':'cancel'});
            if (!valid(ticket)) throw Error();
            accepted=true;
            const deadline=Date.now()+12000;
            // Only observe the accepted ticket. Closing the sheet must not lose
            // its outcome or cause another key press.
            while (!blocked && chat.point.id===id && Date.now()<deadline) {
                await new Promise(resolve=>setTimeout(resolve,650));
                if (blocked || !navigator.onLine || chat.point.id!==id) throw Error();
                let state;
                try { ({state}=await exchange('result/'+ticket)); }
                catch (error) {
                    if (!error.status || error.status>=500) continue;
                    throw error;
                }
                if (state==='pending') continue;
                if (chat.point.id!==id) return;
                if (returning) {
                    if (state==='resumed' && active===chat) delete resume.dataset.linked;
                    reflectResume();
                    feedback(chat,state==='resumed'?t.resumeDone:state==='failed'?t.resumeRefused:t.resumeUnknown);
                } else feedback(chat,{sent:t.cancelSent,dismissed:t.cancelDismissed,
                    failed:t.cancelFailed}[state] || t.cancelUnknown);
                if (here()) refreshVisible();
                return;
            }
            throw Error();
        } catch (error) {
            if (blocked || chat.point.id!==id) return;
            if (configure) {
                if (!here()) return;
                toggle.indeterminate=true;
                status.textContent=t.actionFailed;
                try {
                    const data=await exchange('preferences/'+id);
                    if (here() && !lateRead(epoch)) preferences(data);
                } catch { /* Reopen the sheet to verify. Never retry a configuration write. */ }
            }
            else if (returning) feedback(chat,submitted ? t.resumeUnknown : t.resumeRefused);
            else feedback(chat,accepted ? t.cancelUnknown :
                error.status===429 ? t.cancelBusy :
                [401,403,404].includes(error.status) || (!submitted && chat.point.archived_at) ? t.cancelUnavailable :
                submitted ? t.cancelUnknown : !navigator.onLine ? t.cancelOffline : t.cancelFailed);
        } finally {
            busy.delete(id);
            if (active?.point.id===id) reflect(id);
        }
    }
    resume.onclick=()=>perform(false,true);
    manual.onclick=()=>perform(false);
    toggle.onchange=()=>perform(true);
    sheet.addEventListener('close',()=>{ if (!sheet.open) visit++; });
    document.addEventListener('sohub-suspending',()=>visit++);
})();
