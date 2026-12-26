// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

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
    const percent = value => new Intl.NumberFormat(lang, {style: 'percent', maximumFractionDigits: 1}).format(value / 100);
    const period = minutes => minutes >= 1440 ? fill(copy.quotaDays, Math.round(minutes / 1440)) : fill(copy.quotaHours, Math.round(minutes / 60));
    const now = () => (Date.now() + offset) / 1000;
    const renewed = row => Boolean(row.renews) && row.renews <= now();
    // A reading kept on screen grows old even when no new answer arrives.
    const aged = () => readings.map(row => ({...row, known: row.known && now() - row.observed <= fresh && !renewed(row)}));
    // A recent reading can be unknown only because its window has renewed since.
    const old = row => !row.known && (now() - row.observed > fresh || !renewed(row));
    const windowKey = row => [row.provider, row.account, row.minutes].join('/');
    const warningText = row => {
        const name = (names[row.provider] || row.provider), read = fill(copy.quotaRead, time(row.observed));
        if (row.known) return [fill(copy.quotaAlert, name, percent(row.remaining), period(row.minutes)), row.account, read].join(' · ');
        return [name, row.account, period(row.minutes), copy.quotaUnknown, fill(copy.quotaLast, percent(row.remaining)), read,
            old(row) ? '' : fill(copy.quotaRenewed, time(row.renews))].filter(Boolean).join(' · ');
    };

    function draw(rows) {
        if (!card) return;
        const snapshot = JSON.stringify(rows);
        if (snapshot === last) return;
        last = snapshot;
        const list = card.querySelector('.quotaList');
        const groups = Map.groupBy(rows, row => row.provider + '\u0000' + row.account);
        list.replaceChildren(...[...groups.values()].map(group => {
            const [first] = group, box = node('section');
            const stale = group.some(old);
            const head = node('div', '', 'quotaRow');
            head.append(node('h3', (names[first.provider] || first.provider) + ' · ' + first.account),
                node('small', fill(stale ? copy.quotaOld : copy.quotaRead, time(first.observed)), stale ? 'quotaOld' : ''));
            box.append(head);
            if (stale) box.append(node('small', copy.quotaStale, 'quotaOld'));
            for (const row of group) {
                const line = node('div', '', 'quotaRow');
                line.append(node('span', period(row.minutes)),
                    node('strong', row.known ? fill(copy.quotaLeft, percent(row.remaining)) : copy.quotaUnknown));
                const bar = node('div', '', 'quotaBar'), level = node('i');
                bar.setAttribute('aria-hidden', 'true');
                level.style.width = (row.known ? row.remaining : 100) + '%';
                if (!row.known) bar.dataset.level = 'unknown';
                if (row.known && row.remaining <= 20) bar.dataset.level = row.remaining <= 5 ? 'low' : 'short';
                bar.append(level);
                const detail = [row.known ? '' : fill(copy.quotaLast, percent(row.remaining)),
                    row.renews ? fill(renewed(row) ? copy.quotaRenewed : copy.quotaRenews, time(row.renews)) : copy.quotaNoRenewal];
                box.append(line, bar, node('small', detail.filter(Boolean).join(' · ')));
            }
            box.append(node('small', fill(copy.quotaResets, first.resets ?? copy.quotaUnknownCount)));
            return box;
        }));
        card.querySelector('.quotaEmpty').hidden = rows.length > 0;
    }

    // The client of the open conversation, an empty name when unknown, or null outside a conversation.
    function conversation() {
        const chat = document.querySelector('#conversation');
        if (!chat || chat.hidden || typeof active === 'undefined' || !active) return null;
        return (active.point.activity?.client || '').toLowerCase();
    }
    document.addEventListener('sohub-contact', () => {
        const notice = document.querySelector('#quotaNotice');
        if (notice && conversation() !== null && notice.dataset.provider !== conversation()) notice.remove();
        else void read();
    });

    const chat = document.querySelector('#conversation');
    if (chat) new MutationObserver(() => {
        const notice = document.querySelector('#conversation #quotaNotice');
        if (notice && chat.hidden) document.querySelector('#searchBox')?.before(notice);
    }).observe(chat, {attributes: true, attributeFilter: ['hidden']});

    // One notice per threshold and renewal period on this device, even across pages.
    function announce(rows) {
        let done;
        try { done = JSON.parse(localStorage.getItem(seen)) || {}; } catch { done = {}; }
        const current = {};
        let urgent;
        // Inside a conversation only its own client matters. The others wait for the list.
        const client = conversation();
        for (const row of rows) {
            if (!row.known || !row.threshold) continue;
            if (client !== null && row.provider !== client) {
                const kept = [row.provider, row.account, row.minutes, Math.round(row.renews / 7200)].join('/');
                if (done[kept] !== undefined) current[kept] = done[kept];
                continue;
            }
            const key = [row.provider, row.account, row.minutes, Math.round(row.renews / 7200)].join('/');
            current[key] = Math.min(row.threshold, done[key] ?? 100);
            if (row.threshold < (done[key] ?? 100) && (!urgent || row.remaining < urgent.remaining)) urgent = row;
        }
        if (!urgent || document.querySelector('dialog[open]')) return;
        try { localStorage.setItem(seen, JSON.stringify(current)); } catch { /* The next page can repeat it. */ }
        document.querySelector('#quotaNotice')?.remove();
        const notice = node('aside', '', 'quotaNotice'), text = node('a', warningText(urgent));
        const close = node('button', '×');
        notice.id = 'quotaNotice';
        notice.dataset.provider = urgent.provider;
        notice.dataset.window = windowKey(urgent);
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
    function show() {
        const rows = aged();
        draw(rows);
        const notice = document.querySelector('#quotaNotice');
        if (!notice) return rows;
        const row = rows.find(item => windowKey(item) === notice.dataset.window);
        if (!row || (row.known && !row.threshold)) notice.remove();
        else {
            const link = notice.querySelector('a'), text = warningText(row);
            if (link.textContent !== text) link.textContent = text;
        }
        return rows;
    }

    async function read() {
        if (ended || document.hidden) return;
        if (readings.length) show();
        if (!navigator.onLine) return;
        try {
            const response = await fetch('/app/quota', {headers: {'X-SoHub-View': scope}, cache: 'no-store',
                redirect: 'error', signal: AbortSignal.timeout(6000)});
            if (ended || response.status !== 200) return;
            const date = Date.parse(response.headers.get('Date'));
            offset = Number.isFinite(date) && Math.abs(date - Date.now()) > 2000 ? date - Date.now() : 0;
            ({readings} = await response.json());
            announce(show());
        } catch { /* The last reading stays, and ages above. */ }
    }
    document.addEventListener('sohub-ended', () => {
        ended = true;
        document.querySelector('#quotaNotice')?.remove();
        // Leaving or reloading the page also ends it. Only a real sign-out forgets the alerts.
        if (!leaving) try { localStorage.removeItem(seen); } catch {}
    });
    document.addEventListener('sohub-suspending', () => { leaving = true; }, true);
    window.addEventListener('pageshow', () => { leaving = false; });
    document.addEventListener('visibilitychange', read);
    setInterval(read, 120000);
    void read();
})();
