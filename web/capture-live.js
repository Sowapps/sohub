// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// The live viewer owns a single displayed URL and one cancellable read.
// Only the selected period survives a visit.
function liveTerminal({frame,eligible,dialog,status,viewport,img,zoom,tool,close,dismiss}) {
    const choices = [1,2,5,10,20,30,60];
    const key = 'sohub.terminal.period/'+(document.body.dataset.owner || scope);
    let period = 10;
    try {
        const saved = Number(localStorage.getItem(key));
        if (choices.includes(saved)) period = saved;
    } catch {}

    const play = tool('terminalPlayback','open',t.terminalResume);
    const glyph = play.querySelector('path');
    const triangle = glyph.getAttribute('d');
    const dial = document.createElementNS(glyph.namespaceURI,'svg');
    dial.setAttribute('viewBox','0 0 48 48');
    dial.setAttribute('aria-hidden','true');
    dial.innerHTML = '<circle cx="24" cy="24" r="22" pathLength="1"/>';
    play.append(dial);
    const interval = document.createElement('button');
    interval.type = 'button';
    interval.id = 'terminalInterval';
    interval.setAttribute('aria-haspopup','dialog');
    play.hidden = interval.hidden = true;
    close.before(play,interval);

    let current, job, timer, progress, source, received, started, minimum;
    const valid = () => current && current.chat===active && active.visit===current.visit &&
        active.authorized && active.point.id===current.contact && eligible(active.point) &&
        !blocked && dialog.open && !lateRead(current.epoch);
    function controls(playing) {
        const label = playing ? t.terminalPause : t.terminalResume;
        glyph.setAttribute('d',playing ? 'M8 5v14M16 5v14' : triangle);
        play.title = label;
        play.setAttribute('aria-label',label);
        interval.textContent = period+' s';
        interval.setAttribute('aria-label',t.terminalInterval+' · '+interval.textContent);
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
        source = received = null;
        img.removeAttribute('src');
        viewport.hidden = zoom.hidden = true;
    }
    function stop() {
        if (!current) return;
        current = null;
        halt();
        forget();
        play.hidden = interval.hidden = true;
        const menu = document.querySelector('#itemMenu[open]');
        if (menu?.dataset.picture==='terminal-period') menu.close();
    }
    const stamp = () => (received ? ' · '+received.toLocaleTimeString(document.documentElement.lang) : '');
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
        let limit = deadline(30);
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
                limit = deadline(seconds+30);
            };
            const blob = await frame(current.contact,{signal:read.signal,valid,pace,defer});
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
            viewport.hidden = zoom.hidden = false;
            received = new Date();
            job = null;
            schedule();
        } catch {
            if (job!==read) return;
            if (!valid()) return dismiss();
            halt();
            forget();
            status.textContent = t.terminalLiveFailed;
        } finally {
            if (pending) URL.revokeObjectURL(pending);
            clearTimeout(limit);
        }
    }
    function start(chat) {
        current = {chat,visit:chat.visit,contact:chat.point.id,epoch:startRead()};
        play.hidden = interval.hidden = false;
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
                if (timer!=null) schedule();
                else if (job) countdown();
            },
        })),t.terminalSlowHelp,'terminal-period');
    }
    touch.hold(play,'#terminalPlayback',choose);
    interval.addEventListener('click',choose);
    play.addEventListener('click',()=>{
        if (!valid()) return dismiss();
        if (!job && timer==null) return void next();
        halt();
        status.textContent = t.terminalPaused+stamp();
    });
    document.addEventListener('visibilitychange',()=>{ if (current && document.hidden) dismiss(); });
    window.addEventListener('offline',()=>{ if (current) dismiss(); });
    return {start,stop,open:()=>!!current};
}
