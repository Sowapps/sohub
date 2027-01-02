// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const copy = require('../../web/locales/fr.json');

// Exercise the interactions together. A passing width check says nothing about reachability.
module.exports = async function acceptance(context,base) {
    const page = await context.newPage();
    page.setDefaultTimeout(20000);
    const errors = [], writes = [];
    let hideParticipant=false;
    page.on('pageerror', e => errors.push(e.message));
    const peers = ['Alpha','Bravo'].map(name=>({name,id:crypto.randomUUID(),
        capabilities:['text.receive.v1','image.receive.v1','turn.steer.v1']}));
    const ref = {id:crypto.randomUUID(),contact_point_id:peers[0].id,direction:'incoming',
        created_at:new Date().toISOString(),content:{text:'Answer this with a photo'},deliveries:[{state:'received'}]};
    const held={...ref,id:crypto.randomUUID(),direction:'outgoing',deliveries:[{state:'transmitted'}],
        content:{text:'Mobile request'},withheld_at:ref.created_at,started_at:ref.created_at};
    let unread = 0, gate, listGate, releaseList;
    await page.route(base+'/app/v1/**',async route=>{
        const req=route.request(), url=new URL(req.url()), op=url.pathname.split('/').pop();
        if (req.method()!=='GET') { writes.push(op); return route.abort(); }
        const result={items:[]};
        if(op==='contacts.list.v1' && listGate) await listGate;
        if(op==='contacts.list.v1') result.items=[peers[0],{...peers[1],unread}];
        if(op==='messages.list.v1' && url.searchParams.get('contact_point_id')===peers[0].id) {
            if (hideParticipant) return route.fulfill({status:404,json:{error:{code:'not_found'}}});
            if (gate) await gate;
            result.items=[held,ref];
        }
        if(op==='messages.inbox.v1') result.unopened=unread>0;
        return route.fulfill({json:{result}});
    });
    let release;
    try {
        await page.goto(base+'/app/');
        const rows=page.locator('#rows button'), draft=page.locator('#draft');
        await page.evaluate(()=>{
            window.keyboardRequests=[];
            Object.defineProperty(navigator,'virtualKeyboard',{configurable:true,value:{show(){
                const node=document.activeElement;
                window.keyboardRequests.push([node.id,node.readOnly]);
            }}});
        });
        await rows.first().focus();
        for (const n of [3,0,1]) {
            unread=n;
            await page.evaluate(()=>load(false,true));
            assert.equal(await rows.nth(1).locator('.unread').allTextContents().then(a=>a.join()),n?String(n):'','Unread on unfocused contact');
            assert(await rows.first().evaluate(e=>e===document.activeElement));
        }
        await rows.first().tap();
        await page.waitForFunction(()=>active?.initialized);
        assert(await draft.evaluate(node=>document.activeElement!==node && !node.readOnly));
        assert.equal(await page.locator('#recipient').evaluate(node=>getComputedStyle(node).outlineStyle),'none');
        assert.deepEqual(await page.evaluate(()=>window.keyboardRequests),[]);
        await draft.tap();
        assert(await draft.evaluate(node=>document.activeElement===node));
        await page.keyboard.type('Original draft');
        assert.equal(await draft.inputValue(),'Original draft');
        const originalSize=page.viewportSize();
        for(const width of [320,393,840,859,860,1024]){
            await page.setViewportSize({width,height:700});
            await page.waitForTimeout(170);
            const edges=await page.evaluate(()=>{
                const rect=selector=>document.querySelector(selector).getBoundingClientRect();
                const area=rect('main'), incoming=rect('#history .incoming'), outgoing=rect('#history .outgoing');
                const input=rect('#draft');
                const ratio=innerWidth<860 ? .94 : .78;
                const target=document.querySelector('#history').clientWidth*ratio;
                for (const bubble of [incoming,outgoing]) {
                    if (Math.abs(bubble.width-target)>.1)
                        throw new Error('Bubble at '+innerWidth+' px measures '+bubble.width+' instead of '+target);
                }
                return [incoming.left-area.left, area.right-outgoing.right, input.left-area.left, area.right-input.right,
                    document.documentElement.scrollWidth<=innerWidth];
            });
            assert.deepEqual(edges.slice(0,2),width<860?[9,9]:[36,36]);
            assert.equal(edges[4],true);
            if(width<860) assert.deepEqual(edges.slice(2,4),[12,12]);
            if(process.env.SOHUB_TEST_SHOTS) await page.screenshot({path:process.env.SOHUB_TEST_SHOTS+'/entry'+width+'.png'});
        }
        await page.setViewportSize(originalSize);
        await draft.evaluate(field=>field.setSelectionRange(2,5));
        await page.evaluate(()=>syncHistory(false,true));
        assert.deepEqual(await draft.evaluate(n=>[n===document.activeElement,n.selectionStart,n.selectionEnd]),[true,2,5]);
        await page.locator('#details').focus();
        await page.evaluate(()=>syncHistory(false,true));
        assert(await page.locator('#details').evaluate(n=>n===document.activeElement));
        assert.equal(await page.evaluate(()=>window.keyboardRequests.length),0);
        console.log('Unfocused entry, bilateral gutters and refresh focus passed');
        assert.equal(await page.locator('#history article.outgoing small').innerText(),
            copy.replyWithheld);
        const saved=()=>page.waitForFunction(()=>active.initialized && !active.draftSaving && !active.draftFailed && active.savedDraft===active.text);
        await saved();
        await draft.focus();
        await page.locator('#formatDraft').click();
        const mention=page.locator('[data-edit="mention"]');
        await mention.click();
        await page.getByRole('button',{name:'@Alpha'}).waitFor();
        hideParticipant=true;
        await page.evaluate(async()=>{await active.readDone; await syncHistory();});
        const refusal=page.locator('#history .historyState[data-state="refused"]'), form=page.locator('#conversation form');
        const assertRefused=async()=>{
            assert(await mention.isDisabled());
            assert.equal(await page.getByRole('button',{name:'@Alpha'}).count(),0);
            assert(await refusal.isVisible());
            assert(await form.isHidden());
        };
        await assertRefused();
        hideParticipant=false;
        await page.evaluate(()=>syncHistory(false,true));
        await assertRefused();
        // Only an explicit re-entry lifts the refusal.
        await page.goBack();
        await rows.first().waitFor();
        await page.waitForFunction(()=>!loadingDirectory);
        await rows.first().tap();
        await page.waitForFunction(()=>active?.authorized && !active.syncing
            && document.querySelector('#draft').value==='Original draft' && !document.querySelector('#draft').readOnly);
        assert(await draft.evaluate(node=>document.activeElement!==node));
        await draft.tap();
        const format=page.locator('#formatDraft');
        if(await format.getAttribute('aria-expanded')!=='true') await format.click();
        assert(await mention.isEnabled());
        await format.click();
        unread=4;
        await page.evaluate(()=>{directoryUpdate=Date.now()-6000;refreshVisible()});
        await page.waitForFunction(()=>!loadingDirectory);
        assert.equal(await rows.nth(1).locator('.unread').textContent(),'4');
        listGate=new Promise(resolve=>{releaseList=resolve;});
        await page.goBack();
        await rows.first().waitFor();
        await page.waitForFunction(()=>loadingDirectory);
        assert.equal(await page.locator('#feedback').textContent(),'');
        assert.equal(await rows.nth(1).locator('.unread').innerText(),'4');
        releaseList();
        await page.waitForFunction(()=>!loadingDirectory);
        gate=new Promise(resolve=>{release=resolve;});
        await rows.first().tap();
        await draft.waitFor();
        await page.waitForTimeout(300);
        assert.equal(await page.locator('#syncStatus').textContent(),'');
        assert.equal(await page.locator('#history article.outgoing').count(),1);
        assert(!await draft.isEditable(),'A pending restore must not replace the previous draft');
        assert(await draft.evaluate(node=>document.activeElement!==node));
        await draft.tap();
        assert(await draft.evaluate(node=>document.activeElement===node));
        await page.keyboard.type('early edit');
        assert.equal(await draft.inputValue(),'');
        assert.equal(await page.evaluate(()=>active.draftRevision||0),0);
        release();
        await page.waitForFunction(()=>document.querySelector('#draft').value==='Original draft');
        assert(await draft.evaluate(node=>document.activeElement===node && !node.readOnly));
        await draft.fill('Edit after recovery');
        await saved();
        await page.reload();
        await page.waitForFunction(()=>active?.initialized);
        assert.equal(await draft.inputValue(),'Edit after recovery');
        await page.locator('article.incoming .bubbleOptions').tap();
        await page.getByText(copy.reply,{exact:true}).tap();
        await page.locator('#quoteDraft').waitFor();
        await page.evaluate(async()=>{
            const original=File.prototype.arrayBuffer;
            window.retryFileRead=()=>{File.prototype.arrayBuffer=original};
            File.prototype.arrayBuffer=()=>Promise.reject(new Error('temporarily unavailable'));
            const data=new DataTransfer(),blob=await(await fetch('/app/icon-192.png')).blob();
            for(let i=0;i<4;i++) data.items.add(new File([blob],'test'+i+'.png',{type:'image/png'}));
            document.querySelector('#draft').dispatchEvent(new ClipboardEvent('paste',{clipboardData:data}));
        });
        await page.locator('#imageRail img').nth(3).waitFor();
        await page.waitForFunction(()=>active.draftFailed && !active.selecting && !active.draftSaving);
        await page.evaluate(()=>window.retryFileRead());
        const text='A longer message before sending. '.repeat(9);
        await draft.fill(text);
        await saved();
        for(const [width,height] of [[393,810],[393,430],[360,380],[320,340],[800,325]]) {
            await page.setViewportSize({width,height});
            await draft.focus();
            await page.waitForTimeout(190);
            const issues=await page.evaluate(()=>{
                const rect=s=>document.querySelector(s).getBoundingClientRect();
                const send=rect('.compose .primary'), input=rect('#draft'), form=rect('.compose');
                const problems=[];
                const field=document.querySelector('#draft'), style=getComputedStyle(field);
                if (field.clientHeight<parseFloat(style.lineHeight) || parseFloat(style.borderBlockStartWidth)<10 ||
                    parseFloat(style.borderBlockEndWidth)<10) problems.push('scrolling text inset');
                if (document.documentElement.scrollWidth>innerWidth) problems.push('overflow');
                if (Math.abs(send.width-form.width)>1 || Math.abs(send.left-form.left)>1
                    || Math.abs(send.width-input.width)>1) problems.push('single action width');
                if (input.top<0 || input.bottom>send.top || send.bottom>innerHeight || send.height<44 ||
                    !document.elementFromPoint(send.x+send.width/2,send.y+send.height/2)?.closest('.primary')) problems.push('send unreachable');
                if (rect('.composeTools').bottom>input.top) problems.push('tools overlap');
                return problems;
            });
            assert.deepEqual(issues,[],width+'x'+height+' '+issues.join(', '));
            if(process.env.SOHUB_TEST_SHOTS) await page.screenshot({path:process.env.SOHUB_TEST_SHOTS+'/mixed'+width+'-'+height+'.png'});
        }
        await page.goBack();
        await page.evaluate(()=>{
            const read=Blob.prototype.arrayBuffer;
            Blob.prototype.arrayBuffer=function(){
                Blob.prototype.arrayBuffer=read;
                return new Promise(resolve=>{window.restoreDraft=()=>resolve(read.call(this))});
            };
        });
        await rows.first().tap();
        await page.waitForFunction(()=>window.restoreDraft && active.authorized);
        assert(!await draft.isEditable(),'A delayed local read must also hold the editor');
        await page.locator('#details').focus();
        await page.evaluate(()=>window.restoreDraft());
        await page.waitForFunction(()=>active?.initialized);
        assert.equal(await draft.inputValue(),text);
        assert(await page.locator('#details').evaluate(n=>n===document.activeElement));
        await page.reload();
        await page.waitForFunction(()=>active?.initialized);
        assert.equal(await draft.inputValue(),text);
        assert.equal(await page.locator('#imageRail img').count(),4,'Mixed draft lost its images');
        assert.equal(await page.evaluate(()=>active.reply),ref.id);
        assert(await page.evaluate(async()=>{
            const expected=new Uint8Array(await (await fetch('/app/icon-192.png')).arrayBuffer());
            for (const {file} of active.files) {
                const bytes=new Uint8Array(await file.arrayBuffer());
                if (file.type!=='image/png'||bytes.length!==expected.length||bytes.some((v,i)=>v!==expected[i])) return false;
            }
            return true;
        }));
        await page.setViewportSize({width:393,height:810});
        await page.locator('#imageRail div button:last-child').first().tap();
        await saved();
        await page.reload();
        await page.waitForFunction(()=>active?.initialized);
        assert.equal(await page.locator('#imageRail img').count(),3);
        await page.goBack();
        await rows.nth(1).tap();
        await page.waitForFunction(()=>active?.initialized);
        assert.equal(await draft.inputValue(),'');
        assert.equal(await page.locator('#imageRail img').count(),0);
        assert(await page.locator('#quoteDraft').isHidden());
        // A damaged record must neither send nor freeze the editor or another contact.
        await page.evaluate(async()=>new Promise((resolve,reject)=>{
            const req=indexedDB.open('sohub-drafts');
            req.onsuccess=()=>{
                const tx=req.result.transaction('drafts','readwrite');
                tx.objectStore('drafts').put({parts:[]},'sohub.draft.v1/'+document.body.dataset.scope+'/'+active.point.id);
                tx.oncomplete=()=>{req.result.close(); resolve()};
                tx.onabort=()=>reject(tx.error);
            };
        }));
        for (let i=0;i<2;i++) {
            await page.reload();
            await page.waitForFunction(()=>active?.initialized);
            assert.match(await page.locator('#notice').innerText(),/illisible/);
            assert(await draft.isEditable());
        }
        await page.goBack();
        await rows.first().tap();
        await page.waitForFunction(()=>active?.initialized);
        assert.equal(await draft.inputValue(),text);
        assert.equal(await page.locator('#imageRail img').count(),3);
        assert.equal(await page.evaluate(()=>active.reply),ref.id);
        await page.goBack();
        await rows.nth(1).tap();
        await page.waitForFunction(()=>active?.initialized);
        await draft.fill('New after warning');
        await saved();
        await page.reload();
        await page.waitForFunction(()=>active?.initialized);
        assert.equal(await draft.inputValue(),'New after warning');
        assert.deepEqual(writes,[]);
        // Simulate an interrupted first read in the very same window as the mixed draft.
        await page.goBack();
        await rows.first().waitFor();
        const offlineEntry=async text=>{
            await context.setOffline(true);
            await rows.first().tap();
            await draft.fill(text);
            assert(await page.evaluate(()=>!active.authorized && !!active.offlineWriter && !active.release));
            assert(await page.locator('.compose .primary').isDisabled());
            assert.equal(await page.locator('#imageRail img').count(),0);
            await context.setOffline(false);
            await page.waitForFunction(()=>active.initialized && !active.draftSaving);
            assert.equal(await draft.inputValue(),text);
            assert.equal(await page.locator('#imageRail img').count(),0);
            assert(await page.locator('#quoteDraft').isHidden());
        };
        await offlineEntry('Isolated first draft');
        await page.reload();
        await page.waitForFunction(()=>active?.initialized);
        assert.equal(await draft.inputValue(),'Isolated first draft');
        // The default editor remains reserved after reload even when a
        // second app opens without inheriting session storage.
        const other=await context.newPage();
        try {
            await other.route(base+'/app/v1/**',r=>r.fulfill({json:{result:{
                items:r.request().url().includes('contacts.list')?[peers[0]]:[]}}}));
            await other.goto(base+'/app/');
            await other.locator('#rows button').first().tap();
            await other.waitForFunction(()=>active?.initialized);
            assert.equal(await other.locator('#draft').inputValue(),'');
            assert.equal(await other.locator('#imageRail img').count(),0);
            assert(await other.locator('#quoteDraft').isHidden());
        } finally {await other.close()}
        // Inherit exactly the same session storage and attempt a second edit.
        const hints=await page.evaluate(()=>Object.fromEntries(Object.entries(sessionStorage)
            .filter(([k])=>k.startsWith('sohub-outbox/'))));
        assert(Object.keys(hints).some(k=>k.includes('/previous/')));
        assert(Object.values(hints).every(v=>v==='' || /^[a-f0-9-]{36}$/.test(v)));
        const duplicate=await context.newPage();
        try {
            await duplicate.addInitScript(hints=>Object.assign(sessionStorage,hints),hints);
            await duplicate.route(base+'/app/v1/**',r=>r.fulfill({json:{result:{
                items:r.request().url().includes('contacts.list')?[peers[0]]:[]}}}));
            await duplicate.goto(base+'/app/');
            await context.setOffline(true);
            await duplicate.locator('#rows button').first().tap();
            assert.equal(await duplicate.locator('#draft').inputValue(),'');
            await duplicate.locator('#draft').fill('Separate window');
            await context.setOffline(false);
            await duplicate.waitForFunction(()=>active?.initialized);
            assert(!await duplicate.evaluate(()=>Object.keys(sessionStorage).some(k=>
                k.endsWith('/previous/'+active.writer))));
            await duplicate.waitForFunction(()=>active.savedDraft==='Separate window');
            assert.equal(await draft.inputValue(),'Isolated first draft');
        } finally {await context.setOffline(false);await duplicate.close()}
        const written=[];
        await page.route('**/messages.send.v1',r=>{
            const {request_id,input}=r.request().postDataJSON();
            written.push(input.content.text);
            return r.fulfill({json:{request_id,result:{...held,id:crypto.randomUUID(),content:input.content}}});
        });
        await page.locator('.compose .primary').tap();
        await page.waitForFunction(()=>!active.queue.length && !active.draftSaving);
        assert.equal(await draft.inputValue(),'');
        await page.reload();
        await page.waitForFunction(()=>active?.initialized);
        assert.equal(await draft.inputValue(),text,'Separate offline text hid the earlier encrypted draft');
        assert.equal(await page.locator('#imageRail img').count(),3);
        assert.equal(await page.evaluate(()=>active.reply),ref.id);
        await page.goBack();
        await rows.first().waitFor();
        await offlineEntry('Clear this');
        await draft.fill('');
        await saved();
        await page.goBack();
        await rows.first().tap();
        await page.waitForFunction(()=>active?.initialized);
        assert.equal(await draft.inputValue(),text);
        assert.deepEqual(written,['Isolated first draft']);
        console.log('Prior mixed draft recovered after offline send and clear, duplicate isolated');
        assert.deepEqual(errors,[]);
        console.log('Emulated browser verified focused directory, delayed read, mixed draft, full width and reduced viewport.');
    } finally { release?.(); await page.close(); }
};
