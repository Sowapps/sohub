// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// Relative names are displayed verbatim. Never resolve them against the browser origin.
function sharedText(chat,item,link,name) {
    if (!item.id || chat.point.archived_at || !name.trim() || link.includes(':')
        || link.replace(/^\.\//,'').split('/').some(part=>!part || part.startsWith('.'))) return null;
    const button = element('button',name===link ? name : name+' · '+link,'sharedTextLink');
    button.type = 'button';
    button.setAttribute('aria-haspopup','dialog');
    button.onclick = async () => {
        if (blocked || active!==chat || !chat.authorized || chat.point.archived_at
            || document.hidden || !button.isConnected || !button.closest('#history')) return;
        const visit = chat.visit, contact = chat.point.id, message = item.id;
        const dialog = element('dialog','','sharedText');
        dialog.setAttribute('aria-label',link);
        const status = element('p',t.loading);
        status.setAttribute('role','status');
        const text = element('pre','');
        text.hidden = true;
        text.tabIndex = 0;
        const back = element('button',t.sharedTextBack,'sheetClose');
        back.type = 'button';
        back.onclick = ()=>dialog.close();
        touch.fillSheet(dialog,element('h2',link),status,text,back);
        document.body.append(dialog);
        const controller = new AbortController();
        const {signal} = controller;
        const current = ()=>!blocked && active===chat && chat.visit===visit && chat.point.id===contact
            && chat.authorized && !chat.point.archived_at && !document.hidden;
        const forget = ()=>{
            text.textContent = '';
            controller.abort();
            dialog.close();
        };
        for (const event of ['sohub-ended','sohub-navigating','sohub-suspending','visibilitychange']) {
            document.addEventListener(event,forget,{signal});
        }
        window.addEventListener('offline',forget,{signal});
        dialog.onclose = ()=>{
            const restore = !signal.aborted && current();
            controller.abort();
            dialog.replaceChildren();
            dialog.remove();
            if (restore) void revealMessage(chat,message);
        };
        dialog.showModal();
        try {
            if (!navigator.onLine) throw Error();
            const response = await fetch('/app/shared-text',{method:'POST',signal,cache:'no-store',redirect:'error',
                headers:{'X-SoHub-View':scope,'Content-Type':'application/json'},
                body:JSON.stringify({contact,message,link})});
            if (!response.ok) throw Error();
            const result = await response.json();
            if (typeof result.text!=='string' || result.text.length>65536) throw Error();
            if (!dialog.open || signal.aborted) return;
            if (!current()) return forget();
            status.textContent = t.sharedTextRead;
            text.textContent = result.text;
            text.hidden = false;
        } catch {
            if (dialog.open) status.textContent = t.sharedTextMissing;
        }
    };
    return button;
}
