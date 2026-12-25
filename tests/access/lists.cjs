// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');

// v1.1.0-r3 on a phone: two lists, filing, closing, withdrawal and a quota notice limited to its conversation.
module.exports = async function lists(context, base) {
    const page = await context.browser().newPage({locale:'fr-FR', viewport:{width:360,height:780}, isMobile:true, hasTouch:true,
        extraHTTPHeaders:{'X-Fixture-Key':process.env.SOHUB_FIXTURE_KEY, Authorization:'Bearer test-web-phone'}});
    page.setDefaultTimeout(20000);
    const errors = [], posts = [], shots = process.env.SOHUB_TEST_SHOTS;
    const shot = name => shots ? page.screenshot({path:shots+'/'+name+'.png'}) : null;
    page.on('pageerror', e => { errors.push(e.message); console.error(e.message); });
    const later = new Date(Date.now()+3600000).toISOString();
    const session = (name,more={}) => ({name,id:crypto.randomUUID(),capabilities:['text.receive.v1','sync.session.v1'],session_until:later,
        activity:{client:'claude',project:'Journal',server:'Orion',state:'working',observed_at:new Date().toISOString()},...more});
    const open = session('Orion Claude'), tidy = session('Altair Codex',{filed:true,unread:2,
        activity:{client:'codex',project:'Journal',server:'Orion',state:'idle',observed_at:new Date().toISOString()}});
    const closed = session('Vega Claude',{capabilities:[],archived_at:new Date(Date.now()-86400000).toISOString(),session_until:undefined});
    const old = session('Deneb Claude',{filed:true,capabilities:[],archived_at:new Date(Date.now()-186400000).toISOString(),session_until:undefined});
    const points = [open,tidy,closed,old];
    const message = (text,state='recorded',more={}) => ({id:crypto.randomUUID(),contact_point_id:open.id,direction:'outgoing',
        created_at:new Date(Date.now()-60000).toISOString(),content:{text},deliveries:[{state}],...more});
    const waiting = message('Envoyé trop vite'), sent = message('Déjà remis','transmitted'), items = [waiting,sent];
    let conflict = true;
    await page.route(base+'/app/quota', route => route.fulfill({json:{readings:[
        {known:true,provider:'codex',account:'forge',minutes:10080,remaining:0,renews:Math.floor(Date.now()/1000)+90000,resets:0,observed:Math.floor(Date.now()/1000),threshold:1}]}}));
    await page.route(base+'/app/session', route => {
        const [id,action] = route.request().postData().split(' ');
        posts.push(action);
        const point = points.find(item=>item.id===id);
        if (action==='file') point.filed = true;
        if (action==='unfile') delete point.filed;
        if (action==='close') Object.assign(point,{archived_at:new Date().toISOString(),capabilities:[],session_until:undefined});
        return route.fulfill({status:204});
    });
    await page.route(base+'/app/withdraw', route => {
        posts.push('withdraw '+route.request().postData());
        if (conflict) return route.fulfill({status:409});
        waiting.withdrawn_at = new Date().toISOString();
        waiting.deliveries[0].state = 'expired';
        return route.fulfill({status:204});
    });
    let gate = null, reads = 0;
    await page.route(base+'/app/v1/**', async route => {
        if (route.request().url().includes('contacts.list') && route.request().url().includes('limit=25')) { reads++; await gate; }
        const url = new URL(route.request().url()), body = route.request().postDataJSON();
        const filed = url.searchParams.get('filed'), query = url.searchParams.get('query');
        const result = url.pathname.includes('contacts.list') ? {items:points.filter(item=>(filed===null || String(!!item.filed)===filed)
                && (!query || item.name.toLowerCase().includes(query.toLowerCase())))}
            : url.pathname.includes('messages.list') ? {items,...(open.archived_at ? {archived_at:open.archived_at} : {activity:open.activity,session_until:later})} : {items:[]};
        return route.fulfill({json:{request_id:body?.request_id,result}});
    });
    const names = () => page.locator('#rows .row strong').allTextContents();
    const tab = label => page.locator('#sessionFilter button').filter({hasText:label});
    try {
        await page.goto(base+'/app/');
        await page.locator('#rows .row').first().waitFor();
        await page.locator('#sessionFilter').waitFor();
        assert.deepEqual(await names(),['Orion Claude','Vega Claude']);
        assert.equal(await page.locator('#archives h2').textContent(),'Sessions fermées');
        assert.equal(await page.locator('.filedCount').innerText(),'2');
        assert(await page.evaluate(()=>document.documentElement.scrollWidth <= innerWidth));
        await shot('lists-active');
        await tab('Archivées').tap();
        await page.waitForFunction(()=>document.querySelector('#rows .row strong')?.textContent==='Altair Codex');
        assert.deepEqual(await names(),['Altair Codex','Deneb Claude']);
        await shot('lists-filed');
        // A search covers both lists and says where a result is filed.
        await page.locator('#search').fill('claude');
        await page.waitForFunction(()=>document.querySelectorAll('#rows .row').length===3);
        assert.equal(await page.locator('.filedMark').count(),1);
        await page.locator('#search').fill('');
        await tab('Actives').tap();
        await page.waitForFunction(()=>document.querySelector('#rows .row strong')?.textContent==='Orion Claude');
        // On a slow network the former list leaves at once. A known one comes back at once, an unknown one is empty.
        let free;
        const slow = () => { gate = new Promise(resolve => { free = () => { gate = null; resolve(); }; }); };
        slow();
        await tab('Archivées').tap();
        assert.deepEqual(await names(),['Altair Codex','Deneb Claude'],'Known list at once');
        await page.evaluate(()=>{ knownLists.clear(); });
        await page.locator('#sessionFilter button').first().tap();
        assert.deepEqual(await names(),[],'Never the former list');
        assert.notEqual(await page.locator('#feedback').innerText(),'');
        // Several requests for one list are one read, and nothing moves while a finger rests on it.
        const before = reads;
        await page.evaluate(()=>{ void load(); void load(); void load(false,true); });
        await page.waitForTimeout(200);
        assert.equal(reads,before,'The running read is shared');
        free();
        await page.waitForFunction(()=>document.querySelector('#rows .row strong')?.textContent==='Orion Claude');
        const input = await page.context().newCDPSession(page), place = await page.locator('#rows .row').first().boundingBox();
        await input.send('Input.dispatchTouchEvent',{type:'touchStart',touchPoints:[{x:place.x+40,y:place.y+20}]});
        await page.evaluate(()=>{ window.kept = document.querySelector('#rows .row'); void load(); });
        await page.waitForTimeout(300);
        assert(await page.evaluate(()=>window.kept.isConnected),'Still under the finger');
        await input.send('Input.dispatchTouchEvent',{type:'touchMove',touchPoints:[{x:place.x+40,y:place.y+50}]});
        await input.send('Input.dispatchTouchEvent',{type:'touchEnd',touchPoints:[]});
        await page.waitForFunction(()=>!window.kept.isConnected);

        // The Codex notice belongs to the list. It never covers a Claude conversation.
        const notice = page.locator('#quotaNotice');
        await notice.waitFor();
        const [alert,search] = [await notice.boundingBox(),await page.locator('#searchBox').boundingBox()];
        assert(alert.y+alert.height<=search.y, 'The notice never covers the search');
        await page.locator('#rows .row').first().tap();
        await page.locator('#history article').first().waitFor();
        await notice.waitFor({state:'detached'});

        // Withdrawal: refused once a terminal may have the message, then accepted.
        const menu = async text => {
            const bubble = page.locator('#history article').filter({hasText:text});
            await bubble.locator('button').last().tap();
            return page.locator('dialog[open]');
        };
        let options = await menu('Déjà remis');
        assert.equal(await options.getByText('Retirer ce message').count(),0);
        await page.keyboard.press('Escape');
        options = await menu('Envoyé trop vite');
        await shot('withdraw');
        await options.getByText('Retirer ce message').tap();
        await options.getByText('Trop tard').waitFor();
        await page.keyboard.press('Escape');
        conflict = false;
        options = await menu('Envoyé trop vite');
        await options.getByText('Retirer ce message').tap();
        await page.locator('#history article').filter({hasText:'Retiré avant sa remise'}).waitFor();
        assert.equal(posts.filter(item=>item==='withdraw '+waiting.id).length,2);

        // Filing keeps the conversation usable.
        await page.locator('#details').tap();
        const sheet = page.locator('#sessionDetails'), file = page.locator('#fileSession');
        assert.equal(await file.innerText(),'Archiver');
        await file.tap();
        await sheet.getByText('Elle continue de communiquer').waitFor();
        assert.equal(await file.innerText(),'Désarchiver');
        assert(await page.locator('#draft').isEnabled());
        await file.tap();
        await sheet.getByText('de retour dans les actives').waitFor();

        // Closing needs a second gesture, and cancelling sends nothing.
        await page.locator('#closeSession').tap();
        await shot('close');
        await page.locator('#cancelClose').tap();
        assert(await page.locator('#closeConfirm').isHidden());
        assert(!posts.includes('close'));
        await page.locator('#closeSession').tap();
        await page.locator('#confirmClose').tap();
        await page.locator('#archive').getByText('Session fermée').waitFor();
        assert.deepEqual(posts.filter(item=>!item.startsWith('withdraw')),['file','unfile','close']);
        const send = page.locator('#conversation form button[type=submit]');
        assert.equal(await send.count(),1);
        assert(await send.isHidden() || await send.isDisabled());
        await page.locator('#back').tap();
        await page.waitForFunction(()=>document.querySelectorAll('#archives .row').length===2);
        assert.deepEqual(errors,[]);
        console.log('Two lists, filing, confirmed closing, withdrawal and scoped quota notice passed.');
    } finally { await page.close(); }
};
