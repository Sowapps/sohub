// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// Registration is explicit. Never infer eligibility from a generic text input
// (a pairing code or an unmasked secret can have exactly that type).
window.voiceFields = (() => {
    let capture;
    function available(enabled) {
        document.documentElement.classList.toggle('hasFieldVoice', !!enabled && !!capture);
    }
    function connect(short) {
        capture = short;
        for (const id of ['search','computerName']) {
            const field = document.getElementById(id);
            if (field) wrap(field,field.getAttribute('aria-label') || t.computerName);
        }
    }

    // The control knows capture state and sample time only. Text editing
    // and submission belong to the owning field and form, respectively.
    function control(button, title = '') {
        const details = document.createElement('span'), elapsed = document.createElement('span');
        const meter = document.createElement('span'), finishing = document.createElement('span');
        details.className = 'voiceDetails';
        details.setAttribute('aria-hidden','true');
        meter.className = 'voiceLevel';
        for (let i = 0; i < 6; i++) meter.append(document.createElement('i'));
        finishing.textContent = t.dictateFinishing;
        details.append(elapsed,meter,finishing);
        button.classList.add('voiceControl');
        button.append(details);
        function show(state) {
            button.dataset.state = state;
            button.setAttribute('aria-pressed',String(state === 'opening' || state === 'listening'));
            const label = {idle:t.dictate, opening:t.dictateStop, listening:t.dictateStop, writing:t.dictateWriting}[state];
            button.title = label;
            button.setAttribute('aria-label',title ? label+' · '+title : label);
            button.disabled = state === 'writing';
            if (state === 'idle' || state === 'opening') {
                elapsed.textContent = '0:00';
                button.style.removeProperty('--level');
            }
        }
        function update(seconds,level) {
            const time = Math.floor(seconds/60)+':'+String(seconds%60).padStart(2,'0');
            if (elapsed.textContent !== time) elapsed.textContent = time;
            button.style.setProperty('--level',level.toFixed(3));
        }
        show('idle');
        return {show,update};
    }

    // A local error stays beside its microphone. Restarting is a fresh take:
    // no sound is kept and the text, corrections included, is left as it is.
    // Emptied rather than hidden, which would hide the whole .voiceInput.
    function failure(restart) {
        const box = document.createElement('span'), message = document.createElement('span');
        const again = document.createElement('button');
        box.className = 'voiceError';
        box.setAttribute('role','status');
        again.type = 'button';
        again.textContent = t.voiceRestart;
        again.onclick = restart;
        function show(text, retry = true) {
            message.textContent = text;
            box.replaceChildren(...(text ? [message,...(retry ? [again] : [])] : []));
        }
        return {box,show};
    }

    function wrap(field, title, limit = 0) {
        if (!['text','textarea','search'].includes(field.type) || field.readOnly || field.pattern) return field;
        const row = document.createElement('span'), mic = document.createElement('button');
        const status = failure(() => mic.onclick());
        row.className = 'voiceInput';
        mic.type = 'button';
        mic.className = 'fieldMic';
        mic.append(document.querySelector('#fieldMicrophone').content.cloneNode(true));
        const indicator = control(mic,title);
        if (field.parentNode) field.replaceWith(row);
        row.append(field,mic,status.box);
        let recording;
        mic.onclick = async () => {
            if (recording) {
                recording.stop();
                indicator.show('writing');
                status.show(t.dictateWriting,false);
                return;
            }
            let warning = '', retry = true, heard = false;
            const cancel = new AbortController();
            const before = field.value;
            // Keep the suffix and the user's selection. An untouched input
            // appends. A real edit ends this take even if the user later undoes it.
            const start = field.dataset.voiceCaret ? field.selectionStart : before.length;
            const end = field.dataset.voiceCaret ? field.selectionEnd : before.length;
            const left = before.slice(0,start), right = before.slice(end);
            let current = before, inserting = false;
            const valid = () => !cancel.signal.aborted && field.value === current &&
                field.isConnected && !field.matches(':disabled,[readonly]') &&
                !!field.getClientRects().length && !field.closest('[hidden],[inert],dialog:not([open])');
            if (!capture || !valid()) return;
            field.dataset.voiceCaret = '1';
            function insert(text) {
                if (!valid()) return;
                const words = text.replace(/\s+/gu,' ').trim();
                if (!words) return;
                const phrase = (/\S$/u.test(left)?' ':'') + words + (/^[\p{L}\p{N}]/u.test(right)?' ':'');
                const value = left + phrase + right;
                if ((limit && Array.from(value).length > limit) ||
                    (field.maxLength >= 0 && value.length > field.maxLength)) {
                    warning = t.voiceFieldLimit;
                    retry = false;
                    status.show(warning,retry);
                    return;
                }
                warning = '';
                retry = true;
                if (value === current) return;
                field.value = current = value;
                field.setSelectionRange(start+phrase.length,start+phrase.length);
                inserting = true;
                try { field.dispatchEvent(new Event('input',{bubbles:true})); }
                finally { inserting = false; }
            }
            status.show('');
            indicator.show('opening');
            recording = capture({signal:cancel.signal,onPreview:insert,onLevel:indicator.update,
                onReady:()=>{heard=true; indicator.show('listening');},onWriting:()=>indicator.show('writing')});
            if (!recording) {
                indicator.show('idle');
                status.show(t.dictateAbsent);
                return;
            }
            // A fast return may reuse the same field before the visibility
            // check runs. End this take as soon as its visit ends.
            const stop = () => cancel.abort();
            const listening = {signal:cancel.signal};
            for (const event of ['sohub-navigating','sohub-ended','sohub-suspending']) {
                document.addEventListener(event,stop,listening);
            }
            field.addEventListener('input',()=>{ if (!inserting) stop(); },listening);
            const check = setInterval(()=>{ if (!valid()) cancel.abort(); },200);
            try {
                const result = await recording.result;
                if (valid() && !result?.trim()) warning = t.voiceNoText;
                else insert(result);
            } catch (error) {
                warning = error?.name === 'NotAllowedError' ? t.dictateDenied : heard ? t.voiceFailed : t.dictateAbsent;
            } finally {
                clearInterval(check);
                status.show(cancel.signal.aborted ? '' : warning,retry);
                cancel.abort();
                recording = null;
                indicator.show('idle');
            }
        };
        field.addEventListener('focus',()=>{field.dataset.voiceCaret='1';});
        return row;
    }
    return {connect,available,control,failure,wrap};
})();
