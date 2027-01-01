// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// Pictures of the computer screen kept in their conversation, on this device only, until the person deletes them.
// Only an authorized request from this exact session can return a saved screen through a transient ticket.
const pictures = (() => {
    const owner = document.body.dataset.owner || '';
    let db, list = [], ready;
    const urls = new Map();
    const store = (mode, action) => new Promise((resolve, reject) => {
        const tx = db.transaction('pictures',mode), result = action(tx.objectStore('pictures'));
        tx.oncomplete = () => resolve(result?.result);
        tx.onabort = tx.onerror = () => reject(tx.error);
    });
    function open() {
        return ready ??= (async () => {
            if (!owner || !window.indexedDB) throw new Error('unavailable');
            db = await new Promise((resolve, reject) => {
                const request = indexedDB.open('sohub-pictures',1);
                request.onupgradeneeded = () => request.result.createObjectStore('pictures',{keyPath:'id'});
                request.onsuccess = () => resolve(request.result);
                request.onerror = () => reject(request.error);
            });
            db.onversionchange = () => db.close();
            const all = await store('readonly',items => items.getAll());
            const foreign = all.filter(item => item.owner !== owner || expired(item));
            if (foreign.length) await store('readwrite',items => { for (const item of foreign) items.delete(item.id); });
            list = all.filter(item => item.owner === owner && item.blob && !expired(item)).sort((a,b) => a.at-b.at);
        })().catch(error => { ready = null; throw error; });
    }
    const source = item => {
        if (!urls.has(item.id)) urls.set(item.id,URL.createObjectURL(item.blob));
        return urls.get(item.id);
    };

    const expired=item=>item.until && item.until<=Date.now();
    async function add(chat, blob, automatic=false, at=Date.now()) {
        const item = {id:crypto.randomUUID(),owner,contact:chat.point.id,at,blob};
        if (automatic) item.until=item.at+10*60*1000;
        try {
            await open();
            await store('readwrite',items => items.add(item));
            if (!automatic) void navigator.storage?.persist?.().catch(() => {});
        } catch { touch.say(t.pictureUnsaved); return null; }
        list.push(item);
        if (active === chat && !blocked) renderChat();
        return item;
    }
    async function remove(item, silent=false) {
        try { await store('readwrite',items => items.delete(item.id)); }
        catch { return touch.say(t.actionFailed); }
        list = list.filter(other => other !== item);
        const shown = document.querySelector('#picture-'+item.id);
        shown?.remove();
        if (urls.has(item.id)) URL.revokeObjectURL(urls.get(item.id));
        urls.delete(item.id);
        if (!silent) touch.say(t.pictureDeleted);
        else document.dispatchEvent(new CustomEvent('sohub-picture-expired',{detail:item.id}));
    }
    function purge() {
        for (const item of list.filter(expired)) void remove(item,true);
    }
    setInterval(purge,5000);
    document.addEventListener('visibilitychange',purge);
    window.addEventListener('pageshow',purge);
    const file = item => new File([item.blob],'ecran-'+new Date(item.at).toISOString().slice(0,16).replace(/[:T]/g,'-')+'.png',{type:'image/png'});
    document.addEventListener('sohub-picture-expired', event=>{
        const menu=document.querySelector('#itemMenu');
        if (menu?.dataset.picture===event.detail) {
            menu.close();
            menu.replaceChildren();
        }
    });
    function options(item) {
        if (expired(item)) return false;
        const image = file(item);
        return touch.menu(t.terminalCapture,[
            {icon:'save',label:t.saveImage,run:() => !expired(item) && attachments.save(image)},
            ...(navigator.canShare?.({files:[image]}) ? [{icon:'share',label:t.shareImage,run:() => !expired(item) && navigator.share({files:[image]}).catch(() => {})}] : []),
            {icon:'remove',danger:true,label:t.removeItem,run:() => remove(item)},
        ],'',item.id);
    }

    // A conversation keeps its pictures when its session is opened again: every earlier part of the thread counts.
    // Figures stand between messages. They never count as one of them.
    function place(chat, log) {
        for (const node of log.querySelectorAll(':scope > .screenShot')) node.remove();
        const parts = new Set([chat.point.id,...chat.history.map(item => item.earlier).filter(Boolean)]);
        const mine = list.filter(item => parts.has(item.contact) && !expired(item));
        if (!mine.length) return;
        const rows = [...log.querySelectorAll(':scope > article')];
        const times = chat.history.map(item => Date.parse(item.placedAt || item.acceptedAt) || 0);
        for (const item of mine) {
            // Older than the first message read so far: it comes with the earlier messages.
            if (chat.cursor && times.length && item.at < times[0]) continue;
            const figure = document.createElement('figure');
            figure.className = 'screenShot';
            figure.id = 'picture-'+item.id;
            figure.item = item;
            const view = document.createElement('button');
            view.type = 'button';
            view.setAttribute('aria-label',t.terminalCapture+' · '+t.terminalZoom);
            const image = new Image();
            image.alt = t.terminalCapture;
            image.src = source(item);
            view.append(image);
            view.addEventListener('click',() => document.dispatchEvent(new CustomEvent('sohub-picture',{detail:item})));
            const line = document.createElement('figcaption'), at = new Date(item.at), stamp = document.createElement('time');
            const today = at.toDateString() === new Date().toDateString();
            stamp.dateTime = at.toISOString();
            stamp.textContent = at.toLocaleString(document.documentElement.lang,{hour:'2-digit',minute:'2-digit',...(today ? {} : {day:'2-digit',month:'2-digit'})});
            if (item.until) {
                const expiry=new Date(item.until);
                stamp.dateTime=expiry.toISOString();
                stamp.textContent=expiry.toLocaleTimeString(document.documentElement.lang,{hour:'2-digit',minute:'2-digit'});
                line.append(t.autoPicture+' ',stamp);
            } else line.append(t.computerScreen+' · ',stamp);
            const more = document.createElement('button');
            more.type = 'button';
            more.className = 'bubbleOptions';
            more.textContent = '⋯';
            more.setAttribute('aria-label',t.messageOptions);
            more.addEventListener('click',() => options(item));
            figure.append(view,line,more);
            const next = times.findIndex(time => time > item.at);
            if (next >= 0 && rows[next]) rows[next].before(figure);
            else (rows.at(times.length-1) || log.lastElementChild)?.after(figure);
        }
    }
    void open().then(() => { if (active && !blocked && list.length) renderChat(); }).catch(() => {});
    document.addEventListener('DOMContentLoaded',() => {
        const log = document.querySelector('#history');
        if (log) touch.hold(log,'.screenShot',node => options(node.item));
    });
    // The local album is independent of the loaded message page. Never
    // infer a grant to an older segment from an empty media result.
    async function album(chat, earlier) {
        await open().catch(()=>{});
        if (blocked || active !== chat || !chat.authorized) return [];
        const contacts = new Set([chat.point.id]);
        if (earlier) for (const row of chat.history) if (row.earlier) contacts.add(row.earlier);
        return list.filter(item=>contacts.has(item.contact) && !expired(item)).reverse();
    }
    // Keep consent beside the local pictures. Re-read for every request, including changes in another tab.
    const suspended=new Set();
    async function access(contact, enabled) {
        const key='sohub:screen-stop:'+owner+':'+contact;
        if (enabled===false) {
            suspended.add(contact);
            try { localStorage.setItem(key,'1'); } catch { /* IndexedDB is authoritative when available. */ }
        }
        const paused=()=>{
            if (suspended.has(contact)) return true;
            try { return localStorage.getItem(key)==='1'; } catch { return false; }
        };
        if (enabled===undefined && paused()) return false;
        await open();
        const id='access:'+contact;
        if (typeof enabled==='boolean') {
            await store('readwrite',items=>items.put({id,owner,contact,enabled}));
            suspended.delete(contact);
            try { localStorage.removeItem(key); } catch { /* A retained stop can only deny access. */ }
        }
        const grant=await store('readonly',items=>items.get(id));
        return !paused() && (!grant || (grant.owner===owner && grant.enabled===true));
    }
    async function requested(contact, image) {
        if (!await access(contact)) return null;
        const rows=await store('readonly',items=>image ? items.get(image) : items.getAll());
        const allowed=row=>row?.owner===owner && row.contact===contact && row.blob?.type==='image/png' && !expired(row);
        if (!await access(contact)) return null;
        if (image) return allowed(rows) ? rows.blob : null;
        return {items:rows.filter(allowed).sort((a,b)=>b.at-a.at).slice(0,50).map(({id,at})=>({id,at}))};
    }
    return {expired,add,remove,place,source,file,album,access,requested};
})();
