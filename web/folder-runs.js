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
        if ((type === 'text' || type === 'search') && window.voiceFields) {
            label.htmlFor = input.id = 'filter-'+crypto.randomUUID();
            const row = voiceFields.wrap(input,title);
            row.prepend(label);
            parent.append(row);
            return input;
        }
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
    const hiddenNames = field(form, t.runHidden, 'checkbox');
    const permission = element('small');
    hiddenNames.parentElement.className = 'runHidden';
    form.append(permission);
    const start = button(t.runStart, () => {
        const choice = selected();
        if (!choice?.available || !canStart || (hiddenNames.checked && !choice.hidden_names)) return;
        const input = {offer_id:choice.id, revision:choice.revision, kind:kind.value};
        if (hiddenNames.checked) input.hidden_names = true;
        submit('request', input);
    });
    start.className = 'runPrimary';
    form.append(start);
    offer.addEventListener('change', () => { hiddenNames.checked = false; controls(); });
    for (const input of [offer,kind,hiddenNames]) input.addEventListener('change',()=>{ if (current) open(null); });
    offer.addEventListener('blur', () => drawOffers());

    // Keep an effectful action separate from the read-only inspection selector.
    const launcher = element('section','','agentLaunch');
    launcher.hidden = true;
    form.after(launcher);
    launcher.append(element('h2',t.runLaunch));
    const destination = field(launcher,t.runDestination,'select');
    const rule = element('small');
    const launch = button(t.runStartAgent,()=>{
        const choice = chosenAgent();
        if (canStart && choice?.available) submit('request',{offer_id:choice.id,revision:choice.revision,kind:'agent'});
    });
    launch.className = 'runPrimary';
    launcher.append(rule,launch);
    destination.addEventListener('change',controls);
    destination.addEventListener('blur',drawOffers);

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

    // Keep the search input mounted through paging and background updates.
    const heading = element('div','','runDetails'), results = element('div','','runResults');
    receipt.append(heading);
    const search = field(receipt,t.runSearch,'search');
    search.maxLength = 120;
    search.autocomplete = 'off';
    search.parentElement.hidden = true;
    receipt.append(results);
    let searchTimer;
    search.addEventListener('input',()=>{
        clearTimeout(searchTimer);
        pages.length = 0;
        lastDetail = null;
        results.textContent = t.loading;
        ++serial;
        searchTimer = setTimeout(()=>{ searchTimer = null; invalidate(); },200);
    });

    let server = '', folder = '', offers = [], query = {}, current = '', batch = [];
    let lastOffers, lastAgents, lastRows, lastDetail, intent, reading, writing = false, serial = 0;
    let live = false, wasOpen = false;
    let joining = null;
    // Keep only the receipt key in this view. The displayed address is never
    // persisted or revived from a list, a write response or an old grant.
    const receiptKey = typeof scope === 'string' && scope ? 'sohub-launch-'+scope : null;
    function rememberAgent(id) {
        if (!receiptKey) return;
        try {
            if (id) sessionStorage.setItem(receiptKey,id);
            else sessionStorage.removeItem(receiptKey);
        } catch { /* The in-memory receipt still survives a wake. */ }
    }
    function recalledAgent() {
        if (!receiptKey) return '';
        try {
            const id = sessionStorage.getItem(receiptKey);
            return /^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/.test(id) ? id : '';
        } catch { return ''; }
    }
    const visible = () => !blocked && !document.hidden && view === 'contacts' && !active && place.open && !place.hidden;
    const selected = () => offers.find(item => !item.contract && item.id===offer.value);
    const isAgent = item=>item.contract==='agent.start.v1' && item.agent && ['target','group'].includes(item.scope);
    const agentInScope = item=>isAgent(item) && (!folder || folder===item.folder)
        && (!server || item.scope!=='target' || server===item.server);
    const chosenAgent = ()=>offers.find(item=>agentInScope(item) && item.id===destination.value
        && item.revision===destination.selectedOptions[0]?.dataset.revision);
    const locations = () => offers.map(item => ({server:item.scope === 'target' ? item.server : '', project:item.folder}));
    function controls() {
        const busy = !live || !!intent || writing || !!joining || !navigator.onLine;
        start.disabled = busy || !selected()?.available || offer.selectedOptions[0]?.disabled;
        offer.disabled = kind.disabled = !!intent;
        const allowed = selected()?.hidden_names===true;
        if (!allowed) hiddenNames.checked=false;
        hiddenNames.disabled = !allowed || !!intent;
        permission.textContent = allowed ? t.runNamesOnly : t.runHiddenDenied;
        const agent = chosenAgent();
        destination.disabled = !!intent;
        launch.disabled = busy || !agent?.available || !!destination.selectedOptions[0]?.disabled;
        rule.textContent = !agent ? t.runOneHost : !agent.available ? t.runUnavailable
            : agent.scope==='group' ? t.runPreviewHost+' '+agent.server+'. '+t.runReceiptHost
                : t.runOnlyHost+' '+agent.server;
        for (const node of receipt.querySelectorAll('[data-response]')) node.disabled = busy;
        for (const node of heading.querySelectorAll('[data-enter]')) node.disabled = busy;
    }

    function drawOffers() {
        const agents = offers.filter(agentInScope);
        const versions = JSON.stringify(agents);
        launcher.hidden = !canStart || !agents.length;
        if (versions!==lastAgents && document.activeElement!==destination) {
            lastAgents = versions;
            const before = chosenAgent();
            destination.replaceChildren(new Option(t.runChooseHost,''),...agents.map(item=>{
                const target = item.scope==='target' ? item.server : t.runFirst+' · '+item.group;
                const option = new Option([item.agent,item.folder,target,!item.available && t.runUnavailable].filter(Boolean).join(' · '),item.id);
                option.dataset.revision = item.revision;
                option.disabled = !item.available;
                return option;
            }));
            destination.value = before?.id || '';
        }
        const options = offers.filter(item => !item.contract && (!folder || folder === item.folder)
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
        results.textContent = current ? t.loading : '';
        invalidate();
    }
    function open(item, accepted = []) {
        if (notice.textContent===t.runCannotJoin) notice.textContent='';
        clearTimeout(searchTimer);
        searchTimer = null;
        search.value = '';
        search.parentElement.hidden = true;
        heading.replaceChildren();
        batch = accepted;
        pages.length = 0;
        current = item?.id || '';
        rememberAgent(item?.kind==='agent' ? current : '');
        reloadOutput();
        if (item) {
            drawDetail(item);
            if (visible()) receipt.scrollIntoView({block:'nearest'});
        }
    }
    function title(item) {
        if (item.kind==='agent') return [item.agent,item.folder,item.server].join(' · ');
        return [types[item.kind], item.folder, item.server, item.hidden_names && t.runIncludingHidden].filter(Boolean).join(' · ');
    }
    function summary(item) {
        const date = new Date(item.created_at).toLocaleString(document.documentElement.lang || undefined,
            {dateStyle:'short',timeStyle:'short'});
        const state = item.kind==='agent' && item.state==='completed' ? t.runStarted : states[item.state] || t.runUnknown;
        return [state, item.author, date].join(' · ');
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
    function output(item, lines, next) {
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
        if (item.state==='completed' && (!lines.length || (item.answer==='yes' && text==='Files: 0'))) {
            const empty = element('p',search.value.trim() ? t.runNoMatch : t.runEmpty);
            empty.setAttribute('role','status');
            results.append(empty);
        }
        if (text) results.append(field, row(button(t.runCopy, () => copy(text)),
            button(t.runSelection, () => copy(text.slice(field.selectionStart, field.selectionEnd)))));
        results.append(outputNav(next));
    }
    async function joinAgent(item, node) {
        if (joining || !live || !visible() || current!==item.id || !navigator.onLine) return;
        const epoch=startRead(), mark=++serial;
        joining=node;
        node.textContent=t.runChecking;
        controls();
        const valid=()=>mark===serial && current===item.id && node.isConnected && visible()
            && navigator.onLine && !lateRead(epoch);
        try {
            const point=await currentSession(item.ready_contact,valid);
            if (!valid()) return;
            if (point?.id!==item.ready_contact) throw Error();
            const result=await request('launches.list.v1?'+new URLSearchParams({run_id:item.id}));
            if (!valid()) return;
            const latest=result.items[0];
            if (latest?.id!==item.id || latest.state!=='completed' || latest.kind!=='agent'
                || latest.ready_contact!==point.id) throw Error();
            notice.textContent='';
            select(point);
        } catch (error) {
            if (!valid()) return;
            if ([403,404].includes(error.status)) open(null);
            else clearPresence();
            notice.textContent=t.runCannotJoin;
        } finally {
            joining=null;
            if (node.isConnected) node.textContent=t.runJoin;
            controls();
            if (mark!==serial) void refresh();
        }
    }
    function clearPresence() {
        lastDetail=null;
        heading.querySelector('[data-enter]')?.remove();
        const status=heading.querySelector('[data-presence]');
        if (status) status.textContent=t.runNoPresence;
    }
    function drawDetail(item, lines, next) {
        if (notice.textContent===t.runCannotJoin) notice.textContent='';
        const signature = JSON.stringify([item,lines,next,batch,search.value]);
        if (signature === lastDetail) return;
        lastDetail = signature;
        const progress = element('progress');
        progress.max = 100;
        progress.value = item.percent;
        progress.setAttribute('aria-label', t.runStatus);
        const close = button(t.close, () => open(null));
        heading.replaceChildren(row(element('small', batch.length ? t.runAccepted : t.runActivity),close),
            element('h2',title(item)), element('small',summary(item)), row(progress, element('span',item.percent+'%')));
        if (item.kind==='agent') {
            if (item.state==='completed') {
                const status=element('p',item.ready_contact ? t.runPresent : t.runNoPresence);
                status.dataset.presence='';
                heading.append(status);
                if (item.ready_contact) {
                    const join=button(t.runJoin,()=>void joinAgent(item,join));
                    join.dataset.enter='';
                    join.className='runPrimary';
                    heading.append(join);
                }
            }
            if (item.state==='unknown') heading.append(element('p',t.runStartUnknown));
            if (item.state==='failed') heading.append(element('p',t.runStartFailed));
            search.parentElement.hidden = true;
            results.replaceChildren();
            return controls();
        }
        if (item.question) heading.append(element('p', item.question === 'include_count' ? t.runCount : item.question, 'runQuestion'));
        if (item.answer) heading.append(element('strong', item.answer === 'yes' ? t.runYes : t.runNo));
        if (item.state==='failed') heading.append(element('p',t.runCannotList));
        if (canAnswer) {
            if (item.state === 'waiting' && item.question && !item.answer) {
                heading.append(row(response(item,'yes',t.runYes), response(item,'no',t.runNo)));
            }
            if (['recorded','running','waiting'].includes(item.state)) heading.append(response(item,'stop',t.runStop));
            if (item.retryable) heading.append(response(item,'retry',t.runRetry));
        }
        search.parentElement.hidden = item.state!=='completed';
        results.replaceChildren();
        if (lines) output(item, lines, next);
        for (const sibling of batch) {
            if (sibling.id !== current) results.append(button(title(sibling), () => open(sibling,batch)));
        }
        controls();
    }

    // Only the current filters and result page can accept a read. Never replay a
    // response against the revision returned by a later read.
    function invalidate() {
        ++serial;
        live = false;
        if (!visible()) clearPresence();
        controls();
        void refresh();
    }
    async function refresh() {
        if (reading || writing || joining || searchTimer || !visible() || !navigator.onLine || Date.now() < retryAt) return;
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
            if (!current && !server && !folder) {
                current=recalledAgent();
                if (current) {
                    receipt.hidden=false;
                    heading.textContent=t.loading;
                }
            }
            if (current) {
                detailRead = true;
                const detail = new URLSearchParams({run_id:current});
                if (search.value.trim()) detail.set('name',search.value.trim());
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
            if (current && [403,404].includes(error.status)) {
                open(null);
                notice.textContent = t.runDenied;
            } else if (detailRead && [400,422].includes(error.status)) {
                open(null);
                notice.textContent = t.runMissing;
            } else {
                live = false;
                clearPresence();
                warning.textContent = [403,404].includes(error.status) ? t.runDenied
                    : [400,422].includes(error.status) ? t.runInvalid : t.unreachable;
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
            destination.value = '';
            hiddenNames.checked = false;
            if (!intent) {
                open(null);
            }
            filter();
            drawOffers();
        }
        if (wasOpen !== visible()) {
            wasOpen = visible();
            invalidate();
        }
    }
    // The session drawer borrows the directory while this panel cannot refresh.
    // Remove names and their copy action before navigation, then verify access
    // again on return, even if the same folder and receipt are still selected.
    function conceal() {
        ++serial;
        live = false;
        clearPresence();
        results.replaceChildren();
        controls();
    }
    document.addEventListener('sohub-navigating', () => {
        conceal();
        queueMicrotask(() => {
            root.hidden = !!active;
            if (!active) invalidate();
        });
    });
    const resume = () => {
        conceal();
        if (!document.hidden) void refresh();
    };
    document.addEventListener('freeze',conceal);
    document.addEventListener('visibilitychange', resume);
    document.addEventListener('resume', resume);
    window.addEventListener('offline', () => { clearPresence(); warning.textContent = t.offlineMessage; invalidate(); });
    window.addEventListener('online', resume);
    window.addEventListener('pageshow', resume);
    window.setInterval(() => void refresh(), 5000);
    // scope.js signals navigation immediately before the common cleanup.
    // A real access loss must also discard the tab's opaque receipt key.
    let suspending=false;
    document.addEventListener('sohub-suspending',()=>{ suspending=true; },{once:true});
    document.addEventListener('sohub-ended', () => {
        if (!suspending) rememberAgent('');
        clearTimeout(searchTimer);
        intent = null;
        root.remove();
    });
    return {locations, show};
}
