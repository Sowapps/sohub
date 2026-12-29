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
    // Keep the editable row outside every normal five-message refresh.
    const history=Array.from({length:5},(_,i)=>({...message,id:crypto.randomUUID(),
        content:{...message.content,text:'Récent '+i}})).concat(message);
    const exact=[],receipts=[];
    let unblockClear;
    const clearing=new Promise(resolve=>{unblockClear=resolve;});
    let conflict=false, unavailable=false, scope='first', archived=false;
    await page.route(base+'/app/v1/**',async route=>{
        const req=route.request(),url=new URL(req.url()),op=url.pathname.split('/').pop();
        const result={items:[]};
        if(op==='contacts.list.v1' && url.searchParams.get('filed')!=='true') result.items=[point];
        if(op==='messages.receive.v1') receipts.push(req.postDataJSON());
        if(op==='messages.list.v1') {
            const params=url.searchParams;
            if (params.get('contact_point_id')!==point.id) {
                return route.fulfill({json:{result:{items:[],session_until:point.session_until}}});
            }
            result.history_scope=scope;
            if (archived) result.archived_at=new Date().toISOString();
            else result.session_until=point.session_until;
            if (params.has('message_id')) {
                exact.push(Object.fromEntries(params));
                if (unavailable) return route.fulfill({status:404,json:{error:{code:'not_found'}}});
                result.items=[{...message,unopened:true}];
            } else {
                const start=Number(params.get('cursor') || 0),end=start+Number(params.get('limit') || 5);
                result.items=history.slice(start,end);
                if (end<history.length) result.next_cursor=String(end);
            }
        }
        if(op==='messages.react.v1') {
            const write=req.postDataJSON();
            writes.push(write);
            if (conflict==='superseded') return route.fulfill({status:200,json:{request_id:write.request_id,
                result:{id:message.id,reactions:message.reactions,superseded:true}}});
            if(conflict) return route.fulfill({status:409,json:{error:'stale_revision'}});
            const {emojis,comment}=write.input;
            if (!emojis.length) await clearing;
            message.reactions=[{mine:true,revision:write.expected_revision+1,emojis,comment},peer];
            return route.fulfill({status:202,json:{request_id:write.request_id,result:{id:message.id,reactions:message.reactions}}});
        }
        return route.fulfill({json:{result}});
    });
    try {
        await page.setViewportSize({width:320,height:640});
        await page.goto(base+'/app/');
        await page.locator('#rows button').first().click();
        await page.waitForFunction(()=>active?.authorized && active.history.length===5 && !active.syncing);
        await page.locator('#older').click();
        await page.waitForFunction(()=>active.history.length===6);
        const dialog=page.locator('#reactionPanel'),save=dialog.locator('.reactionSave');
        const text=dialog.locator('#reactionComment'),strip=page.locator('article .reactionStrip');
        await page.locator('article').first().press('Shift+F10');
        await page.locator('#messageOptions').getByRole('button',{name:t.react}).click();
        const all=dialog.getByRole('button',{name:t.emojiAll});
        const summary=dialog.locator('.reactionDetails summary');
        const groups=dialog.locator('.emojiGroups button'),grid=dialog.locator('.emojiGrid');
        const category=id=>dialog.locator('.emojiGroups').getByRole('button',{name:t['emoji_'+id],exact:true});
        const choose=value=>grid.getByText(value,{exact:true}).tap();
        const selected=()=>dialog.locator('.emojiRow [aria-pressed=true]').allTextContents();
        assert.deepEqual(await dialog.locator('input').evaluateAll(nodes=>nodes.map(node=>node.id)),['reactionComment']);
        assert(await text.isHidden());
        assert.equal(await dialog.locator('.reactionHead button svg,.emojiExpand svg').count(),2);
        assert.equal(await grid.locator('button').count(),0);
        assert(await save.isDisabled());
        await all.tap();
        assert.equal(await groups.count(),9);
        await page.emulateMedia({forcedColors:'active'});
        assert.equal(await dialog.locator('.emojiGroups [aria-pressed=true]').evaluate(button=>
            getComputedStyle(button).borderStyle),'double');
        await page.emulateMedia({forcedColors:'none'});
        assert(await groups.evaluateAll(buttons=>buttons.every(b=>b.getBoundingClientRect().width>=44 && b.title)));
        assert.equal(await page.evaluate(()=>new Set(Object.values(emojiGroups).flat()).size),3944);
        for (const id of await page.evaluate(()=>Object.keys(emojiGroups))) {
            await category(id).tap();
            assert.equal(await category(id).getAttribute('aria-pressed'),'true');
            assert.equal(await dialog.locator('.emojiCatalogue strong').textContent(),t['emoji_'+id]);
            assert.equal(await grid.locator('button').count(),await page.evaluate(key=>emojiGroups[key].length,id));
        }
        await choose('🇫🇷');
        assert.deepEqual(await selected(),['🇫🇷']);
        assert.equal(await dialog.locator('.emojiRow button').first().textContent(),'🇫🇷');
        await all.tap();
        assert(await dialog.locator('.emojiCatalogue').isHidden());
        await summary.tap();
        assert(await text.isVisible());
        await page.evaluate(()=>{
            emojiPicker.remember(['🌿']);
            emojiPicker.remember(['🌿','✨','🔥','⚡']);
            window.restoreShort=[dictation?.short,document.querySelector('#dictate').hidden];
            document.querySelector('#dictate').hidden=false;
            dictation.short=({signal,onPreview})=>{
                let done;
                const result=new Promise(resolve=>{done=resolve;});
                window.lastRecording={signal,done,onPreview};
                return {stop(){done('Bonjour '+ '🌱'.repeat(140));},result};
            };
            document.querySelector('#reactionComment').dispatchEvent(new Event('input'));
        });
        const suggested=await dialog.locator('.emojiRow button').allTextContents();
        assert.deepEqual(suggested.slice(0,5),['🇫🇷','⚡','🔥','✨','🌿']);
        const mic=dialog.locator('.reactionMic');
        await mic.tap();
        await page.evaluate(()=>window.lastRecording.onPreview('Bon'));
        assert.equal(await text.inputValue(),'Bon');
        await page.evaluate(()=>window.lastRecording.onPreview('Bonjour à tous'));
        assert.equal(await text.inputValue(),'Bonjour à tous');
        assert(await save.isDisabled());
        await mic.tap();
        await page.waitForFunction(()=>document.querySelector('#reactionComment').value.startsWith('Bonjour'));
        assert.equal(Array.from(await text.inputValue()).length,120);
        assert(await mic.isDisabled());
        await text.fill('Avant');
        await mic.tap();
        await text.fill('Ma correction');
        assert(await page.evaluate(()=>window.lastRecording.signal.aborted));
        await page.evaluate(()=>window.lastRecording.onPreview('Delayed preview'));
        await page.evaluate(()=>window.lastRecording.done('Late result'));
        assert.equal(await text.inputValue(),'Ma correction');
        await mic.tap();
        await summary.tap();
        await page.waitForFunction(()=>window.lastRecording.signal.aborted);
        await page.evaluate(()=>window.lastRecording.done('Collapsed result'));
        await summary.tap();
        assert.equal(await text.inputValue(),'Ma correction');
        await dialog.locator('.emojiRow button').first().tap();
        assert.deepEqual(await selected(),[]);
        assert(await save.isDisabled());
        await all.tap();
        assert.equal(await grid.getByText('🇫🇷',{exact:true}).getAttribute('aria-pressed'),'false');
        await category('people').tap();
        const extent=await grid.evaluate(node=>node.scrollHeight);
        await choose('👍🏾');
        await choose('👨‍👩‍👧‍👦');
        assert.equal(await grid.evaluate(node=>node.scrollHeight),extent,'Rendering new emoji rows cannot shift a touch target');
        await category('faces').tap();
        await choose('❤️');
        await choose('❤️');
        assert.deepEqual(await selected(),['👍🏾','👨‍👩‍👧‍👦']);
        await choose('❤️');
        await all.tap();
        await text.fill('🌱'.repeat(121));
        assert(await mic.isDisabled());
        assert.equal(await text.inputValue(),'🌱'.repeat(121));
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
        assert(await text.isHidden());
        assert.deepEqual(await selected(),['👍🏾','👨‍👩‍👧‍👦','❤️']);
        await summary.tap();
        await text.fill('Bien reçu');
        await summary.tap();
        assert.equal(await dialog.locator('summary bdi').textContent(),'Bien reçu');
        for(const width of [320,390,1024]) {
            await page.setViewportSize({width,height:640});
            assert.ok(await dialog.evaluate(el=>el.scrollWidth<=el.clientWidth && el.getBoundingClientRect().right<=innerWidth));
            if(process.env.SOHUB_TEST_SHOTS) await page.screenshot({path:process.env.SOHUB_TEST_SHOTS+'/reactions-'+width+'.png'});
        }
        await save.click();
        await dialog.waitFor({state:'hidden'});
        await strip.click();
        assert.equal(await text.inputValue(),'Bien reçu');
        await summary.tap();
        await mic.tap();
        await dialog.locator('.reactionClear').click();
        assert(await page.evaluate(()=>window.lastRecording.signal.aborted));
        await page.evaluate(()=>{
            window.lastRecording.onPreview('After removal');
            window.lastRecording.done('Delayed result');
            [dictation.short,document.querySelector('#dictate').hidden]=window.restoreShort;
        });
        assert.equal(await text.inputValue(),'Bien reçu');
        unblockClear();
        await dialog.waitFor({state:'hidden'});
        assert.deepEqual(writes[2].input,{message_id:message.id,emojis:[]});
        assert.equal(await strip.innerText(),'❤️');
        conflict=true;
        await strip.click();
        await all.tap();
        await category('activities').tap();
        await choose('🎉');
        await all.tap();
        message.reactions=[{mine:true,revision:4,emojis:['👏'],comment:'Autre écran'},peer];
        await save.click();
        await dialog.getByText(t.reactChanged).waitFor();
        assert.ok(await save.isDisabled());
        assert.deepEqual(writes.map(r=>r.expected_revision),[0,1,2,3]);
        const target={contact_point_id:point.id,sessions:'continuous',message_id:message.id,limit:'1'};
        assert.deepEqual(exact,[target]);
        assert.equal(await strip.innerText(),'👏 ❤️');
        await dialog.locator('.reactionHead button').click();
        await strip.click();
        assert.equal(await text.inputValue(),'Autre écran');
        conflict=false;
        await summary.tap();
        await text.fill('Nouvelle réponse');
        await save.click();
        await dialog.waitFor({state:'hidden'});
        assert.equal(writes[4].expected_revision,4);
        assert.deepEqual(receipts,[]);
        // A recognized receipt may already have been replaced on another device.
        conflict='superseded';
        await strip.click();
        await summary.tap();
        await text.fill('Révision suivante');
        message.reactions=[{mine:true,revision:7,emojis:['🤔'],comment:'Déjà remplacée'},peer];
        await save.click();
        await dialog.getByText(t.reactChanged).waitFor();
        assert.ok(await save.isDisabled());
        assert.equal(await strip.innerText(),'🤔 ❤️');
        await dialog.locator('.reactionHead button').click();

        const purged=async()=>{
            await dialog.waitFor({state:'hidden'});
            assert.equal(await text.inputValue(),'');
            assert.equal(await dialog.locator('summary bdi').textContent(),'');
            assert.equal(await dialog.locator('details[open]').count(),0);
            assert.equal(await dialog.locator('.reactionPeer').textContent(),'');
            assert.equal(await dialog.locator('.reactionChoices button').count(),0);
        };
        // A refused exact read must withdraw both the open editor and its badge.
        conflict=unavailable=true;
        await strip.click();
        assert.equal(await text.inputValue(),'Déjà remplacée');
        await save.click();
        await purged();
        assert.deepEqual(exact,[target,target,target]);
        assert.equal(await strip.count(),0);
        assert.deepEqual(receipts,[]);
        unavailable=false;
        const reload=async()=>{
            await page.waitForFunction(()=>!active.syncing);
            await page.evaluate(()=>syncHistory(false,true));
        };
        scope='second';
        await reload();
        await page.locator('#older').click();
        await strip.click();
        await summary.tap();
        await text.fill('Brouillon privé');
        scope='third';
        await reload();
        await purged();
        await page.locator('#older').click();
        await strip.click();
        // A direct selection replaces history state without a popstate event.
        await page.evaluate(next=>select(next),{...point,id:crypto.randomUUID(),name:'Jo'});
        await purged();
        await page.waitForFunction(()=>active.authorized && !active.syncing);
        assert.equal(await strip.count(),0);
        await page.evaluate(previous=>select(previous),point);
        await strip.click();
        archived=true;
        await reload();
        await purged();
        assert.equal(await strip.count(),0);
        assert.deepEqual(writes.map(r=>r.expected_revision),[0,1,2,3,4,5,7]);
        assert.deepEqual(errors,[]);
    } finally { await page.close(); }
};
