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
        id:'decision',kind:'single',required:true,label:'Plan Demo · version '+version,options:['GO','Revise'],
        plan:{key:'Demo',version,title,progress:'0–100%',duration:'10 min',lots:[{name:'Review',result:'Preview',duration:'10 min'}]}
    }]);
    const question = label => message(label,[{id:'one',kind:'text',required:true,label}]);
    const latest=plan(2,'New plan'), old=plan(1,'Superseded'), answered=question('First choice'), expired=question('Closed question');
    const older=question('Old decision'), pending=question('Still open');
    const choices=Array.from({length:10},(_,i)=>question('Choice '+i));
    answered.answered_by=crypto.randomUUID();
    expired.question_until=new Date(Date.now()-30000).toISOString();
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
                result = p.get('cursor')===cursor ? {items:[old,expired,pending]} : {items:[latest,answered],next_cursor:cursor};
            } else if (p.get('category')==='media') result.items=media ? [item] : [];
            else if (p.get('query')==='slow') {
                parked();
                await delayed;
                result.items=[message('Late result')];
            } else if (p.get('query')==='decisions') result.items=[...choices,older];
            else if (p.get('message_id')===older.id) result.items=[older];
            else if (p.has('query')) result.items=p.get('query')==='New plan' ? [latest] : [];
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
        await page.evaluate(()=>{
            window.realNow=Date.now;
            Date.now=()=>window.realNow()-120000;
            clockOffset=120000;
        });
        await page.locator('#openDrawer').tap();
        const panel=page.locator('#threadDrawer');
        assert(!await page.locator('#threadDrawerTitle').evaluate(el=>el===document.activeElement));
        const latestRow=panel.locator('.drawerLatest');
        await latestRow.getByText(copy.drawerLatest,{exact:false}).waitFor();
        assert.equal(await latestRow.locator('strong').innerText(),'New plan · version 2');
        await panel.getByText(copy.questionAnswered,{exact:true}).waitFor();
        const filter = panel.getByRole('checkbox',{name:copy.drawerPending});
        const visible = panel.locator('.drawerMessage:visible strong');
        await filter.check();
        assert.deepEqual(await visible.allInnerTexts(),['New plan · version 2']);
        await panel.getByRole('button',{name:copy.more}).tap();
        await panel.getByText('Still open',{exact:true}).waitFor();
        assert.deepEqual(await visible.allInnerTexts(),['New plan · version 2','Still open']);
        await filter.uncheck();
        await panel.getByText(copy.expired,{exact:true}).waitFor();
        assert.equal(await panel.locator('.drawerMessage').count(),4);
        assert.equal(await panel.getByText('Superseded',{exact:false}).count(),0);
        const back=panel.getByRole('button',{name:copy.drawerBack});
        const source=panel.getByRole('button',{name:copy.drawerConversation});
        const detail=panel.locator('.drawerDetail');
        for(const [label,state] of [['First choice','answered'],['Closed question','expired']]){
            await panel.getByText(label,{exact:true}).tap();
            await detail.locator('[data-state='+state+']').waitFor();
            assert(await back.evaluate(button=>{
                const box=button.getBoundingClientRect(), icon=button.querySelector('svg').getBoundingClientRect();
                return document.activeElement!==button && Math.abs(box.top+box.height/2-icon.top-icon.height/2)<1;
            }),'Back is centred without receiving automatic focus');
            assert.equal(await detail.locator('.questionSend:visible:disabled').count(),1);
            await back.tap();
        }
        await page.evaluate(()=>{Date.now=window.realNow; clockOffset=0;});
        for (const width of [320,1280,393]) {
            await page.setViewportSize({width,height:760});
            assert(await panel.evaluate(n=>Math.abs(n.getBoundingClientRect().right-innerWidth)<1 &&
                n.scrollWidth<=n.clientWidth && n.getBoundingClientRect().width<=420));
            if (process.env.SOHUB_TEST_SHOTS) await page.screenshot({path:process.env.SOHUB_TEST_SHOTS+'/drawer'+width+'.png'});
        }
        await panel.getByRole('button',{name:copy.drawerMedia,exact:true}).tap();
        await panel.locator('.drawerTile img').waitFor();
        // The departing tab retains an inert snapshot until its slide completes.
        await panel.locator('[data-exiting]').waitFor({state:'detached'});
        assert(await filter.isHidden());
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
        await detail.locator('.planCard').waitFor();
        await back.tap();
        assert.equal(await input.inputValue(),'New plan');
        await input.fill('decisions');
        const oldRow=panel.getByText('Old decision',{exact:true});
        await oldRow.scrollIntoViewIfNeeded();
        assert(await filter.isHidden());
        const position=()=>panel.locator('.drawerBody').evaluate(el=>el.scrollTop);
        const before=await position();
        assert(before>0);
        await oldRow.tap();
        await detail.getByRole('textbox').fill('Draft answer');
        await back.tap();
        assert.equal(await input.inputValue(),'decisions');
        assert.equal(await position(),before);
        assert.equal(await page.locator('#history article.highlight').count(),0);
        await oldRow.tap();
        assert.equal(await detail.getByRole('textbox').inputValue(),'Draft answer');
        await source.tap();
        await panel.waitFor({state:'hidden'});
        await page.locator('#history article.highlight').waitFor();
        assert.match(await page.locator('#history article.highlight').innerText(),/Old decision/);
        assert.equal(await draft.inputValue(),'Draft stays here');
        await page.locator('#openDrawer').tap();
        await latestRow.waitFor();
        await latestRow.tap();
        await detail.locator('.planCard').waitFor();
        assert.equal(await detail.locator('.questionSend').innerText(),'GO');
        await page.keyboard.press('Escape');
        await panel.waitFor({state:'hidden'});
        await page.locator('#openDrawer').tap();
        await latestRow.waitFor();
        await page.keyboard.press('Escape');
        await panel.waitFor({state:'hidden'});
        media = true;
        await page.evaluate(async data=>{
            const item = await pictures.add(active,new Blob([new Uint8Array(data)],{type:'image/png'}));
            item.at -= 3600000;
            renderChat();
        },[...png]);
        assert.equal(await page.locator('#history .screenShot').count(),0);
        await page.locator('#openDrawer').tap();
        await panel.getByRole('button',{name:copy.drawerMedia,exact:true}).tap();
        await panel.locator('.drawerTile:not(.savedPicture) img').waitFor();
        assert.equal(await panel.locator('.drawerTile').first().evaluate(tile=>tile.classList.contains('savedPicture')),false);
        await panel.locator('.savedPicture button').tap();
        await page.locator('#terminalViewer').waitFor();
        assert(await page.locator('#terminalPlayback').isHidden());
        await page.locator('#terminalDelete').click();
        await page.waitForFunction(async()=>!(await pictures.album(active,false)).length);
        media = true;
        await page.locator('#openDrawer').tap();
        await panel.getByRole('button',{name:copy.drawerMedia,exact:true}).tap();
        await panel.locator('.drawerTile img').waitFor();
        assert.equal(await panel.locator('.savedPicture').count(),0);
        await page.keyboard.press('Escape');
        // Real touch dispatch exercises implicit capture, cancellation and synthetic click suppression.
        const touch = await context.newCDPSession(page);
        const finger = (type,x,y) => touch.send('Input.dispatchTouchEvent',{
            type, touchPoints:type==='touchEnd'||type==='touchCancel' ? [] : [{x,y}]
        });
        const start = (x,y)=>finger('touchStart',x,y);
        const move = (x,y)=>finger('touchMove',x,y);
        const end = ()=>finger('touchEnd');
        const opener=page.locator('#openDrawer');
        const center=await opener.boundingBox();
        for (const back of [false,true]) {
            await start(center.x+center.width/2,center.y+center.height/2);
            await move(center.x-45,center.y+center.height/2);
            if (back) await move(center.x+center.width/2,center.y+center.height/2);
            await end();
            assert(!await panel.isVisible());
        }
        const settle = async node=>node.evaluate(async el=>{
            await new Promise(resolve=>requestAnimationFrame(resolve));
            await Promise.allSettled(el.getAnimations().map(anim=>anim.finished));
        });
        const strip=panel.locator('.drawerStrip');
        const mediaTab=panel.locator('[data-section=media]').and(panel.locator('button'));
        const currentTab=()=>panel.locator('.drawerTabs [aria-pressed=true]').getAttribute('data-section');
        const history=await page.locator('#history').boundingBox();
        const right=history.x+history.width;
        const startY=()=>page.locator('#history').evaluate(log=>{
            log.scrollTop=0;
            const box=log.getBoundingClientRect();
            for(let y=box.bottom-40;y>box.top+12;y-=8) {
                const target=document.elementFromPoint(box.right-50,y);
                if(log.contains(target) && !target.closest('a,button,input,textarea,select,summary,pre,table,.tableWrap,img,.questionCard,.imageRail')) return Math.round(y);
            }
            throw Error('No safe drag position in thread');
        });
        let y=await startY();
        const sessions=page.locator('#sessionDrawer');
        const sessionY=()=>page.locator('#history').evaluate(log=>{
            const rect=log.getBoundingClientRect();
            for(let y=rect.bottom-30;y>rect.top+5;y-=6){
                const target=document.elementFromPoint(rect.left+38,y);
                if(log.contains(target) && !target.closest('a,button,input,textarea,select,summary,pre,table,.tableWrap,img,.questionCard,.imageRail')) return Math.round(y);
            }
            throw Error('Missing start area');
        });
        for (const [x0,dx,dy] of [[10,180,0],[38,16,85],[38,36,0]]) {
            const leftY=await sessionY();
            await start(x0,leftY);
            await move(x0+dx,leftY+dy);
            await end();
            assert(!await sessions.isVisible());
        }
        for (const width of [800,393]) {
            await page.setViewportSize({width,height:760});
            const leftY=await sessionY();
            const origin=(await page.locator('#history').boundingBox()).x;
            await start(origin+38,leftY);
            await move(origin+91,leftY);
            await move(origin+207,leftY);
            await end();
            await sessions.locator('#rows .row').first().waitFor();
            await settle(sessions);
            assert.equal(await sessions.locator('#directory').count(),1);
            assert(!await panel.isVisible());
            await page.keyboard.press('Escape');
            await sessions.waitFor({state:'hidden'});
            await page.waitForFunction(()=>document.querySelector('#directory').hidden);
            assert.equal(await draft.inputValue(),'Draft stays here');
        }
        // Keep the system edge, vertical gestures and controls out of the drawer.
        for (const [x,dx,dy] of [[right-10,-190,0],[right-50,-35,118],[right-120,-130,0]]) {
            await start(x,y);
            await move(x+dx,y+dy);
            await end();
            assert(!await panel.isVisible());
        }
        y=await startY();
        await start(right-50,y);
        await move(right-90,y);
        await move(right-130,y);
        await page.waitForFunction(()=>document.querySelector('#threadDrawer[open]')?.getBoundingClientRect().left>innerWidth/2,null,{timeout:1500});
        await finger('touchCancel');
        await panel.waitFor({state:'hidden'});
        y=await startY();
        await start(right-50,y);
        await move(right-145,y);
        await move(right-255,y);
        await end();
        await panel.waitFor({state:'visible'});
        await settle(panel);
        await latestRow.waitFor();
        const box=await panel.locator('.drawerTabs').boundingBox();
        const mid=box.y+box.height/2;
        const x=box.x+box.width*.8;
        const drag=box.width*.6;
        const fromMedia=()=>start(x-drag,mid);
        const transfers=metrics.length;
        await start(x,mid);
        await move(x-drag/4,mid);
        await move(x-drag/2,mid);
        assert(await strip.evaluate(el=>{
            const [a,b]=[...el.children].map(c=>c.getBoundingClientRect());
            const bounds=el.parentElement.getBoundingClientRect();
            return a.right>bounds.left && b.left<bounds.right && Math.abs(a.right-b.left)<1;
        }));
        await page.waitForTimeout(125);
        await end();
        await settle(strip);
        assert.equal(await currentTab(),'interactions');
        assert.equal(metrics.length,transfers);
        // Recover connectivity mid-drag. No read while moving and no lost refresh on cancel.
        await start(x,mid);
        await move(x-40,mid);
        await move(x-80,mid);
        await page.evaluate(()=>window.dispatchEvent(new Event('online')));
        await page.waitForTimeout(70);
        assert.equal(metrics.length,transfers);
        const resumed=page.waitForRequest(req=>req.url().includes('category=interactions'));
        await finger('touchCancel');
        await resumed;
        await settle(strip);
        await latestRow.waitFor();
        assert.equal(metrics.length,transfers+1);
        // A horizontal stroke on a result must not also open its message.
        const rowBox=await latestRow.boundingBox();
        const ry=rowBox.y+rowBox.height/2;
        await start(x,ry);
        await move(x-drag/2,ry);
        await move(x-drag,ry);
        await end();
        await settle(strip);
        assert.equal(await currentTab(),'media');
        assert(await panel.isVisible());
        await fromMedia();
        await move(x-drag/2,mid);
        await move(x,mid);
        await end();
        await settle(strip);
        await latestRow.waitFor();
        // A fast, short sweep commits without passing the distance threshold.
        await start(x,mid);
        await move(x-30,mid);
        await move(x-112,mid);
        await end();
        await settle(strip);
        await panel.locator('.drawerPage:not([inert]) .drawerTile img').waitFor();
        assert.equal(await currentTab(),'media');
        await fromMedia();
        await move(x-drag/2,mid);
        await move(x,mid);
        await end();
        await settle(strip);
        assert.equal(await currentTab(),'interactions');
        // A keyboard choice uses the same indicator, without motion when requested.
        await page.emulateMedia({reducedMotion:'reduce'});
        await mediaTab.focus();
        await page.keyboard.press('Enter');
        assert.equal(await currentTab(),'media');
        assert.equal(await strip.evaluate(el=>el.getAnimations().length),0);
        const heading=await panel.locator('.drawerHeading').boundingBox();
        const line=heading.y+heading.height/2;
        await start(heading.x+28,line);
        await move(heading.x+138,line);
        await move(heading.x+238,line);
        await end();
        await panel.waitFor({state:'hidden'});
        assert.equal(await draft.inputValue(),'Draft stays here');
        // After a swipe Chromium may deliver the tap without a synthetic click.
        await opener.evaluate(node=>node.addEventListener('click',event=>event.stopImmediatePropagation(),
            {capture:true,once:true}));
        await page.locator('#openDrawer').tap();
        await latestRow.waitFor({timeout:4000});
        assert.equal(await currentTab(),'interactions');
        await start(x,mid);
        await move(x-drag/2,mid);
        await page.evaluate(()=>document.dispatchEvent(new Event('sohub-contact')));
        await end();
        await panel.waitFor({state:'hidden'});
        assert.equal(await panel.locator('.drawerMessage,[data-exiting]').count(),0);
        await touch.detach();
        assert.deepEqual(writes,[]);
        assert.deepEqual(errors,[]);
        assert(metrics.length>=6);
        for (const request of metrics) assert.deepEqual(request,[point.id,'continuous','12']);
        console.log('Conversation drawer, navigation, resolved and expired plans, media and stale reads passed');
    } finally { release(); await page.close(); }
    await actions(context,base);
};

async function actions(context,base) {
    const page=await context.newPage();
    const errors=[], sends=[];
    page.on('pageerror',err=>errors.push(err.message));
    page.setDefaultTimeout(10000);
    const point={name:'Build studio',id:crypto.randomUUID(),capabilities:['text.receive.v1']};
    const message=(text,actions)=>({id:crypto.randomUUID(),contact_point_id:point.id,direction:'incoming',
        created_at:new Date().toISOString(),content:{text,actions},deliveries:[{state:'received'}]});
    const open={kind:'open',url:'https://guide.example.org/notes',label:'Release notes'};
    const download={kind:'download',url:'https://builds.example.org/app.apk',label:'Download APK',icon:'download',detail:'Android preview'};
    const apk=message('**Stable** Android',{layout:'card',items:[download]});
    const update=message('Build available',{layout:'card',items:[{...download,label:'Update after sleep'}]});
    let recovered=false;
    const plan=message('Mobile review');
    plan.content.form=[{id:'decision',label:'Plan M · version 1',kind:'single',required:true,options:['GO','À revoir'],
        plan:{key:'M',version:1,title:'New mobile plan',progress:'0–100%',duration:'10 min',lots:[{name:'Review',result:'Preview',duration:'10 min'}]}}];
    const items=[apk,plan,...['inline','icon','full','row','stack'].map(layout=>message('**'+layout+'**',{
        layout,items:['row','stack'].includes(layout)?[open,{...open,label:'A'.repeat(80)}]:[open]
    })),message('Rejected destination',{layout:'icon',items:[{...open,icon:'download'}]}),...['javascript:alert(1)','https://invalid@example.org','http://example.org','https://bad host'].map(url=>
        message('Rejected destination',{layout:'row',items:[open,{...open,url}]}))];
    await page.route(base+'/app/v1/**',async route=>{
        const request=route.request(),url=new URL(request.url());
        let result={items:[]};
        if(url.pathname.endsWith('contacts.list.v1')) result.items=[point];
        if(url.pathname.endsWith('messages.list.v1')){
            result.items=url.searchParams.has('query')?[apk]:url.searchParams.has('category')?(recovered?[update,apk,plan]:[apk,plan]):items;
        }
        if(request.method()==='GET') return route.fulfill({json:{result}});
        const {request_id,input}=request.postDataJSON();
        sends.push(input);
        result={...message(input.content.text),content:input.content,direction:'outgoing',in_reply_to:input.in_reply_to};
        plan.answered_by=result.id;
        items.unshift(result);
        return route.fulfill({json:{request_id,result}});
    });
    let downloads=0;
    const serve=route=>{
        downloads++;
        return route.fulfill({body:'Fixture',contentType:'application/octet-stream',
            headers:{'Content-Disposition':'attachment; filename="app.apk"'}});
    };
    await context.route(download.url,serve);
    try {
        await page.goto(base+'/app/');
        await page.getByText(point.name,{exact:true}).first().click();
        const history=page.locator('#history'), panel=page.locator('#threadDrawer');
        const groups=history.locator('.messageActions');
        await groups.first().waitFor();
        assert.equal(await groups.count(),6);
        assert.equal(await history.getByText('Rejected destination').count(),5);
        assert.equal(await history.locator('.messageBody strong').count(),6);
        const card=history.locator('[data-layout=card] a');
        assert.equal(await card.getAttribute('download'),'');
        assert.match(await card.innerText(),/builds.example.org/);
        assert.equal(await groups.locator('[aria-label="Release notes"]').count(),1);
        assert.equal(await groups.locator('a[rel="noopener noreferrer"]').count(),8);
        for(const width of [320,1280]){
            await page.setViewportSize({width,height:760});
            assert(await groups.evaluateAll(nodes=>nodes.every(node=>node.scrollWidth<=node.clientWidth+1
                && [...node.children].every(link=>link.getBoundingClientRect().height>=44))));
            const shortcut=history.locator('.reviewPlan');
            await shortcut.scrollIntoViewIfNeeded();
            await shortcut.focus();
            const position=await history.evaluate(el=>el.scrollTop);
            await page.keyboard.press('Enter');
            const detail=panel.locator('.drawerDetail .planCard');
            await detail.waitFor();
            const description=await detail.innerText();
            await panel.locator('.drawerBack').click();
            await panel.getByText('New mobile plan',{exact:true}).click();
            assert.equal(await detail.innerText(),description);
            await page.keyboard.press('Escape');
            await panel.waitFor({state:'hidden'});
            assert.equal(await history.evaluate(el=>el.scrollTop),position);
            await history.evaluate(el=>{el.scrollTop=100});
            await page.locator('#openDrawer').click();
            await panel.getByText('New mobile plan',{exact:true}).click();
            assert.equal(await detail.innerText(),description);
            assert(await detail.evaluate(el=>el.scrollWidth<=el.clientWidth));
            if (process.env.SOHUB_TEST_SHOTS) {
                await page.screenshot({path:process.env.SOHUB_TEST_SHOTS+'/drawer-detail-'+width+'.png'});
            }
            await page.keyboard.press('Escape');
            await panel.waitFor({state:'hidden'});
            assert.equal(await history.evaluate(el=>el.scrollTop),100);
            assert.equal(await history.locator('.highlight').count(),0);
        }
        assert.equal(downloads,0);
        await page.setViewportSize({width:320,height:760});
        const file=page.waitForEvent('download');
        await card.tap();
        assert.equal((await file).suggestedFilename(),'app.apk');
        await page.locator('#openDrawer').tap();
        await panel.getByText('Download APK',{exact:true}).waitFor();
        recovered=true;
        await page.evaluate(()=>document.dispatchEvent(new Event('sohub-local-read')));
        await panel.getByText('Update after sleep',{exact:true}).waitFor({timeout:3000});
        assert.equal(downloads,1);
        assert.deepEqual(sends,[]);
        await panel.getByRole('searchbox').fill('APK');
        await panel.getByText('Download APK',{exact:true}).click();
        const second=page.waitForEvent('download');
        await panel.locator('.drawerDetail a[download]').press('Enter');
        assert.equal((await second).suggestedFilename(),'app.apk');
        assert.equal(downloads,2);
        assert.deepEqual(sends,[]);
        await panel.locator('.drawerBack').click();
        await panel.getByRole('searchbox').fill('');
        await panel.getByText('New mobile plan',{exact:true}).click();
        assert.deepEqual(await panel.locator('.planCard button:visible').allTextContents(),['GO']);
        await panel.getByRole('button',{name:'GO',exact:true}).click();
        await panel.locator('.planCard[data-state=answered]').waitFor();
        assert.equal(sends.length,1);
        assert.equal(sends[0].in_reply_to,plan.id);
        assert.deepEqual(sends[0].content.answers,[{id:'decision',values:['GO']}]);
        assert.equal(sends[0].content.text,'Plan M · version 1: "GO"');
        assert.match(await panel.locator('.drawerDetail').innerText(),/GO envoyé/);
        assert.deepEqual(errors,[]);
        console.log('Shared detail, single plan decision, structured links and APK download passed');
    } finally { await context.unroute(download.url,serve); await page.close(); }
}
