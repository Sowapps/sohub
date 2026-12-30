// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const t = require('../../web/locales/fr.json');

module.exports = async function(context,base) {
    const page = await context.newPage(), errors = [], writes = [];
    page.setDefaultTimeout(7500);
    page.on('pageerror',error=>errors.push(error.message));
    const point = {name:'Atlas',id:crypto.randomUUID(),session_until:new Date(Date.now()+3600000).toISOString(),
        capabilities:['sync.session.v1','text.receive.v1','turn.steer.v1']};
    const defaults = {text:'auto',text_limit:4096,text_large:'auto',image:'auto',image_limit:2097152,
        image_large:'auto',form_file:'auto',form_file_limit:8388608,form_file_large:'auto'};
    const server = {editable:true,revision:0,settings:{}};
    const device = {editable:false,revision:1,settings:{text_limit:8192}};
    const contact = {editable:true,revision:3,settings:{image:'reference'}};
    let status = 200;
    await page.route(base+'/app/v1/**',route=>{
        const url = route.request().url();
        const result = url.includes('contacts.list') ? {items:[point]} : url.includes('messages.list')
            ? {items:[],session_until:point.session_until} : {items:[]};
        return route.fulfill({json:{result}});
    });
    await page.route(url=>url.origin===base && url.pathname==='/app/reception',route=>{
        const request = route.request();
        assert.ok(request.headers()['x-sohub-view']);
        const query = new URL(request.url()).search;
        if (query) assert.equal(query,'?contact_point_id='+point.id);
        const levels = query ? {server,device,contact} : {server};
        if (request.method()==='POST') {
            const change = request.postDataJSON();
            writes.push(change);
            if (status===200) {
                const current = levels[change.scope];
                assert.equal(change.expected_revision,current.revision++);
                current.settings = change.settings;
            }
        }
        return route.fulfill({status,json:{defaults,levels,maximum:8388608}});
    });
    const panel = page.locator('#reception');
    const select = (name,value)=>panel.locator('#reception-'+name).selectOption(value);
    const button = name=>panel.getByRole('button',{name,exact:true});
    const result = text=>panel.getByText(text,{exact:true}).waitFor();
    const limit = panel.locator('input');
    const save = async text=>{
        await button(t.receptionSave).click();
        await result(text);
    };
    async function fit(width) {
        await page.setViewportSize({width,height:790});
        assert.ok(await panel.evaluate(panel=>panel.scrollWidth<=panel.clientWidth &&
            [...panel.querySelectorAll('button,select,input')].filter(n=>n.offsetHeight)
                .every(n=>n.offsetHeight>=44 && n.getBoundingClientRect().right<=innerWidth)));
    }
    try {
        await page.goto(base+'/app/');
        await page.getByText(point.name,{exact:true}).first().tap();
        await page.locator('#details').click();
        await panel.locator('summary').click();
        await limit.waitFor();
        for (const width of [320,390,768]) await fit(width);
        await select('level','device');
        assert.ok(await limit.isDisabled());
        await result(t.readOnly);
        await select('level','contact');
        await select('kind','code');
        assert.equal(await limit.inputValue(),'8192');
        assert.ok((await panel.innerText()).includes(t.receptionText+' · '+t.receptionDevice));
        await limit.fill('8388609');
        assert.ok(await button(t.receptionSave).isDisabled());
        await limit.fill('0');
        await page.evaluate(()=>document.dispatchEvent(new Event('sohub-contact')));
        assert.equal(await limit.inputValue(),'0');
        await save(t.receptionSaved);
        assert.deepEqual(writes[0],{scope:'contact',expected_revision:3,settings:{image:'reference',code_limit:0}});
        await button(t.receptionInherit+' · '+t.receptionLimit).click();
        await save(t.receptionSaved);
        assert.equal(await limit.inputValue(),'8192');
        assert.deepEqual(writes[1].settings,{image:'reference'});
        status=409;
        await select('small','file');
        await save(t.receptionConflict);
        assert.ok(await panel.locator('#reception-small').isDisabled());
        contact.settings.code='refuse';
        contact.revision++;
        status=200;
        await button(t.receptionReload).click();
        await limit.waitFor();
        assert.equal(await panel.locator('#reception-small').inputValue(),'refuse');
        assert.equal(writes.length,3);
        status=403;
        await limit.fill('42');
        await save(t.receptionDenied);
        assert.ok(await limit.isHidden());
        status=200;
        await page.goto(base+'/app/access');
        await panel.locator('summary').click();
        await result(t.receptionServer);
        assert.equal(await panel.locator('#reception-level').count(),0);
        await fit(320);
        await select('kind','form_file');
        await select('_large','refuse');
        await save(t.receptionSaved);
        assert.deepEqual(writes.at(-1),{scope:'server',expected_revision:0,settings:{form_file_large:'refuse'}});
        await page.reload();
        await panel.locator('summary').click();
        await select('kind','form_file');
        assert.equal(await panel.locator('#reception-_large').inputValue(),'refuse');
        assert.deepEqual(errors,[]);
    } finally {await page.close();}
};
