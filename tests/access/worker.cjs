// @author Florent HAZARD <f.hazard@sowapps.com>
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const listeners = {};
const alerts = [];
const opened = [];
let result = {}, endpoint='test', calls=0, responses=[];
const registration = {
    pushManager: {getSubscription: async () => ({endpoint})},
    showNotification: async (name, value) => alerts.push({name, ...value})
};
const self = {registration, addEventListener: (name, callback) => { listeners[name] = callback; }};
vm.runInNewContext(fs.readFileSync(__dirname + '/../../web/worker.js', 'utf8'), {
    self, clients: {openWindow: async path => opened.push(path)}, URLSearchParams,
    AbortSignal, setTimeout:fn=>fn(),
    fetch: async () => {
        calls++;
        const status=responses.shift()??200;
        if (status===0) throw Error('Network change');
        if (status===-1) endpoint='replaced';
        if (status===-2) { endpoint='changed during retry'; throw Error('Disconnected'); }
        return {status:status===-1?200:status, json: async () => result};
    }
});
function fire(name, notification) {
    return new Promise(resolve => listeners[name]({waitUntil: resolve, notification}));
}
(async () => {
    await fire('push');
    assert.equal(alerts.length, 0);
    result = {title: 'New message', contact: 'peer', view: 'viewer', content: 'private'};
    await fire('push');
    assert.equal(alerts.length, 1);
    assert(!JSON.stringify(alerts).includes('private'));
    result = {...result, intervention:true, title:'Local approval needed'};
    await fire('push');
    assert.equal(alerts.length,2);
    assert.notEqual(alerts[0].tag,alerts[1].tag);
    assert.equal(alerts[1].renotify,true);
    await fire('notificationclick', {...alerts[0], close() {}});
    assert.deepEqual(opened, ['/app/#view=viewer&contact=peer']);
    for (const [sequence,requests,shown] of [[[0,200],2,1],[[503,200],2,1],[[0,0],2,0],
        [[504,403],2,0],[[0,401],2,0],[[-2,200],1,0],
        [[403],1,0],[[429],1,0],[[-1],1,0]]) {
        const before=alerts.length;
        calls=0; endpoint='test'; responses=sequence;
        await fire('push');
        assert.equal(calls,requests);
        assert.equal(alerts.length-before,shown);
    }
    console.log('Subscription changes and expired access during retry suppressed');
    console.log('Notification wake and click checks passed');
})();
