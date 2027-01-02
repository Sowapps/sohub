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
    const compact = $('#compactContext'), usage = $('#contextGauge');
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
        const confirmed=text===t.cancelDismissed || text===t.resumeDone || text===t.compactDone;
        if (blocked) return;
        results.set(chat,{id:chat.point.id,text,confirmed,until:Date.now()+60000});
        if (sheet.open && active===chat) show(text,confirmed);
    }
    let visit=0;
    const exchange = (path,body) => terminalExchange('cancel',path,body);
    // Reading preferences neither issues a challenge nor consumes one.
    let observation, sequence=0, expiry;
    function drawContext() {
        clearTimeout(expiry);
        // Ending access replaces the entire shell. Late visibility events
        // and in-flight reads must never render into the signed-out page.
        if (blocked || !sheet.isConnected) return false;
        const point=active?.point;
        const supported=point?.activity?.client?.toLowerCase()==='codex' && !point.archived_at
            && !workstationChannel(point) && point.capabilities?.includes('terminal.cancel.v1');
        const sample=supported && observation?.visit===active.visit && observation;
        const fresh=sample && sample.until>Date.now() && !document.hidden && navigator.onLine && freshActivity(point);
        $('#sessionContext').hidden=!supported;
        const value=fresh ? sample.used+'%' : sample ? t.contextOld : t.contextAbsent;
        $('#contextReading').textContent=value;
        usage.hidden=!fresh;
        usage.textContent=fresh ? value : '';
        usage.title=t.contextUsed+' · '+value;
        usage.setAttribute('aria-label',usage.title);
        compact.hidden=$('#compactHelp').hidden=!fresh || !sample.ready || activityState(point)!=='idle'
            || results.get(active)?.text===t.compactUnknown;
        if (fresh) expiry=setTimeout(drawContext,sample.until-Date.now());
        return supported;
    }

    async function readContext() {
        const id=++sequence, chat=active;
        if (!drawContext() || document.hidden || !navigator.onLine || busy.has(chat.point.id)) return;
        const epoch=startRead(), binding=chat.visit, started=Date.now();
        const current=()=>id===sequence && active===chat && chat.visit===binding && !lateRead(epoch);
        try {
            const data=await exchange('preferences/'+chat.point.id);
            if (!current()) return;
            const used=data.context_used;
            observation=data.client==='codex' && Number.isInteger(used) && used>=0 && used<=100
                && Number.isInteger(data.context_ms) && data.context_ms>0
                ? {visit:binding,used,ready:data.compact_supported===true,until:started+data.context_ms} : null;
        } catch (error) {
            if (!current()) return;
            if ([401,403,404].includes(error.status)) observation=null;
            else if (observation) observation.until=0;
        }
        drawContext();
    }
    document.addEventListener('sohub-contact',()=>{ observation=null; void readContext(); });
    const polling = setInterval(readContext,readTimeout);
    document.addEventListener('sohub-ended',()=>{
        ++sequence;
        observation=null;
        clearInterval(polling);
        clearTimeout(expiry);
    }, {once:true});
    document.addEventListener('visibilitychange',readContext);
    window.addEventListener('offline',()=>{ if (observation) observation.until=0; drawContext(); });
    window.addEventListener('online',readContext);
    sheet.addEventListener('toggle',()=>{ if (sheet.open) drawContext(); });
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
        compact.disabled=resume.disabled=manual.disabled=busy.has(id);
        toggle.disabled=manual.disabled || toggle.indeterminate;
    }
    $('#details').addEventListener('click',async ()=>{
        const token=++visit, chat=active;
        resume.hidden=label.hidden=true;
        delete resume.dataset.linked;
        show();
        if (!chat) return;
        const last=results.get(chat);
        if (last?.id===chat.point.id && (Date.now()<last.until || last.text===t.compactUnknown)) {
            show(last.text,last.confirmed);
        }
        reflect(chat.point.id);
        if (workstationChannel(chat.point) || manual.disabled || blocked || !navigator.onLine || chat.point.archived_at) return;
        try {
            const data=await exchange('preferences/'+chat.point.id);
            if (visit===token && active===chat && !blocked && sheet.open) preferences(data);
        } catch { /* The manual control stays available in every state. */ }
    });
    async function perform(configure,returning=false,compacting=false) {
        const chat=active, id=chat?.point.id;
        if (!id || workstationChannel(chat.point) || busy.has(id)) return;
        const token=++visit, epoch=startRead();
        const here=()=>token===visit && active===chat && sheet.open && !blocked;
        const enabled=toggle.checked;
        busy.add(id);
        reflect(id);
        if (configure) show();
        else feedback(chat,compacting ? t.compactWait : returning ? t.resumeWait : t.cancelPending);
        let submitted=false,accepted=false;
        try {
            if (!here() || !navigator.onLine || chat.point.archived_at) throw Error();
            const {live,client,auto_supported,resume_supported,compact_supported}=await exchange(id);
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
            if (compacting && (!here() || !drawContext() || compact.hidden || client!=='codex' || compact_supported!==true)) throw Error();
            submitted=true;
            const {ticket}=await exchange(id,{live,action:compacting?'compact':returning?'resume':'cancel'});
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
                if (compacting) {
                    feedback(chat,state==='compacted'?t.compactDone:state==='failed'?t.compactFailed:t.compactUnknown);
                } else if (returning) {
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
            else if (compacting) feedback(chat,submitted ? t.compactUnknown : t.compactFailed);
            else if (returning) feedback(chat,submitted ? t.resumeUnknown : t.resumeRefused);
            else feedback(chat,accepted ? t.cancelUnknown :
                error.status===429 ? t.cancelBusy :
                [401,403,404].includes(error.status) || (!submitted && chat.point.archived_at) ? t.cancelUnavailable :
                submitted ? t.cancelUnknown : !navigator.onLine ? t.cancelOffline : t.cancelFailed);
        } finally {
            busy.delete(id);
            if (compacting && active===chat) { observation=null; drawContext(); }
            if (active?.point.id===id) reflect(id);
        }
    }
    compact.onclick=()=>perform(false,false,true);
    resume.onclick=()=>perform(false,true);
    manual.onclick=()=>perform(false);
    toggle.onchange=()=>perform(true);
    sheet.addEventListener('close',()=>{ if (!sheet.open) visit++; });
    document.addEventListener('sohub-suspending',()=>visit++);
})();
