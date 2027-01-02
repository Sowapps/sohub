// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

const messageTree = (() => {
    const icons = new Set([
        'branch', 'folder', 'sheet', 'cube', 'tag', 'landscape', 'archiveBox',
        'codeBracket', 'bulletList', 'checklist', 'clipboard', 'textCursor', 'server', 'monitor',
        'device', 'terminal', 'cylinder', 'person', 'checkedShield', 'dialPanel', 'sliderPanel',
        'speechBubble', 'envelope', 'camera', 'microphone', 'smile', 'playScreen', 'bentArrow',
        'outboxArrow', 'inboxArrow', 'tick', 'circledI', 'clock', 'lightningBolt', 'play',
        'pause', 'circledSquare', 'powerButton', 'circularArrow', 'eraser', 'trashCan', 'sun',
        'moon', 'sidePanel', 'expand', 'magnifier', 'plusMagnifier', 'plus', 'cross',
        'upArrow', 'downArrow', 'leftArrow', 'uTurnArrow', 'outwardArrow', 'downChevron', 'doubleChevron',
    ]);
    const normalize = value => value.toLocaleLowerCase(document.documentElement.lang || 'en')
        .normalize('NFD').replace(/\p{M}/gu,'');
    const views = new WeakMap();
    let enlarged;

    function drawing(name) {
        const svg = document.querySelector('#chatIcons').content.getElementById('icon-'+name).cloneNode(true);
        svg.removeAttribute('id');
        svg.removeAttribute('data-uses');
        return svg;
    }

    function build(tree) {
        const line = s => typeof s === 'string' && s.trim() && Array.from(s).length <= 120;
        if (!line(tree.title) || !Array.isArray(tree.items) || !tree.items.length || tree.items.length > 128) return null;
        const roots = [], nodes = [], path = [roots], expanded = new Set();
        for (const data of tree.items) {
            const {name,level,icon,status} = data || {};
            if (!line(name) || !Number.isInteger(level) || level < 1 || level > 6 || level > path.length
                || (icon !== undefined && !icons.has(icon))
                || (status !== undefined && !['online','offline'].includes(status))) return null;
            const node = {name, icon, status, children:[], key:normalize(name)};
            path.length = level;
            path[level-1].push(node);
            path.push(node.children);
            nodes.push(node);
            if (data.expanded === true) expanded.add(node);
        }
        const branches = nodes.filter(node => node.children.length);
        const box = element('section','','messageTree');
        const head = element('div','','treeHead'), inline = element('div','','treeList');
        const enlarge = element('button','');
        enlarge.type = 'button';
        enlarge.setAttribute('aria-haspopup','dialog');
        enlarge.setAttribute('aria-label',t.treeEnlarge+' · '+tree.title);
        enlarge.append(touch.icon('expand'),element('span',t.treeEnlarge));
        head.append(element('b',tree.title),enlarge);
        box.append(head,inline);

        function draw(target, filter = '', focus = null) {
            const hit = node => node.key.includes(filter);
            const relevant = node => hit(node) || node.children.some(relevant);
            let refocus;
            function list(items, parentMatch, ancestors) {
                const ul = element('ul','');
                for (const node of items) {
                    if (!parentMatch && !relevant(node)) continue;
                    const li = element('li',''), count = node.children.length;
                    const row = element(count ? 'button' : 'div','','treeRow');
                    const open = !!count && (!!filter || expanded.has(node));
                    if (count) {
                        row.type = 'button';
                        row.setAttribute('aria-expanded',String(open));
                        row.append(touch.icon('details'));
                        row.onclick = () => {
                            if (filter) {
                                for (const parent of ancestors) expanded.add(parent);
                                enlarged.query.value = '';
                            }
                            if (open) expanded.delete(node);
                            else expanded.add(node);
                            if (target === inline) draw(inline,'',node);
                            else enlarged.refresh(node);
                        };
                        if (focus === node) refocus = row;
                    }
                    if (node.icon) row.append(drawing(node.icon));
                    row.append(element('span',node.name,'treeName'));
                    if (node.status) {
                        const off = node.status === 'offline';
                        row.append(element('span',off ? t.offlineMessage : t.treeOnline,'treeTag'+(off?' off':'')));
                    }
                    if (count && !filter) row.append(element('span',count,'treeCount'));
                    li.append(row);
                    if (open) li.append(list(node.children,parentMatch || hit(node),[...ancestors,node]));
                    ul.append(li);
                }
                return ul;
            }
            target.replaceChildren(list(roots,!filter,[]));
            refocus?.focus({preventScroll:!filter});
            return nodes.filter(hit).length;
        }

        enlarge.onclick = () => {
            if (enlarged) return;
            const sheet = element('dialog',''), bar = element('div','','treeBar');
            sheet.id = 'treeSheet';
            sheet.setAttribute('aria-label',tree.title);
            const exit = element('button',''), close = element('button',t.close,'treeClose');
            exit.setAttribute('aria-label',t.close);
            exit.append(touch.icon('dismiss'));
            exit.onclick = close.onclick = () => sheet.close();
            bar.append(element('h2',tree.title),exit);
            const search = element('div','','treeSearch'), query = element('input','');
            query.type = 'search';
            query.placeholder = t.treeSearch;
            query.setAttribute('aria-label',t.treeSearch);
            search.append(drawing('magnifier'),window.voiceFields?.wrap(query,query.getAttribute('aria-label') || query.placeholder) ?? query);
            const tools = element('div','','treeTools'), results = element('span',''), fold = element('button','');
            results.setAttribute('role','status');
            tools.append(results,fold);
            const scroll = element('div','','treeScroll'), large = element('div','','treeList');
            const empty = element('p',t.blank,'treeEmpty');
            scroll.append(large,empty);
            sheet.append(bar,search,tools,scroll,close);
            document.body.append(sheet);
            const canExpand = () => branches.some(node => !expanded.has(node));
            function refresh(focus) {
                const filter = normalize(query.value.trim());
                const n = draw(large,filter,focus);
                results.textContent = n+' '+(filter ? (n===1?t.treeMatch:t.treeMatches) : (n===1?t.treeItem:t.treeItems));
                fold.hidden = !!filter || !branches.length;
                fold.textContent = canExpand() ? t.treeShowAll : t.treeHideAll;
                empty.hidden = !!n;
            }
            fold.onclick = () => {
                if (canExpand()) branches.forEach(node => expanded.add(node));
                else expanded.clear();
                refresh();
            };
            query.oninput = () => { refresh(); scroll.scrollTop = 0; };
            sheet.onclose = () => {
                enlarged = null;
                sheet.remove();
                if (box.isConnected) draw(inline);
            };
            enlarged = {box, query, refresh, sheet};
            refresh();
            sheet.showModal();
        };
        draw(inline);
        return box;
    }

    function view(chat,item) {
        if (!views.has(chat)) views.set(chat,new Map());
        const entries = views.get(chat);
        if (!entries.has(item.id)) entries.set(item.id,{box:build(item.tree), snapshot:JSON.stringify(item.tree)});
        return entries.get(item.id).box;
    }

    function reconcile(chat,visible) {
        const entries = views.get(chat);
        let current = false;
        for (const [id,entry] of entries || []) {
            const item = visible.get(id);
            if (typeof item?.text !== 'string' || JSON.stringify(item.tree) !== entry.snapshot) entries.delete(id);
            else if (entry.box === enlarged?.box) current = true;
        }
        if (!current) enlarged?.sheet.close();
    }
    return {view,reconcile,drawing,hasIcon:name=>icons.has(name)};
})();
