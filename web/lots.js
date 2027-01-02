// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// Only the presentation is grouped. The history, receipts and reply targets keep all source IDs.
const workLots = (() => {
    let preference;
    function level() {
        const control = $('#progressLevel');
        const fallback = $('#history').dataset.progressDefault === 'plan' ? 'plan' : 'lot';
        if (preference === undefined) {
            const owner = document.body.dataset.preferenceScope || document.documentElement.dataset.themeOwner;
            const key = owner && 'sohub.progress.v1/'+owner;
            preference = 'server';
            try {
                const saved = key && localStorage.getItem(key);
                if (['plan','lot'].includes(saved)) preference = saved;
            } catch {}
            control.value = preference;
            control.querySelector('[value=server]').textContent = t.progressServer+' · '+(fallback==='plan' ? t.progressPlan : t.progressLot);
            control.onchange = () => {
                preference = control.value;
                try {
                    if (!key) throw new Error();
                    if (preference==='server') localStorage.removeItem(key);
                    else localStorage.setItem(key,preference);
                } catch { touch.say(t.progressTemporary); }
                renderChat();
            };
        }
        return preference==='server' ? fallback : preference;
    }

    function project(chat,history) {
        const byPlan = level()==='plan';
        const groups = new Map(), membership = new Map(), previous = new Map(), closures = new Map();
        for (const row of history.querySelectorAll('article.lotProgress')) {
            if (row.lotGroup?.chat===chat) previous.set(row.lotGroup.key,row);
        }
        for (const item of chat.history) {
            const lot = subject(item);
            if (item.observed || !item.id || typeof item.text!=='string' || typeof lot?.name!=='string' || !stage(item).state
                || !lot.name.trim() || !/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/.test(lot.id)) continue;
            const opening = item.replyTo || item.id;
            const keyFor = id=>JSON.stringify([chat.historyScope,item.earlier || chat.point.id,item.direction,opening,id]);
            const key = keyFor(byPlan ? null : lot.id);
            if (!byPlan && lot.completed_lot_id) closures.set(keyFor(lot.completed_lot_id),item);
            if (!groups.has(key)) groups.set(key,{key,opening,byPlan,chat,reports:new Map(),row:previous.get(key)});
            const group = groups.get(key);
            if (!group.reports.has(item.id)) {
                group.reports.set(item.id,item);
                group.latest = item;
            }
            membership.set(item,group);
        }
        for (const [key,item] of closures) {
            const completed = groups.get(key);
            if (completed) completed.closure = item;
        }
        return membership;
    }

    function current(group, job) {
        const {chat,opening,latest} = group;
        return chat===active && !blocked && !latest.earlier && !chat.point.archived_at
            && job?.id===opening && job.report_id===latest.id
            && (!job.lot || job.lot.id===subject(latest).id);
    }

    // Keep source messages immutable for detail, quoting and receipt controls.
    function subject(item) {
        if (item.operation?.short && item.replyTo) return {id:item.replyTo,name:item.operation.title};
        return item.operation?.lot;
    }

    function title(group, item) {
        const lot = subject(item);
        if (item.operation.short) return lot.name;
        if (!group.byPlan) return lot.position ? lot.position+'/'+lot.total+' · '+lot.name : lot.name;
        const {chat,opening} = group;
        if (!item.earlier && chat.ongoing?.id===opening) return chat.ongoing.title;
        const answer = chat.history.find(row=>row.id===opening && row.earlier===item.earlier && row.decision);
        return group.reports.get(opening)?.operation.title || (answer && questionBoard.summary(answer,chat.history)) || t.progressLevel;
    }

    function stateLabel(state) {
        return {running:t.workRunning,waiting:t.workWaiting,blocked:t.workBlocked,completed:t.workCompleted,
            cancelled:t.workCancelled,failed:t.workFailed}[state];
    }

    function stage(item) {
        const report = item.operation;
        const state = stateLabel(report.state);
        const label = [report.state==='running' && report.label ? null : state,report.label,
            Number.isInteger(report.percent) ? report.percent+' %' : null].filter(Boolean).join(' · ');
        return {state,label};
    }

    function distinct(parts) {
        const seen = new Set();
        return parts.filter(part=>{
            if (!part) return false;
            const key = part.normalize().trim().replace(/\s+/g,' ').toLowerCase();
            if (seen.has(key)) return false;
            seen.add(key);
            return true;
        });
    }

    function paint(group, activity) {
        const {row,latest} = group;
        const summary = current(group,activity?.job) ? activity : null;
        const lot = subject(latest);
        const detailed = !group.byPlan && !!lot.state;
        const open = !latest.earlier && group.chat.ongoing?.id===group.opening;
        const explicit = group.closure ? 'completed' : lot.state;
        const pending = ['waiting','blocked','running'].includes(explicit || latest.operation.state);
        const missing = !group.byPlan && !open && pending;
        const parallel = detailed && open && !summary && pending;
        const past = !detailed && !group.byPlan && !summary && pending;
        const state = missing || past ? 'past' : detailed ? explicit
            : summary?.mode==='waiting' && latest.operation.state==='running' ? 'waiting' : latest.operation.state;
        const heading = title(group,latest);
        const status = missing && detailed ? t.lotUnconfirmed : past ? t.lotPrevious
            : parallel && state==='running' ? t.lotParallel : stateLabel(state);
        const reason = past ? stateLabel(latest.operation.state) : detailed ? (missing ? null : lot.phase)
            : summary ? summary.reason : latest.operation.label;
        const percent = group.closure?.operation.percent ?? (summary ? summary.percent : latest.operation.percent);
        const total = Number.isInteger(percent) ? t.workTotal.replace('{percent}',String(percent)) : '';
        const parts = distinct([heading,(detailed || state==='blocked' || (!summary && state!=='running')) && status,reason,summary?.notice]);
        const caption = parts.slice(1).join(' · ') || distinct([heading,status]).slice(1).join('');
        const at = (group.closure || latest).acceptedAt;
        const time = new Date(at).toLocaleTimeString(document.documentElement.lang,
            {hour:'2-digit',minute:'2-digit',hourCycle:'h23'});
        const live = !!summary && !summary.job.pending && group.chat.authorized && navigator.onLine;
        const review = live && pendingRequest(group.chat) && canWrite(group.chat.point);
        const button = row.querySelector('.lotStep');
        row.dataset.workState = state;
        // A plan has one latest report, but each explicitly running lot owns its arc.
        const animate = state==='running' && activity?.mode==='running' && group.chat.authorized
            && navigator.onLine && !blocked && !activity.job?.pending
            && (live || (parallel && activity.job?.id===group.opening));
        row.classList.toggle('lotLive',!!animate);
        const name = distinct([heading,status,reason,summary?.notice,total,time]).join(' · ');
        if (button.getAttribute('aria-label')===name && button.querySelector('time')?.dateTime===at
            && !!button.querySelector('.lotNext')===!!review) return;
        const symbol = {running:'lotRunning',waiting:'pause',blocked:'pause',completed:'lotCompleted',failed:'dismiss',cancelled:'dismiss',past:'details'}[state];
        const lines = element('span','');
        lines.append(element('strong',heading),element('span',caption));
        const stamp = element('time',time);
        stamp.dateTime = at;
        button.setAttribute('aria-label',name);
        const facts = element('small','');
        facts.append(stamp,total);
        button.replaceChildren(touch.icon(symbol),lines,facts);
        if (review) {
            const next = touch.icon('details');
            next.classList.add('lotNext');
            button.append(next);
        }
    }

    function row(group,summary) {
        if (!group.row) {
            const article = group.row = element('article','','lotProgress');
            const button = element('button','','lotStep');
            button.type = 'button';
            button.setAttribute('aria-haspopup','dialog');
            button.onclick = () => {
                const {chat,latest,reports} = article.lotGroup;
                if (blocked || active!==chat || !article.isConnected) return;
                messageView.report(reports.get(chat.highlight?.id) || latest,chat,article);
            };
            article.append(button);
            article.tabIndex = -1;
        }
        group.row.lotGroup = group;
        group.row.querySelector('.sessionBoundary')?.remove();
        paint(group,summary);
        return group.row;
    }

    function details(dialog,bubble,item,chat,body) {
        const group = bubble.lotGroup;
        dialog.append(element('strong',subject(item).name,'lotHeading'),element('p',stage(item).label));
        if (item.operation.lot?.state) dialog.append(element('p',stateLabel(item.operation.lot.state)));
        if (group.closure && item.id===group.latest.id) {
            dialog.append(element('p',t.workCompleted+' · '+group.closure.text));
        }
        if (group.reports.size>1) {
            const select = element('select','','lotReports');
            select.setAttribute('aria-label',t.progressReports);
            let index = 0;
            for (const report of group.reports.values()) {
                const option = element('option',(++index)+' · '+stage(report).label);
                option.value = report.id;
                option.selected = report.id===item.id;
                select.append(option);
            }
            select.onchange = () => {
                const selected = bubble.lotGroup.reports.get(select.value);
                if (selected && !blocked && active===chat) messageView.report(selected,chat,bubble,true);
            };
            dialog.append(select);
        }
        dialog.append(body);
        const button = element('button','','lotAction');
        button.type = 'button';
        dialog.append(button);
        const visit = chat.visit;
        const intent = () => {
            const shown = bubble.lotGroup;
            if (shown.latest.id!==item.id || visit!==chat.visit || !bubble.isConnected || !chat.authorized
                || !current(shown,chat.ongoing) || chat.ongoing.pending || !navigator.onLine
                || !canWrite(chat.point) || recovery.pending(chat)) return null;
            return pendingRequest(chat) ? 'reviewRequest' : 'askProgress';
        };
        // A refresh may withdraw a control. Never replace a review under the user's finger with a send.
        const request = intent();
        if (request) button.textContent = t[request];
        button.refresh = () => {
            if (!request || intent()!==request) button.hidden = true;
        };
        button.onclick = () => {
            if (button.hidden || !dialog.open || !button.isConnected || intent()!==request) return;
            dialog.close();
            if (request==='reviewRequest') reviewRequest(chat);
            else outbox.askProgress(chat,group.opening);
        };
        button.refresh();
    }

    function refresh(chat,summary) {
        const dialog = $('#messageOptions');
        if (dialog.open) dialog.querySelector('.lotAction')?.refresh();
        if (active!==chat) return false;
        let found = false;
        for (const row of $('#history').querySelectorAll('.lotProgress')) {
            const group = row.lotGroup;
            if (!group || group.chat!==chat) continue;
            const selected = current(group,summary?.job);
            if (selected || row.classList.contains('lotLive') || group.opening===chat.ongoing?.id)
                paint(group,summary);
            if (selected) found = true;
        }
        return found;
    }
    return {project,row,stage,details,refresh};
})();
