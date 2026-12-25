// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// Speak instead of typing. The sound goes to the local service of this installation, comes back as text in the editor,
// and is forgotten. Nothing is sent to the conversation: the person reads, corrects and sends.
(() => {
    const button = document.querySelector('#dictate'), field = document.querySelector('#draft');
    if (!button || !field || !navigator.mediaDevices?.getUserMedia || !window.AudioWorkletNode) return;
    const RATE = 16000, PART = 45*RATE, LONGEST = 58*RATE;
    let session = null, known = 0;

    // The service can be absent. The button only shows when it answers.
    async function look() {
        if (blocked || document.hidden || !active || !navigator.onLine || Date.now()-known < 60000) return;
        known = Date.now();
        const answer = await fetch('/app/dictation',{headers:{'X-SoHub-View':scope},cache:'no-store',redirect:'error',signal:AbortSignal.timeout(5000)}).catch(() => null);
        if (answer && !session) button.hidden = answer.status !== 204;
    }
    function draw() {
        const state = !session ? 'idle' : session.stopped ? 'writing' : 'listening';
        button.dataset.state = state;
        button.setAttribute('aria-pressed',String(state === 'listening'));
        const label = {idle:t.dictate, listening:t.dictateStop, writing:t.dictateWriting}[state];
        button.title = label;
        button.setAttribute('aria-label',label);
        button.disabled = state === 'writing';
    }
    function pcm(chunks, length) {
        const out = new Int16Array(length);
        let at = 0;
        for (const chunk of chunks) for (const value of chunk) out[at++] = Math.max(-1,Math.min(1,value))*32767;
        return out;
    }
    // Long speech leaves in parts, cut in the quietest instant so that no word is split.
    function cut(all) {
        const step = RATE/10;
        let best = all.length, least = Infinity;
        for (let at = Math.floor(all.length*.7); at+step <= all.length; at += step) {
            let sum = 0;
            for (let i = at; i < at+step; i++) sum += all[i]*all[i];
            if (sum < least) { least = sum; best = at+step/2; }
        }
        return best;
    }
    function insert(chat, text) {
        if (!text) return;
        const start = active === chat ? field.selectionStart : chat.text.length, end = active === chat ? field.selectionEnd : start;
        const before = chat.text.slice(0,start), after = chat.text.slice(end);
        const words = (before && !/\s$/.test(before) ? ' ' : '')+text+(after && !/^\s/.test(after) ? ' ' : '');
        chat.text = before+words+after;
        recovery.draft(chat);
        if (active !== chat) return;
        field.value = chat.text;
        field.setSelectionRange(start+words.length,start+words.length);
        field.dispatchEvent(new Event('input',{bubbles:true}));
    }
    async function write(sound) {
        for (let pause = 800, tries = 0;; pause *= 2, tries++) {
            const answer = await fetch('/app/dictation',{method:'POST',headers:{'X-SoHub-View':scope,'Content-Type':'audio/l16'},body:sound,
                cache:'no-store',redirect:'error',signal:AbortSignal.timeout(40000)}).catch(() => null);
            if (answer?.ok) return (await answer.json()).text;
            if (tries >= 4 || (answer && answer.status < 500 && answer.status !== 429)) throw new Error('unavailable');
            await new Promise(resolve => setTimeout(resolve,pause));
        }
    }
    // Parts are written in their order, even when one takes longer.
    function hand(job, all) {
        const part = job;
        part.work = part.work.then(async () => insert(part.chat,await write(all))).catch(() => { part.lost = true; });
    }
    async function start() {
        const chat = active;
        if (session || blocked || !chat || !canWrite(chat.point)) return;
        const job = session = {chat, chunks:[], length:0, stopped:false, work:Promise.resolve(), lost:false};
        draw();
        try {
            job.stream = await navigator.mediaDevices.getUserMedia({audio:{channelCount:1,echoCancellation:true,noiseSuppression:true,autoGainControl:true}});
            if (session !== job || job.stopped) return finish(job);
            job.context = new AudioContext({sampleRate:RATE});
            await job.context.audioWorklet.addModule('/app/recorder.js');
            const source = job.context.createMediaStreamSource(job.stream), node = new AudioWorkletNode(job.context,'sohub-recorder');
            node.port.onmessage = ({data}) => {
                if (job.stopped) return;
                job.chunks.push(data);
                job.length += data.length;
                let peak = 0;
                for (const value of data) peak = Math.max(peak,Math.abs(value));
                button.style.setProperty('--level',Math.min(1,peak*3).toFixed(2));
                if (job.length < PART) return;
                const all = pcm(job.chunks,job.length), place = Math.min(cut(all),LONGEST);
                hand(job,all.slice(0,place));
                const rest = Float32Array.from(all.subarray(place),value => value/32767);
                job.chunks = [rest];
                job.length = rest.length;
            };
            source.connect(node);
            // The browser only runs what leads to an output. This one stays silent.
            const mute = job.context.createGain();
            mute.gain.value = 0;
            node.connect(mute).connect(job.context.destination);
            await job.context.resume();
            navigator.vibrate?.(12);
        } catch (error) {
            job.stopped = true;
            touch.say(error?.name === 'NotAllowedError' ? t.dictateDenied : t.dictateFailed);
            finish(job);
        }
    }
    async function finish(job) {
        job.stopped = true;
        for (const track of job.stream?.getTracks() || []) track.stop();
        void job.context?.close().catch(() => {});
        draw();
        if (job.length > RATE/4) hand(job,pcm(job.chunks,job.length));
        job.chunks = [];
        await job.work;
        if (job.lost) touch.say(t.dictateFailed);
        if (session === job) session = null;
        button.style.removeProperty('--level');
        draw();
    }
    button.addEventListener('click',() => { if (session) { if (!session.stopped) void finish(session); } else void start(); });
    // Leaving the page or the conversation ends the recording and keeps what was said.
    const leave = () => { if (session && !session.stopped) void finish(session); };
    document.addEventListener('visibilitychange',() => { if (document.hidden) leave(); else void look(); });
    document.addEventListener('sohub-contact',() => { if (session && session.chat !== active) leave(); known = 0; void look(); });
    document.addEventListener('sohub-ended',() => { if (session) { session.stopped = true; for (const track of session.stream?.getTracks() || []) track.stop(); } });
    draw();
    void look();
})();
