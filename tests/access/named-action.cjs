// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');

module.exports = async function namedAction(context,base) {
    const page=await context.newPage(), writes=[], errors=[];
    page.on('pageerror',err=>errors.push(err.message));
    page.setDefaultTimeout(9000);
    const point={id:crypto.randomUUID(),name:'Studio agent',capabilities:['text.receive.v1']};
    const deadline=seconds=>new Date(Date.now()+seconds*1000).toISOString();
    const make=(key,version,fields=[])=>({
        id:crypto.randomUUID(),contact_point_id:point.id,direction:'incoming',created_at:deadline(-10),
        question_until:deadline(180),deliveries:[{state:'received'}],
        content:{text:'Test release',form:[{id:'action',label:'Studio v1.2.'+version,kind:'single',required:true,
            options:['Mettre en production'],action:{key,version}},...fields]}
    });
    const first=make('release',1), latest=make('release',2);
    const expired=make('expired',3), fields=make('note',4,[{id:'team',kind:'text',required:true,label:'Team'}]);
    const invalid=make('bad',5);
    invalid.content.form[0].options=['GO'];
    expired.question_until=deadline(-5);
    const rows=[latest,fields,first,expired,invalid], answers=new Map();
    await page.route(base+'/app/v1/**',async route=>{
        const req=route.request(), url=new URL(req.url()), p=url.searchParams;
        let result={items:[]};
        if(url.pathname.endsWith('contacts.list.v1')) result.items=[point];
        if(url.pathname.endsWith('messages.list.v1')) {
            const start=Number(p.get('cursor')), limit=Number(p.get('limit'));
            result.history_scope='action-fixture';
            result.items=rows.slice(start,start+limit);
            if(start+limit<rows.length)result.next_cursor=String(start+limit);
        }
        if(url.pathname.endsWith('messages.send.v1')) {
            const body=req.postDataJSON();
            writes.push(body);
            result={...body.input,id:crypto.randomUUID(),created_at:deadline(0),deliveries:[{state:'recorded'}]};
            answers.set(body.request_id,result);
            if(body.input.in_reply_to===latest.id) return route.abort();
            fields.answered_by=result.id;
        }
        if(url.pathname.endsWith('messages.get.v1')) result=answers.get(p.get('original_request_id'));
        await route.fulfill({json:{result}});
    });
    try {
        await page.goto(base+'/app/');
        await page.getByText(point.name,{exact:true}).first().tap();
        await page.waitForFunction(()=>active?.initialized && active.history.length===5 && !active.syncing);
        const card=n=>page.locator('#history .questionCard').filter({hasText:'Studio v1.2.'+n});
        assert.equal(await card(1).getAttribute('data-state'),'aside');
        assert.equal(await card(3).getAttribute('data-state'),'expired');
        assert.equal(await card(5).count(),0);
        const inactive=async n=>{
            assert.equal(await card(n).locator('button:visible:enabled').count(),0);
            assert.equal(await card(n).locator('.questionSend:visible:disabled').count(),1);
            await card(n).locator('.questionSend').evaluate(button=>button.click());
        };
        for(const n of [1,3])await inactive(n);
        assert.equal(writes.length,0);
        assert.deepEqual(await card(2).locator('button:visible').allTextContents(),['Mettre en production']);
        assert.equal(await card(2).locator('select,input,.questionCount:visible').count(),0);
        const send=card(4).locator('.questionSend');
        await send.tap();
        assert.equal(await card(4).locator('input').getAttribute('aria-invalid'),'true');
        await card(4).locator('input').fill('Studio');
        await card(4).locator('input').press('Enter');
        assert.equal(writes.length,0);
        await send.tap();
        await page.locator('#history [data-state=answered]').waitFor();
        assert.deepEqual(writes[0].input.content.answers,[{id:'action',values:['Mettre en production']},{id:'team',values:['Studio']}]);
        await page.locator('#openDrawer').tap();
        const drawer=page.locator('#threadDrawer');
        await drawer.getByText('Studio v1.2.2',{exact:true}).first().tap();
        const detail=drawer.locator('.drawerDetail .questionCard');
        assert.deepEqual(await detail.locator('button:visible').allTextContents(),['Mettre en production']);
        await detail.locator('.questionSend').evaluate(button=>{button.click();button.click()});
        await detail.locator('.questionCheck').waitFor();
        assert.equal(writes.length,2);
        assert.equal(writes[1].input.in_reply_to,latest.id);
        assert.equal(writes[1].input.content.text,'Studio v1.2.2: "Mettre en production"');
        assert.deepEqual(writes[1].input.content.answers,[{id:'action',values:['Mettre en production']}]);
        await detail.locator('.questionCheck').tap();
        await drawer.locator('.drawerDetail [data-state=answered]').waitFor();
        await page.keyboard.press('Escape');
        await drawer.waitFor({state:'hidden'});
        // The native close event restores the live card after the dialog disappears.
        await page.locator('#history .questionCard[inert]').waitFor({state:'detached',timeout:1500});
        assert.equal(await card(2).getAttribute('data-state'),'answered');
        await inactive(2);
        assert.equal(writes.length,2);
        assert.deepEqual(errors,[]);
        console.log('Named action and fields, expiry, replacement, double click, lost receipt and shared drawer passed');
    } finally { await page.close(); }
};
