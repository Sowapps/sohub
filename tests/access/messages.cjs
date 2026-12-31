// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const copy = require('../../web/locales/fr.json');

module.exports = async function messages(context, base) {
    const page = await context.newPage();
    page.setDefaultTimeout(20000);
    const errors = [];
    page.on('pageerror', e => {errors.push(e.message); console.error(e.message)});
    const action = {id:crypto.randomUUID(),key:'report',title:'Report',description:'Status report',version:1,revision:1};
    const point = {name:'Studio',id:crypto.randomUUID(),capabilities:['text.receive.v1','sync.session.v1']};
    point.activity = {client:'Codex',project:'Journal',server:'Orion',state:'permission',observed_at:new Date().toISOString()};
    point.session_until = new Date(Date.now()+3600000).toISOString();
    const link='https://example.org/studio/composer.html';
    const literal = JSON.stringify({display_automation:{automation_id:'Automation_example'}});
    const frame = '\ue200genui\ue202'+literal+'\ue201';
    const report = ['# Plan Z terminé — v1.0.0-r14','',
        '**[Ouvrir SoHub](https://sohub.forge.sowapps.com/app/) · [Voir la recette et les captures](https://share.forge.sowapps.com/sohub/recette-r14.html)**',
        '', 'La version est déployée sur la FORGE et [publiée sur GitHub](https://github.com/Sowapps/sohub).',
        '', '| Lot | Résultat |', '| --- | --- |', '| Communications | Reprise après interruption, messages ordonnés avec images, annonces MCP |',
        '| Continuité mobile | Deux fenêtres utilisables simultanément, brouillons indépendants, restauration des images |',
        '', '### Bilan','1. Vérifier','   - *[Un lien](https://example.org/a(b))*', '2. **Confirmer *le résultat***',
        '> [**Revenir**](https://example.org/back)', '> _code_ et `**littéral**`',
        '', '| Nom | Test |', '| --- | ---: |', '| A\\|B | `A|B` |','---','snake_case_id',
        '**[interdit](javascript:alert)** · **[refus](https://user@example.org/path)**'];
    const markdown = ['## Plan', '', '| Lot | Durée |', '| --- | --- |', '| **Chat** | 10 min |',
        '', '1. Lire', '2. Tester', '', link, 'Voir aussi [le site](https://example.org/a).',
        '```js','const n = 1 < 2;','  // suite','```','```','https://example.org','```','',...report,
        '', 'Fin du rapport.',frame].join('\n');
    const danger = '<script>alert(1)</script> [test](javascript:null) https://foo@example.org/x (https://example.org/ok).';
    const items = [danger,markdown].map(text=>({id:crypto.randomUUID(), contact_point_id:point.id,
        direction:'incoming',content:{text},deliveries:[{state:'received'}]}));
    const missed = {id:crypto.randomUUID(), contact_point_id:point.id,
        direction:'incoming',deliveries:[{state:'expired'}]};
    const envelope = {id:crypto.randomUUID(), revision:3, contact_point_id:point.id, text:'After unlock'};
    let unlocked = false, sent;
    let reject = true;
    await page.route(base+'/app/v1/**',r=>{
        const url = r.request().url();
        if (url.includes('messages.send')) {
            const intent = r.request().postDataJSON();
            sent = intent.input;
            if (reject) return r.fulfill({status:400,json:{error:{code:'invalid_input'}}});
            const result = {id:crypto.randomUUID(),in_reply_to:sent.in_reply_to,
                contact_point_id:point.id,direction:'outgoing',content:sent.content,deliveries:[{state:'recorded'}]};
            items.unshift(result);
            return r.fulfill({json:{request_id:intent.request_id,result}});
        }
        if (url.includes('messages.receive') && r.request().postDataJSON().input.delivery_id === envelope.id) {
            missed.recovered = true;
            missed.content = {text:envelope.text};
            missed.deliveries[0].state = 'received';
        }
        if (url.includes('actions.list')) return r.fulfill({json:{result:{actions:[action],items:[]}}});
        return r.fulfill({json:{request_id:r.request().postDataJSON()?.request_id, result:{activity:point.activity,session_until:point.session_until,items:url.includes('contacts.list') ? [point]
            :url.includes('messages.list') ? [missed,...items]
            :url.includes('messages.inbox') && unlocked && !missed.content ? [envelope] : []}}});
    });
    await page.addInitScript(()=>Object.defineProperty(navigator,'clipboard',{value:{
        writeText:async text=>{
            if (window.rejectCopy) throw new DOMException('Refused','NotAllowedError');
            window.copied=text;
        }
    }}));
    await page.addInitScript(() => {
        const original = window.fetch.bind(window);
        window.fetch = async (input, config) => {
            if (input === '/app/live' && config.headers['X-SoHub-View']) return Response.json({
                url:location.origin+'/.well-known/mercure', topic:'urn:test', token:'test-only', expires:Date.now()/1000+60
            });
            if (String(input).includes('/.well-known/mercure')) {
                if (config.headers.Authorization !== 'Bearer test-only' || String(input).includes('test-only')) throw Error('Incorrect subscription');
                return new Response(new ReadableStream({start(controller) {
                    window.signalChange = () => {
                        for (const part of ['data: {"chan','ged":true}\r\n\r\n']) controller.enqueue(new TextEncoder().encode(part));
                    };
                    window.dropStream = () => controller.error(new Error('Offline'));
                }}), {headers:{'Content-Type':'text/event-stream'}});
            }
            return original(input,config);
        };
        // Isolate live refresh from polling, then exercise the real polling callback after a disconnect.
        const interval = window.setInterval.bind(window);
        window.setInterval = (fn,ms,...rest) => {
            if (ms === 5000 && fn.name === 'refreshVisible') { window.poll = fn; return 0; }
            return interval(fn,ms,...rest);
        };
    });
    try {
        await page.goto(base+'/app/');
        await page.locator('#rows button').first().click({timeout:5000});
        const plan=page.locator('article').first();
        const content=plan.locator('.messageBody');
        await plan.locator('table strong').waitFor();
        assert.equal(await plan.locator('li').count(),5);
        const links=content.locator('strong a');
        assert.deepEqual(await links.allTextContents(),['Ouvrir SoHub','Voir la recette et les captures']);
        assert.deepEqual(await links.evaluateAll(nodes=>nodes.map(node=>node.href)),
            ['https://sohub.forge.sowapps.com/app/','https://share.forge.sowapps.com/sohub/recette-r14.html']);
        assert.equal(await content.locator('li ul li em a').getAttribute('href'),'https://example.org/a(b)');
        assert.equal(await content.locator('li strong em').textContent(),'le résultat');
        assert.equal(await content.locator('blockquote a strong').textContent(),'Revenir');
        assert.equal(await content.locator('blockquote code').textContent(),'**littéral**');
        assert.equal(await content.locator('table').last().locator('td').first().textContent(),'A|B');
        assert.equal(await content.locator('td code').textContent(),'A|B');
        assert.equal(await content.locator('hr').count(),1);
        assert.equal(await content.locator('a').count(),7);
        assert.match(await content.innerText(),/snake_case_id/);
        assert.equal(await content.locator('.clientPreview').textContent(),copy.codexAutomation);
        assert((await content.textContent()).endsWith('Fin du rapport.\n'+copy.codexAutomation));
        assert.doesNotMatch(await content.textContent(),/Automation_example|genui|display_automation/);
        const samples = await page.evaluate(({frame,literal})=>{
            const render = text=>messageView.formatted({text});
            const marker = '\ue200genui\ue202{}\ue201';
            const sample = JSON.stringify({example:marker,code:'**literal**'},null,2);
            if (render(sample).textContent!==sample) throw Error('A JSON example changed');
            const inside = 'A ` '+marker+' ` B';
            if (render('``'+inside+'``').querySelector('code')?.textContent!==inside)
                throw Error('Nested ticks must protect a presentation example');
            const malformed = '\ue200genui\ue202{invalid}\ue201';
            const other = '\ue200genui\ue202{"widget":"https://example.org/hidden","html":"<script>"}\ue201';
            const preview = render('Avant '+other+' après '+frame);
            const code = render(['`'+frame+'`','````json',frame,'```','````','~~~<img>',literal,'~~~'].join('\n'));
            return {
                text:preview.textContent, active:preview.querySelectorAll('button,a,script,img').length,
                literal:render(literal).textContent, malformed:render(malformed).textContent,
                codes:[...code.querySelectorAll('code')].map(node=>node.textContent),
                tags:[...code.querySelectorAll('.codeHeading strong')].map(node=>node.textContent),
                excerpt:messageView.preview(frame+'\n```js\nx()\n```').trim()
            };
        },{frame,literal});
        assert.deepEqual(samples,{text:'Avant '+copy.codexPresentation+' après '+copy.codexAutomation,
            active:0,literal,malformed:'\ue200genui\ue202{invalid}\ue201',codes:[frame,frame+'\n```',literal],
            tags:['JSON',copy.codeBlock],excerpt:copy.codexAutomation+' x()'});
        assert.deepEqual(await content.locator('.codeHeading strong').allTextContents(),['JavaScript',copy.codeBlock]);
        const viewport=page.viewportSize();
        for(const width of [320,393,840]){
            await page.setViewportSize({width,height:730});
            await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
            await plan.locator('h3[data-level="1"]').evaluate(node=>node.scrollIntoView({block:'start'}));
            assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
            assert(await content.locator('.codeBlock').evaluateAll(nodes=>nodes.every(node=>{
                const button = node.querySelector('.copyBlock').getBoundingClientRect();
                return button.height>=44 && button.bottom<=node.querySelector('pre').getBoundingClientRect().top
                    && node.scrollWidth<=node.clientWidth;
            })));
            assert(await links.first().evaluate(node=>node.matches('a[target="_blank"][rel~="noopener"]')
                && node.getClientRects().length && getComputedStyle(node).textDecoration.includes('underline')));
            await page.waitForFunction(()=>document.querySelector('.messageBody strong a').getBoundingClientRect().top>0);
            await links.first().tap({trial:true});
            const firstRow=content.locator('table').first().locator('td').first();
            if (width>540) assert(await firstRow.evaluate(node=>node.nextElementSibling.getBoundingClientRect().left
                >=node.getBoundingClientRect().right));
            else assert(await firstRow.evaluate(node=>node.clientWidth>180 && node.clientHeight<38
                && node.nextElementSibling.getBoundingClientRect().top>=node.getBoundingClientRect().bottom));
            assert.equal(await content.locator('table').last().locator('td').last().evaluate(node=>node.style.textAlign),'right');
            if (process.env.SOHUB_TEST_SHOTS) await page.screenshot({path:process.env.SOHUB_TEST_SHOTS+'/report'+width+'.png'});
        }
        await page.setViewportSize(viewport);
        console.log('Nested report links, emphasis, literal code, table cells and unsafe links checked');
        assert.equal(await plan.locator('pre').first().textContent(),'const n = 1 < 2;\n  // suite');
        await plan.getByRole('button',{name:copy.copyBlock}).first().tap();
        assert.equal(await page.evaluate(()=>window.copied),'const n = 1 < 2;\n  // suite');
        assert.equal(await content.locator('.copyBlock').first().textContent(),copy.copied);
        const notice = page.locator('.toast[role=status]');
        assert.equal(await notice.textContent(),copy.copied);
        await page.evaluate(()=>{window.rejectCopy=true;});
        await plan.getByRole('button',{name:copy.copyBlock}).last().press('Enter');
        await page.waitForFunction(label=>document.querySelector('.toast')?.textContent===label,copy.copySelection);
        assert.equal(await page.evaluate(()=>getSelection().toString()),'https://example.org');
        assert.equal(await page.evaluate(()=>window.copied),'const n = 1 < 2;\n  // suite');
        await page.evaluate(()=>{window.rejectCopy=false;getSelection().removeAllRanges();});
        await plan.getByRole('button',{name:copy.copyBlock}).last().tap();
        assert.equal(await page.evaluate(()=>window.copied),'https://example.org');
        assert.equal(await page.locator('dialog[open]').count(),0);
        assert.equal(await plan.locator('a').first().getAttribute('href'),link);
        assert.equal(await page.locator('article script').count(),0);
        const other=page.locator('article').nth(1);
        assert.equal(await other.locator('a').count(),1);
        assert.equal(await other.locator('a').getAttribute('href'),'https://example.org/ok');
        const options=page.locator('#messageOptions');
        const button=label=>options.getByRole('button',{name:label,exact:true});
        await plan.locator('h3').first().scrollIntoViewIfNeeded();
        const rect=await plan.locator('h3').first().boundingBox();
        const input=await context.newCDPSession(page);
        await input.send('Input.dispatchTouchEvent',{type:'touchStart',touchPoints:[{x:rect.x+10,y:rect.y+10}]});
        await page.waitForTimeout(600);
        await input.send('Input.dispatchTouchEvent',{type:'touchEnd',touchPoints:[]});
        if (process.env.SOHUB_TEST_SHOTS) await page.screenshot({path:process.env.SOHUB_TEST_SHOTS+'/menu.png'});
        await button(copy.showSource).tap();
        assert.equal(await content.textContent(),markdown);
        assert.equal(await content.locator('a').first().getAttribute('href'),link);
        assert.equal(await other.locator('.source').count(),0);
        await page.setViewportSize({width:1100,height:740});
        await content.click({button:'right',position:{x:10,y:8}});
        await button(copy.copySource).click();
        assert.equal(await page.evaluate(()=>window.copied),markdown);
        await plan.press('Shift+F10');
        await button(copy.showMarkdown).click();
        await plan.locator('table').first().waitFor();
        assert.equal(await plan.locator('table').count(),3);
        await plan.press('Enter');
        await button(copy.copyText).click();
        assert.match(await page.evaluate(()=>window.copied),/Chat\t10 min/);
        const formatted = await page.evaluate(()=>window.copied);
        assert(formatted.includes('const n = 1 < 2;\n  // suite\nhttps://example.org'));
        assert(formatted.endsWith(copy.codexAutomation));
        assert.doesNotMatch(formatted,/JavaScript|Copier|Copié|Automation_example/);
        const late=page.locator('article').last();
        assert.doesNotMatch(await late.innerText(), /attente|expir/i);
        // A live text-only agent can offer actions without granting media or steering.
        await page.locator('#attach').click();
        const tools = page.locator('#mediaDialog');
        await tools.getByRole('button',{name:action.title,exact:true}).waitFor();
        assert.equal(await tools.getByRole('button',{name:copy.agentActions,exact:true}).count(),0);
        for (const label of [copy.gallery,copy.camera,copy.pasteImage])
            assert.equal(await tools.getByRole('button',{name:label,exact:true}).count(),0);
        assert.equal(await tools.getByRole('switch').count(),0);
        await page.keyboard.press('Escape');
        await page.locator('#draft').fill('Still writing');
        point.capabilities.push('image.receive.v1','turn.steer.v1');
        await page.evaluate(()=>{active.nextProbe=0});
        unlocked = true;
        await page.evaluate(()=>window.dispatchEvent(new Event('online')));
        await late.getByText('After unlock').waitFor();
        assert.equal(await page.getByText('After unlock').count(),1);
        assert.equal(await late.locator('small').innerText(),copy.recovered);
        await page.locator('#attach').waitFor();
        assert.equal(await page.locator('#draft').inputValue(), 'Still writing');
        await page.setViewportSize({width:320,height:720});
        const quote=page.locator('#quoteDraft');
        const swipe = async (distance,edge=false) => {
            const row = late.locator('.messageBody p');
            await row.scrollIntoViewIfNeeded();
            const r = await row.boundingBox();
            const move = async (type,x) => input.send('Input.dispatchTouchEvent',{type,
                touchPoints:type==='touchEnd'?[]:[{x:(edge ? 20 : Math.max(78,r.x+6))+x,y:r.y+6}]});
            await move('touchStart',0);
            for (let x=10; x<=distance; x+=10) await move('touchMove',x);
            if (distance>=60 && !edge) {
                await page.waitForSelector('#history .incoming.replyReady');
                assert(await late.evaluate(node=>{
                    const thread=node.closest('#history');
                    return node.getBoundingClientRect().right<=thread.getBoundingClientRect().right+.1
                        && thread.scrollWidth===thread.clientWidth;
                }), 'The moving reply must stay inside the thread');
            }
            await move('touchEnd',0);
        };
        const draftFocused=()=>page.locator('#draft').evaluate(field=>field===document.activeElement && !field.readOnly);
        await page.locator('#draft').blur();
        await swipe(90,true);
        assert(!await quote.isVisible() && !await page.locator('#sessionDrawer').isVisible());
        await swipe(30);
        assert.equal(await quote.isVisible(),false);
        assert(!await draftFocused());
        await swipe(90);
        await quote.waitFor();
        await page.waitForTimeout(190);
        assert(await draftFocused(),'The completed swipe opens the editor even when it started folded');
        assert.match(await quote.innerText(),/After unlock/);
        await page.setViewportSize({width:360,height:720});
        await page.locator('#cancelReply').tap();
        await quote.waitFor({state:'hidden'});
        assert.equal(await page.locator('#draft').inputValue(), 'Still writing');
        await page.locator('#draft').blur();
        await late.locator('.bubbleOptions').tap();
        await button(copy.reply).tap();
        await quote.waitFor();
        assert(await draftFocused(),'Reply from the menu opens the editor on the same gesture');
        await page.locator('#cancelReply').tap();
        await quote.waitFor({state:'hidden'});
        await page.evaluate(()=>syncHistory(false,true));
        await plan.locator('.bubbleOptions').tap();
        await button(copy.reply).tap();
        await quote.waitFor();
        assert.match(await quote.innerText(),/Studio — Plan/);
        if (process.env.SOHUB_TEST_SHOTS) await page.screenshot({path:process.env.SOHUB_TEST_SHOTS+'/reply.png'});
        await page.locator('.primary').tap();
        await page.locator('.retrySend').waitFor();
        assert.equal(sent.in_reply_to, items[1].id);
        assert.equal(sent.target,undefined);
        assert.equal(sent.content.text,'Still writing');
        assert.equal(await quote.isVisible(),false);
        assert.match(await page.locator('article.local blockquote').innerText(),/Plan/);
        reject=false;
        await page.locator('.retrySend').tap();
        await page.locator('article.outgoing:not(.local)').waitFor();
        assert.match(await page.locator('article.outgoing blockquote').innerText(),/Plan/);
        await page.evaluate(()=>{
            const before=active.point.activity;
            const item={direction:'outgoing',state:'recorded'};
            for (const [state,reason] of [['permission',t.waitPermission],['draft',t.waitDraft],['paused',t.waitPaused],
                    ['error',t.waitError],['question',t.waitQuestion],['idle',t.recorded],
                    // A session that accepts guidance does not make the message wait for the end of the task.
                    ['working',active.point.capabilities.includes('turn.steer.v1') ? t.recorded : t.waitWorking]]) {
                active.point.activity={...before, observed_at:new Date(Date.now()+clockOffset).toISOString(),state};
                showActivity();
                if (document.querySelector('[data-queued]')?.textContent!==reason || deliveryLabel(item,active)!==reason)
                    throw Error('Inconsistent queue reason '+state);
            }
            active.point.activity={...before,state:'draft',observed_at:new Date(0).toISOString()};
            showActivity();
            if (document.querySelector('[data-queued]').textContent!==t.recorded || deliveryLabel(item,active)!==t.recorded)
                throw Error('Stale queue reason');
            active.point.activity=before;
            showActivity();
        });
        await page.locator('article.outgoing .bubbleOptions').tap();
        assert.equal(await button(copy.reply).count(),0);
        await page.locator('#messageOptions button').first().tap();
        await page.waitForFunction(()=>window.signalChange && window.poll);
        await page.locator('#draft').fill('Still here');
        await page.locator('#attach').tap();
        const file = page.waitForEvent('filechooser');
        await page.getByRole('button',{name:copy.gallery}).tap();
        await (await file).setFiles(__dirname+'/../../web/icon-192.png');
        await page.locator('#imageRail img').waitFor();
        const form = [{id:'name',label:'Name',kind:'text',required:true},
            {id:'size',label:'Size',kind:'single',required:true,options:['S','M']},
            {id:'tags',label:'Tags',kind:'multiple',required:false,options:['x','y']}];
        const question = {id:crypto.randomUUID(),contact_point_id:point.id,direction:'incoming',
            deliveries:[{state:'received'}],content:{text:'Test form',form},question_until:new Date(Date.now()+60000).toISOString()};
        items.unshift(question);
        point.activity.observed_at = new Date().toISOString();
        await page.evaluate(async ()=>{
            let count=0;
            const onChange=()=>++count;
            document.addEventListener('sohub-change',onChange);
            for (let i=0;i<8;i++) {
                window.signalChange();
                await new Promise(resolve=>setTimeout(resolve,65));
            }
            document.removeEventListener('sohub-change',onChange);
            if (count!==1) throw Error('Live burst starved or repeated the first read');
        });
        const card=page.locator('.questionCard');
        await card.waitFor();
        assert.equal(await page.locator('#activity').textContent(),copy.pushPermission);
        await page.setViewportSize({width:320,height:550});
        await card.locator('.questionSend').click();
        assert(await card.locator('[aria-invalid=true]').count() > 0);
        await card.locator('select').selectOption({label:'M'});
        await card.locator('[type=checkbox]').last().check();
        const field=card.locator('[type=text]');
        await field.fill('Alex');
        items.unshift({...question, id:crypto.randomUUID(),content:{text:'Live update'}});
        point.activity.observed_at = new Date(Date.now()-20000).toISOString();
        await page.evaluate(()=>window.signalChange());
        await page.getByText('Live update',{exact:true}).waitFor();
        assert.equal(await field.inputValue(),'Alex');
        assert.equal(await page.locator('#activity').textContent(),copy.activityUnknown);
        assert(await field.evaluate(node=>document.activeElement===node));
        assert(await page.evaluate(()=>document.documentElement.scrollWidth <= innerWidth));
        await page.setViewportSize({width:1024,height:740});
        await card.locator('.questionSend').click();
        await page.locator('.questionCard[data-state=answered]').waitFor();
        assert.equal(sent.in_reply_to,question.id);
        assert.equal(sent.content.text,'Name: "Alex"\nSize: "M"\nTags: "y"');
        assert.equal(await page.locator('#draft').inputValue(),'Still here');
        assert.equal(await page.locator('#imageRail img').count(),1);
        await page.evaluate(()=>window.dropStream());
        items.unshift({...question,id:crypto.randomUUID(),question_until:new Date(Date.now()-3000).toISOString()});
        await page.evaluate(()=>window.poll());
        await page.locator('.questionCard[data-state=expired]').waitFor();
        assert.equal(await page.locator('.questionSend:visible:enabled').count(),0);
        assert.equal(await page.locator('[data-state=expired] .questionSend:visible:disabled').count(),1);
        console.log('Private wake, stale state, poll fallback, form controls, draft, attachments and expiry passed.');
        assert.deepEqual(errors,[]);
        console.log('Touch and keyboard menus, exact source, safe links and formatted copy passed.');
    } finally { await page.close(); }
};
