// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const copy = require('../../web/locales/fr.json');

module.exports = async function drawer(context,base) {
    const page = await context.newPage();
    page.setDefaultTimeout(15000);
    const errors = [], writes = [];
    page.on('pageerror',err=>errors.push(err.message));
    const point = {name:'Drawer studio',id:crypto.randomUUID(),capabilities:['text.receive.v1','image.receive.v1']};
    const message = (text,form) => ({id:crypto.randomUUID(),contact_point_id:point.id,direction:'incoming',
        created_at:new Date().toISOString(),content:{text,form},deliveries:[{state:'received'}]});
    const plan = (version,title) => message(title,[{
        id:'decision',kind:'single',required:true,label:'Review',options:['GO','Revise'],
        plan:{key:'Demo',version,title,progress:'0–100%',duration:'10 min',lots:[{name:'Review',result:'Preview',duration:'10 min'}]}
    }]);
    const question = label => message(label,[{id:'one',kind:'text',required:true,label}]);
    const latest=plan(2,'New plan'), old=plan(1,'Superseded'), answered=question('First choice'), expired=question('Closed question');
    answered.answered_by=crypto.randomUUID();
    expired.question_until='2021-01-01T10:00:00Z';
    const item=message('Picture');
    item.direction='outgoing';
    item.content.images=[crypto.randomUUID()];
    const png = require('node:fs').readFileSync(__dirname+'/../../web/icon-192.png');
    const cursor = crypto.randomUUID();
    let release, parked, media = true;
    const delayed = new Promise(resolve=>{ release=resolve; });
    const waiting = new Promise(resolve=>{ parked=resolve; });
    const metrics=[];
    await page.route(base+'/app/v1/**',async route=>{
        const req=route.request(), url=new URL(req.url()), p=url.searchParams;
        if (req.method()!=='GET') { writes.push(url.pathname); return route.abort(); }
        let result={items:[]};
        if (url.pathname.endsWith('contacts.list.v1')) result.items=[point];
        if (url.pathname.endsWith('messages.list.v1')) {
            if (p.has('category') || p.has('query')) {
                metrics.push([p.get('contact_point_id'),p.get('sessions'),p.get('limit')]);
            }
            if (p.get('category')==='interactions') {
                result = p.get('cursor')===cursor ? {items:[old,expired]} : {items:[latest,answered],next_cursor:cursor};
            } else if (p.get('category')==='media') result.items=media ? [item] : [];
            else if (p.get('query')==='slow') {
                parked();
                await delayed;
                result.items=[message('Late result')];
            } else if (p.has('query')) result.items=p.get('query')==='New plan' ? [latest] : [];
            else result.items=[latest];
            if (result.items.length) result.history_scope='current-grant';
            if (!p.has('category') && !p.has('query') && !p.has('message_id')) result.next_cursor=cursor;
        }
        return route.fulfill({json:{result}});
    });
    await page.route(base+'/app/images/**',route=>{
        const url=new URL(route.request().url());
        if (url.search) return route.fulfill({body:png,contentType:'application/octet-stream'});
        return route.fulfill({json:{ticket:'1234567890.'+'a'.repeat(64),type:'image/png',
            digest:require('node:crypto').createHash('sha256').update(png).digest('hex')}});
    });
    try {
        await page.goto(base+'/app/');
        await page.getByText(point.name,{exact:true}).first().click();
        const draft=page.locator('#draft');
        await draft.fill('Draft stays here');
        await draft.blur();
        await page.locator('#openDrawer').tap();
        const panel=page.locator('#threadDrawer');
        const latestRow=panel.locator('.drawerLatest');
        await latestRow.getByText(copy.drawerLatest,{exact:false}).waitFor();
        assert.match(await latestRow.innerText(),/New plan/);
        await panel.getByText(copy.questionAnswered,{exact:true}).waitFor();
        await panel.getByRole('button',{name:copy.more}).tap();
        await panel.getByText(copy.expired,{exact:true}).waitFor();
        assert.equal(await panel.locator('.drawerMessage').count(),3);
        assert.equal(await panel.getByText('Superseded',{exact:false}).count(),0);
        for (const width of [320,1280,393]) {
            await page.setViewportSize({width,height:760});
            assert(await panel.evaluate(n=>Math.abs(n.getBoundingClientRect().right-innerWidth)<1 &&
                n.scrollWidth<=n.clientWidth && n.getBoundingClientRect().width<=420));
            if (process.env.SOHUB_TEST_SHOTS) await page.screenshot({path:process.env.SOHUB_TEST_SHOTS+'/drawer'+width+'.png'});
        }
        await panel.getByRole('button',{name:copy.drawerMedia,exact:true}).tap();
        await panel.locator('.drawerTile img').waitFor();
        assert(await page.evaluate(()=>active.drawerImages.size===1));
        const input=panel.getByRole('searchbox');
        await input.fill('slow');
        await Promise.race([waiting,page.waitForTimeout(3000).then(()=>{ throw Error('Search did not start'); })]);
        await input.fill('nothing');
        await panel.getByText(copy.blank,{exact:true}).waitFor();
        const response=page.waitForResponse(r=>new URL(r.url()).searchParams.get('query')==='slow');
        release();
        await (await response).finished();
        assert.equal(await panel.locator('.drawerMessage').count(),0);
        assert(await page.evaluate(()=>!active.drawerImages));
        await input.fill('New plan');
        await panel.locator('.drawerMessage').tap();
        await panel.waitFor({state:'hidden'});
        await page.locator('#history article.highlight').waitFor();
        assert.equal(await draft.inputValue(),'Draft stays here');
        await page.locator('#openDrawer').tap();
        await latestRow.waitFor();
        await latestRow.tap();
        await panel.waitFor({state:'hidden'});
        await page.locator('#openDrawer').tap();
        await latestRow.waitFor();
        await page.keyboard.press('Escape');
        await panel.waitFor({state:'hidden'});
        media = false;
        await page.evaluate(async data=>{
            const item = await pictures.add(active,new Blob([new Uint8Array(data)],{type:'image/png'}));
            item.at -= 3600000;
            renderChat();
        },[...png]);
        assert.equal(await page.locator('#history .screenShot').count(),0);
        await page.locator('#openDrawer').tap();
        await panel.getByRole('button',{name:copy.drawerMedia,exact:true}).tap();
        await panel.locator('.savedPicture button').tap();
        await page.locator('#terminalViewer').waitFor();
        assert(await page.locator('#terminalRefresh').isHidden());
        await page.locator('#terminalDelete').click();
        await page.waitForFunction(async()=>!(await pictures.album(active,false)).length);
        media = true;
        await page.locator('#openDrawer').tap();
        await panel.getByRole('button',{name:copy.drawerMedia,exact:true}).tap();
        await panel.locator('.drawerTile img').waitFor();
        assert.equal(await panel.locator('.savedPicture').count(),0);
        await page.keyboard.press('Escape');
        assert.deepEqual(writes,[]);
        assert.deepEqual(errors,[]);
        assert(metrics.length>=6);
        for (const request of metrics) assert.deepEqual(request,[point.id,'continuous','12']);
        console.log('Conversation drawer, navigation, resolved and expired plans, media and stale reads passed');
    } finally { release(); await page.close(); }
};
