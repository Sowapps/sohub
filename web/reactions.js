// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// One editor, one participant's version. Never add a chat message or mark one read.
const reactions = (() => {
    const panel=document.querySelector('#reactionPanel');
    const field=selector=>panel.querySelector(selector);
    const symbols=field('#reactionEmojis'), comment=field('#reactionComment');
    const save=field('.reactionSave'), remove=field('.reactionClear'), choices=field('.reactionChoices');
    const status=field('[role=status]'), count=field('output'), peer=field('.reactionPeer');
    const segmenter=typeof Intl.Segmenter==='function' && new Intl.Segmenter(undefined,{granularity:'grapheme'});
    const pictograph=String.raw`\p{Extended_Pictographic}\uFE0F?\p{Emoji_Modifier}?`;
    const emoji=new RegExp('^(?:\\p{Regional_Indicator}{2}|[0-9#*]\\uFE0F?\\u20E3|\\u{1F3F4}[\\u{E0020}-\\u{E007E}]+\\u{E007F}|'
        +pictograph+'(?:\\u200D'+pictograph+')*)$','u');
    const key=value=>value.replaceAll('\uFE0F','');
    const own=items=>items.find(row=>row.mine) || {revision:0,emojis:[]};
    const available=(chat,item)=>Array.isArray(item.reactions) && item.id && !item.earlier
        && !chat.point.archived_at && canWrite(chat.point) && rights.includes('messages.react');
    let edit;

    function parse() {
        const input=symbols.value.trim().split(/\s+/u).filter(Boolean);
        const tokens=segmenter ? input.flatMap(word=>Array.from(segmenter.segment(word),part=>part.segment)) : input;
        return Array.from(new Map(tokens.map(value=>[key(value),value])).values());
    }
    function refresh() {
        if (!edit) return;
        const values=parse(), length=Array.from(comment.value).length;
        const invalid=length>120 || values.some(value=>!emoji.test(value))
            || comment.value.trim() && (!values.length || /[\p{Cc}\p{Zl}\p{Zp}]/u.test(comment.value));
        const locked=edit.sending || edit.uncertain;
        for (const button of choices.children) {
            button.setAttribute('aria-pressed',String(values.some(v=>key(v)===key(button.textContent))));
            button.disabled=locked;
        }
        count.textContent=length+' / 120';
        symbols.disabled=comment.disabled=remove.disabled=locked;
        remove.hidden=!edit.mine.emojis.length;
        save.disabled=locked || !!invalid || !values.length && !edit.mine.emojis.length;
        status.textContent=edit.notice || (invalid?t.reactInvalid:'');
    }
    function leave() {
        edit=null;
        if (panel.open) panel.close();
        symbols.value=comment.value=status.textContent='';
        peer.replaceChildren();
        choices.replaceChildren();
    }
    function current(state) {
        return state===edit && panel.open && active===state.chat && active.visit===state.visit
            && state.contact===active.point.id && !blocked && !active.point.archived_at;
    }
    function open(chat,item) {
        if (blocked || active!==chat || panel.open || !available(chat,item)) return;
        const mine=own(item.reactions);
        edit={chat,visit:chat.visit,contact:chat.point.id,id:item.id,mine};
        const other=item.reactions.find(row=>!row.mine && row.emojis.length);
        peer.replaceChildren();
        peer.hidden=!other;
        if (other) {
            peer.append(element('strong',chat.point.name),element('p',other.emojis.join(' ')));
            if (other.comment) peer.append(element('p',other.comment));
        }
        choices.replaceChildren();
        for (const symbol of ['👍','❤️','👏','🎉','😄','🤔']) {
            const button=element('button',symbol);
            button.type='button';
            button.onclick=()=>{
                const items=parse(), keep=items.filter(value=>key(value)!==key(symbol));
                symbols.value=(keep.length===items.length ? items.concat(symbol) : keep).join(' ');
                refresh();
            };
            choices.append(button);
        }
        symbols.value=mine.emojis.join(' ');
        comment.value=mine.comment || '';
        refresh();
        panel.showModal();
    }

    async function apply(clear) {
        const state=edit;
        if (!state || !current(state) || state.sending || state.uncertain || (!clear && save.disabled)) return;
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
        state.notice=t.loading;
        refresh();
        const input={message_id:row.id,emojis:clear?[]:parse()};
        if (!clear && comment.value.trim()) input.comment=comment.value.trim();
        const write={request_id:crypto.randomUUID(),expected_revision:state.mine.revision,input,
            expires_at:new Date(Date.now()+clockOffset+180000).toISOString().replace(/\.\d+Z$/,'Z')};
        try {
            const result=await request('messages.react.v1',write);
            if (lateRead(epoch) || !current(state)) return;
            const latest=active.history.find(item=>item.id===state.id);
            if (!latest || result.id!==state.id || !Array.isArray(result.reactions)
                || own(result.reactions).revision!==state.mine.revision+1) throw Error();
            active.change=(active.change || 0)+1;
            latest.reactions=result.reactions;
            leave();
            renderChat();
            void syncHistory(false,true);
        } catch (error) {
            if (!current(state)) return;
            state.notice=error.status===409?t.reactChanged:t.reactFailed;
            state.uncertain=true;
            void syncHistory(false,true);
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
        if (hasComment) {
            const icon=document.createElementNS('http://www.w3.org/2000/svg','svg');
            const path=document.createElementNS(icon.namespaceURI,'path');
            path.setAttribute('d','M5 4h14a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2h-8l-6 4v-4a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2ZM7 9h10M7 13h7');
            icon.setAttribute('viewBox','0 0 24 24');
            icon.setAttribute('aria-hidden','true');
            icon.append(path);
            strip.append(icon);
        }
        button.append(strip);
        button.onclick=()=>open(chat,item);
        bubble.append(button);
    }

    field('.reactionHead button').onclick=leave;
    panel.addEventListener('close',()=>{ if (!panel.open) leave(); });
    for (const event of ['sohub-ended','sohub-suspending']) document.addEventListener(event,leave);
    addEventListener('popstate',leave);
    symbols.oninput=comment.oninput=refresh;
    save.onclick=()=>apply(false);
    remove.onclick=()=>apply(true);
    return {available,open,decorate};
})();
