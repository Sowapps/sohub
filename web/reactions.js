// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// One editor, one participant's version. Never add a chat message or mark one read.
const reactions = (() => {
    const panel=document.querySelector('#reactionPanel');
    const field=selector=>panel.querySelector(selector);
    const comment=field('#reactionComment'), details=field('.reactionDetails'), preview=field('summary bdi');
    const save=field('.reactionSave'), remove=field('.reactionClear'), choices=field('.reactionChoices');
    const status=field('[role=status]'), count=field('output'), peer=field('.reactionPeer');
    const {key}=emojiPicker;
    const mic=field('.reactionMic');
    const own=items=>items.find(row=>row.mine) || {revision:0,emojis:[]};
    const available=(chat,item)=>Array.isArray(item.reactions) && item.id && !item.earlier
        && !chat.point.archived_at && canWrite(chat.point) && rights.includes('messages.react');
    // Closing a dialog or losing the network cannot turn an uncertain row
    // back into a known revision. A fresh history row naturally retires it.
    const uncertain=new WeakSet();
    let edit;

    function refresh() {
        if (!edit) return;
        const values=edit.selected, length=Array.from(comment.value).length;
        // The protocol counts each escaped UTF-16 unit as six bytes.
        const invalid=length>120 || JSON.stringify(values).replace(/[^\x00-\x7f]/g,'......').length>16384
            || comment.value.trim() && (!values.length || /[\p{Cc}\p{Zl}\p{Zp}]/u.test(comment.value));
        const locked=edit.sending || edit.uncertain;
        edit.update?.(values,!!locked);
        mic.hidden=!edit.update || !dictation?.short || document.querySelector('#dictate').hidden;
        mic.disabled=locked || !!edit.voice?.finishing || (!edit.voice && length>=120);
        mic.setAttribute('aria-pressed',String(!!edit.voice));
        mic.setAttribute('aria-label',edit.voice?t.dictateStop:t.dictate);
        count.textContent=length+' / 120';
        preview.textContent=comment.value.trim();
        comment.disabled=remove.disabled=locked;
        remove.hidden=!edit.mine.emojis.length;
        save.disabled=locked || !!edit.voice || !!invalid || !values.length && !edit.mine.emojis.length;
        status.textContent=edit.notice || (invalid?t.reactInvalid:'');
    }
    function leave() {
        edit?.voice?.cancel.abort();
        edit=null;
        if (panel.open) panel.close();
        details.open=false;
        preview.textContent=comment.value=status.textContent=count.textContent='';
        peer.replaceChildren();
        choices.replaceChildren();
    }
    function current(state) {
        return state===edit && panel.open && active===state.chat && active.visit===state.visit
            && state.contact===active.point.id && state.scope===active.historyScope && !blocked && !active.point.archived_at;
    }
    function reconcile(visible) {
        if (!edit) return;
        const row=visible.get(edit.id);
        if (!current(edit) || !row || !available(active,row)) leave();
    }
    function open(chat,{id}) {
        if (blocked || active!==chat || panel.open) return;
        const item=chat.history.find(row=>row.id===id);
        if (!item || !available(chat,item)) return;
        const mine=own(item.reactions);
        edit={chat,visit:chat.visit,scope:chat.historyScope,contact:chat.point.id,id:item.id,mine,selected:[]};
        if (uncertain.has(item)) {
            edit.uncertain=true;
            edit.notice=t.loading;
            refresh();
            panel.showModal();
            void recheck(edit,true);
            return;
        }
        populate(item);
        panel.showModal();
    }
    function populate(item) {
        const {chat,mine}=edit;
        const other=item.reactions.find(row=>!row.mine && row.emojis.length);
        peer.replaceChildren();
        peer.hidden=!other;
        if (other) {
            peer.append(element('strong',chat.point.name),element('p',other.emojis.join(' ')));
            if (other.comment) peer.append(element('p',other.comment));
        }
        edit.selected=[...mine.emojis];
        edit.update=emojiPicker.mount(choices,edit.selected,symbol=>{
            const items=edit.selected, index=items.findIndex(value=>key(value)===key(symbol));
            if (index<0) items.push(symbol);
            else items.splice(index,1);
            refresh();
        },t,field('.reactionAdd').content.cloneNode(true));
        comment.value=mine.comment || '';
        refresh();
    }

    // The usual five-row refresh cannot settle a conflict in older history.
    // Fetch only the requested row and never report a delivery or move focus.
    async function recheck(state,reopening=false) {
        const epoch=startRead();
        if (lateRead(epoch) || Date.now()<retryAt) {
            state.notice=navigator.onLine?t.reactFailed:t.offlineMessage;
            return refresh();
        }
        const query=new URLSearchParams({contact_point_id:state.contact,sessions:'continuous',message_id:state.id,limit:1});
        let page;
        try {
            page=await request('messages.list.v1?'+query);
        } catch (error) {
            if (!current(state)) return;
            if (![404,410].includes(error.status)) {
                state.notice=t.reactFailed;
                return refresh();
            }
        }
        if (!current(state)) return;
        if (lateRead(epoch)) return leave();
        const chat=state.chat;
        const row=chat.history.find(item=>item.id===state.id);
        if (!row || !available(chat,row)) return leave();
        const fresh=page?.items?.find(item=>item.id===state.id && item.contact_point_id===state.contact);
        chat.change=(chat.change || 0)+1;
        chat.recent=null;
        if (!fresh || page.history_scope!==state.scope || page.archived_at
            || (chat.point.session_until && !page.session_until) || !Array.isArray(fresh.reactions)) {
            leave();
            delete row.reactions;
            return renderChat();
        }
        if (own(fresh.reactions).revision>=own(row.reactions).revision) row.reactions=fresh.reactions;
        uncertain.delete(row);
        renderChat();
        if (reopening && current(state)) {
            state.mine=own(row.reactions);
            state.uncertain=false;
            state.notice='';
            populate(row);
        }
    }

    async function apply(clear) {
        const state=edit;
        if (!state || !current(state) || state.sending || state.uncertain || (!clear && save.disabled)) return;
        if (clear && state.voice) stopVoice();
        const row=active.history.find(item=>item.id===state.id);
        if (!row || !available(active,row) || own(row.reactions).revision!==state.mine.revision) {
            state.notice=t.reactChanged;
            state.uncertain=true;
            return refresh();
        }
        const epoch=startRead();
        if (lateRead(epoch)) {
            state.notice=t.offlineMessage;
            return refresh();
        }
        state.sending=true;
        uncertain.add(row);
        state.notice=t.loading;
        refresh();
        const input={message_id:row.id,emojis:clear?[]:[...state.selected]};
        if (!clear && comment.value.trim()) input.comment=comment.value.trim();
        const write={request_id:crypto.randomUUID(),expected_revision:state.mine.revision,input,
            expires_at:new Date(Date.now()+clockOffset+180000).toISOString().replace(/\.\d+Z$/,'Z')};
        try {
            const result=await request('messages.react.v1',write);
            if (lateRead(epoch) || !current(state)) return;
            if (result.superseded===true) throw Object.assign(new Error('Superseded reaction'),{status:409});
            const latest=active.history.find(item=>item.id===state.id);
            if (!latest || result.id!==state.id || !Array.isArray(result.reactions)
                || own(result.reactions).revision!==state.mine.revision+1
                || own(latest.reactions).revision>state.mine.revision+1) throw Error();
            active.change=(active.change || 0)+1;
            uncertain.delete(latest);
            latest.reactions=result.reactions;
            emojiPicker.remember(input.emojis.filter(v=>!state.mine.emojis.some(old=>key(v)===key(old))));
            leave();
            renderChat();
            void syncHistory(false,true);
        } catch (error) {
            if (!current(state) || lateRead(epoch)) return;
            state.notice=error.status===409?t.reactChanged:t.reactFailed;
            state.uncertain=true;
            await recheck(state);
        } finally {
            if (edit===state) {
                state.sending=false;
                if (lateRead(epoch)) leave();
                else refresh();
            }
        }
    }

    function decorate(bubble,item,chat) {
        if (!available(chat,item)) return;
        const counts=new Map();
        for (const row of item.reactions) for (const symbol of row.emojis) {
            counts.set(symbol,(counts.get(symbol)||0)+1);
        }
        if (!counts.size) return;
        const button=element('button','','reactionStrip');
        button.type='button';
        button.setAttribute('aria-haspopup','dialog');
        const label=Array.from(counts,([symbol,n])=>n===1?symbol:symbol+' '+n).join(' ');
        const hasComment=item.reactions.some(row=>row.comment);
        button.setAttribute('aria-label',t.reactions+' · '+label+(hasComment?' · '+t.reactHasComment:''));
        const strip=element('span','');
        strip.append(element('bdi',label));
        if (hasComment) strip.append(touch.icon('comment'));
        button.append(strip);
        button.onclick=()=>open(chat,item);
        bubble.append(button);
    }

    mic.onclick=async()=>{
        const state=edit;
        if (!state || !current(state) || state.sending || state.uncertain || !details.open) return;
        if (state.voice) {
            state.voice.finishing=true;
            state.voice.handle.stop();
            state.notice=t.dictateWriting;
            return refresh();
        }
        const cancel=new AbortController(), before=comment.value;
        let displayed=before;
        const insert=transcript=>{
            if (cancel.signal.aborted || !current(state) || !details.open || state.sending || state.uncertain
                || comment.value!==displayed) return;
            const words=transcript.replace(/\s+/gu,' ').trim();
            if (!words) return;
            const next=Array.from([before.trimEnd(),words].filter(Boolean).join(' ')).slice(0,120).join('');
            if (next===displayed) return;
            comment.value=displayed=next;
            refresh();
        };
        const handle=dictation.short({signal:cancel.signal,onPreview:insert});
        if (!handle) return touch.say(t.dictateAbsent);
        state.voice={handle,cancel};
        state.notice='';
        refresh();
        try {
            insert(await handle.result);
        } catch {
            if (!cancel.signal.aborted) state.notice=t.dictateFailed;
        } finally {
            if (state.voice?.handle===handle) state.voice=null;
            if (current(state)) refresh();
        }
    };
    field('.reactionHead button').onclick=leave;
    panel.addEventListener('close',()=>{ if (!panel.open) leave(); });
    for (const event of ['sohub-ended','sohub-suspending']) document.addEventListener(event,leave);
    addEventListener('popstate',leave);
    function stopVoice() {
        if (edit?.voice) {
            edit.voice.cancel.abort();
            edit.voice=null;
            edit.notice='';
        }
        refresh();
    }
    details.ontoggle=()=>{ if (!details.open) stopVoice(); };
    comment.oninput=stopVoice;
    save.onclick=()=>apply(false);
    remove.onclick=()=>apply(true);
    return {available,open,decorate,leave,reconcile};
})();
