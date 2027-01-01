// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// The live viewer owns a single displayed URL and one cancellable read.
// Only the selected period survives a visit.
function liveTerminal({frame,eligible,dialog,status,interval,viewport,img,zoom,tool,actions,help,dismiss}) {
    const choices = [1,2,5,10,20,30,60];
    const key = 'sohub.terminal.period/'+(document.body.dataset.owner || scope);
    let period = 10;
    try {
        const saved = Number(localStorage.getItem(key));
        if (choices.includes(saved)) period = saved;
    } catch {}

    const play = tool('terminalPlayback','open',t.terminalResume);
    const glyph = play.querySelector('path');
    const pause = touch.path('pause');
    const triangle = glyph.getAttribute('d');
    const dial = document.createElementNS(glyph.namespaceURI,'svg');
    dial.setAttribute('viewBox','0 0 48 48');
    dial.setAttribute('aria-hidden','true');
    dial.innerHTML = '<circle cx="24" cy="24" r="22" pathLength="1"/>';
    play.append(dial);
    play.setAttribute('aria-describedby',interval.id+' '+help.id);
    play.hidden = interval.hidden = help.hidden = true;
    actions.append(play);
    const keep = document.createElement('button'), download = document.createElement('button');
    keep.id = 'terminalKeepFrame';
    download.id = 'terminalDownloadFrame';
    keep.textContent = t.saveImage;
    download.textContent = t.terminalDownload;
    for (const button of [keep,download]) {
        button.type = 'button';
        button.hidden = true;
        button.setAttribute('aria-describedby',help.id);
        actions.append(button);
    }

    let current, job, timer, progress, source, picture, started, minimum;
    let failures = 0;
    const retrySeconds = [2,5,15,60];
    const valid = () => current && current.chat===active && active.visit===current.visit &&
        active.authorized && !active.participantHidden && active.point.id===current.contact && eligible(active.point) &&
        !blocked && dialog.open && !lateRead(current.epoch);
    let paused = false;
    function pausedActions() {
        const available = paused && picture && valid();
        keep.hidden = download.hidden = !available;
        keep.disabled = !!picture?.saving || !!picture?.saved;
        help.textContent = available ? t.terminalPausedHelp : t.terminalHelp;
    }
    function controls(playing) {
        if (playing) paused = false;
        pausedActions();
        const label = playing ? t.terminalPause : t.terminalResume;
        glyph.setAttribute('d',playing ? pause : triangle);
        play.title = label;
        play.setAttribute('aria-label',label);
        interval.textContent = ' · '+period+' s';
    }
    function halt() {
        clearTimeout(timer);
        progress?.cancel();
        job?.abort();
        timer = job = null;
        controls(false);
    }
    function forget() {
        if (source) URL.revokeObjectURL(source);
        source = picture = null;
        paused = false;
        pausedActions();
        img.removeAttribute('src');
        viewport.hidden = true;
        const menu = document.querySelector('#itemMenu[open]');
        if (menu?.dataset.picture==='terminal-picture') menu.close();
    }
    function stop() {
        if (!current) return;
        current = null;
        halt();
        forget();
        play.hidden = interval.hidden = help.hidden = true;
        zoom.removeAttribute('aria-describedby');
        zoom.removeAttribute('aria-keyshortcuts');
        const menu = document.querySelector('#itemMenu[open]');
        if (menu?.dataset.picture==='terminal-period') menu.close();
    }
    const stamp = () => (picture ? ' · '+picture.at.toLocaleTimeString(document.documentElement.lang) : '');
    function countdown() {
        progress?.cancel();
        const duration = Math.max(minimum,period)*1000;
        const elapsed = performance.now()-started;
        if (elapsed<duration && !matchMedia('(prefers-reduced-motion: reduce)').matches) {
            progress = dial.firstElementChild.animate({strokeDashoffset:[1,0]},duration);
            progress.currentTime = elapsed;
        }
        return Math.max(0,duration-elapsed);
    }
    function schedule() {
        clearTimeout(timer);
        // The interval is measured from the preceding start. A slow host
        // skips refreshes. There is no queue to catch up on.
        status.textContent = (minimum>period ? t.terminalSlower : t.terminalLive)+stamp();
        timer = setTimeout(next,countdown());
    }
    async function next() {
        if (!valid()) return dismiss();
        timer = null;
        started = performance.now();
        minimum = 1;
        const read = job = new AbortController();
        const deadline = seconds => setTimeout(()=>read.abort(),seconds*1000);
        let limit = deadline(27);
        controls(true);
        countdown();
        status.textContent = source ? t.terminalLive+stamp() : t.terminalWaiting;
        let pending;
        try {
            const pace = seconds => {
                if (job!==read || seconds<=minimum) return;
                minimum = seconds;
                countdown();
                if (minimum>period) status.textContent = t.terminalSlower+stamp();
            };
            const defer = seconds => {
                clearTimeout(limit);
                limit = deadline(seconds+27);
            };
            const blob = await frame(current.contact,{signal:read.signal,valid,pace,defer,period});
            if (job!==read) return;
            // Decode off-screen so zoom and the scroll position survive the exchange.
            const preload = new Image();
            pending = preload.src = URL.createObjectURL(blob);
            await preload.decode();
            if (job!==read) return;
            if (!valid() || read.signal.aborted) throw Error();
            const previous = source;
            img.src = source = pending;
            pending = null;
            if (previous) URL.revokeObjectURL(previous);
            viewport.hidden = false;
            picture = {blob,at:new Date()};
            if (failures) touch.say(t.terminalRestored);
            failures = 0;
            job = null;
            schedule();
        } catch (error) {
            if (job!==read) return;
            if (!valid()) return dismiss();
            const temporary = read.signal.aborted || error instanceof TypeError || error.status >= 500;
            halt();
            // A transient failure must not discard a selected frame mid-menu.
            // An access refusal still invalidates both image and menu immediately.
            if (!document.querySelector('#itemMenu[open][data-picture="terminal-picture"]')
                || !temporary) forget();
            if (!temporary && !error.expiredTicket) {
                status.textContent = t.terminalLiveFailed;
                return;
            }
            const delay = retrySeconds[Math.min(failures++,retrySeconds.length-1)];
            status.textContent = t.terminalRetry.replace('{seconds}',String(delay));
            controls(true);
            timer = setTimeout(next,delay*1000);
        } finally {
            if (pending) URL.revokeObjectURL(pending);
            clearTimeout(limit);
        }
    }
    function start(chat) {
        if (!eligible(chat.point)) return dismiss();
        failures = 0;
        current = {chat,visit:chat.visit,contact:chat.point.id,epoch:startRead()};
        play.hidden = interval.hidden = help.hidden = false;
        zoom.setAttribute('aria-describedby',help.id);
        zoom.setAttribute('aria-keyshortcuts','Shift+F10');
        void next();
    }
    function choose() {
        if (!valid()) return false;
        return touch.menu(t.terminalInterval,choices.map(seconds=>({
            icon:'again',label:seconds+' s'+(seconds===period ? ' ✓' : ''),
            run() {
                if (!valid()) return;
                period = seconds;
                try { localStorage.setItem(key,String(period)); } catch {}
                controls(!!job || timer!=null);
                if (timer!=null && !failures) schedule();
                else if (job) countdown();
            },
        })),t.terminalSlowHelp,'terminal-period');
    }
    // Both the menu and the paused controls use the exact frame selected.
    // Never ask the host for another frame to service either action.
    async function saveFrame(session,selected) {
        if (session!==current || !valid() || !selected || selected.saving || selected.saved) return;
        selected.saving = true;
        pausedActions();
        try {
            selected.saved = !!await pictures.add(session.chat,selected.blob,false,selected.at.getTime());
            if (selected.saved && session===current && valid()) touch.say(t.terminalKept);
        } finally {
            selected.saving = false;
            if (session===current) pausedActions();
        }
    }
    keep.onclick = () => {
        if (!valid()) return dismiss();
        if (paused) void saveFrame(current,picture);
    };
    download.onclick = () => {
        if (!valid()) return dismiss();
        if (paused && picture) attachments.save(pictures.file(picture));
    };
    function snapshot() {
        if (!valid() || !picture) return false;
        // Keep the frame the person touched, even if a refresh finishes
        // while the menu is open. Dismissing the menu releases it.
        const session = current, selected = picture;
        const available = () => current===session && valid();
        let used = false;
        touch.menu(t.computerScreen,[
            {icon:'copy',label:t.terminalKeep,async run() {
                if (used || !available()) return;
                used = true;
                await saveFrame(session,selected);
            }},
            {icon:'save',label:t.terminalDownload,run() {
                if (used || !available()) return;
                used = true;
                attachments.save(pictures.file(selected));
            }},
        ],'','terminal-picture');
        const menu = document.querySelector('#itemMenu');
        // A previous close event can arrive after this shared menu reopens.
        // Release callbacks only once the current menu really has closed.
        function release() {
            if (menu.open && menu.dataset.picture==='terminal-picture') return;
            menu.removeEventListener('close',release);
            if (menu.dataset.picture==='terminal-picture') menu.replaceChildren();
        }
        menu.addEventListener('close',release);
        return true;
    }
    play.setAttribute('aria-keyshortcuts','Shift+F10');
    for (const [node,open] of [[play,choose],[zoom,snapshot]]) {
        touch.hold(node,'#'+node.id,open);
        node.addEventListener('keydown',event=>{
            if (event.key!=='ContextMenu' && !(event.key==='F10' && event.shiftKey)) return;
            if (open()) event.preventDefault();
        });
    }
    play.addEventListener('click',()=>{
        if (!valid()) return dismiss();
        if (!job && timer==null) return void next();
        paused = true;
        halt();
        status.textContent = t.terminalPaused+stamp();
    });
    document.addEventListener('visibilitychange',()=>{ if (current && document.hidden) dismiss(); });
    window.addEventListener('offline',()=>{ if (current) dismiss(); });
    return {start,stop,open:()=>!!current};
}
