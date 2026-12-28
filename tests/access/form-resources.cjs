// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

const assert=require('node:assert/strict');
const {createHash}=require('node:crypto');
const path=require('node:path');
module.exports=async function fileField(context,base) {
    const page=await context.newPage(),errors=[];
    page.setDefaultTimeout(7500);
    page.on('pageerror',e=>errors.push(e.message));
    const key=crypto.randomUUID(), target=crypto.randomUUID();
    let interrupted=false, revision=0, draft, conflict=false, loseSave=false;
    const offsets=[],store=new Map();
    await page.route(base+'/app/form-files/**',async route=>{
        const req=route.request(),headers=req.headers(),id=req.url().split('/').pop();
        assert(headers['x-sohub-view']);
        if(req.method()==='DELETE'){
            store.delete(id);
            return route.fulfill({status:204});
        }
        if(req.method()==='GET') {
            const row=store.get(id);
            return route.fulfill({body:row.bytes,headers:row.headers,contentType:'application/octet-stream'});
        }
        assert.equal(headers['x-sohub-target'],target);
        const offset=Number(headers['x-sohub-offset']);
        const row=store.get(id)||{bytes:Buffer.alloc(0),headers};
        const chunk=req.postDataBuffer();
        offsets.push(offset);
        if(offset===row.bytes.length)row.bytes=Buffer.concat([row.bytes,chunk]);
        store.set(id,row);
        if(offset===1048576&&!interrupted) {
            interrupted=true;
            return route.abort();
        }
        if(row.bytes.length===Number(headers['x-sohub-size'])) {
            assert.equal(headers['x-sohub-digest'],createHash('sha256').update(row.bytes).digest('hex'));
        }
        return route.fulfill({json:{offset:row.bytes.length}});
    });
    await page.route(base+'/app/form-drafts/'+key,async route=>{
        if(route.request().method()==='POST') {
            const payload=route.request().postDataJSON();
            if(conflict || payload.revision!==revision)return route.fulfill({status:409});
            revision++;
            draft={values:payload.values,step:payload.step};
            if (loseSave) {
                loseSave=false;
                return route.abort();
            }
        }
        return route.fulfill({json:{revision,draft}});
    });
    try {
        const open=async()=>{
            await page.goto(base+'/app/');
            await page.evaluate(async ({target,key})=>{
                const card=element('div','','questionCard');
                document.body.prepend(card);
                const status=element('span','','draftFeedback');
                card.append(status);
                const editor=window.editor=SoHubForms.mount(card,{
                    schema:[{kind:'file',id:'proof',label:'Evidence',required:true}],chat:{point:{id:target}},messageId:key,
                    onChange(){SoHubDrafts.save(key,editor.snapshot());}
                });
                const saved=await SoHubDrafts.load(key,status);
                if(saved) editor.restore(saved);
            },{target,key});
        };
        await open();
        const choose=page.locator('.formFile input');
        await choose.setInputFiles({name:'notes.log',mimeType:'text/plain',buffer:Buffer.alloc(1050000,65)});
        const retry=page.locator('.formFileRow button').first();
        await retry.waitFor();
        assert.equal(await page.evaluate(()=>editor.validate()),false);
        await retry.click();
        await page.locator('.formSample pre').waitFor();
        assert.deepEqual(offsets,[0,1048576,1048576]);
        await choose.setInputFiles(path.resolve(__dirname,'../../web/icon-192.png'));
        await page.locator('.formSample img').waitFor();
        await page.evaluate(()=>{
            const create=URL.createObjectURL,release=URL.revokeObjectURL;
            window.testPdfPreviews=new Map();
            URL.createObjectURL=blob=>{
                const url=create(blob);
                testPdfPreviews.set(url,blob);
                return url;
            };
            URL.revokeObjectURL=url=>{testPdfPreviews.delete(url);release(url)};
        });
        await choose.setInputFiles({name:'piece.pdf',mimeType:'application/pdf',buffer:Buffer.from('%PDF-1.6\n%%EOF')});
        await page.locator('.formSample').filter({hasText:'PDF'}).waitFor();
        const link=page.locator('.formSample a');
        assert.equal(await link.getAttribute('rel'),'noopener noreferrer');
        const preview=await link.getAttribute('href');
        assert.match(preview,/^blob:/);
        assert.equal(await page.evaluate(url=>testPdfPreviews.get(url).text(),preview),'%PDF-1.6\n%%EOF');
        assert.equal(await page.locator('iframe,object,embed').count(),0);
        await page.locator('.formFileRow').last().locator('button').last().click();
        assert.equal(await page.evaluate(url=>testPdfPreviews.has(url),preview),false);
        await page.waitForFunction(()=>editor.validate() && editor.payload().answers[0].values.length===2);
        await page.waitForResponse(r=>r.url().endsWith(key) && r.request().method()==='POST');
        assert.equal(draft.values.proof.length,2);
        await open();
        await page.locator('.formSample img').waitFor();
        await page.locator('.formSample pre').waitFor();
        assert.equal(await page.evaluate(()=>editor.validate()),true);
        loseSave=true;
        const lost=page.waitForRequest(r=>r.url().endsWith(key) && r.method()==='POST');
        await page.evaluate(key=>SoHubDrafts.save(key,editor.snapshot()),key);
        await lost;
        const confirmed=page.waitForResponse(r=>r.url().endsWith(key) && r.request().method()==='POST' && r.status()===200);
        await page.evaluate(key=>SoHubDrafts.save(key,{...editor.snapshot(),step:'review'}),key);
        await confirmed;
        assert.equal(draft.step,'review');
        conflict=true;
        draft={step:1,values:{proof:draft.values.proof}};
        revision++;
        await page.locator('.formFileRow').last().locator('button').last().click();
        await page.locator('.draftFeedback').filter({hasText:'autre écran'}).waitFor();
        assert.equal(draft.values.proof.length,2);
        assert.equal(await page.locator('.formFileRow').count(),1);
        assert.deepEqual(errors,[]);
        console.log('Resumable upload, preview, discard, draft restore and concurrent edit passed');
    } finally { await page.close(); }
};
