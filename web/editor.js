// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// Keep one source of truth on both the textarea and the Android plain-text adapter.
function bindDraftEditor(field) {
    if (!field) return;
    const form = field.form;
    const toggle = button('Aa',t.draftFormat);
    toggle.id = 'formatDraft';
    form.querySelector('#attach').after(toggle);
    const tools = element('div',''), row = element('div','','draftRow');
    const panel = element('div','','draftPanel'), hint = element('small','');
    tools.id = 'draftTools';
    tools.hidden = true;
    tools.setAttribute('role','group');
    tools.setAttribute('aria-label',t.draftFormat);
    toggle.setAttribute('aria-controls',tools.id);
    toggle.setAttribute('aria-expanded','false');
    hint.setAttribute('role','status');
    tools.append(row,panel,hint);
    form.querySelector('.compose').before(tools);
    let owner, point, mode, previous, pending, previewText, composing = false;

    function button(text,label=text) {
        const node = element('button',text);
        node.type = 'button';
        node.title = label;
        node.setAttribute('aria-label',label);
        return node;
    }
    const actions = {};
    for (const [action,text,label] of [
        ['bold',t.draftBold[0],t.draftBold],['italic','I',t.draftItalic],['code','</>',t.codeBlock],
        ['link',t.draftLink],['mention','@',t.draftMention],['preview',t.draftPreview],['undo',t.draftUndo]
    ]) {
        const node = button(text,label);
        node.dataset.edit = action;
        node.onclick = ()=>edit(action);
        row.append(node);
        actions[action] = node;
    }
    function show(action) {
        mode = action;
        panel.replaceChildren();
        pending = previewText = null;
        hint.textContent = '';
        for (const key of ['link','mention','preview']) actions[key].setAttribute('aria-pressed',String(mode===key));
    }
    function close() {
        show(null);
        tools.hidden = true;
        toggle.setAttribute('aria-expanded','false');
    }
    const available = ()=>active && !blocked && !field.readOnly && !field.disabled && canWrite(active.point);
    const editable = ()=>available() && !composing && !dictation?.owns(active);
    const participant = ()=>available() && active.authorized && !active.participantHidden && active.point.name;
    function selection() {
        if (!editable() || field.value!==active.text) return null;
        return {chat:active,text:field.value,from:field.selectionStart,to:field.selectionEnd};
    }
    const current = item=>item && editable() && item.chat===active && point===active.point.id
        && item.text===field.value && active.text===field.value
        && item.start===field.selectionStart && item.end===field.selectionEnd;

    function sync() {
        const changed = owner!==active || point!==active?.point.id;
        if (changed || !available()) {
            owner = active;
            point = active?.point.id;
            previous = null;
            composing = false;
            close();
        }
        toggle.disabled = !available() || Boolean(dictation?.owns(active));
        if (toggle.disabled && !tools.hidden) close();
        if (previous && previous.after!==field.value) previous = null;
        if (tools.hidden) return;
        const locked = !editable();
        for (const [key,node] of Object.entries(actions)) {
            node.disabled = key!=='preview' && (locked || (key==='undo' && !previous)
                || (key==='mention' && !participant()));
        }
        if (pending && (!current(pending) || (mode==='mention' && pending.name!==participant()))) show(null);
        if (mode==='preview' && previewText!==field.value) {
            previewText = field.value;
            panel.replaceChildren(messageView.passive(previewText,false,true));
        }
    }
    function write(text,from,to) {
        field.focus({preventScroll:true});
        field.value = text;
        field.setSelectionRange(from,to);
        field.dispatchEvent(new Event('input',{bubbles:true}));
    }
    function replace(item,value,offset,width) {
        if (!current(item)) return show(null);
        const after = item.text.slice(0,item.from)+value+item.text.slice(item.to);
        if (after.length>field.maxLength || new TextEncoder().encode(after).length>16384) {
            hint.textContent = t.invalid;
            return;
        }
        previous = {...item,after, restoreVoice:dictation?.format?.(item,after,offset,width)};
        show(null);
        const start = item.from+offset;
        write(after,start,start+width);
    }
    function link(item,label) {
        if (label.length>512 || label.includes(']')) {
            show(null);
            hint.textContent = t.draftLabel;
            return;
        }
        pending = item;
        const address = element('input','');
        // A virtual keyboard's implicit submit must never send the enclosing draft.
        address.setAttribute('form','');
        address.inputMode = 'url';
        address.autocomplete = 'off';
        address.spellcheck = false;
        address.placeholder = 'https://';
        address.setAttribute('aria-label',t.draftAddress);
        const insert = button(t.draftInsert);
        insert.onclick = ()=>{
            if (pending!==item) return;
            if (!current(item)) return show(null);
            const url = address.value.trim();
            if (!messageView.linkable(url)) {
                hint.textContent = t.draftBadAddress;
                return;
            }
            replace(item,'['+label+']('+url+')',1,label.length);
        };
        address.onkeydown = event=>{
            if (event.key!=='Enter' || event.isComposing) return;
            event.preventDefault();
            insert.click();
        };
        panel.append(address,insert);
        address.focus({preventScroll:true});
    }
    function edit(action) {
        sync();
        if (tools.hidden || actions[action].disabled) return;
        if (action===mode) return show(null);
        show(action);
        if (action==='preview') return sync();
        const item = selection();
        if (!item) return show(null);
        // Keep the original bounds even when formatting trims surrounding spaces.
        item.start = item.from;
        item.end = item.to;
        if (action==='undo') {
            const saved = previous;
            previous = null;
            show(null);
            saved.restoreVoice?.();
            return write(saved.text,saved.from,saved.to);
        }
        if (action==='mention') {
            pending = item;
            item.name = participant();
            const value = '@'+item.name;
            const choice = button(value);
            choice.dir = 'auto';
            choice.onclick = ()=>{
                if (pending===item && item.name===participant()) replace(item,value,value.length,0);
            };
            panel.append(choice);
            hint.textContent = t.draftMentionHint;
            return;
        }
        const source = item.text.slice(item.from,item.to);
        const label = source.trim();
        if (!label || label.includes('\n')) {
            show(null);
            hint.textContent = t.draftSelect;
            return;
        }
        item.from += source.indexOf(label);
        item.to = item.from+label.length;
        if (action==='link') return link(item,label);
        if (action==='code' && [label[0],label.at(-1),item.text[item.from-1],item.text[item.to]].includes('`')) {
            show(null);
            hint.textContent = t.draftTicks;
            return;
        }
        const marker = action==='code' ? '`'.repeat(1+Math.max(0,...(label.match(/`+/g)||[]).map(run=>run.length)))
            : action==='bold' ? '**' : '*';
        replace(item,marker+label+marker,marker.length,label.length);
    }

    // Chromium can recalculate :focus-visible between blur and focus. Keep Aa
    // in the tab order for that transfer, then let the actual focus decide.
    form.addEventListener('keydown', event=>{
        if (event.key!=='Tab' || !event.target.closest('.compose') || !toggle.getClientRects().length) return;
        toggle.dataset.traversing = '';
        requestAnimationFrame(()=>delete toggle.dataset.traversing);
    });

    // Keep the draft selection while opening the toolbar with a pointer.
    form.querySelector('.composeTools').addEventListener('pointerdown', event=>{
        if (document.activeElement===field && event.target.closest('button')) event.preventDefault();
    });
    toggle.onclick = event=>{
        sync();
        if (!tools.hidden) return close();
        if (!available()) return;
        tools.hidden = false;
        toggle.setAttribute('aria-expanded','true');
        sync();
        if (event.detail===0) actions.bold.focus({preventScroll:true});
    };
    tools.addEventListener('keydown',event=>{
        if (event.key!=='Escape' || event.isComposing) return;
        event.preventDefault();
        close();
        field.focus({preventScroll:true});
    });
    field.addEventListener('compositionstart',()=>{ composing = true; sync(); });
    field.addEventListener('compositionend',()=>{ composing = false; sync(); });
    document.addEventListener('sohub-ended',sync);
    document.addEventListener('sohub-left-contact',sync);
    return {sync,selection};
}
