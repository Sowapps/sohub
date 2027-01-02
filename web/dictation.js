// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// Keep the full recording for segmentation, live edits and retries. Only
// the recognizer's input can skip silence at the edges and sustained hiss.
function dictationAudio(sound, rate) {
    const pad = Math.round(.35 * rate);
    let start = 0, end = sound.length;
    while (start < end && Math.abs(sound[start]) <= 8) start++;
    if (start === end) return sound.subarray(0,0);
    while (Math.abs(sound[end-1]) <= 8) end--;
    let from = Math.max(0,start-pad), last = Math.min(sound.length,end+pad);
    if (end-start < rate) return sound.subarray(from,last);

    // Both providers can lose a quiet phrase when a long noisy pause lowers
    // whole-clip RMS below 49 in PCM16. Require rapid sign changes and low
    // power in *every* frame. Preserve quiet vowels, clicks and digital gaps.
    const frame = Math.round(.02*rate);
    function hiss(at,stop) {
        let energy = 0, changes = 0;
        for (let i = at; i < stop; i++) {
            if (Math.abs(sound[i]) > 96) return false;
            energy += sound[i]*sound[i];
            if (i > at && sound[i]*sound[i-1] < 0) changes++;
        }
        return changes*3 >= stop-at && energy < 49*49*(stop-at);
    }
    let run = start, copy = null, written = 0;
    for (let at = start; at <= end;) {
        // Include a partial frame with its neighbour.
        const stop = end-at < 2*frame ? end : at+frame;
        if (at < end && hiss(at,stop)) { at = stop; continue; }
        if (at-run >= rate) {
            if (run === start && at === end) return sound.subarray(0,0);
            if (run === start) from = at-pad;
            else if (at === end) last = run+pad;
            else {
                copy ??= new Int16Array(last-from);
                copy.set(sound.subarray(from,run+pad),written);
                written += run+pad-from;
                from = at-pad;
            }
        }
        if (at === end) break;
        run = at = stop;
    }
    if (!copy) return sound.subarray(from,last);
    copy.set(sound.subarray(from,last),written);
    return copy.subarray(0,written+last-from);
}

// Draft offsets are UTF-16 code units. A take owns only its new words (2).
// Earlier spoken positions (1) survive cancelling this recording. Keep audio
// and recognizer state out of snapshots, saved drafts and undo history.
function voiceTake(value, from, to, previous) {
    let mask = previous?.value === value ? previous.mask.replaceAll('2','1') : '0'.repeat(value.length);
    let before, started = false;
    function snapshot(start,end) {
        return {value,mask,from:start,to:end};
    }
    function replace(next,left,right,spoken) {
        const inserted = next.length-value.length+right-left;
        mask = mask.slice(0,left)+(spoken?'2':'0').repeat(inserted)+mask.slice(right);
        value = next;
    }
    function edit(next) {
        if (next === value) return;
        // A formatting action can wrap an entire passage in a single input.
        // Keep the original positions only when their location is unambiguous.
        const inner = value && next.indexOf(value);
        if (inner>0 && inner+value.length<next.length && inner===next.lastIndexOf(value)) {
            edit(next.slice(0,inner+value.length));
            edit(next);
            return;
        }
        let left = 0, right = value.length, end = next.length;
        while (left<right && left<end && value[left]===next[left]) left++;
        if (left>0 && /[\uDC00-\uDFFF]/.test(value[left])) left--;
        while (right>left && end>left && value[right-1]===next[end-1]) { right--; end--; }
        if (right<value.length && /[\uDC00-\uDFFF]/.test(value[right])) { right++; end++; }
        // A correction can shift a pending selection or consume it entirely.
        // In the latter case insert after the edit, never over the new words.
        if (!started) {
            if (right <= from) { from += end-right; to += end-right; }
            else if (left < to) from = to = end;
        } else if (before) {
            const first = mask.indexOf('2'), last = mask.lastIndexOf('2');
            if (last < 0 || (left <= last && right > first)) before = null;
            else {
                const shift = right <= first ? 0 : before.value.length-value.length;
                before.value = before.value.slice(0,left+shift)+next.slice(left,end)+before.value.slice(right+shift);
                before.mask = before.mask.slice(0,left+shift)+'0'.repeat(end-left)+before.mask.slice(right+shift);
                // Continue after a typed suffix when the eraser keeps the
                // microphone open. A replacement restores its original range.
                if (before.from===before.to) before.from = before.to = end+shift;
                else if (right <= first) { before.from += end-right; before.to += end-right; }
            }
        }
        replace(next,left,right,false);
    }
    function speak(next,left,right) {
        if (!started) before = snapshot(left,right);
        started = true;
        replace(next,left,right,true);
    }
    function rollback(cursor) {
        if (!started) return snapshot(from,to);
        if (before) return before;
        // A manual edit inside speech wins. Remove only remaining spoken
        // positions, keeping a separator between two surviving words.
        let text = '', kept = '', caret = 0;
        for (let i=0;i<value.length;i++) {
            if (mask[i]==='2') continue;
            if (mask[i-1]==='2' && text && !/\s$/.test(text) && !/\s/.test(value[i])) { text+=' '; kept+='0'; }
            text+=value[i]; kept+=mask[i];
            if (i<cursor) caret=text.length;
        }
        return {value:text,mask:kept,from:caret,to:caret};
    }
    return {snapshot, edit, speak, rollback, selection:()=>started ? null : [from,to]};
}

function voiceOrigin(draft) {
    if (!draft) return;
    let spoken = false, typed = false;
    for (let i=0;i<draft.value.length;i++) {
        if (/\s/.test(draft.value[i])) continue;
        if (draft.mask[i]==='0') typed = true;
        else spoken = true;
    }
    if (spoken) return typed ? 'mixed' : 'dictated';
}

// Positions of code and addresses, marked in linear time. Fences and blocks follow the message renderer.
// A backtick span closes on a run of the same length in its block. Left open, it covers its line,
// or the rest of the text from three backticks. An escaped run opens nothing but may close.
function guardedText(value) {
    const guarded = new Uint8Array(value.length);
    const guard = (from,to) => guarded.fill(1,from,to);
    let at = 0, covered = 0, fence = null, ticks = [];
    let paragraph = 0, structured = false;
    function pair() {
        // Tables and escaped multi-tick runs change inline boundaries. Keep the
        // whole ambiguous paragraph literal instead of guessing its cells.
        if (structured) guard(paragraph,at);
        structured = false;
        paragraph = at;
        const later = new Map();
        for (let i=ticks.length-1; i>=0; i--) {
            ticks[i].close = later.get(ticks[i].length);
            later.set(ticks[i].length,ticks[i]);
        }
        for (const {index,length,close,escaped,end} of ticks) {
            if (escaped || index < covered) continue;
            if (close) covered = close.index+length;
            else covered = length >= 3 ? value.length : end;
            guard(index,covered);
        }
        ticks = [];
    }
    // The capture keeps line breaks, so that offsets stay exact.
    for (const [i,line] of value.split(/(\r\n?|\n)/).entries()) {
        const start = at;
        at += line.length;
        const end = at;
        if (i%2) continue;
        if (fence) {
            guard(start,end);
            if (fence.test(line)) fence = null;
            continue;
        }
        const open = /^\s*(`{3,}|~{3,})(.*)$/.exec(line);
        if (open && !(open[1][0]==='`' && open[2].includes('`'))) {
            pair();
            fence = new RegExp('^\\s*'+open[1][0]+'{'+open[1].length+',}\\s*$');
            guard(start,end);
            continue;
        }
        if (/^(?: {4}|\t)/.test(line)) guard(start,end);
        // A title, list item, quote or rule is a block of its own; a blank line only ends one.
        const alone = /^(?:#{1,6}\s+.|\s*(?:[-*+]|\d{1,6}[.)])\s+.|> |\s*(?:-{3,}|\*{3,}|_{3,})\s*$)/.test(line);
        if (alone || !line.trim()) pair();
        if (line.includes('|') || line.includes('\\``')) {
            paragraph = Math.min(start,paragraph);
            structured = true;
        }
        let escape = -1;
        for (const {0:text,index} of line.matchAll(/\\+|`+/g)) {
            if (text[0] === '\\') escape = text.length%2 ? index+text.length : -1;
            else ticks.push({index:start+index,length:text.length,escaped:index===escape,end});
        }
        if (alone) pair();
    }
    pair();
    // Line breaks inside a fence stay unmarked; no word contains one.
    for (const token of value.matchAll(/\S+/g))
        if (token[0].includes('://')) guard(token.index,token.index+token[0].length);
    return guarded;
}

// First dictated word or phrase that differs from a known name only by case, accents, spaces, hyphens
// or a final "ie" heard as "y" (Foxy for Foxie). Names with other delimiters and names sharing a spelling
// are left out. Only value[from,to] is searched. Code, addresses, paths and identifiers are never offered.
function voiceTerm(value, from, to, names) {
    const fold = text => text.normalize('NFD').replace(/[^\p{L}\p{N}]/gu,'').toLowerCase();
    const sounds = folded => folded.replace(/ie$/,'y');
    const known = names.filter(name => typeof name === 'string' && /^[\p{L}\p{M}\p{N} -]+$/u.test(name));
    const spellings = new Map();
    for (const name of known) {
        const key = sounds(fold(name));
        if (key) spellings.set(key,spellings.has(key) && spellings.get(key) !== name ? null : name);
    }
    if (!spellings.size) return null;
    // A heard "ie" is one character longer than its key. No longer phrase can match.
    const longest = Math.max(...[...spellings.keys()].map(key => key.length))+1;
    const guarded = guardedText(value);
    const words = [...value.matchAll(/[\p{L}\p{M}\p{N}]+/gu)]
        .filter(word => word.index >= from && word.index+word[0].length <= to);
    for (let first = 0; first < words.length; first++) {
        const at = words[first].index;
        let folded = '';
        for (let last = first; last < words.length; last++) {
            const end = words[last].index+words[last][0].length;
            if (last > first && !/^[ -]$/.test(value.slice(words[last-1].index+words[last-1][0].length,words[last].index))) break;
            folded += fold(words[last][0]);
            if (folded.length > longest) break;
            const word = value.slice(at,end);
            const name = spellings.get(sounds(folded));
            if (!name || known.includes(word)) continue;
            if (/[_@./\\#-]$/.test(value.slice(0,at)) || /^(?:[_@/\\-]|\.[\p{L}\p{N}])/u.test(value.slice(end))) continue;
            if (guarded.subarray(at,end).includes(1)) continue;
            return {at,end,word,name};
        }
    }
    return null;
}

// Speak instead of typing. The sound goes to the local service of this installation, comes back as text in the editor,
// and is forgotten. Nothing is sent to the conversation: the person reads, corrects and sends.
(() => {
    const button = document.querySelector('#dictate'), field = document.querySelector('#draft');
    const composer = !!(button && field);
    if (!composer && !document.querySelector('#access')) return;
    const unavailable = () => composer ? blocked : stopped;
    const owner = () => composer ? active : null;
    if (!navigator.mediaDevices?.getUserMedia || !window.AudioWorkletNode) return;
    const RATE = 16000, PART = 45*RATE, LIVE_PART = 15*RATE, LONGEST = 58*RATE;
    // Milliseconds: one answer (permission or service), everything left to
    // write after Stop, and the first sound of an open microphone.
    const ANSWER = 30000, BOUND = 45000, READY = 5000;
    const erase = document.querySelector('#eraseDictation');
    const history = document.querySelector('#voiceHistory'), undo = document.querySelector('#voiceUndo');
    undo?.prepend(touch.icon('voiceUndo'));
    let session = null, comment = null, known = 0, live = false;
    const indicator = composer ? voiceFields.control(button) : null;
    const error = composer ? voiceFields.failure(() => start()) : null;
    let failed = null;
    if (error) (button.closest('.compose') || button).after(error.box);
    // The error only shows in the conversation whose take failed.
    function reveal() {
        if (failed) error.box.hidden = !(active && belongs(failed,active) && shown(active));
    }
    function forget() {
        failed = null;
        error.show('');
    }

    // The service can be absent. The button only shows when it answers.
    async function look() {
        if (unavailable() || document.hidden || !navigator.onLine || Date.now()-known < 60000) return;
        known = Date.now();
        const answer = await fetch('/app/dictation',{headers:{'X-SoHub-View':scope},cache:'no-store',redirect:'error',signal:AbortSignal.timeout(5000)}).catch(() => null);
        if (session) return;
        // A probe timeout cannot prove that the configured service is absent.
        // Keep the last working state and let the next capture report failures.
        if ((!answer || answer.status >= 500) && !phone.chosen()) {
            known = 0;
            return;
        }
        const offered = answer?.status === 204 || phone.chosen();
        if (button) button.hidden = !offered;
        voiceFields.available(offered);
        live = answer?.headers.get('X-SoHub-Live') === '1';
    }
    function draw() {
        // Red only once the microphone really hears. Words said before would be lost.
        const state = !session ? 'idle' : session.stopped || session.ending ? 'writing' : session.heard ? 'listening' : 'opening';
        indicator.show(state);
        if (erase) erase.hidden = state !== 'listening';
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
        let level = 0;
        const step = () => {
            if (session !== job || job.stopped || job.ending) return;
            const heard = Math.floor(job.samples / RATE);
            level += ((job.level || 0)-level)*(job.level > level ? .35 : .1);
            indicator.update(heard,level);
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
    const draft = chat => chat.voice?.value === chat.text ? chat.voice : null;
    function sync(chat) {
        if (!history) return;
        if (chat.voice && chat.voice.value!==chat.text) delete chat.voice;
        const current = draft(chat), origin = voiceOrigin(current);
        const recording = session && belongs(session,chat);
        const redo = !recording && !!current?.redo;
        history.hidden = !recording && !origin && !current?.change;
        history.querySelector('span').textContent = origin === 'mixed' ? t.voiceMixed : origin ? t.voiceOnly : '';
        undo.hidden = !recording && !current?.change;
        undo.disabled = recovery.pending(chat);
        undo.dataset.redo = String(redo);
        undo.querySelector('span').textContent = redo ? t.voiceRedo : t.voiceUndo;
    }
    function restore(chat, target, change, redo = false) {
        chat.voice = {...target,change,redo};
        field.value = target.value;
        field.setSelectionRange(target.from,target.to);
        field.dispatchEvent(new Event('input',{bubbles:true}));
    }
    // Called after keyboard normalization and before the draft saver observes the input.
    function edited() {
        if (!active || blocked || active.voice?.value === field.value) return;
        if (session && shown(session.chat)) {
            session.take.edit(field.value);
            active.voice = session.take.snapshot(field.selectionStart,field.selectionEnd);
        } else if (active.voice) {
            const take = voiceTake(active.voice.value,0,0,active.voice);
            take.edit(field.value);
            active.voice = take.snapshot(field.selectionStart,field.selectionEnd);
        }
    }
    undo?.addEventListener('click',()=>{
        const chat = active;
        if (!chat || !shown(chat) || !canWrite(chat.point) || recovery.pending(chat) || field.value!==chat.text) return;
        const current = draft(chat);
        if (session && belongs(session,chat)) {
            session.take.edit(field.value);
            const target = session.take.rollback(field.selectionStart);
            abandon(chat);
            restore(chat,target,current && current.value!==target.value ? {...current,change:null} : null,true);
        } else if (current?.change) {
            const {change,redo,...reverse} = current;
            restore(chat,change,reverse,!redo);
        }
    });
    function clearSpeech() {
        const job = session;
        if (!job?.heard || job.ending || job.stopped || !shown(job.chat)) return;
        // An older phone decoder may answer even after cancellation. Both
        // previews and queued final passes retain their original signal.
        job.cancel.abort();
        job.cancel = new AbortController();
        job.work = Promise.resolve();
        for (let i=words.length-1;i>=0;i--) if (words[i].job===job) words.splice(i,1);
        keep(job,new Int16Array(0));
        job.tail = job.after = '';
        job.where = null;
        job.lost = job.said = false;
        if (job.port?.postMessage) {
            job.reset = job.segment;
            job.port.postMessage({erase:job.reset});
        }
        job.take.edit(field.value);
        const saved = job.take.rollback(field.selectionStart);
        job.take = voiceTake(saved.value,saved.from,saved.to,saved);
        restore(job.chat,saved,null);
        if (live) void speak(job);
    }
    erase?.addEventListener('click',clearSpeech);
    // Local opt-in spelling of the contact's own names. Nothing changes without a press, and any other
    // change of the editor or of the conversation withdraws the offer.
    const termSuggestion = (() => {
        let bar, label, apply, keep, revert, current = null, writing = false;
        const namesOf = chat => [chat.point.activity?.project,chat.point.name];
        const valid = item => active === item.chat && shown(item.chat) && item.chat.authorized
            && canWrite(item.chat.point) && !recovery.pending(item.chat) && field.value === item.value
            && namesOf(item.chat).every((name,i) => name === item.names[i]);
        const hide = () => {
            current = null;
            if (bar) bar.hidden = true;
        };
        function write(item, value, voice) {
            const added = value.length-field.value.length;
            const caret = [field.selectionStart,field.selectionEnd]
                .map(at => at <= item.at ? at : Math.max(item.at,at+added));
            item.chat.voice = voice;
            field.value = value;
            field.setSelectionRange(...caret);
            // This input is the offer's own: it must not withdraw its Undo.
            writing = true;
            field.dispatchEvent(new Event('input',{bubbles:true}));
            writing = false;
        }
        function replace() {
            const item = current;
            if (!item || !valid(item)) return hide();
            const {at,end,name} = item, old = draft(item.chat);
            const value = item.value.slice(0,at)+name+item.value.slice(end);
            let voice;
            if (old) {
                const take = voiceTake(old.value,at,end,old);
                take.speak(value,at,end);
                voice = {...take.snapshot(at,at+name.length),change:old.change};
            }
            const previous = {value:item.value,voice:old};
            write(item,value,voice);
            Object.assign(item,{previous,value:field.value});
            apply.hidden = keep.hidden = true;
            revert.hidden = false;
        }
        function undoReplacement() {
            const item = current;
            if (!item?.previous || !valid(item)) return hide();
            write(item,item.previous.value,item.previous.voice);
            hide();
        }
        function button(key, run) {
            const control = document.createElement('button');
            control.type = 'button';
            control.textContent = t[key];
            control.addEventListener('click',run);
            return control;
        }
        function build() {
            bar = document.createElement('div');
            bar.id = 'voiceTerm';
            bar.setAttribute('role','status');
            label = document.createElement('span');
            apply = button('voiceTermApply',replace);
            keep = button('voiceTermKeep',hide);
            revert = button('voiceTermUndo',undoReplacement);
            bar.append(label,apply,keep,revert);
            (history || field).before(bar);
        }
        return {
            offer(chat, from, to) {
                if (!chat.authorized) return;
                const names = namesOf(chat);
                const found = voiceTerm(field.value,from,to,names);
                if (!found) return;
                const item = {...found,chat,names,value:field.value};
                if (!valid(item)) return;
                if (!bar) build();
                current = item;
                label.textContent = t.voiceTerm.replace(/\{(word|name)\}/g,(match,key) => found[key]);
                apply.hidden = keep.hidden = bar.hidden = false;
                revert.hidden = true;
            },
            check() {
                if (current && !writing && !valid(current)) hide();
            },
            dismiss(chat) {
                if (!chat || current?.chat === chat) hide();
            },
        };
    })();
    // While a person speaks, the last passage is provisional: `tail` is its exact text in the editor, replaced each time.
    // False when the person corrected these words meanwhile: their text wins and nothing is written.
    function insert(job, chat, text, last) {
        const value = field.value;
        if (chat !== job.chat && job.where !== chat) {
            job.take = voiceTake(value,field.selectionEnd,field.selectionEnd,draft(chat));
        }
        job.take.edit(value);
        let from = field.selectionStart, to = field.selectionEnd, follows = true;
        const selected = job.take.selection();
        if (selected) {
            follows = selected[0]===from && selected[1]===to;
            [from,to] = selected;
        } else if (job.tail && job.where === chat) {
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
        } else if (from !== to) {
            // Only the selection captured at start can be replaced.
            follows = false;
            from = to;
        }
        const before = value.slice(0,from), after = value.slice(to), caret = [field.selectionStart,field.selectionEnd];
        const added = text && (before && !/\s$/.test(before) ? ' ' : '')+text+(after && !/^\s/.test(after) ? ' ' : '');
        if (value !== before+added+after) {
            job.take.speak(before+added+after,from,to);
            field.value = before+added+after;
            const shift = at => at <= from ? at : Math.max(from,at+added.length-(to-from));
            field.setSelectionRange(...(follows ? [from+added.length,from+added.length] : caret.map(shift)));
            if (follows) field.scrollTop = field.scrollHeight;
            chat.voice = job.take.snapshot(field.selectionStart,field.selectionEnd);
            chat.voice.change = job.take.rollback(field.selectionStart);
            field.dispatchEvent(new Event('input',{bubbles:true}));
        }
        if (text) job.said = true;
        job.where = chat;
        job.at = from;
        job.tail = last ? '' : added;
        job.before = before;
        job.after = after;
        if (last) termSuggestion.offer(chat,from,from+added.length);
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
        const {signal} = job.cancel;
        const wait = time => new Promise(resolve => setTimeout(resolve,time));
        while (session === job && !job.stopped && !signal.aborted) {
            await wait(250);
            await written(job);
            if (signal.aborted) return;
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
            job.work = ask(sound,signal).catch(() => null);
            const text = await job.work;
            if (signal.aborted) return;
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
    // A provider, or a pause, that ignores cancellation must not hold a take open.
    function until(promise,signal) {
        return new Promise((resolve,reject) => {
            const abort = () => reject(signal.reason);
            void promise.then(resolve,reject).finally(() => signal.removeEventListener('abort',abort));
            if (signal.aborted) abort();
            else signal.addEventListener('abort',abort,{once:true});
        });
    }
    const ask = (sound,signal) => until(recognize(sound,signal),signal);
    async function recognize(sound,signal) {
        signal.throwIfAborted();
        if (!sound.length) return '';
        // The phone first when the person chose it. Otherwise, or if it does not answer, the installation.
        if (phone.chosen()) try { return names(await phone.write(sound,signal)); } catch {}
        signal.throwIfAborted();
        const answer = await fetch('/app/dictation',{method:'POST',headers:{'X-SoHub-View':scope,'Content-Type':'audio/l16'},body:sound,
            cache:'no-store',redirect:'error',signal:speechSignal(ANSWER,signal)}).catch(() => null);
        if (answer?.ok) return names((await answer.json()).text);
        throw Object.assign(new Error('unavailable'),{again:!answer || answer.status >= 500 || answer.status === 429});
    }
    async function write(sound,signal) {
        const begun = performance.now();
        for (let pause = 800, tries = 0;; pause *= 2, tries++) {
            try { return await ask(sound,signal); } catch (error) {
                if (signal.aborted || tries >= 4 || performance.now()-begun > BOUND || !error.again) throw error;
            }
            await until(new Promise(resolve => setTimeout(resolve,pause)),signal);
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
        const {signal} = job.cancel;
        job.work = job.work.then(async preview => {
            // Past the deadline, go on without the service to mark what is missing.
            if (signal.aborted && !job.late) return;
            let text = '', failed = false;
            try { text = same && preview != null ? preview : await write(input,signal); } catch { failed = true; }
            if (signal.aborted && !job.late) return;
            if (!text && covered && covered <= all.length) text = job.tail.trim();
            else if (failed) text = '';
            // What could not be written leaves a visible mark in its place.
            const lost = failed && (!text || dictationAudio(all.subarray(covered),RATE).length > 0);
            if (text) job.said = true;
            if (lost) {
                job.lost = true;
                // A failed first passage is an alert, never a replacement for selected text.
                if (!text && job.take.selection() && !repair) return;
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
    for (const name of ['pointerdown','blur']) field?.addEventListener(name,() => { field.inputMode = ''; });
    // Load the worklet in parallel with permission. Until it is ready, use
    // short Web Audio batches from the same stream. Never open a second mic.
    // Only rejects: permission left unanswered, no sound at all, or a failed
    // capture. A stream granted too late is released by `capture`.
    function listen(job,receive,ended) {
        return new Promise((_,reject) => {
            const expect = time => {
                clearTimeout(job.watch);
                job.watch = setTimeout(() => reject(new Error('silent')),time);
            };
            expect(ANSWER);
            capture(job,chunk => { clearTimeout(job.watch); receive(chunk); },ended,() => expect(READY)).catch(reject);
        });
    }
    async function capture(job,receive,ended,opened) {
        const context = job.context = new AudioContext({sampleRate:RATE});
        let installed = false;
        const ready = context.audioWorklet.addModule('/app/recorder.js').then(()=>installed=true,()=>false);
        job.stream = await navigator.mediaDevices.getUserMedia({audio:{channelCount:1,echoCancellation:false,noiseSuppression:false,autoGainControl:true}});
        if (job.stopped) {
            for (const track of job.stream.getTracks()) track.stop();
            return;
        }
        opened();
        for (const track of job.stream.getTracks()) track.addEventListener('ended',()=>{
            if (!job.stopped) ended();
        },{once:true});
        const source = context.createMediaStreamSource(job.stream), mute = context.createGain();
        mute.gain.value = 0;
        mute.connect(context.destination);
        const accept = data=>{
            if (job.stopped || job.reset) return;
            const chunk = new Int16Array(data.length);
            let peak = 0;
            for (let i=0;i<data.length;i++) {
                peak = Math.max(peak,Math.abs(data[i]));
                chunk[i] = Math.max(-1,Math.min(1,data[i]))*32767;
            }
            job.level = Math.min(1,peak*3);
            receive(chunk);
        };
        let early;
        if (!installed && context.createScriptProcessor) {
            early = context.createScriptProcessor(1024,1,1);
            early.onaudioprocess = event=>accept(event.inputBuffer.getChannelData(0));
            source.connect(early);
            early.connect(mute);
        }
        await context.resume();
        if (job.stopped) return;
        // Bound capture during a stalled module download to five seconds.
        // On failure the usual finish path still transcribes those samples.
        const limit = new Promise(resolve=>{job.limit = setTimeout(()=>resolve(false),READY);});
        const loaded = await Promise.race([ready,limit]);
        clearTimeout(job.limit);
        if (job.stopped) return;
        if (early) {
            early.onaudioprocess = null;
            source.disconnect(early);
            early.disconnect();
        }
        if (!loaded) throw new Error('unavailable');
        const node = new AudioWorkletNode(context,'sohub-recorder');
        job.port = node.port;
        node.port.onmessage = ({data})=>{
            if (data.erased) {
                if (data.erased===job.reset) job.reset = 0;
                return;
            }
            accept(data);
        };
        source.connect(node);
        node.connect(mute);
        navigator.vibrate?.(12);
    }
    function start() {
        const chat = active;
        if (session || comment || blocked || !chat || !canWrite(chat.point) || recovery.pending(chat)) return;
        const selection = typeof draftEditor === 'undefined'
            ? {chat,text:field.value,from:field.selectionStart,to:field.selectionEnd} : draftEditor.selection();
        if (!selection || selection.chat!==chat || selection.text!==field.value) return;
        const job = session = {chat, cancel:new AbortController(), chunks:[], length:0, samples:0, stopped:false, work:Promise.resolve(), lost:false,
            take:voiceTake(field.value,selection.from,selection.to,draft(chat)), segment:0, tried:0, covered:0, tail:'', after:'', at:0};
        forget();
        room();
        draw();
        void listen(job,chunk=>{
            job.samples += chunk.length;
            if (!job.heard) { job.heard = true; draw(); follow(job); if (live) void speak(job); }
            job.chunks.push(chunk);
            job.length += chunk.length;
            if (job.length < (live ? LIVE_PART : PART)) return;
            const all = pcm(job.chunks,job.length);
            const place = Math.min(live ? settled(all,job.covered) : cut(all,job.covered),LONGEST);
            split(job,all,place);
        },()=>void finish(job)).catch(error=>{
            if (job.stopped) return;
            job.failure = error?.name === 'NotAllowedError' ? t.dictateDenied : t.dictateAbsent;
            void finish(job);
        });
    }
    // Synchronous handle for a short comment, or null when the mic is busy.
    // onReady fires once on first audio. The caller owns text limits and
    // insertion, and aborts its signal on dismissal. A preview is the whole take.
    function short({signal,onReady,onPreview,onLevel,onWriting}) {
        if (session || comment || unavailable() || button?.hidden || signal.aborted) return null;
        const job = comment = {cancel:new AbortController(),chat:owner()};
        let resolve, reject, length = 0;
        const result = new Promise((ok,fail)=>{resolve=ok;reject=fail;});
        const chunks = [];
        const abort = ()=>{
            stop(job);
            job.cancel.abort();
            reject(job.cancel.signal.reason);
        };
        job.abort = abort;
        signal.addEventListener('abort',abort,{once:true});
        // Keep only the newest samples while the recognizer is busy. The final
        // pass shares its queue and reuses an identical successful preview.
        let tried = 0, pending = false, previous, work = Promise.resolve(null);
        const preview = ()=>{
            if (!live || !onPreview || pending || job.stopped || length-tried < .9*RATE) return;
            tried = length;
            const sound = dictationAudio(pcm(chunks,length),RATE);
            if (matches(previous,sound)) return;
            previous = sound;
            pending = true;
            work = ask(sound,job.cancel.signal).catch(()=>null);
            void work.then(text=>{
                pending = false;
                if (job.stopped) return;
                if (text===null) previous = null;
                if (text) onPreview(text);
                preview();
            });
        };
        const complete = ()=>{
            if (job.stopped) return;
            stop(job);
            onWriting?.();
            const sound = dictationAudio(pcm(chunks,length),RATE);
            chunks.length = 0;
            if (length<=RATE/4) return resolve('');
            const late = setTimeout(()=>job.cancel.abort(),BOUND);
            work.then(text=>{
                job.cancel.signal.throwIfAborted();
                return text!==null && matches(previous,sound) ? text : write(sound,job.cancel.signal);
            }).then(resolve,reject).finally(()=>clearTimeout(late));
        };
        void listen(job,chunk=>{
            const part = chunk.subarray(0,20*RATE-length);
            chunks.push(part);
            length += part.length;
            if (!job.heard) { job.heard = true; onReady?.(); }
            onLevel?.(Math.floor(length/RATE),job.level || 0);
            if (length>=20*RATE) complete();
            else preview();
        },complete).catch(error=>{
            if (job.stopped) return;
            if (length) return complete();
            stop(job);
            reject(error);
        });
        return {
            stop:()=>{
                if (job.timer || job.stopped) return;
                if (!job.heard) return complete();
                job.timer = setTimeout(complete,350);
            },
            result:result.finally(()=>{
                signal.removeEventListener('abort',abort);
                comment = null;
            })
        };
    }
    function stop(job) {
        if (job.stopped) return;
        job.stopped = true;
        clearTimeout(job.timer);
        clearTimeout(job.limit);
        clearTimeout(job.watch);
        for (const track of job.stream?.getTracks() || []) track.stop();
        void job.context?.close().catch(() => {});
    }
    function idle() {
        session = null;
        draw();
    }
    async function finish(job) {
        stop(job);
        draw();
        // One bound for the queue, the providers and their retries.
        job.deadline = setTimeout(() => { job.late = true; job.cancel.abort(); },BOUND);
        if (job.length > RATE/4 && (job.covered !== job.length || !shown(job.chat))) hand(job,pcm(job.chunks,job.length));
        job.preview = null;
        job.chunks = [];
        await written(job);
        clearTimeout(job.deadline);
        if (session !== job) return;
        idle();
        const message = job.lost ? t.dictateFailed : job.failure || (job.heard && !job.said ? t.voiceNoText : '');
        if (!message) return;
        failed = {chat:job.chat};
        error.show(message);
        reveal();
    }
    function discard() {
        stop(session);
        clearTimeout(session.deadline);
        session.cancel.abort();
        session.preview = null;
        session.chunks = [];
        idle();
    }
    // Only the outbox can commit the visible words. Dropping the rest is synchronous,
    // including during the last syllable, a retry, or an unanswered phone request.
    function abandon(chat) {
        termSuggestion.dismiss(chat);
        for (let i = words.length-1; i >= 0; i--) {
            const {job} = words[i];
            if (chat && !belongs(job,chat)) continue;
            job.cancel.abort();
            words.splice(i,1);
        }
        if (session && (!chat || belongs(session,chat))) discard();
        if (failed && (!chat || belongs(failed,chat))) forget();
    }
    // The formatting tool knows which characters survive verbatim. Ordinary
    // input diffing cannot disambiguate a wrapped phrase repeated in the draft.
    function format(item,after,offset,width) {
        const {chat,from,to} = item;
        const old = draft(chat);
        if (!old || old.value !== item.text) return;
        const added = after.length-old.value.length+to-from;
        const mask = old.mask.slice(0,from)+'0'.repeat(offset)
            +old.mask.slice(from,from+width)+'0'.repeat(added-offset-width)+old.mask.slice(to);
        const formatted = chat.voice = {value:after,mask};
        return () => { if (chat.voice === formatted) chat.voice = old; };
    }
    voiceFields.connect(short);
    if (!composer) {
        document.addEventListener('visibilitychange',() => { if (document.hidden) comment?.abort(); else void look(); });
        document.addEventListener('sohub-ended',() => comment?.abort());
        void look();
        return;
    }
    dictation = {
        short, sync, format, edited,
        origin: chat => voiceOrigin(draft(chat)),
        owns: chat => session && belongs(session,chat),
        sent: chat => { abandon(chat); delete chat.voice; },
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
    const leave = () => {
        comment?.abort();
        if (session && !session.stopped) void finish(session);
    };
    document.addEventListener('visibilitychange',() => { if (document.hidden) leave(); else void look(); });
    // A new version waits for the last words.
    document.addEventListener('sohub-before-update',event => { if (session || comment || words.length) event.preventDefault(); });
    document.addEventListener('sohub-contact',() => { known = 0; void look(); });
    // The microphone is only open while its conversation is on screen and can receive a message, whatever the way out.
    setInterval(() => {
        if (session && !session.stopped && (!shown(session.chat) || !canWrite(session.chat.point))) leave();
        if (comment && (blocked || active!==comment.chat)) comment.abort();
        if (words.length) place();
        termSuggestion.check();
        reveal();
    },300);
    field.addEventListener('input',termSuggestion.check);
    document.addEventListener('sohub-ended',() => { comment?.abort(); abandon(); });
    draw();
    void look();
})();
