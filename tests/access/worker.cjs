// @author Florent HAZARD <f.hazard@sowapps.com>
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const listeners = {};
const alerts = [];
const opened = [];
let result = {};
const registration = {
    pushManager: {getSubscription: async () => ({endpoint: 'test'})},
    showNotification: async (name, value) => alerts.push({name, ...value})
};
const self = {registration, addEventListener: (name, callback) => { listeners[name] = callback; }};
vm.runInNewContext(fs.readFileSync(__dirname + '/../../web/worker.js', 'utf8'), {
    self, clients: {openWindow: async path => opened.push(path)}, URLSearchParams,
    fetch: async () => ({status: 200, json: async () => result})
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
    console.log('Notification wake and click checks passed');
})();
