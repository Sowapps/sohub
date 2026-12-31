// @author Florent HAZARD <f.hazard@sowapps.com>
// Runs with Node alone: no server, browser or package.
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const source = fs.readFileSync(__dirname + '/../../web/launch.js', 'utf8');

function start({standalone = true, found = [], resources = [], status = 204, next = 'r1', offline = false, store = new Map(), hash = '', state = null} = {}) {
    const listeners = {}, frames = [], seen = {removed: false, classes: [], reloads: 0, measures: []};
    let now = 100;
    const cover = {querySelector: () => ({style: {}}), classList: {add: name => seen.classes.push(name)},
        remove: () => { seen.removed = true; }};
    const elements = new Set(found);
    vm.runInNewContext(source, {
        document: {
            body: {dataset: seen.body = {scope: 'view', version: 'r1'}},
            querySelector: name => name === '#launch' ? cover : elements.has(name) ? {} : null,
            querySelectorAll: () => [],
            addEventListener: (name, callback) => { listeners[name] = callback; },
            removeEventListener: () => {}
        },
        sessionStorage: {getItem: key => store.get(key) ?? null, setItem: (key, value) => store.set(key, value)},
        matchMedia: () => ({matches: standalone}),
        performance: {
            now: () => now,
            getEntriesByType: type => type === 'resource' ? resources : [],
            getEntriesByName: () => [],
            measure: (name, options) => seen.measures.push({name, ...options.detail})
        },
        requestAnimationFrame: callback => frames.push(callback),
        setTimeout: callback => callback(),
        URLSearchParams, history: {state}, location: {hash, reload: () => seen.reloads++},
        fetch: async () => {
            if (offline) throw Error('offline');
            return {status, headers: {get: () => next}};
        }
    });
    seen.frame = at => { now = at; frames.shift()?.(); };
    seen.fail = () => listeners.error({target: {matches: () => true}});
    return seen;
}

(async () => {
    const fragment = '#view=view&contact=peer';
    for (const options of [{hash:fragment}, {state:{scope:'view',notice:'message',contact:'peer'}}]) {
        const pending = start({...options,found:['#rows .row','#conversation:not([hidden])']});
        pending.frame(400);
        assert(!pending.removed);
        delete pending.body.notice;
        pending.frame(500);
        assert.equal(pending.measures[0].state,'conversation');
    }
    assert.equal(start({standalone:false,hash:fragment}).body.notice,'loading');
    assert.equal(start({hash:'#view=elsewhere&contact=peer'}).body.notice,undefined);
    const delayed = start({hash:fragment,found:['#rows .row']});
    delayed.frame(6200);
    assert.equal(delayed.measures[0].state,'notice');
    const rows = start({found: ['#rows .row'], resources: [
        {name: 'https://x/app/app.js?v=r1', transferSize: 0},
        {name: 'https://x/app/app.css?v=r1', transferSize: 500}
    ]});
    rows.frame(120);
    assert(rows.removed);
    assert.equal(rows.measures[0].state, 'rows');
    assert.equal(rows.measures[0].files, 2);
    assert.equal(rows.measures[0].downloaded, 1);

    const empty = start({resources: [{name: 'https://x/app/v1/contacts.list.v1?limit=25', responseEnd: 200}]});
    empty.frame(300);
    assert(!empty.removed, 'The rows of an answer have time to be drawn');
    empty.frame(400);
    assert(empty.removed);
    assert.equal(empty.measures[0].state, 'empty');

    const slow = start();
    slow.frame(6000);
    assert(!slow.removed);
    slow.frame(6100);
    assert.equal(slow.measures[0].state, 'limit');

    const browser = start({standalone: false});
    assert(browser.removed);
    assert.equal(browser.measures.length, 0);

    const store = new Map();
    const changed = start({next: 'r2', store});
    await changed.fail();
    await changed.fail();
    assert.equal(changed.reloads, 1);
    const again = start({next: 'r2', store});
    await again.fail();
    assert.equal(again.reloads, 0, 'Never a reload loop');
    for (const options of [{next: 'r1'}, {next: null}, {status: 401, next: 'r2'}, {status: 403, next: 'r2'}, {offline: true}]) {
        const kept = start(options);
        await kept.fail();
        assert.equal(kept.reloads, 0);
    }

    // The server rules, read from the source. A request-level check needs the PHP fixtures.
    const web = fs.readFileSync(__dirname + '/../../src/Http/Web.php', 'utf8');
    assert.match(web, /\$versioned && \$request->query->get\('v'\) !== self::VERSION\) \{\s*return new Response\('', 409, \$headers\);/);
    assert.match(web, /'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff',\s*'Referrer-Policy'/);
    const worker = fs.readFileSync(__dirname + '/../../web/worker.js', 'utf8');
    assert.doesNotMatch(worker, /caches\.open\((?!'sohub-(?:share|share-view|push-rotation)'\))/, 'The worker keeps no page and no conversation');
    // The active view is a single identity hint for the server check. Never
    // persist a page or a conversation in the new cache, even by mistake.
    assert.doesNotMatch(worker, /profile\.(put|add|addAll)\(/);
    const signedOut = fs.readFileSync(__dirname + '/../../web/signed-out.js', 'utf8');
    assert(signedOut.includes("caches.delete('sohub-share-view')"));
    console.log('Launch timing, release mismatch and private page checks passed');
})().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
