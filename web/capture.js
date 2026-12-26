// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

(() => {
    const sheet = document.querySelector('#sessionDetails');
    if (!sheet) return;
    // A server-side episode survives reconnects. A stale local timer alone
    // can never request a picture, and competing tabs cannot claim it twice.
    const requested=new WeakMap();
    document.addEventListener('sohub-capture-hint',async ()=>{
        const chat=active, point=chat?.point, hint=point?.activity?.capture_hint;
        if (!chat?.authorized || !hint || requested.get(chat)===hint || point.archived_at ||
            !point.capabilities?.includes('terminal.capture.v1') || !freshActivity(point) ||
            point.activity.state!=='unknown' || document.hidden || blocked || !navigator.onLine) return;
        const epoch=startRead(), visit=chat.visit;
        const valid=()=>active===chat && chat.visit===visit && !blocked && !document.hidden &&
            !lateRead(epoch) && chat.authorized && chat.point.id===point.id && !chat.point.archived_at;
        requested.set(chat,hint);
        const signal=AbortSignal.timeout(30000);
        const path='/app/terminal-image/';
        try {
            const response=await fetch(path+point.id,{method:'POST',signal,cache:'no-store',redirect:'error',
                headers:{'X-SoHub-View':scope,'X-SoHub-Capture-Episode':hint}});
            if (response.status!==202) return;
            const {ticket}=await response.json();
            if (!/^[\da-f-]{36}$/i.test(ticket)) return;
            while (valid() && !signal.aborted) {
                await new Promise(resolve=>setTimeout(resolve,1000));
                if (!valid()) return;
                const result=await fetch(path+ticket,{signal,cache:'no-store',redirect:'error',headers:{'X-SoHub-View':scope}});
                if (result.status===202) continue;
                if (result.status!==200 || result.headers.get('Content-Type')!=='image/png') return;
                const blob=await result.blob();
                if (valid() && blob.size<=1048576) await pictures.add(chat,blob,true);
                return;
            }
        } catch { /* No retry of an uncertain capture. Manual capture remains independent. */ }
    });
    const element = (tag,id,text='') => {
        const node = document.createElement(tag);
        node.id = id;
        node.textContent = text;
        if (tag==='button') node.type = 'button';
        return node;
    };
    const open = element('button','terminalCapture');
    open.innerHTML = '<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">'
        +'<rect x="3" y="4" width="18" height="16" rx="2"/><path d="m7 9 3 3-3 3M13 15h4"/></svg><span><strong></strong><small></small></span>';
    open.querySelector('strong').textContent = t.terminalCapture;
    open.querySelector('small').textContent = t.terminalHelp;
    open.hidden = true;
    $('#technical').before(open);
    const dialog = element('dialog','terminalViewer');
    const title = element('h2','terminalTitle');
    const status = element('p','terminalStatus');
    status.setAttribute('role','status');
    const viewport = element('div','terminalViewport');
    const img = element('img','terminalImage');
    img.alt = t.terminalCapture;
    viewport.append(img);
    const actions = element('div','terminalActions');
    const tool = (id,icon,label) => {
        const node = element('button',id);
        node.className = 'iconButton';
        node.title = label;
        node.setAttribute('aria-label',label);
        node.append(touch.icon(icon));
        return node;
    };
    const zoom = tool('terminalZoom','zoom',t.terminalZoom);
    const download = tool('terminalSave','save',t.saveImage);
    const refresh = tool('terminalRefresh','again',t.terminalRefresh);
    const erase = tool('terminalDelete','remove',t.removeItem);
    const close = tool('terminalClose','dismiss',t.close);
    actions.append(zoom,download,refresh,erase,close);
    dialog.setAttribute('aria-labelledby',title.id);
    dialog.append(title,status,viewport,actions);
    document.body.append(dialog);

    let controller, shown, selected;
    // Closing the viewer loses nothing: the picture stays in the conversation until the person deletes it.
    function clear() {
        controller?.abort();
        controller = shown = null;
        img.removeAttribute('src');
        viewport.hidden = zoom.hidden = download.hidden = erase.hidden = true;
        zoom.setAttribute('aria-pressed','false');
        viewport.classList.remove('zoomed');
        refresh.disabled = false;
    }
    function dismiss() {
        selected = null;
        clear();
        dialog.close();
    }
    async function display(item) {
        shown = item;
        img.src = pictures.source(item);
        await img.decode();
        const at = new Date(item.at);
        status.textContent = at.toLocaleString(document.documentElement.lang,{dateStyle:'short',timeStyle:'short'});
        viewport.hidden = download.hidden = zoom.hidden = erase.hidden = false;
    }
    async function capture(again = false) {
        clear();
        if (!selected || selected!==active || blocked || selected.point.archived_at) return dismiss();
        const job = controller = new AbortController();
        const limit = setTimeout(()=>job.abort(),30000);
        const load = async (id,method) => {
            const send = () => fetch('/app/terminal-image/'+id,{
                method,headers:{'X-SoHub-View':scope},signal:job.signal,cache:'no-store',redirect:'error'
            });
            const response = await send();
            // The server explicitly refused admission. A missing response
            // never authorizes a second capture or second image download.
            const pause = Number(response.headers.get('Retry-After'));
            if (response.status!==429 || !Number.isInteger(pause) || pause<1 || pause>=30) return response;
            await new Promise(resolve=>setTimeout(resolve,pause*1000));
            if (controller!==job || job.signal.aborted || blocked || selected!==active) throw Error();
            return send();
        };
        refresh.disabled = true;
        status.textContent = t.terminalWaiting;
        try {
            const request = await load(selected.point.id,'POST');
            if (request.status!==202) throw Error();
            const {ticket} = await request.json();
            if (!/^[\da-f-]{36}$/.test(ticket)) throw Error();
            while (!job.signal.aborted) {
                await new Promise(resolve=>setTimeout(resolve,1000));
                const response = await load(ticket,'GET');
                if (response.status===202) continue;
                if (response.status!==200 || response.headers.get('Content-Type')!=='image/png') throw Error();
                const blob = await response.blob();
                if (controller!==job) return;
                if (blob.size>1048576) throw Error();
                const chat = selected;
                const kept = await pictures.add(chat,blob);
                if (controller!==job) return;
                // Without room to keep it, the picture still shows, and says so.
                await display(kept || {id:crypto.randomUUID(),at:Date.now(),blob,loose:true});
                erase.hidden = !kept;
                refresh.disabled = false;
                return;
            }
            throw Error();
        } catch {
            if (controller!==job) return;
            const expired = job.signal.aborted;
            clear();
            // One automatic new picture after a lost response. A picture changes nothing on the host.
            if (again!==true && !expired && navigator.onLine && dialog.open) {
                clearTimeout(limit);
                status.textContent = t.terminalWaiting;
                await new Promise(resolve=>setTimeout(resolve,1200));
                if (!controller && dialog.open && selected) return capture(true);
                return;
            }
            status.textContent = t.terminalFailed;
        } finally { clearTimeout(limit); }
    }
    $('#details').addEventListener('click',async () => {
        const chat = active;
        const eligible = point => point?.capabilities.includes('terminal.capture.v1') && !point.archived_at;
        open.hidden = !eligible(chat?.point);
        if (!chat || blocked || !chat.point.capabilities.includes('sync.session.v1') || !navigator.onLine) return;
        if (eligible(chat.point) || Date.now()<(chat.captureProbeAt || 0)) return;
        chat.captureProbeAt = Date.now()+10000;
        // The host may have joined or stopped since this conversation was opened.
        try {
            const page = await request('contacts.list.v1?'+new URLSearchParams({query:chat.point.name,limit:'25',sessions:'continuous'}));
            const current = page.items.find(item=>item.id===chat.point.id);
            if (active!==chat || blocked || (!current && page.next_cursor)) return;
            if (eligible(current) && !eligible(chat.point))
                chat.point = {...chat.point, capabilities:[...chat.point.capabilities,'terminal.capture.v1']};
            if (sheet.open) open.hidden = !eligible(current);
        } catch { /* The server rechecks the grant on every image operation. */ }
    });
    open.addEventListener('click',()=>{
        if (blocked || !active) return;
        selected = active;
        title.textContent = t.computerScreen;
        refresh.hidden = false;
        dialog.showModal();
        void capture();
    });
    zoom.addEventListener('click',()=>zoom.setAttribute('aria-pressed',String(viewport.classList.toggle('zoomed'))));
    refresh.addEventListener('click',()=>capture());
    download.addEventListener('click',()=>{ if (shown && !pictures.expired(shown)) attachments.save(pictures.file(shown)); });
    erase.addEventListener('click',()=>{
        const item = shown;
        dismiss();
        if (item) void pictures.remove(item);
    });
    document.addEventListener('sohub-picture',event=>{
        if (blocked || dialog.open || !active || pictures.expired(event.detail)) return;
        clear();
        title.textContent = t.computerScreen;
        refresh.hidden = true;
        dialog.showModal();
        void display(event.detail).catch(()=>{ status.textContent = t.imageUnavailable; });
    });
    close.addEventListener('click',dismiss);
    document.addEventListener('sohub-picture-expired',event=>{ if (shown?.id===event.detail) dismiss(); });
    dialog.addEventListener('close',()=>{ if (!dialog.open) dismiss(); });
    sheet.addEventListener('close',()=>{ if (!sheet.open) dismiss(); });
    for (const event of ['sohub-contact','sohub-ended','sohub-suspending'])
        document.addEventListener(event,dismiss);
    window.addEventListener('pagehide',dismiss);
})();
