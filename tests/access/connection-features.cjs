// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// Offline contact and account boundaries. The browser test exercises the actual sheet.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

for (const language of ['en','fr']) {
    const t = require('../../web/locales/'+language+'.json');
    const panel = {}, terminal = {}, images = {}, peers = {};
    const nodes = {'#connectionFeatures':panel, '#featureTerminal':terminal, '#featureImages':images, '#featurePeers':peers};
    const rights = ['contacts.list','messages.list','sessions.configure'];
    const context = vm.createContext({
        t, rights, blocked:false, $:key=>nodes[key], navigator:{onLine:true}, suspendedActivity:new WeakSet(),
        document:{body:{dataset:{}},querySelector:()=>null,addEventListener(){}},
        canWrite:point=>point.capabilities.includes('text.receive.v1')
    });
    for (const file of ['live','peers','quota']) {
        vm.runInContext(fs.readFileSync(__dirname+'/../../web/'+file+'.js','utf8'),context);
    }
    const point = {
        session_until:new Date(Date.now()+3600000).toISOString(),
        activity:{client:'Claude',server:'STUDIO',state:'unknown',observed_at:new Date().toISOString()},
        capabilities:['sync.session.v1','text.receive.v1','send.device.v1','terminal.capture.v1','image.receive.v1']
    };
    const rows = [{provider:'claude',account:'studio'},{provider:'codex',account:'studio'}];
    const windows = () => context.sharedQuotaWindows(point,rows);
    const show = (authorized=true) => context.showConnectionFeatures({point,authorized});
    show();
    assert.equal(panel.hidden,false);
    assert.equal(terminal.textContent,t.featureAvailable);
    assert.equal(images.textContent,t.featureSupported);
    assert.equal(peers.textContent,t.featureByPermission);
    assert.equal(windows().length,1);
    assert.equal(windows()[0],rows[0]);
    rows.push({provider:'claude',account:'another'});
    assert.equal(windows().length,0);
    rows.pop();
    point.activity.workstation = true;
    show();
    assert.equal(windows().length,0,'Never copy a matching local account onto MCP');
    assert.equal(terminal.textContent,t.featureUnsupported);
    assert.equal(images.textContent,t.featureSupported);
    point.activity.observed_at = new Date(Date.now()-35000).toISOString();
    show();
    assert.equal(images.textContent,t.featureUnavailable);
    assert.equal(peers.textContent,t.featureUnavailable);
    point.awaiting_workstation = true;
    delete point.activity;
    show();
    assert.equal(windows().length,0);
    assert.equal(terminal.textContent,t.featureUnsupported);
    assert.equal(images.textContent,t.featureUnavailable);
    delete point.awaiting_workstation;
    point.activity = {client:'Codex',server:'another'};
    assert.equal(windows().length,0);
    show(false);
    assert.equal(terminal.textContent,t.featureUnavailable);
    assert.equal(images.textContent,t.featureUnavailable);
    rights.pop();
    show();
    assert.equal(peers.textContent,t.featureUnavailable);
    point.capabilities = ['text.receive.v1'];
    show();
    assert.equal(images.textContent,t.featureNotOffered);
    assert.equal(peers.textContent,t.featureNotOffered);
    point.activity = {client:'Codex',server:'studio'};
    point.session_until = '2000-01-01T00:00:00Z';
    assert.equal(windows().length,0);
    point.archived_at = new Date().toISOString();
    point.session_until = new Date(Date.now()+3600000).toISOString();
    show();
    assert.equal(panel.hidden,true);
    assert.equal(windows().length,0);
}
console.log('Contact features and isolated account readings passed in both languages.');
