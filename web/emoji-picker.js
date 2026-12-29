// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// The picker never needs a message, recipient or comment. Only committed choices
// affect the ranking. Keep the recent vocabulary in the current signed-in tab.
const emojiPicker = (()=>{
    const key = value=>value.replaceAll('\uFE0F','');
    const storage = ()=>'sohub.emoji.v1/'+document.body.dataset.scope;
    const defaults=['👍','❤️','👏','🎉','😄','🤔'];
    const known = new Set(Object.values(emojiGroups).flat());
    function read() {
        try {
            const rows=JSON.parse(sessionStorage.getItem(storage()));
            return rows.filter(row=>known.has(row.symbol) && Number.isSafeInteger(row.count) && row.count>0);
        } catch { return []; }
    }
    function remember(symbols) {
        const rows=read();
        for (const symbol of symbols) {
            if (!known.has(symbol)) continue;
            const index=rows.findIndex(r=>r.symbol===symbol);
            const count=index<0?0:rows.splice(index,1)[0].count;
            rows.unshift({symbol,count:count+1});
        }
        try { sessionStorage.setItem(storage(),JSON.stringify(rows.slice(0,100))); } catch {}
    }
    document.addEventListener('sohub-ended',()=>{try {sessionStorage.removeItem(storage());} catch {}});
    function suggestions(selected) {
        const recent=read(), frequent=[...recent].sort((a,b)=>b.count-a.count);
        const items=[...selected,...recent.slice(0,3).map(r=>r.symbol),...frequent.map(r=>r.symbol),...defaults];
        const distinct=new Map();
        for (const value of items) if (!distinct.has(key(value))) distinct.set(key(value),value);
        return [...distinct.values()].slice(0,selected.length+6);
    }
    function mount(host,selected,toggle,labels,addIcon=labels.emojiAll) {
        const row=document.createElement('div'), grid=document.createElement('div');
        row.className='emojiRow';
        grid.className='emojiCatalogue';
        grid.hidden=true;
        const expand=document.createElement('button');
        expand.type='button';
        expand.className='emojiExpand';
        expand.append(addIcon);
        expand.setAttribute('aria-label',labels.emojiAll);
        expand.setAttribute('aria-expanded','false');
        const groups=document.createElement('div'), caption=document.createElement('strong');
        groups.className='emojiGroups';
        groups.setAttribute('role','group');
        groups.setAttribute('aria-label',labels.emojiAll);
        caption.setAttribute('aria-live','polite');
        const body=document.createElement('div');
        body.className='emojiGrid';
        let locked=false, active=new Set();
        function symbol(value) {
            const button=document.createElement('button');
            button.type='button';
            button.textContent=value;
            button.disabled=locked;
            button.setAttribute('aria-pressed',String(active.has(key(value))));
            button.onclick=()=>toggle(value);
            return button;
        }
        function show(id) {
            caption.textContent=labels['emoji_'+id];
            for (const button of groups.children) button.setAttribute('aria-pressed',String(button.value===id));
            body.replaceChildren(...emojiGroups[id].map(symbol));
            body.scrollTop=0;
        }
        const icons={faces:'😀',people:'👋',nature:'🐻',food:'🍎',places:'🚗',activities:'⚽',objects:'💡',symbols:'🔣',flags:'🏁'};
        for (const id of Object.keys(emojiGroups)) {
            const button=document.createElement('button');
            button.type='button';
            button.value=id;
            button.textContent=icons[id];
            button.title=labels['emoji_'+id];
            button.setAttribute('aria-label',button.title);
            button.onclick=()=>show(id);
            groups.append(button);
        }
        function update(values,disabled) {
            const changed=locked!==disabled || active.size!==values.length || values.some(v=>!active.has(key(v)));
            const visible=suggestions(values);
            if (!changed && row.childElementCount===visible.length &&
                visible.every((value,i)=>row.children[i].textContent===value)) return;
            locked=disabled;
            active=new Set(values.map(key));
            expand.disabled=disabled;
            for (const button of groups.children) button.disabled=disabled;
            const before=row.querySelector('button:focus')?.textContent;
            row.replaceChildren(...visible.map(symbol));
            if (before) (Array.from(row.children).find(button=>button.textContent===before) || row.firstChild)?.focus();
            for (const button of body.children) {
                const pressed=String(active.has(key(button.textContent)));
                if (button.getAttribute('aria-pressed')!==pressed) button.setAttribute('aria-pressed',pressed);
                if (button.disabled!==disabled) button.disabled=disabled;
            }
        }
        expand.onclick=()=>{
            grid.hidden=!grid.hidden;
            expand.setAttribute('aria-expanded',String(!grid.hidden));
            if (grid.hidden) return;
            if (!body.childElementCount) show(groups.firstChild.value);
            groups.querySelector('[aria-pressed=true]').focus({preventScroll:true});
        };
        grid.append(groups,caption,body);
        host.replaceChildren(row,expand,grid);
        update(selected,false);
        return update;
    }
    return {key,mount,remember};
})();
