// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const t = require('../../web/locales/fr.json');

module.exports = async function documents(context,base) {
    const page = await context.newPage();
    page.setDefaultTimeout(7500);
    const errors = [], writes = [], uploads = [];
    const receipts = new Map(), wrongPath = [];
    await page.route(base+'/app/images/**',route=>{
        wrongPath.push(route.request().url());
        return route.abort();
    });
    const contact = {name:'Files',id:crypto.randomUUID(),capabilities:['text.receive.v1','send.device.v1']};
    page.on('pageerror',e=>errors.push(String(e)));
    await page.route(base+'/app/form-files/**',async route=>{
        const req=route.request(), data=req.postDataBuffer();
        uploads.push({id:req.url().split('/').pop(),headers:req.headers(),data});
        return route.fulfill({json:{offset:data.length}});
    });
    await page.route(base+'/app/v1/**',async route=>{
        const req=route.request(), path=new URL(req.url()).pathname;
        if (path.endsWith('messages.send.v1')) {
            const {request_id,input}=req.postDataJSON();
            writes.push(input);
            const result={id:crypto.randomUUID(),contact_point_id:contact.id,content:input.content,deliveries:[{state:'recorded'}]};
            receipts.set(request_id,result);
            return route.fulfill({json:{request_id,result}});
        }
        if (path.endsWith('messages.get.v1')) {
            const result=receipts.get(new URL(req.url()).searchParams.get('original_request_id'));
            return result ? route.fulfill({json:{result}}) : route.fulfill({status:404,json:{error:{code:'not_found'}}});
        }
        const items=path.endsWith('contacts.list.v1') ? [contact] : [];
        return route.fulfill({json:{result:{items}}});
    });
    const first={name:'Réunion.md',mimeType:'text/markdown',buffer:Buffer.from('# Salut')};
    const second={name:'notes.php',mimeType:'application/octet-stream',buffer:Buffer.from('<?php exit;')};
    const select=async files=>{
        await page.locator('#attach').tap();
        const chosen=page.waitForEvent('filechooser');
        await page.getByRole('button',{name:t.document,exact:true}).tap();
        await (await chosen).setFiles(files);
    };
    const ready=()=>page.waitForFunction(()=>active?.initialized && !recovery.pending(active));
    try {
        await page.goto(base+'/app/');
        await page.getByText(contact.name,{exact:true}).click();
        await ready();
        await page.locator('#draft').fill('Review');
        await select(first);
        await page.getByRole('button',{name:t.removeDocument+' '+first.name}).tap();
        assert.equal(await page.locator('.documentTile').count(),0);
        await select([first,second]);
        await select({...first,buffer:Buffer.alloc(0)});
        await page.waitForFunction(text=>document.querySelector('#notice').textContent===text,t.attachmentLimit);
        assert.equal(await page.locator('#draft').inputValue(),'Review');
        assert.equal(await page.locator('#imageRail .documentTile').count(),2);
        assert.equal(uploads.length,0);
        await page.waitForFunction(()=>!active.draftSaving && !active.selecting);
        await page.reload();
        await ready();
        await page.locator('#imageRail .documentTile').nth(1).waitFor();
        await page.locator('#sendMessage').tap();
        await page.waitForFunction(()=>active?.queue.length===0);
        assert.deepEqual(errors,[]);
        assert.equal(writes.length,1);
        assert.equal(writes[0].target.id,contact.id);
        assert.equal(writes[0].content.images,undefined);
        assert.equal(uploads.length,2);
        for (const [i,file] of [first,second].entries()) {
            const {id,headers,data}=uploads[i];
            assert.equal(headers['x-sohub-document'],'1');
            assert.equal(decodeURIComponent(headers['x-sohub-name']),file.name);
            assert.deepEqual(data,file.buffer);
            assert.deepEqual(writes[0].content.documents[i],{id,name:file.name,size:data.length});
        }
        // A still-active r7 worker knows only "outbox" and only takes slots
        // marked true. The page owns fallback until the new worker activates.
        await page.evaluate(()=>{
            Object.defineProperty(navigator,'userAgent',{value:'Android'});
            window.slots=[];
            const add=IDBObjectStore.prototype.add;
            IDBObjectStore.prototype.add=function(record,...args){
                if (this.name==='pending') slots.push(record.background);
                return add.call(this,record,...args);
            };
            const old={postMessage({type}){ if(type==='outbox') throw new Error('Legacy handoff'); }};
            Object.defineProperty(navigator.serviceWorker,'controller',{value:old});
            const content={images:['stale']};
            transmission.bindFiles(content,[{document:{name:'ok'}}]);
            if ('images' in content) throw Error('Stale image ID');
        });
        for (const mimeType of ['application/octet-stream','']) {
            await select({...first,mimeType});
            await page.locator('#sendMessage').tap();
            await page.waitForFunction(()=>active?.queue.length===0);
            await page.evaluate(()=>{
                navigator.serviceWorker.controller.postMessage=({type,view,target},[port])=>{
                    if (type!==transmission.documentTransfer) throw Error('Missing document handoff');
                    port.postMessage('accepted');
                    transmission.run(view,target).finally(()=>port.postMessage('finished'));
                };
            });
        }
        assert.deepEqual(await page.evaluate(()=>window.slots),['outbox-documents-v1','outbox-documents-v1']);
        assert.equal(writes.length,3);
        assert.equal(uploads.length,4);
        assert(uploads.slice(2).every(file=>file.data.equals(first.buffer)));
        assert.deepEqual(wrongPath,[]);
        assert.deepEqual(errors,[]);
        console.log('Document draft, refusal, reload, removal, ordered transfer and worker upgrade passed');
    } finally { await page.close(); }
};
