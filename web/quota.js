// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// Only the local reader uses the server label as an account. Identical
// provider and server strings on a workstation do not identify that account.
function sharedQuotaWindows(point, rows) {
    if (!sessionActive(point) || workstationChannel(point)) return [];
    const provider = point.activity?.client?.toLowerCase();
    const server = point.activity?.server?.toLowerCase();
    if (!provider || !server) return [];
    const matched = rows.filter(row => row.provider === provider);
    return new Set(matched.map(row=>row.account)).size === 1 &&
        matched[0].account.toLowerCase() === server ? matched : [];
}

// Remaining provider capacity, for the signed-in person only. A missing, old or renewed
// reading is unknown, never zero. Providers and accounts always stay separate.
(() => {
    const {scope} = document.body.dataset;
    const card = document.querySelector('#quota');
    if (!scope) return;
    const copy = JSON.parse(document.body.dataset.copy);
    const seen = 'sohub.quota.v1/' + scope;
    const names = {claude: 'Claude', codex: 'Codex'};
    const lang = document.documentElement.lang;
    // Same age as the server's Quota::FRESH.
    const fresh = 1500;
    let ended = false, leaving = false, last = '', readings = [], offset = 0;
    const node = (tag, text = '', className = '') => {
        const item = document.createElement(tag);
        item.textContent = text;
        if (className) item.className = className;
        return item;
    };
    const fill = (text, ...values) => { let i = 0; return text.replace(/%s/g, () => values[i++] ?? ''); };
    const time = seconds => new Date(seconds * 1000).toLocaleString(lang, {weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit'});
    const format = new Intl.NumberFormat(lang, {style: 'percent', maximumFractionDigits: 1});
    const percent = value => value > 0 && value < 0.1 ? '< ' + format.format(0.001) : format.format(value / 100);
    const period = minutes => minutes >= 1440 ? fill(copy.quotaDays, Math.round(minutes / 1440)) : fill(copy.quotaHours, Math.round(minutes / 60));
    const now = () => (Date.now() + offset) / 1000;
    const renewed = row => Boolean(row.renews) && row.renews <= now();
    // A reading kept on screen grows old even when no new answer arrives.
    const aged = () => readings.map(row => ({...row, known: row.known && now() - row.observed <= fresh && !renewed(row)}));
    const old = row => now() - row.observed > fresh;
    const renewal = row => row.renews ? fill(renewed(row) ? copy.quotaRenewed : copy.quotaRenews, time(row.renews)) : copy.quotaNoRenewal;
    const left = row => row.known ? fill(row.remaining === 0 ? copy.quotaExhausted : copy.quotaLeft, percent(row.remaining)) : copy.quotaUnknown;
    const windowKey = row => [row.provider, row.account, row.minutes].join('/');
    const warningText = row => {
        const name = names[row.provider] || row.provider, read = fill(old(row) ? copy.quotaOld : copy.quotaRead, time(row.observed));
        if (row.known && row.remaining > 0) return fill(copy.quotaAlert, name, percent(row.remaining), period(row.minutes));
        return [name, left(row), !row.known && (renewed(row) ? renewal(row) : read)].filter(Boolean).join(' · ');
    };

    function appendWindows(box, group, header = box) {
        const first = group[0], stale = group.every(old);
        const sharedTime = group.every(row => row.observed === first.observed);
        if (sharedTime) header.append(node('small', fill(stale ? copy.quotaOld : copy.quotaRead, time(first.observed)), stale ? 'quotaOld' : ''));
        if (stale) box.append(node('small', copy.quotaStale, 'quotaOld'));
        for (const row of group) {
            const line = node('div', '', 'quotaRow');
            line.append(node('span', period(row.minutes)), node('strong', left(row)));
            const bar = node('div', '', 'quotaBar'), level = node('i');
            bar.setAttribute('aria-hidden', 'true');
            level.style.width = (row.known ? row.remaining : 100) + '%';
            if (!row.known) bar.dataset.level = 'unknown';
            if (row.known && row.remaining <= 20) bar.dataset.level = row.remaining <= 5 ? 'low' : 'short';
            bar.append(level);
            const detail = [row.known ? '' : fill(copy.quotaLast, percent(row.remaining)), renewal(row)];
            if (!sharedTime) detail.unshift(fill(old(row) ? copy.quotaOld : copy.quotaRead, time(row.observed)));
            box.append(line, bar, node('small', detail.filter(Boolean).join(' · ')));
        }
    }

    const gauge = document.querySelector('#quotaGauge');
    const session = document.querySelector('#sessionQuota');
    // Outside a conversation the person's global thresholds still apply.
    function visibleReadings(rows) {
        const point = conversation();
        return point ? sharedQuotaWindows(point,rows) : rows;
    }

    let displayed;
    function drawSession(rows) {
        if (!gauge || !session || ended) return;
        const point = conversation();
        const client = point?.activity?.client?.toLowerCase();
        const provider = sessionActive(point) && Object.hasOwn(names,client) ? client : null;
        const remote = point && workstationChannel(point);
        const windows = sharedQuotaWindows(point,rows);
        const snapshot = JSON.stringify([point?.id,provider,remote,point?.session_until,point?.archived_at,
            windows.map(row=>[row,old(row),renewed(row)])]);
        if (snapshot === displayed) return;
        displayed = snapshot;
        gauge.hidden = !provider;
        session.hidden = !point?.session_until || !!point.archived_at;
        document.querySelector('#sessionChevron').toggleAttribute('hidden',!!provider);
        const list = session.querySelector('.quotaList');
        list.replaceChildren();
        const known = windows.length && windows.every(row => row.known && Number.isFinite(row.remaining)
            && row.remaining >= 0 && row.remaining <= 100);
        const limiting = known && windows.reduce((a,b)=>a.remaining <= b.remaining ? a : b);
        const remaining = limiting ? limiting.remaining : null;
        const digits = gauge.querySelector('b');
        digits.textContent = remaining === null ? '–' : remaining === 0 ? '×' :
            remaining < 1 ? '<1' : String(Math.floor(remaining));
        digits.classList.toggle('exhausted',remaining === 0);
        digits.classList.toggle('full',remaining === 100);
        gauge.dataset.level = !limiting ? 'unknown' : remaining <= 5 ? 'low' : remaining <= 20 ? 'short' : 'normal';
        gauge.querySelector('circle+circle').setAttribute('stroke-dasharray',(remaining ?? 0)+' 100');
        gauge.setAttribute('aria-label',[copy.quotaShared,limiting ? left(limiting) : copy.quotaUnknown,
            limiting && period(limiting.minutes)].filter(Boolean).join(' · '));
        if (session.hidden) return;
        if (!windows.length) {
            list.append(node('small',remote ? copy.quotaChannel : copy.quotaUnknown));
            return;
        }
        list.append(node('small',names[provider]+' · '+windows[0].account));
        appendWindows(list, windows);
    }

    function draw(rows) {
        if (!card) return;
        const snapshot = JSON.stringify(rows.map(row => [row,old(row),renewed(row)]));
        if (snapshot === last) return;
        last = snapshot;
        const list = card.querySelector('.quotaList');
        const groups = Map.groupBy(rows, row => row.provider + '\u0000' + row.account);
        list.replaceChildren(...[...groups.values()].map(group => {
            const [first] = group, box = node('section');
            const head = node('div', '', 'quotaRow');
            head.append(node('h3', (names[first.provider] || first.provider) + ' · ' + first.account));
            box.append(head);
            appendWindows(box,group,head);
            box.append(node('small', fill(copy.quotaResets, first.resets ?? copy.quotaUnknownCount)));
            return box;
        }));
        card.querySelector('.quotaEmpty').hidden = rows.length > 0;
    }

    // The current contact, or null outside a conversation.
    function conversation() {
        const chat = document.querySelector('#conversation');
        if (!chat || chat.hidden || typeof active === 'undefined' || !active) return null;
        return active.point;
    }
    document.addEventListener('sohub-quota-identity',show);
    document.addEventListener('sohub-contact', read);

    const chat = document.querySelector('#conversation');
    if (chat) new MutationObserver(() => {
        const notice = document.querySelector('#conversation #quotaNotice');
        if (notice && chat.hidden) document.querySelector('#searchBox')?.before(notice);
    }).observe(chat, {attributes: true, attributeFilter: ['hidden']});

    // Keep the first renewal estimate as the anchor. Quota::record treats
    // changes of less than two hours as drift, including across clock buckets.
    let remembered = {};
    const alertable = row => row.known && row.threshold && row.remaining <= row.threshold;
    document.addEventListener('sohub-alert-mode',()=>{
        if (foreground.mode()!=='toast') document.querySelector('#quotaNotice')?.remove();
    });
    function announce(rows) {
        if (foreground.mode()!=='toast') return;
        if (document.querySelector('dialog[open]')) return;
        try { remembered = JSON.parse(localStorage.getItem(seen)) || remembered; } catch {}
        let urgent, period;
        for (const row of visibleReadings(rows)) {
            if (!alertable(row)) continue;
            const key = windowKey(row), previous = remembered[key];
            const same = previous && Math.abs(row.renews - previous.renews) < 7200;
            // Read old rounded keys on upgrade, without replacing an exact period.
            const prior = previous ? (same ? previous.threshold : 100)
                : remembered[key + '/' + Math.round(row.renews / 7200)] ?? 100;
            if (row.threshold < prior && (!urgent || row.remaining < urgent.remaining)) {
                urgent = row;
                period = same ? previous.renews : row.renews;
            }
        }
        if (!urgent) return;
        const open = document.querySelector('#quotaNotice');
        const visible = rows.find(row=>windowKey(row) === open?.dataset.window);
        if (visible && visible !== urgent && alertable(visible) && visible.remaining <= urgent.remaining) return;
        remembered[windowKey(urgent)] = {renews:period,threshold:urgent.threshold};
        try { localStorage.setItem(seen, JSON.stringify(remembered)); } catch { /* Keep it in memory on this page. */ }
        document.querySelector('#quotaNotice')?.remove();
        const notice = node('aside', '', 'quotaNotice'), text = node('a', warningText(urgent));
        const close = node('button', '×');
        notice.id = 'quotaNotice';
        notice.dataset.provider = urgent.provider;
        notice.dataset.window = windowKey(urgent);
        notice.dataset.threshold = urgent.threshold;
        notice.dataset.renews = period;
        notice.setAttribute('role', 'status');
        text.href = '/app/access#quota';
        close.type = 'button';
        close.setAttribute('aria-label', copy.close);
        close.onclick = () => notice.remove();
        notice.append(text, close);
        // It takes its own row above the messages or the search, instead of covering them.
        const place = document.querySelector(conversation() !== null ? '#history' : '#searchBox');
        if (place) place.before(notice);
        else document.body.append(notice);
    }

    // The card and an open warning follow the reading: never a former value presented as current.
    let expiry;
    function show() {
        clearTimeout(expiry);
        if (ended) return;
        const rows = aged();
        const stamp = now();
        const next = Math.min(...rows.flatMap(row=>[row.observed + fresh, row.renews]).filter(deadline=>deadline>stamp));
        if (next - stamp <= 120) expiry = setTimeout(show, (next - stamp) * 1000 + 1);
        draw(rows);
        drawSession(rows);
        const notice = document.querySelector('#quotaNotice');
        if (!notice) return;
        const row = visibleReadings(rows).find(item => windowKey(item) === notice.dataset.window);
        // A new threshold must win the cross-tab lock before it can appear.
        // Never silently promote an older open notice in a second tab.
        const replaced = row?.known && (!alertable(row) || row.threshold !== Number(notice.dataset.threshold)
            || Math.abs(row.renews - Number(notice.dataset.renews)) >= 7200);
        if (!row || replaced) notice.remove();
        else {
            const link = notice.querySelector('a'), text = warningText(row);
            if (link.textContent !== text) link.textContent = text;
        }
    }

    let requestId = 0;
    async function read() {
        if (ended || document.hidden) return;
        show();
        if (!navigator.onLine) return;
        const id = ++requestId;
        const current = () => !ended && !document.hidden && id === requestId;
        try {
            const response = await fetch('/app/quota', {headers: {'X-SoHub-View': scope}, cache: 'no-store',
                redirect: 'error', signal: AbortSignal.timeout(6000)});
            if (!current()) return;
            if ([401,403].includes(response.status)) {
                readings = [];
                show();
                return;
            }
            if (response.status !== 200) return;
            const result = await response.json();
            if (!current()) return;
            const date = Date.parse(response.headers.get('Date'));
            offset = Number.isFinite(date) && Math.abs(date - Date.now()) > 2000 ? date - Date.now() : 0;
            readings = Array.isArray(result.readings) ? result.readings : [];
            show();
            // Serialize the read/mark pair between tabs of the same person.
            const alert = () => { if (current()) announce(aged()); };
            if (navigator.locks) await navigator.locks.request(seen, alert);
            else alert();
        } catch { /* The last reading stays, and ages above. */ }
    }
    document.addEventListener('sohub-ended', () => {
        ended = true;
        clearTimeout(expiry);
        readings = [];
        displayed = undefined;
        if (gauge && session) {
            gauge.hidden = session.hidden = true;
            const features = document.querySelector('#connectionFeatures');
            if (features) features.hidden = true;
            session.querySelector('.quotaList').replaceChildren();
        }
        remembered = {};
        document.querySelector('#quotaNotice')?.remove();
        // Leaving or reloading the page also ends it. Only a real sign-out forgets the alerts.
        if (!leaving) try { localStorage.removeItem(seen); } catch {}
    });
    document.addEventListener('sohub-suspending', () => { leaving = true; }, true);
    window.addEventListener('pageshow', () => { leaving = false; });
    document.addEventListener('visibilitychange', read);
    window.addEventListener('online', read);
    document.addEventListener('resume', read);
    setInterval(read, 120000);
    void read();
})();
