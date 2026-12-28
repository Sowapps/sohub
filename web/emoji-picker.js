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
        return [...new Map(items.map(v=>[key(v),v])).values()].slice(0,Math.max(selected.length,6));
    }
    function mount(host,selected,toggle,labels) {
        const row=document.createElement('div'), grid=document.createElement('div');
        row.className='emojiRow';
        grid.className='emojiCatalogue';
        grid.hidden=true;
        const expand=document.createElement('button');
        expand.type='button';
        expand.textContent='＋';
        expand.setAttribute('aria-label',labels.emojiAll);
        expand.setAttribute('aria-expanded','false');
        const groups=document.createElement('select');
        groups.setAttribute('aria-label',labels.emojiAll);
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
        function show() {
            if (!groups.length) return;
            body.replaceChildren(...emojiGroups[groups.value].map(symbol));
            body.scrollTop=0;
        }
        function update(values,disabled) {
            locked=disabled;
            active=new Set(values.map(key));
            groups.disabled=expand.disabled=disabled;
            const visible=suggestions(values);
            const before=row.querySelector('button:focus')?.textContent;
            row.replaceChildren(...visible.map(symbol));
            if (before) Array.from(row.children).find(button=>button.textContent===before)?.focus({preventScroll:true});
            if (grid.hidden) return;
            for (const button of body.children) {
                button.setAttribute('aria-pressed',String(active.has(key(button.textContent))));
                button.disabled=disabled;
            }
        }
        expand.onclick=()=>{
            grid.hidden=!grid.hidden;
            expand.setAttribute('aria-expanded',String(!grid.hidden));
            if (grid.hidden) return;
            if (!groups.length) {
                for (const id of Object.keys(emojiGroups)) groups.add(new Option(labels['emoji_'+id],id));
            }
            show();
            groups.focus({preventScroll:true});
        };
        groups.onchange=show;
        grid.append(groups,body);
        host.replaceChildren(row,expand,grid);
        update(selected,false);
        return update;
    }
    return {key,mount,remember};
})();
