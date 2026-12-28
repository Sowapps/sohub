// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert=require('node:assert/strict');
const t=require('../../web/locales/fr.json');

module.exports=async function reactions(context,base) {
    const page=await context.newPage(), writes=[], errors=[];
    page.setDefaultTimeout(5000);
    page.on('pageerror',err=>errors.push(err.message));
    const point={name:'Alix',id:crypto.randomUUID(),capabilities:['text.receive.v1'],
        session_until:new Date(Date.now()+3600000).toISOString()};
    const peer={mine:false,revision:1,emojis:['❤️'],comment:'<b>Bravo</b>'};
    const message={id:crypto.randomUUID(),contact_point_id:point.id,direction:'incoming',
        created_at:new Date().toISOString(),content:{type:'text',version:1,text:'Nouvelle version'},
        deliveries:[{state:'received'}],reactions:[]};
    let conflict=false;
    await page.route(base+'/app/v1/**',async route=>{
        const req=route.request(),url=new URL(req.url()),op=url.pathname.split('/').pop();
        const result={items:[]};
        if(op==='contacts.list.v1' && url.searchParams.get('filed')!=='true') result.items=[point];
        if(op==='messages.list.v1') Object.assign(result,{items:[message],session_until:point.session_until});
        if(op==='messages.react.v1') {
            const write=req.postDataJSON();
            writes.push(write);
            if(conflict) return route.fulfill({status:409,json:{error:'stale_revision'}});
            const {emojis,comment}=write.input;
            message.reactions=[{mine:true,revision:write.expected_revision+1,emojis,comment},peer];
            return route.fulfill({status:202,json:{request_id:write.request_id,result:{id:message.id,reactions:message.reactions}}});
        }
        return route.fulfill({json:{result}});
    });
    try {
        await page.setViewportSize({width:320,height:640});
        await page.goto(base+'/app/');
        await page.locator('#rows button').first().click();
        await page.waitForFunction(()=>active?.authorized);
        const dialog=page.locator('#reactionPanel'),save=dialog.locator('.reactionSave');
        const text=dialog.locator('#reactionComment'),strip=page.locator('article .reactionStrip');
        await page.locator('article').first().press('Shift+F10');
        await page.locator('#messageOptions').getByRole('button',{name:t.react}).click();
        await dialog.locator('#reactionEmojis').fill('👍🏾👨‍👩‍👧‍👦❤️❤️');
        await text.fill('🌱'.repeat(121));
        assert.ok(await save.isDisabled());
        await text.fill('🌱'.repeat(120));
        await save.click();
        await strip.waitFor();
        assert.equal(writes.length,1);
        assert.equal(writes[0].expected_revision,0);
        assert.deepEqual(writes[0].input,{message_id:message.id,emojis:['👍🏾','👨‍👩‍👧‍👦','❤️'],comment:'🌱'.repeat(120)});
        assert.match(await strip.innerText(),/❤️ 2/);
        assert.doesNotMatch(await strip.innerText(),/Bravo/);
        await strip.click();
        assert.ok((await dialog.innerText()).includes(peer.comment));
        assert.equal(await dialog.locator('.reactionPeer b').count(),0);
        await text.fill('Bien reçu');
        for(const width of [320,390,1024]) {
            await page.setViewportSize({width,height:640});
            assert.ok(await dialog.evaluate(el=>el.scrollWidth<=el.clientWidth && el.getBoundingClientRect().right<=innerWidth));
            if(process.env.SOHUB_TEST_SHOTS) await page.screenshot({path:process.env.SOHUB_TEST_SHOTS+'/reactions-'+width+'.png'});
        }
        await save.click();
        await dialog.waitFor({state:'hidden'});
        await strip.click();
        assert.equal(await text.inputValue(),'Bien reçu');
        await dialog.locator('.reactionClear').click();
        await dialog.waitFor({state:'hidden'});
        assert.deepEqual(writes[2].input,{message_id:message.id,emojis:[]});
        assert.equal(await strip.innerText(),'❤️');
        conflict=true;
        await strip.click();
        await dialog.locator('#reactionEmojis').fill('🎉');
        await save.click();
        await dialog.getByText(t.reactChanged).waitFor();
        assert.ok(await save.isDisabled());
        assert.deepEqual(writes.map(r=>r.expected_revision),[0,1,2,3]);
        assert.deepEqual(errors,[]);
    } finally { await page.close(); }
};
