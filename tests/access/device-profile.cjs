// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const copy = require('../../web/locales/fr.json');

module.exports = async function deviceProfile(context,base) {
    const page = await context.newPage();
    page.setDefaultTimeout(10000);
    try {
        const profile = {model:'Pixel 8', system:'Android 15', client:'android', apk_version:'v1.2.0-r27',
            web_version:'v1.2.0-r28', capabilities:['microphone','push'], notifications:'granted',
            push_registered:true, synced_at:'2026-12-28T08:15:00Z'};
        const items = [
            {name:'Test phone',owner_kind:'person',profile},
            {name:'Test tablet',owner_kind:'person'},
            {name:'Atelier Codex',owner_kind:'organization',session_access:true},
            {name:'Shared station',owner_kind:'organization'},
        ].map(item=>({...item,id:crypto.randomUUID(),revision:1}));
        await page.route(base+'/app/v1/devices.list.v1**',route=>route.fulfill({json:{result:{items}}}));
        await page.route(base+'/app/',async route=>{
            const response = await route.fetch();
            const body = (await response.text()).replace('<header>', '<header><span class="workspace">Northwind</span>');
            await route.fulfill({response,body});
        });
        await page.goto(base+'/app/#devices');
        const phone = page.locator('.deviceReport').filter({hasText:'Test phone'});
        await phone.locator('summary').click();
        await phone.getByText('v1.2.0-r27').waitFor();
        await phone.getByText('v1.2.0-r28').waitFor();
        await phone.getByText(copy.devicePermission_granted).waitFor();
        await phone.getByText(copy.deviceRegistered).waitFor();
        assert.equal(await page.locator('#devices-organization details').count(),0);
        assert.equal(await page.locator('#devices-organization h2').textContent(),copy.networkDevices.replace('{name}','Northwind'));
        await page.locator('#devices-session').getByText('Atelier Codex').waitFor();
        await page.locator('#devices-organization').getByText('Shared station').waitFor();
        assert.equal(await page.locator('#devices-session details,#devices-organization details').count(),0);
        assert.deepEqual(await page.locator('#rows section').evaluateAll(nodes=>nodes.map(n=>n.id)),
            ['devices-person','devices-organization','devices-session']);
        assert.equal(await page.locator('#placeFilter:visible,#sessionFilter:visible,#searchBox:visible').count(),0);
        assert(await page.evaluate(()=>document.documentElement.scrollWidth <= innerWidth));
        assert.equal(await page.locator('#devices-person h2').textContent(),'Mes appareils');
        const snapshot = await page.evaluate(()=>JSON.parse(sessionStorage.getItem('sohub.devices.v1')));
        assert.equal(snapshot.items.length,4);
        assert(!JSON.stringify(snapshot).includes('Pixel 8'));
        const shared = await page.locator('#devices-organization .row').elementHandle();
        profile.notifications='denied';
        profile.push_registered=false;
        delete profile.apk_version;
        await page.locator('#refresh').click();
        await phone.getByText(copy.devicePermission_denied).waitFor();
        await phone.getByText(copy.deviceUnknownVersion).waitFor();
        await phone.getByText(copy.deviceUnregistered).waitFor();
        await page.locator('.deviceReport summary').filter({hasText:'Test tablet'}).click();
        await page.getByText(copy.deviceNoReport).waitFor();
        assert(await shared.evaluate(node=>node.isConnected),'Keep unchanged network rows');
        items.pop();
        await page.locator('#refresh').click();
        await page.locator('#devices-organization').waitFor({state:'detached'});
        assert.equal(await page.evaluate(()=>JSON.parse(sessionStorage.getItem('sohub.devices.v1')).items.length),3);
        await page.locator('nav [data-view=contacts]').click();
        await page.locator('#searchBox').waitFor();

        // Simulate an earlier tab snapshot, then a confirmed withdrawal followed by a failed read.
        await page.evaluate(snapshot=>sessionStorage.setItem('sohub.devices.v1', JSON.stringify(snapshot)),snapshot);
        await page.route(base+'/app/v1/devices.list.v1**',route=>route.fulfill({status:503,json:{}}));
        await page.goto(base+'/app/#devices');
        await page.reload();
        await page.getByText('Test phone',{exact:true}).waitFor();
        assert.equal(await page.getByText(copy.deviceNoReport).count(),0);
        await page.goto(base+'/app/access');
        await page.goto(base+'/app/#devices');
        await page.waitForFunction(()=>document.querySelector('#feedback').textContent===t.listFailed);
        await page.getByText('Shared station',{exact:true}).waitFor();
        await page.unroute(base+'/app/v1/devices.list.v1**');
        await page.route(base+'/app/v1/devices.remove.v1',route=>route.fulfill({
            json:{request_id:route.request().postDataJSON().request_id,result:{removed:true}}
        }));
        await page.goto(base+'/app/access');
        await page.evaluate(id=>request('devices.remove',{request_id:crypto.randomUUID(),input:{device_id:id}}),
            snapshot.items[3].id);
        assert.equal(await page.evaluate(()=>sessionStorage.getItem('sohub.devices.v1')),null);
        await page.route(base+'/app/v1/devices.list.v1**',route=>route.fulfill({status:503,json:{}}));
        await page.goto(base+'/app/#devices');
        await page.waitForFunction(()=>document.querySelector('#feedback').textContent===t.listFailed);
        assert.equal(await page.getByText('Shared station').count(),0);
    } finally { await page.close(); }
};
