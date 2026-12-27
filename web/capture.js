// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

(() => {
    const sheet = document.querySelector('#sessionDetails');
    if (!sheet) return;

    // Transport only. Saving a manual or automatic picture is a separate choice
    // made by the caller. A live frame never enters the picture store.
    async function frame(contact,{signal,valid,episode,pace,defer}) {
        const check = () => { if (signal.aborted || !valid()) throw Error(); };
        const wait = seconds => new Promise((resolve,reject) => {
            check();
            const stop = () => { clearTimeout(timer); reject(Error()); };
            const timer = setTimeout(()=>{
                signal.removeEventListener('abort',stop);
                resolve();
            },seconds*1000);
            signal.addEventListener('abort',stop,{once:true});
        });
        const load = async (id,method) => {
            const headers = {'X-SoHub-View':scope};
            if (method==='POST' && episode) headers['X-SoHub-Capture-Episode'] = episode;
            if (pace) headers['X-SoHub-Live'] = '1';
            const send = () => fetch('/app/terminal-image/'+id,{
                method,headers,signal,cache:'no-store',redirect:'error'
            });
            check();
            const response = await send();
            // Retry an explicit admission delay once. A live POST can wait
            // one budget window before receiving a ticket. Never extend a
            // ticket's deadline or retry an automatic episode.
            const pause = Number(response.headers.get('Retry-After'));
            const beforeTicket = method==='POST' && defer;
            if (episode || response.status!==429 || !Number.isInteger(pause)
                || pause<1 || pause>(beforeTicket ? 60 : 29)) return response;
            check();
            if (beforeTicket) defer(pause);
            pace?.(pause);
            await wait(pause);
            check();
            return send();
        };
        const request = await load(contact,'POST');
        if (request.status!==202) throw request;
        const delay = response => {
            const seconds = Number(response.headers.get('SoHub-Idle-Seconds'));
            return pace && Number.isInteger(seconds) && seconds>0 && seconds<=6 ? seconds : 1;
        };
        let seconds = delay(request);
        const {ticket} = await request.json();
        if (!/^[\da-f-]{36}$/i.test(ticket)) throw Error();
        while (true) {
            pace?.(seconds);
            await wait(seconds);
            const response = await load(ticket,'GET');
            seconds = delay(response);
            if (response.status===202) continue;
            if (response.status!==200 || response.headers.get('Content-Type')!=='image/png') throw response;
            const blob = await response.blob();
            check();
            if (blob.size>1048576) throw Error();
            pace?.(seconds);
            return blob;
        }
    }

    // A server-side episode survives reconnects. A stale local timer alone
    // can never request a picture, and competing tabs cannot claim it twice.
    const requested=new WeakMap();
    document.addEventListener('sohub-capture-hint',async ()=>{
        const chat=active, point=chat?.point, hint=point?.activity?.capture_hint;
        if (live.open() || !chat?.authorized || !hint || requested.get(chat)===hint || point.archived_at ||
            !point.capabilities?.includes('terminal.capture.v1') || !freshActivity(point) ||
            point.activity.state!=='unknown' || document.hidden || blocked || !navigator.onLine) return;
        const epoch=startRead(), visit=chat.visit;
        const valid=()=>active===chat && chat.visit===visit && !blocked && !document.hidden &&
            !lateRead(epoch) && chat.authorized && chat.point.id===point.id && !chat.point.archived_at;
        requested.set(chat,hint);
        const signal=AbortSignal.timeout(30000);
        try {
            const blob = await frame(point.id,{signal,valid,episode:hint});
            if (valid()) await pictures.add(chat,blob,true);
        } catch { /* No retry of an uncertain capture. Manual capture remains independent. */ }
    });
    const element = (tag,id,text='') => {
        const node = document.createElement(tag);
        node.id = id;
        node.textContent = text;
        if (tag==='button') node.type = 'button';
        return node;
    };
    const entry = (id,name,help,path) => {
        const button = element('button',id);
        button.className = 'terminalEntry';
        button.innerHTML = '<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">'
            +'<rect x="3" y="4" width="18" height="16" rx="2"/><path d="'+path+'"/></svg><span><strong></strong><small></small></span>';
        button.querySelector('strong').textContent = name;
        button.querySelector('small').textContent = help;
        button.hidden = true;
        $('#technical').before(button);
        return button;
    };
    const watch = entry('terminalLive',t.terminalLive,t.terminalLiveHelp,'M10 8l6 4-6 4z');
    const open = entry('terminalCapture',t.terminalCapture,t.terminalHelp,'m7 9 3 3-3 3M13 15h4');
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
    const eligible = point => point?.capabilities?.includes('terminal.capture.v1') && !point.archived_at;
    const live = liveTerminal({frame,eligible,dialog,status,viewport,img,zoom,tool,close,dismiss});

    let controller, shown, selected;
    // Closing the viewer loses nothing: the picture stays in the conversation until the person deletes it.
    function clear() {
        live.stop();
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
        if (shown!==item) return;
        const at = new Date(item.at);
        status.textContent = at.toLocaleString(document.documentElement.lang,{dateStyle:'short',timeStyle:'short'});
        viewport.hidden = download.hidden = zoom.hidden = erase.hidden = false;
    }
    async function capture(again = false) {
        clear();
        if (!selected || selected!==active || blocked || selected.point.archived_at) return dismiss();
        const job = controller = new AbortController();
        const limit = setTimeout(()=>job.abort(),30000);
        const chat = selected;
        const valid = () => controller===job && !blocked && chat===active && !chat.point.archived_at && dialog.open;
        refresh.disabled = true;
        status.textContent = t.terminalWaiting;
        try {
            const blob = await frame(chat.point.id,{signal:job.signal,valid});
            if (!valid()) return;
            const kept = await pictures.add(chat,blob);
            if (!valid()) return;
            // Without room to keep it, the picture still shows, and says so.
            await display(kept || {id:crypto.randomUUID(),at:Date.now(),blob,loose:true});
            erase.hidden = !kept;
            refresh.disabled = false;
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
        open.hidden = watch.hidden = !eligible(chat?.point);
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
            if (sheet.open) open.hidden = watch.hidden = !eligible(current);
        } catch { /* The server rechecks the grant on every image operation. */ }
    });
    watch.addEventListener('click',()=>{
        if (blocked || !active?.authorized || !eligible(active.point) || dialog.open || !sheet.open) return;
        clear();
        title.textContent = active.point.name;
        refresh.hidden = true;
        dialog.showModal();
        live.start(active);
    });
    open.addEventListener('click',()=>{
        if (blocked || !active || dialog.open) return;
        selected = active;
        title.textContent = t.computerScreen;
        refresh.hidden = false;
        dialog.showModal();
        void capture();
    });
    zoom.addEventListener('click',()=>zoom.setAttribute('aria-pressed',String(viewport.classList.toggle('zoomed'))));
    refresh.addEventListener('click',()=>{ if (selected) void capture(); });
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
