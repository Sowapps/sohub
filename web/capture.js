// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

(() => {
    const sheet = document.querySelector('#sessionDetails');
    if (!sheet) return;

    // Transport only. Saving a manual or automatic picture is a separate choice
    // made by the caller. A live frame never enters the picture store.
    async function frame(contact,{signal,valid,episode,pace,defer,period}) {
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
            if (pace && method==='POST') headers['X-SoHub-Capture-Period'] = String(period);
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
            // A ticket can expire, be consumed in a second window or lose
            // access. Discard its frame. Only a fresh POST can admit a viewer.
            if (pace && response.status===404) throw {expiredTicket:true};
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
        const valid=()=>!live.open() && active===chat && chat.visit===visit && !blocked && !document.hidden &&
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
    const open = element('button','terminalCapture');
    open.className = 'terminalEntry';
    const screen = touch.icon('terminal');
    for (const [key,value] of Object.entries({width:18,height:18,fill:'none',stroke:'currentColor','stroke-width':2})) {
        screen.setAttribute(key,value);
    }
    open.append(screen,document.createTextNode(t.terminalShort));
    open.setAttribute('aria-description',t.terminalLiveHelp);
    open.hidden = true;
    $('#terminalCancel').before(open);
    const dialog = element('dialog','terminalViewer');
    const title = element('h2','terminalTitle');
    const status = element('span','terminalStatus');
    status.setAttribute('role','status');
    const interval = element('span','terminalPeriod');
    const heading = element('div','terminalHeading');
    heading.append(title,status,interval);
    const viewport = element('div','terminalViewport');
    const img = element('img','terminalImage');
    img.alt = t.terminalCapture;
    img.draggable = false;
    const zoom = element('button','terminalZoom');
    zoom.setAttribute('aria-label',t.terminalZoom);
    zoom.append(img);
    viewport.append(zoom);
    const actions = element('div','terminalActions');
    const help = element('p','terminalHelp',t.terminalHelp);
    const tool = (id,icon,label) => {
        const node = element('button',id);
        node.className = 'iconButton';
        node.title = label;
        node.setAttribute('aria-label',label);
        node.append(touch.icon(icon));
        return node;
    };
    const download = tool('terminalSave','save',t.saveImage);
    const erase = tool('terminalDelete','remove',t.removeItem);
    const close = tool('terminalClose','dismiss',t.close);
    actions.append(download,erase);
    dialog.setAttribute('aria-labelledby',title.id);
    dialog.append(close,heading,viewport,actions,help);
    document.body.append(dialog);
    const eligible = point => point?.capabilities?.includes('terminal.capture.v1') && !point.archived_at;
    const live = liveTerminal({frame,eligible,dialog,status,interval,viewport,img,zoom,tool,actions,help,dismiss});

    let shown;
    function clear() {
        live.stop();
        shown = null;
        img.removeAttribute('src');
        viewport.hidden = download.hidden = erase.hidden = true;
        zoom.setAttribute('aria-pressed','false');
        viewport.classList.remove('zoomed');
    }
    function dismiss() {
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
        viewport.hidden = download.hidden = erase.hidden = false;
    }
    $('#details').addEventListener('click',() => {
        open.hidden = !eligible(active?.point);
        if (active && !blocked) void refreshCapabilities(active);
    });
    function showLive() {
        if (blocked || !active?.authorized || !eligible(active.point) || dialog.open) return;
        clear();
        title.textContent = active.point.name;
        dialog.showModal();
        live.start(active);
    }
    open.addEventListener('click',()=>{ if (sheet.open) showLive(); });
    document.addEventListener('sohub-permission-terminal',event=>{
        const panel=$('#threadDrawer');
        if (event.detail!==active || !panel?.open || panel.querySelector('.drawerPermission')?.hidden!==false) return;
        showLive();
        if (dialog.open) {
            panel.addEventListener('close',dismiss,{once:true});
            dialog.addEventListener('close',()=>panel.removeEventListener('close',dismiss),{once:true});
        }
    });
    zoom.addEventListener('click',()=>{
        const enlarged = viewport.classList.toggle('zoomed');
        zoom.setAttribute('aria-pressed',String(enlarged));
        // Anchor only on entry. A live frame can arrive while reading older lines.
        if (enlarged) viewport.scrollTo(0,viewport.scrollHeight);
    });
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
        dialog.showModal();
        void display(event.detail).catch(()=>{ if (shown===event.detail) status.textContent = t.imageUnavailable; });
    });
    close.addEventListener('click',dismiss);
    document.addEventListener('sohub-picture-expired',event=>{ if (shown?.id===event.detail) dismiss(); });
    dialog.addEventListener('close',()=>{ if (!dialog.open) dismiss(); });
    sheet.addEventListener('close',()=>{ if (!sheet.open) dismiss(); });
    for (const event of ['sohub-contact','sohub-ended','sohub-suspending'])
        document.addEventListener(event,dismiss);
    window.addEventListener('pagehide',dismiss);
})();
