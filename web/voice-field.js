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

    function wrap(field, title, limit = 0) {
        if (!['text','textarea','search'].includes(field.type) || field.readOnly || field.pattern) return field;
        const row = document.createElement('span'), mic = document.createElement('button');
        const status = document.createElement('span');
        row.className = 'voiceInput';
        status.setAttribute('role','status');
        mic.type = 'button';
        mic.className = 'fieldMic';
        mic.append(document.querySelector('#fieldMicrophone').content.cloneNode(true));
        function display(listening, message = '') {
            mic.setAttribute('aria-label',(listening ? t.dictateStop : t.dictate)+' · '+title);
            mic.setAttribute('aria-pressed',String(listening));
            status.textContent = message;
        }
        display(false);
        if (field.parentNode) field.replaceWith(row);
        row.append(field,mic,status);
        let recording;
        mic.onclick = async () => {
            if (recording) {
                recording.stop();
                mic.disabled = true;
                status.textContent = t.dictateWriting;
                return;
            }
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
                    status.textContent = t.voiceFieldLimit;
                    return;
                }
                status.textContent = '';
                if (value === current) return;
                field.value = current = value;
                field.setSelectionRange(start+phrase.length,start+phrase.length);
                inserting = true;
                try { field.dispatchEvent(new Event('input',{bubbles:true})); }
                finally { inserting = false; }
            }
            recording = capture({signal:cancel.signal,onPreview:insert});
            if (!recording) return display(false,t.dictateAbsent);
            display(true);
            field.addEventListener('input',()=>{ if (!inserting) cancel.abort(); },{signal:cancel.signal});
            const check = setInterval(()=>{ if (!valid()) cancel.abort(); },200);
            try {
                const result = await recording.result;
                if (valid() && !result?.trim()) status.textContent = t.voiceNoText;
                else insert(result);
            } catch (error) {
                if (!cancel.signal.aborted) status.textContent = error?.name === 'NotAllowedError' ? t.dictateDenied : t.dictateAbsent;
            } finally {
                clearInterval(check);
                const warning = !cancel.signal.aborted && status.textContent !== t.dictateWriting ? status.textContent : '';
                cancel.abort();
                recording = null;
                mic.disabled = false;
                display(false,warning);
            }
        };
        field.addEventListener('focus',()=>{field.dataset.voiceCaret='1';});
        return row;
    }
    return {connect,available,wrap};
})();
