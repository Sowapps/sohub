// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// Offers are named server choices. A folder label never identifies an action.
function folderRuns(place, locationsChanged) {
    const canStart = rights.includes('launches.request'), canAnswer = rights.includes('launches.respond');
    const states = {
        recorded:t.runRecorded, running:t.folderActive, waiting:t.runWaiting, stop_requested:t.runStopping,
        stopped:t.folderStopped, failed:t.runFailed, completed:t.runDone, unknown:t.runUnknown
    };
    const types = {documents:t.runDocuments, images:t.runImages};
    const root = element('section', '', 'folderRuns');
    place.append(root);

    function button(label, click) {
        const node = element('button', label);
        node.type = 'button';
        node.addEventListener('click', () => {
            if (node.isConnected && !node.disabled && !blocked) click();
        });
        return node;
    }
    function field(parent, title, type = 'text') {
        const label = element('label', title);
        const input = document.createElement(type === 'select' ? 'select' : 'input');
        if (type !== 'select') input.type = type;
        label.append(input);
        parent.append(label);
        return input;
    }
    function choices(node, options) {
        for (const [value, name] of Object.entries(options)) node.add(new Option(name, value));
    }
    function row(...children) {
        const box = element('div', '', 'runRow');
        box.append(...children);
        return box;
    }
    function pager(stack, update) {
        const previous = button(t.runPrevious, () => { stack.pop(); update(); });
        const next = button(t.runNext, () => { stack.push(next.value); update(); });
        const node = row(previous, next);
        return cursor => {
            previous.disabled = !stack.length;
            next.disabled = !cursor;
            next.value = cursor || '';
            node.hidden = previous.disabled && next.disabled;
            return node;
        };
    }

    const form = element('article'), activity = element('article'), receipt = element('article');
    const notice = element('p'), warning = element('p');
    for (const node of [notice, warning]) node.setAttribute('role','status');
    root.append(form, notice, receipt, warning, activity);
    form.hidden = receipt.hidden = true;
    form.append(row(element('h2', t.runHeading), element('small', t.runReadOnly)));
    const offer = field(form, t.runInspect, 'select'), kind = field(form, t.runType, 'select');
    choices(kind, types);
    const start = button(t.runStart, () => {
        const choice = selected();
        if (choice?.available && canStart) submit('request', {offer_id:choice.id, revision:choice.revision, kind:kind.value});
    });
    start.className = 'runPrimary';
    form.append(start);
    offer.addEventListener('change', controls);
    offer.addEventListener('blur', () => drawOffers());

    const filters = element('form');
    filters.hidden = true;
    const toggle = button(t.runFilters, () => {
        filters.hidden = !filters.hidden;
        toggle.setAttribute('aria-expanded', String(!filters.hidden));
    });
    toggle.setAttribute('aria-expanded', 'false');
    const fields = {
        folder:field(filters, t.runFolder), author:field(filters, t.runAuthor),
        state:field(filters, t.runStatus, 'select'), date:field(filters, t.runDate, 'date')
    };
    choices(fields.state, {'': t.runAll, ...states});
    fields.folder.maxLength = fields.author.maxLength = 120;
    const apply = element('button', t.runApply);
    apply.type = 'submit';
    filters.append(row(button(t.placeReset, () => { filters.reset(); filter(); }), apply));
    filters.addEventListener('submit', event => { event.preventDefault(); filter(); });
    const list = element('div', '', 'runList');
    const tokens = [], pages = [];
    const historyNav = pager(tokens, reloadHistory), outputNav = pager(pages, reloadOutput);
    activity.append(row(element('h2',t.runActivity), toggle), filters, list, historyNav());

    let server = '', folder = '', offers = [], query = {}, current = '', batch = [];
    let lastOffers, lastRows, lastDetail, intent, reading, writing = false, serial = 0;
    let live = false, wasOpen = false;
    const visible = () => !blocked && !document.hidden && view === 'contacts' && !active && place.open && !place.hidden;
    const selected = () => offers.find(item => item.id === offer.value);
    const locations = () => offers.map(item => ({server:item.scope === 'target' ? item.server : '', project:item.folder}));
    function controls() {
        const busy = !live || !!intent || writing || !navigator.onLine;
        start.disabled = busy || !selected()?.available || offer.selectedOptions[0]?.disabled;
        offer.disabled = kind.disabled = !!intent;
        for (const node of receipt.querySelectorAll('[data-response]')) node.disabled = busy;
    }

    function drawOffers() {
        const options = offers.filter(item => (!folder || folder === item.folder)
            && (!server || item.scope !== 'target' || item.server === server));
        const signature = JSON.stringify(options);
        if (signature !== lastOffers && document.activeElement !== offer) {
            lastOffers = signature;
            const before = offer.value;
            offer.replaceChildren(...options.map(item => {
                const destination = item.scope === 'target' ? item.server
                    : (item.scope === 'all' ? t.runAll : t.runFirst) + ' · ' + (item.scope === 'network' ? t.runNetwork : item.group);
                const name = [item.folder, destination, !item.available && t.runUnavailable].filter(Boolean).join(' · ');
                const option = new Option(name, item.id);
                option.disabled = !item.available;
                return option;
            }));
            // A withdrawn or unavailable offer must never silently redirect a start.
            if (before && !options.some(item => item.id === before)) {
                offer.insertBefore(new Option(t.runInspect,''), offer.firstChild);
                offer.firstChild.disabled = true;
                offer.value = '';
            } else offer.value = before || options.find(item => item.available)?.id || options[0]?.id || '';
            form.hidden = !canStart || !options.length;
        }
        controls();
    }

    function filter() {
        query = {};
        for (const [name,input] of Object.entries(fields)) {
            const value = input.value.trim();
            if (value) query[name] = value;
        }
        tokens.length = 0;
        reloadHistory();
    }
    function reloadHistory() {
        lastRows = null;
        list.textContent = t.loading;
        historyNav().hidden = true;
        invalidate();
    }
    function reloadOutput() {
        lastDetail = null;
        receipt.hidden = !current;
        receipt.textContent = current ? t.loading : '';
        invalidate();
    }
    function open(item, accepted = []) {
        batch = accepted;
        pages.length = 0;
        current = item?.id || '';
        reloadOutput();
        if (item) {
            drawDetail(item);
            if (visible()) receipt.scrollIntoView({block:'nearest'});
        }
    }
    function title(item) {
        return [types[item.kind], item.folder, item.server].filter(Boolean).join(' · ');
    }
    function summary(item) {
        const date = new Date(item.created_at).toLocaleString(document.documentElement.lang || undefined,
            {dateStyle:'short',timeStyle:'short'});
        return [states[item.state] || t.runUnknown, item.author, date].join(' · ');
    }
    function entry(item, accepted) {
        const node = button(title(item), () => open(item, accepted));
        node.append(element('small', summary(item)));
        return node;
    }
    function drawHistory(result) {
        const signature = JSON.stringify([result.items, result.next]);
        if (signature === lastRows) return;
        lastRows = signature;
        list.replaceChildren(...result.items.map(item => entry(item)));
        if (!result.items.length) list.textContent = t.runNone;
        historyNav(result.next);
    }
    function response(item, action, label) {
        const node = button(label, () => submit('respond',
            {run_id:item.id, expected_revision:item.revision, action}));
        node.dataset.response = action;
        return node;
    }
    function output(lines, next) {
        const text = lines.join('\n');
        const field = element('textarea');
        field.value = text;
        field.readOnly = true;
        field.rows = Math.max(2, Math.min(9, lines.length));
        field.setAttribute('aria-label', t.runOutput);
        const copy = async value => {
            if (!value) {
                field.focus();
                return touch.say(t.runSelect);
            }
            if (!await touch.copy(value)) touch.say(t.copyHint);
        };
        if (text) receipt.append(field, row(button(t.runCopy, () => copy(text)),
            button(t.runSelection, () => copy(text.slice(field.selectionStart, field.selectionEnd)))));
        receipt.append(outputNav(next));
    }
    function drawDetail(item, lines, next) {
        const signature = JSON.stringify([item,lines,next,batch]);
        if (signature === lastDetail) return;
        lastDetail = signature;
        const progress = element('progress');
        progress.max = 100;
        progress.value = item.percent;
        progress.setAttribute('aria-label', t.runStatus);
        const close = button(t.close, () => open(null));
        receipt.replaceChildren(row(element('small', batch.length ? t.runAccepted : t.runActivity),close),
            element('h2',title(item)), element('small',summary(item)), row(progress, element('span',item.percent+'%')));
        if (item.question) receipt.append(element('p', item.question === 'include_count' ? t.runCount : item.question, 'runQuestion'));
        if (item.answer) receipt.append(element('strong', item.answer === 'yes' ? t.runYes : t.runNo));
        if (canAnswer) {
            if (item.state === 'waiting' && item.question && !item.answer) {
                receipt.append(row(response(item,'yes',t.runYes), response(item,'no',t.runNo)));
            }
            if (['recorded','running','waiting'].includes(item.state)) receipt.append(response(item,'stop',t.runStop));
            if (item.retryable) receipt.append(response(item,'retry',t.runRetry));
        }
        if (lines) output(lines, next);
        for (const sibling of batch) {
            if (sibling.id !== current) receipt.append(button(title(sibling), () => open(sibling,batch)));
        }
        controls();
    }

    // Only the current filters and result page can accept a read. Never replay a
    // response against the revision returned by a later read.
    function invalidate() {
        ++serial;
        live = false;
        controls();
        void refresh();
    }
    async function refresh() {
        if (reading || writing || !visible() || !navigator.onLine || Date.now() < retryAt) return;
        if (intent) return send();
        const mark = serial, epoch = startRead();
        const valid = () => mark === serial && visible() && !lateRead(epoch);
        reading = true;
        let detailRead = false;
        try {
            const params = new URLSearchParams(query);
            if (tokens.length) params.set('cursor', tokens.at(-1));
            const data = await request('launches.list.v1' + (params.size ? '?' + params : ''));
            if (!valid()) return;
            offers = data.offers;
            locationsChanged();
            drawOffers();
            drawHistory(data);
            if (current) {
                detailRead = true;
                const detail = new URLSearchParams({run_id:current});
                if (pages.length) detail.set('cursor', pages.at(-1));
                const page = await request('launches.list.v1?' + detail);
                if (!valid()) return;
                if (page.items[0]?.id !== current) throw Object.assign(Error(), {status:404});
                drawDetail(page.items[0], page.lines, page.next);
            }
            warning.textContent = '';
            live = true;
        } catch (error) {
            if (!valid()) return;
            if (detailRead && [400,404,422].includes(error.status)) {
                open(null);
                notice.textContent = t.runMissing;
            } else {
                live = false;
                warning.textContent = [400,422].includes(error.status) ? t.runInvalid : t.unreachable;
            }
        } finally {
            reading = false;
            controls();
            if (mark !== serial) void refresh();
        }
    }
    function submit(operation, input) {
        if (!visible() || !live || intent || !navigator.onLine) return;
        intent = {path:'launches.' + operation + '.v1', body:{input, request_id:crypto.randomUUID(),
            expires_at:new Date(Date.now()+clockOffset+120000).toISOString().replace(/\.\d+Z$/, 'Z')}};
        ++serial;
        notice.textContent = t.runChecking;
        controls();
        void send();
    }
    async function send() {
        if (writing || !intent || !visible() || Date.now() < retryAt) return;
        writing = true;
        try {
            if (Date.parse(intent.body.expires_at) <= Date.now()+clockOffset) {
                intent = null;
                notice.textContent = t.runUncertain;
                return;
            }
            const result = await request(intent.path, intent.body);
            if (blocked || !result.items?.length) throw Error();
            intent = null;
            notice.textContent = '';
            open(result.items[0], result.items);
        } catch (error) {
            // A lost receipt may hide a committed write. Keep its exact envelope
            // until acknowledged, explicitly refused or expired.
            if (error.status >= 400 && error.status < 500 && ![408,429].includes(error.status)) {
                intent = null;
                notice.textContent = t.runRefused;
            } else notice.textContent = t.runChecking;
        } finally {
            writing = false;
            live = false;
            controls();
            if (!intent) void refresh();
        }
    }
    function show(host, project) {
        const changed = server !== host || folder !== project;
        server = host;
        folder = project;
        if (changed) {
            fields.folder.value = folder;
            if (!intent) {
                current = '';
                receipt.hidden = true;
                receipt.replaceChildren();
            }
            filter();
            drawOffers();
        }
        if (wasOpen !== visible()) {
            wasOpen = visible();
            invalidate();
        }
    }
    const resume = () => invalidate();
    document.addEventListener('visibilitychange', resume);
    document.addEventListener('resume', resume);
    window.addEventListener('offline', () => { warning.textContent = t.offlineMessage; invalidate(); });
    window.addEventListener('online', resume);
    window.addEventListener('pageshow', resume);
    window.setInterval(() => void refresh(), 5000);
    document.addEventListener('sohub-ended', () => { intent = null; root.remove(); });
    return {locations, show};
}
