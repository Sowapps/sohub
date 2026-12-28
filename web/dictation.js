// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// Keep the full recording for segmentation, live edits and retries. Only
// the recognizer's input can skip long stretches of digital silence at
// the edges. Interior pauses and a margin around every utterance remain.
function dictationAudio(sound, rate) {
    const pad = Math.round(.35 * rate);
    let start = 0, end = sound.length;
    // Both recognizers use a whole-clip RMS floor near 49 in PCM16.
    // Stop at even one sample above 8. Quiet speech must not be gated.
    while (start < end && Math.abs(sound[start]) <= 8) start++;
    if (start === end) return sound.subarray(0,0);
    while (Math.abs(sound[end-1]) <= 8) end--;
    return sound.subarray(Math.max(0,start-pad),Math.min(sound.length,end+pad));
}

// Speak instead of typing. The sound goes to the local service of this installation, comes back as text in the editor,
// and is forgotten. Nothing is sent to the conversation: the person reads, corrects and sends.
(() => {
    const button = document.querySelector('#dictate'), field = document.querySelector('#draft');
    if (!button || !field || !navigator.mediaDevices?.getUserMedia || !window.AudioWorkletNode) return;
    const RATE = 16000, PART = 45*RATE, LIVE_PART = 15*RATE, LONGEST = 58*RATE;
    let session = null, known = 0, live = false;
    // Keep a single focusable control. Its name says what a tap does. The meter and seconds are visual only.
    const details = document.createElement('span'), elapsed = document.createElement('span');
    const meter = document.createElement('span'), finishing = document.createElement('span');
    details.className = 'voiceDetails';
    details.setAttribute('aria-hidden','true');
    meter.className = 'voiceLevel';
    for (let i = 0; i < 6; i++) meter.append(document.createElement('i'));
    finishing.textContent = t.dictateFinishing;
    details.append(elapsed,meter,finishing);
    button.append(details);

    // The service can be absent. The button only shows when it answers.
    async function look() {
        if (blocked || document.hidden || !active || !navigator.onLine || Date.now()-known < 60000) return;
        known = Date.now();
        const answer = await fetch('/app/dictation',{headers:{'X-SoHub-View':scope},cache:'no-store',redirect:'error',signal:AbortSignal.timeout(5000)}).catch(() => null);
        if (!answer || session) return;
        button.hidden = answer.status !== 204 && !phone.chosen();
        live = answer.headers.get('X-SoHub-Live') === '1';
    }
    function draw() {
        // Red only once the microphone really hears. Words said before would be lost.
        const state = !session ? 'idle' : session.stopped || session.ending ? 'writing' : session.heard ? 'listening' : 'opening';
        button.dataset.state = state;
        if (state === 'listening') elapsed.textContent = '0:00';
        button.setAttribute('aria-pressed',String(['opening','listening'].includes(state)));
        const label = {idle:t.dictate, opening:t.dictateStop, listening:t.dictateStop, writing:t.dictateWriting}[state];
        button.title = label;
        button.setAttribute('aria-label',label);
        button.disabled = state === 'writing';
        if (active && !blocked) controls();
    }
    // Audio arrives once, but live previews can read the same samples many times.
    // Keep PCM16 blocks so those reads need only a contiguous copy.
    function pcm(chunks, length) {
        if (chunks.length === 1) return chunks[0];
        const out = new Int16Array(length);
        let at = 0;
        for (const chunk of chunks) { out.set(chunk,at); at += chunk.length; }
        return out;
    }
    // Quick to rise, slow to fall. Count samples across recognition segments, excluding permission and processing time.
    function follow(job) {
        let level = 0, seconds = 0;
        const step = () => {
            if (session !== job || job.stopped || job.ending) return;
            const heard = Math.floor(job.samples / RATE);
            if (heard !== seconds) {
                seconds = heard;
                elapsed.textContent = Math.floor(seconds/60)+':'+String(seconds%60).padStart(2,'0');
            }
            level += ((job.level || 0)-level)*(job.level > level ? .35 : .1);
            button.style.setProperty('--level',level.toFixed(3));
            requestAnimationFrame(step);
        };
        step();
    }
    // Keep every sample already represented by the provisional text in this
    // passage. Cutting earlier could erase that text if the final pass fails.
    function cut(all, covered) {
        const step = RATE/10;
        let best = all.length, least = Infinity;
        for (let at = Math.max(covered,Math.floor(all.length*.7)); at+step <= all.length; at += step) {
            let sum = 0;
            for (let i = at; i < at+step; i++) sum += all[i]*all[i];
            if (sum < least) { least = sum; best = at+step/2; }
        }
        return best;
    }
    function split(job, all, place) {
        hand(job,all.subarray(0,place));
        keep(job,all.slice(place));
    }
    // What stays to be written.
    function keep(job, all) {
        job.chunks = [all];
        job.length = all.length;
        job.tried = job.covered = 0;
        job.preview = null;
        job.segment++;
    }
    // Prefer a clear pause. In continuous speech look for shorter breaths
    // before repeating an increasingly expensive preview of the same words.
    function settled(all, covered) {
        if (all.length < 6*RATE) return 0;
        const step = RATE/10, levels = [];
        for (let at = 0; at+step <= all.length; at += step) {
            let sum = 0;
            for (let i = at; i < at+step; i++) sum += all[i]*all[i];
            levels.push(Math.sqrt(sum/step));
        }
        const loud = [...levels].sort((a,b) => a-b)[Math.floor(levels.length*.9)];
        const first = Math.max(55,Math.ceil(covered/step)-1);
        for (const need of [5,2]) {
            for (let at = levels.length, quiet = 0; at-- > first;) {
                quiet = levels[at] < loud*.12 ? quiet+1 : 0;
                if (quiet === need) return (at+Math.floor(need/2))*step;
            }
        }
        return all.length >= LIVE_PART ? cut(all,covered) : 0;
    }
    // Words only enter an editor that the person sees and whose saved draft is back. Until then they wait here, so that
    // they never replace a draft. A session that opened again receives them in its new editor. A closed one gives them back
    // to be copied, all together.
    const words = [];
    const shown = chat => active === chat && !blocked && !document.querySelector('#conversation').hidden;
    const belongs = (job,chat) => job.chat === chat || job.chat === chat.previousDraft;
    function place() {
        const chat = active;
        if (!chat || !shown(chat) || (canWrite(chat.point) && recovery.pending(chat))) return;
        const waiting = words.filter(item => belongs(item.job,chat));
        if (!canWrite(chat.point)) {
            if ((session && belongs(session,chat)) || waiting.some(item => item.pending)) return;
            const all = waiting.map(item => item.text).filter(Boolean).join(' ');
            for (const item of waiting) words.splice(words.indexOf(item),1);
            if (all) touch.menu(t.dictate,[{icon:'copy',label:t.copyText,run:() => touch.copy(all)}],all);
            return;
        }
        for (const item of waiting) {
            if (item.pending) return;
            const {job,sound,covered,text} = item;
            if (!insert(job,chat,text,true)) {
                // Keep this slot while rewriting only what followed a manual
                // correction. Later passages and a send must still see it.
                job.tail = '';
                if (covered < sound.length) {
                    if (hand(job,sound.slice(covered),item)) return;
                    // A failed ending too short to retry still needs its mark.
                    if (item.lost) insert(job,chat,'[…]',true);
                }
                if (!job.stopped && covered > sound.length) keep(job,pcm(job.chunks,job.length).slice(covered-sound.length));
            }
            words.splice(words.indexOf(item),1);
        }
    }
    // Repeated phrases are common in long recordings. An earlier occurrence
    // cannot stand in for the provisional words after a manual correction.
    function provisional(job, value) {
        if (value === job.before+job.after) return -1;
        if (value.startsWith(job.tail,job.at)) return job.at;
        const suffix = job.tail+job.after;
        return value.endsWith(suffix) ? value.length-suffix.length : -1;
    }
    // While a person speaks, the last passage is provisional: `tail` is its exact text in the editor, replaced each time.
    // False when the person corrected these words meanwhile: their text wins and nothing is written.
    function insert(job, chat, text, last) {
        const value = field.value;
        let from = field.selectionStart, to = field.selectionEnd, follows = true;
        if (job.tail && job.where === chat) {
            const at = provisional(job,value);
            if (at < 0) return false;
            follows = from === to && from === at+job.tail.length;
            from = at;
            to = at+job.tail.length;
        } else if (job.where === chat && value.endsWith(job.after)) {
            // The next words follow the last ones, wherever the person is reading or correcting.
            const at = value.length-job.after.length;
            follows = from === to && from === at;
            from = to = at;
        }
        const before = value.slice(0,from), after = value.slice(to), caret = [field.selectionStart,field.selectionEnd];
        const added = text && (before && !/\s$/.test(before) ? ' ' : '')+text+(after && !/^\s/.test(after) ? ' ' : '');
        if (value !== before+added+after) {
            field.value = before+added+after;
            const shift = at => at <= from ? at : Math.max(from,at+added.length-(to-from));
            field.setSelectionRange(...(follows ? [from+added.length,from+added.length] : caret.map(shift)));
            if (follows) field.scrollTop = field.scrollHeight;
            field.dispatchEvent(new Event('input',{bubbles:true}));
        }
        job.where = chat;
        job.at = from;
        job.tail = last ? '' : added;
        job.before = before;
        job.after = after;
        return true;
    }
    // Once the person has corrected the provisional words, the sound that gave them is done. Only what follows is still written.
    function corrected(job, all) {
        if (!job.covered || !job.tail || !shown(job.where) || provisional(job,field.value) >= 0) return all;
        const rest = all.slice(job.covered);
        job.tail = '';
        job.covered = 0;
        return rest;
    }
    // A long recording or correction can queue another passage during a pending one.
    async function written(job) {
        for (let work; work !== job.work;) await (work = job.work);
    }
    // Only the samples sent to the decoder matter. Compare the entire
    // normalized passage, never a duration or a volume estimate alone.
    function matches(previous, sound) {
        if (previous?.length !== sound.length) return false;
        for (let i = 0; i < sound.length; i++) if (previous[i] !== sound[i]) return false;
        return true;
    }
    // One pass after the other: a slow service only makes the words come later.
    async function speak(job) {
        const wait = time => new Promise(resolve => setTimeout(resolve,time));
        while (session === job && !job.stopped) {
            await wait(250);
            await written(job);
            if (job.stopped || job.ending || job.length < .8*RATE || job.length-job.tried < .9*RATE) continue;
            const whole = pcm(job.chunks,job.length), all = corrected(job,whole);
            if (all !== whole) { keep(job,all); continue; }
            const place = settled(all,job.covered);
            if (place) { split(job,all,place); continue; }
            job.tried = job.length;
            // A stop or a hard cut can arrive before this request returns.
            // Queue final passages behind it and reuse an exact match.
            const segment = job.segment;
            const sound = dictationAudio(all,RATE);
            if (matches(job.preview,sound)) continue;
            job.preview = sound;
            job.work = ask(sound,job.cancel.signal).catch(() => null);
            const text = await job.work;
            if (text === null && job.preview === sound) job.preview = null;
            if (job.stopped) return;
            if (text && segment === job.segment && shown(job.chat) && canWrite(job.chat.point) && !recovery.pending(job.chat)
                && !words.some(item => belongs(item.job,job.chat))) {
                if (insert(job,job.chat,text,false)) job.covered = all.length;
            } else if (text === null) await wait(1500);
        }
    }
    // Only the recognizer's new output, never a draft. Leave paths, identifiers and addresses alone.
    function names(text) {
        const spellings = {sohub:'SoHub', sowapps:'Sowapps', codex:'Codex', claude:'Claude', omniscenda:'Omniscenda'};
        return text.replace(/(?<![\p{L}\p{M}\p{N}_@./-])(?:so[ -]?hub|sow[ -]?apps|codex|claude|omniscenda)(?![\p{L}\p{M}\p{N}_@/-]|\.[\p{L}\p{N}])/giu,
            name => spellings[name.toLowerCase().replace(/[ -]/g,'')]);
    }
    async function ask(sound,signal) {
        signal.throwIfAborted();
        if (!sound.length) return '';
        // The phone first when the person chose it. Otherwise, or if it does not answer, the installation.
        if (phone.chosen()) try { return names(await phone.write(sound,signal)); } catch {}
        signal.throwIfAborted();
        const answer = await fetch('/app/dictation',{method:'POST',headers:{'X-SoHub-View':scope,'Content-Type':'audio/l16'},body:sound,
            cache:'no-store',redirect:'error',signal:speechSignal(30000,signal)}).catch(() => null);
        if (answer?.ok) return names((await answer.json()).text);
        throw Object.assign(new Error('unavailable'),{again:!answer || answer.status >= 500 || answer.status === 429});
    }
    async function write(sound,signal) {
        const begun = performance.now();
        for (let pause = 800, tries = 0;; pause *= 2, tries++) {
            try { return await ask(sound,signal); } catch (error) {
                if (signal.aborted || tries >= 4 || performance.now()-begun > 45000 || !error.again) throw error;
            }
            await new Promise(resolve => setTimeout(resolve,pause));
        }
    }
    // Parts are written in their order, even when one takes longer.
    function hand(job, sound, repair = null) {
        const all = repair ? sound : corrected(job,sound);
        if (all.length <= RATE/4) return false;
        const covered = !repair && job.tail ? job.covered : 0;
        const input = dictationAudio(all,RATE);
        const same = !repair && all === sound && matches(job.preview,input);
        if (repair) repair.pending = true;
        else job.preview = null;
        job.work = job.work.then(async preview => {
            const {signal} = job.cancel;
            if (signal.aborted) return;
            let text = '', failed = false;
            try { text = same && preview != null ? preview : await write(input,signal); } catch { failed = true; }
            if (signal.aborted) return;
            if (!text && covered && covered <= all.length) text = job.tail.trim();
            else if (failed) text = '';
            // What could not be written leaves a visible mark in its place.
            const lost = failed && (!text || dictationAudio(all.subarray(covered),RATE).length > 0);
            if (lost) {
                job.lost = true;
                text = (text+' […]').trim();
            }
            if (repair) {
                if (text) Object.assign(repair,{text,sound:all,covered:0,pending:false});
                else words.splice(words.indexOf(repair),1);
            } else if (text || covered) words.push({job,text,sound:all,covered,lost});
            place();
        });
        return true;
    }
    // The editor opens wide so that the words can be read, without the keyboard. A touch in the text brings it.
    function room() {
        if (document.activeElement === field) return;
        field.inputMode = 'none';
        field.focus({preventScroll:true});
    }
    for (const name of ['pointerdown','blur']) field.addEventListener(name,() => { field.inputMode = ''; });
    async function start() {
        const chat = active;
        if (session || blocked || !chat || !canWrite(chat.point) || recovery.pending(chat)) return;
        const job = session = {chat, cancel:new AbortController(), chunks:[], length:0, samples:0, stopped:false, work:Promise.resolve(), lost:false,
            segment:0, tried:0, covered:0, tail:'', after:'', at:0};
        room();
        draw();
        try {
            job.stream = await navigator.mediaDevices.getUserMedia({audio:{channelCount:1,echoCancellation:false,noiseSuppression:false,autoGainControl:true}});
            if (session !== job || job.stopped) {
                for (const track of job.stream.getTracks()) track.stop();
                return;
            }
            for (const track of job.stream.getTracks()) track.addEventListener('ended',() => {
                if (session === job && !job.stopped) void finish(job);
            },{once:true});
            job.context = new AudioContext({sampleRate:RATE});
            await job.context.audioWorklet.addModule('/app/recorder.js');
            if (job.stopped) return;
            const source = job.context.createMediaStreamSource(job.stream), node = new AudioWorkletNode(job.context,'sohub-recorder');
            node.port.onmessage = ({data}) => {
                if (job.stopped) return;
                job.samples += data.length;
                if (!job.heard) { job.heard = true; draw(); follow(job); if (live) void speak(job); }
                const chunk = new Int16Array(data.length);
                let peak = 0;
                for (let i = 0; i < data.length; i++) {
                    peak = Math.max(peak,Math.abs(data[i]));
                    chunk[i] = Math.max(-1,Math.min(1,data[i]))*32767;
                }
                job.chunks.push(chunk);
                job.length += chunk.length;
                job.level = Math.min(1,peak*3);
                // This bound also applies while the previous recognition is slow.
                if (job.length < (live ? LIVE_PART : PART)) return;
                const all = pcm(job.chunks,job.length);
                const place = Math.min(live ? settled(all,job.covered) : cut(all,job.covered),LONGEST);
                split(job,all,place);
            };
            source.connect(node);
            // The browser only runs what leads to an output. This one stays silent.
            const mute = job.context.createGain();
            mute.gain.value = 0;
            node.connect(mute).connect(job.context.destination);
            await job.context.resume();
            navigator.vibrate?.(12);
        } catch (error) {
            // Ended by the person while it was opening: nothing went wrong.
            if (job.stopped) return;
            touch.say(error?.name === 'NotAllowedError' ? t.dictateDenied : t.dictateAbsent);
            finish(job);
        }
    }
    function stop(job) {
        if (job.stopped) return;
        job.stopped = true;
        clearTimeout(job.timer);
        if (!job.heard) elapsed.textContent = '0:00';
        for (const track of job.stream?.getTracks() || []) track.stop();
        void job.context?.close().catch(() => {});
    }
    function idle() {
        session = null;
        button.style.removeProperty('--level');
        draw();
    }
    async function finish(job) {
        stop(job);
        draw();
        if (job.length > RATE/4 && (job.covered !== job.length || !shown(job.chat))) hand(job,pcm(job.chunks,job.length));
        job.preview = null;
        job.chunks = [];
        await written(job);
        if (session !== job) return;
        if (job.lost) touch.say(t.dictateFailed);
        idle();
    }
    function discard() {
        stop(session);
        session.cancel.abort();
        session.preview = null;
        session.chunks = [];
        idle();
    }
    // Only the outbox can commit the visible words. Dropping the rest is synchronous,
    // including during the last syllable, a retry, or an unanswered phone request.
    function abandon(chat) {
        for (let i = words.length-1; i >= 0; i--) {
            const {job} = words[i];
            if (chat && !belongs(job,chat)) continue;
            job.cancel.abort();
            words.splice(i,1);
        }
        if (session && (!chat || belongs(session,chat))) discard();
    }
    dictation = {
        owns: chat => session && belongs(session,chat),
        sent: abandon,
    };
    button.addEventListener('click',() => {
        const job = session;
        if (!job) return void start();
        if (job.stopped || job.ending) return;
        // People touch the button on their last syllable. Listen a little longer so that it is not cut.
        job.ending = true;
        draw();
        job.timer = setTimeout(() => finish(job),job.heard ? 350 : 0);
    });
    // Leaving the page or the conversation ends the recording and keeps what was said.
    const leave = () => { if (session && !session.stopped) void finish(session); };
    document.addEventListener('visibilitychange',() => { if (document.hidden) leave(); else void look(); });
    // A new version waits for the last words.
    document.addEventListener('sohub-before-update',event => { if (session || words.length) event.preventDefault(); });
    document.addEventListener('sohub-contact',() => { known = 0; void look(); });
    // The microphone is only open while its conversation is on screen and can receive a message, whatever the way out.
    setInterval(() => {
        if (session && !session.stopped && (!shown(session.chat) || !canWrite(session.chat.point))) leave();
        if (words.length) place();
    },300);
    document.addEventListener('sohub-ended',() => abandon());
    draw();
    void look();
})();
