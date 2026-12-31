// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const copy = require('../../web/locales/fr.json');

module.exports = async function images(context,base) {
    const page = await context.newPage();
    page.setDefaultTimeout(20000);
    const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    const point = {name:'Photos',id:crypto.randomUUID(),capabilities:['text.receive.v1','image.receive.v1','turn.steer.v1']};
    const legacy = {name:'Legacy',id:crypto.randomUUID(),capabilities:['text.receive.v1']};
    const reference = {id:crypto.randomUUID(),contact_point_id:point.id,direction:'incoming',
        content:{text:'Which design?'},deliveries:[{state:'received'}]};
    const history = [];
    const originals = new Map();
    const png = require('node:fs').readFileSync(__dirname+'/../../web/icon-192.png');
    let interrupt = true, refused, downloads = 0;
    await page.route(base+'/app/v1/**',r=>{
        const url = r.request().url();
        if (url.includes('messages.send')) {
            const {content,in_reply_to} = r.request().postDataJSON().input;
            history.unshift({id:crypto.randomUUID(),contact_point_id:point.id,direction:'outgoing',
                content,in_reply_to,deliveries:[{state:'recorded'}]});
            return r.fulfill({json:{request_id:r.request().postDataJSON().request_id,result:history[0]}});
        }
        return r.fulfill({json:{result:{items:url.includes('contacts.list')?[legacy,point]:
            url.includes('messages.list')?[...history,reference]:[]}}});
    });
    await page.route(base+'/app/images/**',r=>{
        const req = r.request();
        if (req.method()==='GET') {
            const url = new URL(req.url());
            if (url.pathname.endsWith(refused)) return r.fulfill({status:403});
            if (url.search) {
                downloads++;
                return r.fulfill({body:png, contentType:'application/octet-stream'});
            }
            return r.fulfill({json:{ticket:'1234567890.'+'a'.repeat(64),type:'image/png',
                digest:require('node:crypto').createHash('sha256').update(png).digest('hex')}});
        }
        if (interrupt) {
            interrupt = false;
            return r.abort();
        }
        originals.set(req.url().split('/').pop(),req.postDataBuffer());
        return r.fulfill({json:{offset:req.postDataBuffer().length}});
    });
    try {
        await page.goto(base+'/app/');
        await page.getByText('Legacy',{exact:true}).click();
        assert.equal(await page.locator('#attach').isVisible(),false);
        await page.locator('#back').click();
        await page.getByText('Photos',{exact:true}).click();
        const editor=page.locator('#draft');
        assert(await editor.evaluate(node=>document.activeElement===node));
        const opened=await editor.boundingBox();
        await editor.blur();
        const resting=await editor.boundingBox();
        assert(opened.height>=resting.height+22);
        await editor.tap();
        assert((await editor.boundingBox()).height >= resting.height+22,JSON.stringify([resting,await editor.boundingBox()]));
        await editor.blur();
        assert.equal((await editor.boundingBox()).height,resting.height);
        await editor.fill('Review this');
        const choose = async (label,count)=>{
            await page.locator('#attach').tap();
            const file = page.waitForEvent('filechooser');
            await page.getByRole('button',{name:label}).tap();
            await (await file).setFiles(Array.from({length:count},()=>({name:'one.png',mimeType:'image/png',buffer:png})));
        };
        const toggle = page.locator('#mediaDialog').getByRole('switch',{name:copy.guideNext});
        await page.locator('#attach').tap();
        await toggle.tap();
        await page.keyboard.press('Escape');
        assert(await page.locator('#timing').isVisible());
        await page.locator('#timing').tap();
        await toggle.tap();
        await page.keyboard.press('Escape');
        assert(await page.locator('#timing').isHidden());
        await page.locator('#attach').tap();
        await toggle.tap();
        await page.keyboard.press('Escape');
        await choose(copy.gallery,2);
        await page.locator('#imageRail img').nth(1).waitFor();
        assert.equal(await page.locator('#camera').getAttribute('capture'),'environment');
        await choose(copy.camera,1);
        await page.locator('#imageRail img').nth(2).waitFor();
        await page.evaluate(async ()=>{
            const data = new DataTransfer();
            const blob = await (await fetch('/app/icon-192.png')).blob();
            data.items.add(new File([blob],'test.png',{type:'image/png'}));
            document.querySelector('#draft').dispatchEvent(new ClipboardEvent('paste',{clipboardData:data}));
        });
        const rail = page.locator('#imageRail');
        await rail.locator('img').nth(3).waitFor();
        await rail.evaluate(node=>{
            const root=document.documentElement;
            const initial=root.dataset.mode;
            for (const mode of ['light','dark']) {
                root.dataset.mode=mode;
                for (const image of node.querySelectorAll('img')) {
                    const box=getComputedStyle(image.parentElement);
                    if (box.borderStyle!=='solid' || parseFloat(box.borderWidth)<1 || box.borderColor===box.backgroundColor)
                        throw Error('Missing image boundary in '+mode);
                }
            }
            if (initial) root.dataset.mode=initial;
            else delete root.dataset.mode;
        });
        assert(await rail.evaluate(el=>el.scrollWidth>el.clientWidth && el.offsetHeight < 100));
        assert.equal(await page.locator('#draft').inputValue(),'Review this');
        const reply = async () => {
            await page.locator('article.incoming .bubbleOptions').tap();
            await page.getByText(copy.reply,{exact:true}).tap();
            await page.locator('#quoteDraft').waitFor();
        };
        await reply();
        await page.locator('#cancelReply').tap();
        await page.locator('#quoteDraft').waitFor({state:'hidden'});
        assert.equal(await rail.locator('img').count(),4);
        await reply();
        if (process.env.SOHUB_TEST_SHOTS) await page.screenshot({path:process.env.SOHUB_TEST_SHOTS+'/images.png'});
        await rail.locator('img').last().tap({position:{x:12,y:49}});
        await page.locator('#mediaDialog img').waitFor();
        await page.waitForFunction(() => document.querySelector('#mediaDialog img').complete);
        if (process.env.SOHUB_TEST_SHOTS) await page.screenshot({path:process.env.SOHUB_TEST_SHOTS+'/picture.png'});
        assert(await page.evaluate(() => document.querySelector('#mediaDialog button:last-child').getBoundingClientRect().top
            - document.querySelector('#mediaDialog img').getBoundingClientRect().bottom >= 8),'The picture stays clear of the button');
        await page.locator('#mediaDialog button').last().tap();
        await rail.locator('button[aria-label]').last().tap();
        assert.equal(await rail.locator('img').count(),3);
        // Hold only the wall clock while testing manual recovery. A slow test
        // host must not race the automatic retry exercised in retry.cjs.
        await page.evaluate(()=>{ const now = Date.now(); window.realNow = Date.now; Date.now = ()=>now; });
        await page.locator('.primary').tap();
        await page.getByText(/Nouvel essai automatique/).waitFor();
        assert.equal(history.length,0);
        assert.equal(await page.locator('#quoteDraft').isVisible(),false);
        assert.equal(await page.locator('article.local img').count(),3);
        assert.equal(await editor.inputValue(),'');
        await page.locator('.retrySend').tap();
        await page.evaluate(()=>{ Date.now = window.realNow; delete window.realNow; });
        await page.locator('article.outgoing:not(.local) img').last().waitFor();
        assert.equal(history.length,1);
        assert.equal(history[0].in_reply_to,reference.id);
        assert.equal(await page.locator('#quoteDraft').isVisible(),false);
        assert.equal(history[0].content.timing,'steer');
        assert(await page.locator('#timing').isHidden());
        assert.equal(history[0].content.text,'Review this');
        assert.equal(history[0].content.images.length,3);
        for (const id of history[0].content.images) assert.deepEqual(originals.get(id),png);
        assert.equal(await rail.isVisible(),false);
        refused = history[0].content.images[2];
        await page.reload();
        await page.waitForFunction(()=>active?.initialized);
        await page.waitForFunction(()=>Array.from(document.querySelectorAll('#history .imageRail img'))
            .filter(img=>img.naturalWidth===192).length===2);
        assert.equal(await page.locator('#history .imageRail button').count(),3);
        assert.equal(await page.locator('#history .imageRail img').count(),2);
        assert.equal(downloads,2);
        let release;
        const stalled = new Promise(resolve=>{release=resolve;});
        await page.route(base+'/app/images/'+refused,async route=>{
            await stalled;
            await route.fulfill({status:404});
        });
        const failed = page.waitForResponse(response=>response.url().endsWith(refused));
        await page.locator('#history .imageRail button').last().click();
        await page.locator('#mediaDialog .pendingMedia').waitFor();
        await page.locator('#mediaDialog button').last().click();
        release();
        await (await failed).finished();
        assert.equal(await page.locator('#mediaDialog[open]').count(),0);
        console.log('Cold image previews restored, private denial retained a text action');
        assert.deepEqual(errors,[]);
        console.log('Gallery, camera hint, paste, horizontal draft, preview, removal and upload retry passed.');
    } finally { await page.close(); }
};
