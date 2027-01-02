// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

const t = JSON.parse(document.body.dataset.copy);
const rights = JSON.parse(document.body.dataset.operations);
const scope = document.body.dataset.scope;
const sections = document.querySelector('#sections');
const adminSections = document.querySelector('#adminSections');
const feedback = document.querySelector('#feedback');
const dialog = document.querySelector('dialog');
const form = dialog.querySelector('form');
const admin = document.querySelector('#access').dataset.admin === '1';
const can = name => rights.includes(name);
let stopped = false;
let adminRetryAt = 0;
let busy = false;
let generation = 0;

function node(tag, text = '', className = '') {
    const value = document.createElement(tag);
    value.textContent = text;
    value.className = className;
    return value;
}

function button(label, click) {
    const control = node('button', label);
    control.type = 'button';
    control.addEventListener('click', click);
    return control;
}

function forgetDeviceDirectory() {
    try { sessionStorage.removeItem('sohub.devices.v1'); } catch { /* No accessible snapshot. */ }
}

function disconnect(preserve = false) {
    if (!preserve) forgetDeviceDirectory();
    stopped = true;
    document.dispatchEvent(new Event('sohub-ended'));
    form.replaceChildren();
    void accessEnded(t,document.body.dataset.scope);
}

async function request(name, write, cursor) {
    const url = new URL('/app/v1/' + name + '.v1', location.origin);
    if (cursor && typeof cursor === 'object') url.search = new URLSearchParams(cursor);
    else if (cursor) url.searchParams.set('cursor', cursor);
    const response = await fetch(url, {
        signal: AbortSignal.timeout(5000),
        method: write ? 'POST' : 'GET', cache: 'no-store', redirect: 'error',
        headers: {'X-SoHub-View': scope, 'Content-Type': 'application/json'},
        body: write ? JSON.stringify(write) : undefined
    });
    if (response.status === 429 || response.status === 503) {
        const wait = Number(response.headers.get('Retry-After')) || (response.status === 429 ? 30 : 3);
        adminRetryAt = Math.max(adminRetryAt, Date.now()+wait*1000);
    }
    if (response.status === 401 || response.status === 403) disconnect();
    if (response.status === 409 && (await response.json()).error?.code === 'last_administrator') {
        throw new Error('preserve');
    }
    if (!response.ok || stopped) throw Object.assign(new Error(response.status >= 500 ? 'lost' : 'stale'),
        {status:response.status});
    const data = await response.json();
    if (!data.result || (write && data.request_id !== write.request_id)) throw new Error('lost');
    if (name==='devices.remove' && write) forgetDeviceDirectory();
    return data.result;
}

function field(title, control) {
    const label = node('label', title);
    label.append(control);
    return label;
}

function spokenName(input) {
    const title = node('label',t.accessName);
    title.htmlFor = input.id = 'accessName';
    const group = node('div');
    group.append(title,window.voiceFields?.wrap(input,t.accessName) ?? input);
    return group;
}

function credentials() {
    const name = node('input');
    name.required = true;
    name.maxLength = 100;
    name.autocomplete = 'off';
    const until = node('input');
    until.type = 'datetime-local';
    until.required = true;
    until.min = new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 16);
    return {
        fields: [spokenName(name), field(t.validUntil, until)],
        data: () => ({name: name.value.trim(), valid_until: new Date(until.value).toISOString().replace('.000Z', 'Z')})
    };
}

function panel(title, children, accept) {
    const heading = node('h2', title);
    heading.id = 'actionTitle';
    const controls = node('div', '', 'actions');
    controls.append(button(accept ? t.cancel : t.close, () => dialog.close()));
    if (accept) {
        const submit = node('button', t.confirm, 'primary');
        submit.type = 'submit';
        controls.append(submit);
    }
    form.replaceChildren(heading, ...children, controls);
    form.onsubmit = event => {
        event.preventDefault();
        if (accept && !busy) accept();
    };
    dialog.showModal();
}

function action(title, description, operation, input, revision, fields = []) {
    panel(title, [node('p', description), ...fields], async () => {
        const write = {
            request_id: crypto.randomUUID(), expires_at: new Date(Date.now() + 120000).toISOString().replace(/\.\d+Z$/, 'Z'),
            input: input(), expected_revision: revision
        };
        busy = true;
        sections.inert = true;
        if (adminSections) adminSections.inert = true;
        dialog.close();
        feedback.textContent = t.pending;
        try {
            const result = await request(operation, write);
            if (result.disconnected) return disconnect();
            feedback.textContent = t.saved;
            if (operation === 'devices.challenge' && result.code) {
                pendingChallenge = result.id;
                result.credential = result.id + '.' + result.code;
            }
            if (operation === 'devices.prove') feedback.textContent = result.accepted ? t.waitForReview : t.invalidCode;
            if (operation === 'devices.confirm') pendingChallenge = null;
            if (result.credential && !document.hidden && !stopped) {
                const secret = node('textarea');
                secret.readOnly = true;
                secret.value = result.credential;
                panel(t.saveSecret, [field(title, secret)]);
                secret.select();
            }
        } catch (error) {
            feedback.textContent = ['stale', 'preserve'].includes(error.message) ? t[error.message] : t.lost;
        } finally {
            busy = false;
            sections.inert = false;
            if (adminSections) adminSections.inert = false;
            if (!stopped) load();
        }
    });
}

function row(title, detail, actions) {
    const item = node('div', '', 'row');
    const label = node('div', '', 'label');
    label.append(node('strong', title), node('p', detail, 'meta'));
    const controls = node('div', '', 'actions');
    controls.append(...actions);
    item.append(label, controls);
    return item;
}

function device(item) {
    const shared = item.owner_kind === 'organization';
    const description = item.name + ' · ' + item.id;
    const actions = [];
    if (!shared && typeof deviceGuides === 'function') {
        actions.push(button(t.deviceGuides, () => deviceGuides(item)));
    }
    if (shared && can('services.enroll')) {
        actions.push(button(t.enroll, () => {
            const entry = credentials();
            action(t.enroll, description + '. ' + t.hostAccess, 'services.enroll',
                () => ({device_id: item.id, ...entry.data()}), undefined, entry.fields);
        }));
    }
    if (can('devices.remove') && (!shared || admin)) {
        actions.push(button(t.remove, () => action(t.remove, description + '. ' + t.cutoff,
            'devices.remove', () => ({device_id: item.id}), item.revision)));
    }
    return row(item.name, t[item.owner_kind] + ' · #' + item.id.slice(-8), actions);
}

function group(title, parent) {
    if (parent === sections) {
        const group = node('section', '', 'personalGroup');
        const card = node('div', '', 'card');
        group.append(node('h2', title), card);
        sections.append(group);
        return card;
    }
    const container = node('section', '', 'card');
    container.append(node('h3', title));
    parent.append(container);
    return container;
}

function list(title, operation, render, parent = sections) {
    const container = group(title, parent);
    // Both kinds of device share a single cursor. Never fetch the same page twice.
    const shared = operation === 'devices.list' && adminSections && admin && (can('services.enroll') || can('devices.remove'))
        ? group(t.sharedDevices, adminSections) : null;
    if (shared) shared.hidden = true;
    const version = generation;
    async function page(cursor) {
        const more = button(t.more, () => { more.remove(); page(next); });
        let next;
        try {
            const data = await request(operation, null, cursor);
            if (version !== generation || stopped) return;
            for (const item of data.items) {
                const destination = shared && item.owner_kind === 'organization' ? shared : container;
                destination.append(render(item));
                destination.hidden = false;
            }
            next = data.next_cursor;
            if (next) container.append(more);
            else if (!container.querySelector('.row')) container.append(node('p', t.blank, 'meta'));
        } catch {
            container.append(node('p', t.stillLoading));
        }
    }
    page();
    return container;
}

function member(item) {
    const title = item.administrator ? t.administrator : t.member;
    const actions = [];
    if (can('members.status')) {
        const label = item.enabled ? t.suspend : t.restore;
        actions.push(button(label, () => action(label, item.id + (item.enabled ? '. ' + t.suspendEffect : ''),
            'members.status', () => ({actor_id: item.id, enabled: !item.enabled}), item.revision)));
    }
    if (can('members.role') && (item.enabled || item.administrator)) {
        const label = item.administrator ? t.demote : t.promote;
        actions.push(button(label, () => action(label, item.id + '. ' + t.preserve,
            'members.role', () => ({actor_id: item.id, administrator: !item.administrator}), item.revision)));
    }
    const parts = [item.self && t.myself, title, !item.enabled && t.suspended];
    return row(parts.filter(Boolean).join(' · '), '#' + item.id.slice(-8), actions);
}

async function locks() {
    const container = group(t.locks, adminSections);
    try {
        const state = await request('installation.locks');
        for (const [key, title] of [['registration_closed', t.registrations], ['device_addition_closed', t.newDevices]]) {
            const label = state[key] ? t.unlock : t.lock;
            const input = {
                registration_closed: state.registration_closed,
                device_addition_closed: state.device_addition_closed,
                [key]: !state[key]
            };
            const control = button(label, () => action(label, title + '. ' + t.lockEffect,
                'installation.configure', () => input, state.revision));
            container.append(row(title, state[key] ? t.closed : t.open, can('installation.configure') ? [control] : []));
        }
    } catch {
        container.append(node('p', t.stillLoading));
    }
}

function token(item) {
    const date = value => new Date(value).toLocaleString(document.documentElement.lang);
    const used = item.last_used_at ? t.used + ' ' + date(item.last_used_at) : t.unused;
    const details = [item.audience.toUpperCase(), t[item.operation], t.expires + ' ' + date(item.valid_until),
        used, ...item.targets].join(' · ');
    const control = button(t.withdraw, () => action(t.withdraw, item.name + ' · ' + item.id + '. ' + t.withdrawEffect,
        'tokens.withdraw', () => ({token_id: item.id})));
    return row(item.name, details, can('tokens.withdraw') ? [control] : []);
}

function choice(items) {
    const select = node('select');
    for (const [value, label] of items) select.add(new Option(label, value));
    return select;
}

function tokens() {
    const section = list(t.accountAccess, 'tokens.list', token);
    const heading = node('h3', t.tokens);
    section.prepend(heading);
    const options = ['devices.list', 'contacts.list'].filter(can).map(key => [key + '.v1', t[key + '.v1']]);
    if (!can('tokens.issue') || !options.length) return;
    heading.after(button(t.createToken, () => {
        const entry = credentials();
        const audience = choice([['api', 'API'], ['mcp', 'MCP']]);
        const operation = choice(options);
        const targets = node('div');
        const selected = new Set();
        let version = 0;
        function validate() {
            form.querySelector('button[type=submit]').disabled = selected.size < 1 || selected.size > 100;
        }
        async function page(cursor) {
            const current = ++version;
            if (!cursor) {
                selected.clear();
                targets.replaceChildren();
                validate();
            }
            try {
                const result = await request(operation.value.slice(0, -3), null, cursor);
                if (version !== current || !form.contains(targets)) return;
                for (const item of result.items) {
                    const box = node('input');
                    box.type = 'checkbox';
                    box.addEventListener('change', () => {
                        if (box.checked) selected.add(item.id);
                        else selected.delete(item.id);
                        validate();
                    });
                    const label = node('label');
                    label.append(box, node('span', item.name + ' · ' + item.id));
                    targets.append(label);
                }
                if (!result.items.length) targets.append(node('p', t.blank));
                if (result.next_cursor) {
                    const more = button(t.more, () => { more.remove(); page(result.next_cursor); });
                    targets.append(more);
                }
            } catch {
                targets.append(node('p', t.stillLoading));
            }
        }
        operation.addEventListener('change', () => page());
        action(t.createToken, t.targetChoice, 'tokens.issue',
            () => ({...entry.data(), operation: operation.value, audience: audience.value, targets: [...selected]}),
            undefined, [...entry.fields, field(t.audience, audience), field(t.operation, operation), targets]);
        page();
    }));
}

let pendingChallenge;

// Only platform hints are available. Never infer a hostname from the website address.
const platform = navigator.userAgentData?.platform || navigator.userAgent;
const mobile = /Android|iPhone|iPad|iOS/i.test(platform);
const suggestion = /Android/i.test(platform) ? t.androidName : /iPad/i.test(platform) ? 'iPad'
    : /iPhone|iOS/i.test(platform) ? 'iPhone' : /Windows/i.test(platform) ? 'PC Windows'
    : /Mac/i.test(platform) ? 'Mac' : /Linux/i.test(platform) ? 'PC Linux' : '';
const deviceName = document.querySelector('form[action="/computer"] input[name=name]');
if (deviceName && !deviceName.value) deviceName.value = suggestion;
const help = document.querySelector('#mobileHelp');
if (help && mobile && !matchMedia('(display-mode: standalone)').matches && !navigator.standalone) help.hidden = false;

function pairing() {
    const controls = [];
    if (can('devices.challenge')) controls.push(button(t.pairStart, () =>
        action(t.pairStart, t.codeWarning, 'devices.challenge', () => ({}))));
    if (can('devices.prove')) controls.push(button(t.pairPhone, () => {
        const code = node('input');
        code.required = true;
        code.autocomplete = 'off';
        code.pattern = '[a-z0-9A-Z\\-]{36}\\..+';
        const name = node('input');
        name.required = true;
        name.maxLength = 100;
        name.value = suggestion;
        action(t.pairPhone, t.phoneHelp, 'devices.prove', () => {
            const [challenge_id, proof] = code.value.trim().split('.');
            return {challenge_id, code: proof, name: name.value.trim()};
        }, undefined, [field(t.pairCode, code), spokenName(name)]);
    }));
    if (pendingChallenge && can('devices.review') && can('devices.confirm')) {
        const challenge_id = pendingChallenge;
        controls.push(button(t.pairReview, async () => {
            try {
                const {organization_id, source, candidate} = await request('devices.review', null, {challenge_id});
                if (document.hidden || stopped || pendingChallenge !== challenge_id || dialog.open) return;
                const description = [organization_id, source.name, source.id, '→', candidate.name, candidate.id].join(' · ');
                action(t.pairReview, description, 'devices.confirm', () => ({challenge_id, candidate_id: candidate.id}));
            } catch {
                feedback.textContent = t.noRequest;
            }
        }));
    }
    if (controls.length) return can('devices.prove')
        ? row(t.haveCode, t.phoneHelp, controls)
        : row(t.pairTitle, t.pairHelp, controls);
}

function load() {
    ++generation;
    sections.replaceChildren();
    adminSections?.replaceChildren();
    const pair = pairing();
    if (can('devices.list')) {
        const devices = list(t.devices, 'devices.list', device);
        if (pair) devices.prepend(pair);
    } else if (pair) {
        const target = sections.closest('.setup') ? sections : group(t.devices, sections);
        target.append(pair);
    }
    if (adminSections && admin && can('services.enroll')) {
        adminSections.append(row(t.newHost, t.newHostHelp, [button(t.enrollNew, () => {
            const entry = credentials();
            action(t.enrollNew, t.newHostHelp, 'services.enroll',
                () => ({create_device: true, ...entry.data()}), undefined, entry.fields);
        })]));
    }
    if (can('tokens.list')) tokens();
    if (!adminSections) return;
    if (can('members.list')) list(t.members, 'members.list', member, adminSections);
    if (can('installation.locks')) locks();
}

dialog.addEventListener('close', () => {
    if (!dialog.open) {
        form.replaceChildren();
        form.onsubmit = null;
    }
});
// An idle settings page must also notice a withdrawn device.
window.setInterval(async () => {
    if (busy || stopped || document.hidden || !navigator.onLine) return;
    try {
        const response = await fetch('/app/access', {headers: {'X-SoHub-View': scope},
            cache: 'no-store', redirect: 'error', signal: AbortSignal.timeout(4500)});
        if ([401, 403, 404].includes(response.status)) disconnect();
    } catch {
        // A network failure cannot acknowledge a change or re-enable a revoked view.
    }
}, 5000);
document.addEventListener('visibilitychange', () => {
    if (document.hidden && dialog.open) dialog.close();
    if (!document.hidden && !busy && !stopped) load();
});
load();
