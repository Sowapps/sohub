// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// The browser owns the album. Never populate a ticket from a preview, a live frame or an earlier contact.
(() => {
    const row=$('#screenAccess'), toggle=$('#allowScreens');
    if (!row || !toggle) return;
    let inflight, revision=0;
    const valid=()=>!blocked && !document.hidden && navigator.onLine;
    const cancel=()=>inflight?.abort();
    for (const name of ['sohub-ended','sohub-suspending']) document.addEventListener(name,cancel);
    document.addEventListener('visibilitychange',()=>{ if (document.hidden) cancel(); });
    window.addEventListener('pagehide',cancel);

    async function withdraw(contact) {
        const answer=await fetch('/app/saved-captures',{method:'POST',cache:'no-store',redirect:'error',
            signal:AbortSignal.timeout(4500),headers:{'X-SoHub-View':scope,'X-SoHub-Contact':contact,
                'Content-Type':'application/json'},body:JSON.stringify({withdraw:true})});
        if (!answer.ok || (await answer.json()).ok!==true) throw Error();
    }

    async function permission(change) {
        const chat=active, point=chat?.point, attempt=++revision;
        row.hidden=blocked || !chat?.authorized || !!point?.archived_at || !point?.capabilities.includes('sync.session.v1');
        if (row.hidden) return;
        toggle.disabled=toggle.indeterminate=true;
        try {
            const withdrawal=change===false ? withdraw(point.id).catch(()=>{
                if (!blocked) touch.say(t.withdrawScreensFailed);
            }) : null;
            const enabled=await pictures.access(point.id,change);
            await withdrawal;
            if (attempt!==revision || active!==chat) return;
            toggle.checked=enabled;
            toggle.disabled=toggle.indeterminate=false;
        } catch {
            if (attempt===revision && active===chat) {
                touch.say(change===false ? t.screenSettingFailed : t.actionFailed);
                toggle.indeterminate=false;
                toggle.checked=false;
                toggle.disabled=false;
            }
        }
    }
    $('#details').addEventListener('click',()=>void permission());
    toggle.addEventListener('change',()=>{
        cancel();
        void permission(toggle.checked);
    });
    const uuid=value=>typeof value==='string' && /^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/.test(value);
    async function respond({contact,request,image_id:image}, options) {
        if (!uuid(request) || !uuid(contact) || (image!==undefined && !uuid(image))) return;
        const payload=await pictures.requested(contact,image);
        if (!valid() || options.signal.aborted) return;
        const type=payload instanceof Blob ? 'image/png' : 'application/json';
        const body=payload instanceof Blob ? payload : JSON.stringify(payload || {denied:true});
        await fetch('/app/saved-captures/'+request,{...options,method:'POST',body,
            headers:{...options.headers,'Content-Type':type,'X-SoHub-Contact':contact}});
    }
    document.addEventListener('sohub-screen-request',async ()=>{
        if (!valid() || inflight) return;
        inflight=new AbortController();
        const options={cache:'no-store',redirect:'error',headers:{'X-SoHub-View':scope},
            signal:AbortSignal.any([inflight.signal,AbortSignal.timeout(6000)])};
        try {
            const response=await fetch('/app/saved-captures',options);
            if (!response.ok) return;
            const {items}=await response.json();
            for (const item of items) await respond(item,options);
        } catch { /* No automatic replay. Only a fresh ticket observation permits a response. */ }
        finally { inflight=null; }
    });
})();
