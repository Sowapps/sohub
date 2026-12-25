// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

(() => {
    const sheet = document.querySelector('#sessionDetails');
    if (!sheet) return;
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
    const zoom = element('button','terminalZoom',t.terminalZoom);
    const download = element('a','terminalSave',t.terminalDownload);
    download.download = 'terminal.png';
    const refresh = element('button','terminalRefresh',t.terminalRefresh);
    const close = element('button','terminalClose',t.close);
    actions.append(zoom,download,refresh,close);
    dialog.setAttribute('aria-labelledby',title.id);
    dialog.append(title,status,viewport,actions);
    document.body.append(dialog);

    let controller, url, until, timer, selected;
    function clear() {
        controller?.abort();
        controller = null;
        clearInterval(timer);
        img.removeAttribute('src');
        download.removeAttribute('href');
        if (url) URL.revokeObjectURL(url);
        url = null;
        viewport.hidden = zoom.hidden = download.hidden = true;
        zoom.setAttribute('aria-pressed','false');
        viewport.classList.remove('zoomed');
        refresh.disabled = false;
    }
    function dismiss() {
        selected = null;
        clear();
        dialog.close();
    }
    function remaining() {
        const seconds = Math.ceil((until-Date.now())/1000);
        if (seconds<=0) {
            clear();
            status.textContent = t.terminalExpired;
        } else if (url) {
            status.textContent = t.terminalTimeout+' '+Math.floor(seconds/60)+':'+String(seconds%60).padStart(2,'0');
        }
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
        until = Date.now()+300000;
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
                if (Date.now()>=until || blob.size>1048576) throw Error();
                img.src = url = URL.createObjectURL(blob);
                await img.decode();
                if (controller!==job) return;
                download.href = url;
                viewport.hidden = download.hidden = zoom.hidden = refresh.disabled = false;
                timer = setInterval(remaining,1000);
                remaining();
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
        title.textContent = t.terminalCapture+' · '+selected.point.name;
        dialog.showModal();
        void capture();
    });
    zoom.addEventListener('click',()=>zoom.setAttribute('aria-pressed',String(viewport.classList.toggle('zoomed'))));
    refresh.addEventListener('click',()=>capture());
    close.addEventListener('click',dismiss);
    dialog.addEventListener('close',()=>{ if (!dialog.open) dismiss(); });
    sheet.addEventListener('close',()=>{ if (!sheet.open) dismiss(); });
    document.addEventListener('visibilitychange',()=>{ if (url) remaining(); });
    for (const event of ['sohub-contact','sohub-ended','sohub-suspending'])
        document.addEventListener(event,dismiss);
    window.addEventListener('pagehide',dismiss);
})();
