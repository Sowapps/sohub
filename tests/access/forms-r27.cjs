// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const path = require('node:path');
const fr = require('../../web/locales/fr.json');
const schema = [
    {id:'office',label:'Office',labels:{fr:'Sur place',en:'In person'},kind:'boolean',required:true,review:true,
        defaults:['true'],blocks:[{kind:'markdown',text:'Choose **one** option.'},
            {kind:'callout',text:'Allow one hour.'},{kind:'card',title:'Map',text:'[Map](https://example.org)'},
            {kind:'slide',text:'First slide'},{kind:'slide',text:'Second slide'}]},
    {id:'city',label:'City',kind:'single',required:true,searchable:true,
        choices:[{value:'west',label:'Nantes',labels:{fr:'Nantes',en:'Nantes office'},
            visible_if:{id:'office',op:'eq',value:'true'}},
            {value:'east',label:'Lyon'},{value:'north',label:'Lille'}]},
    {id:'rooms',label:'Rooms',kind:'multiple',options:['Paris','Montréal','New York'],required:false,
        min:'2',max:'2',searchable:true,visible_if:{id:'office',op:'eq',value:'true'}},
    {id:'email',label:'Email',kind:'email',help:'Work address',placeholder:'lee@example.org',required:true,page:2},
    {id:'site',label:'Site',kind:'url',required:false,page:2},
    {id:'phone',label:'Phone',kind:'tel',required:false,page:2,required_if:{id:'office',op:'eq',value:'false'}},
    {id:'date',label:'Date',kind:'date',min:'2027-01-01',required:true,page:2},
    {id:'time',label:'Time',kind:'time',max:'18:00',required:true,page:2},
    {id:'count',label:'Count',kind:'number',step:'0.2',min:'0.1',required:true,page:2},
    {id:'rate',label:'Rate',kind:'slider',min:'1',max:'5',required:true,page:2},
    {id:'notes',label:'Notes',kind:'textarea',required:false,page:2},
    {id:'contact',label:'Contact',kind:'text',required:true,page:2,
        enabled_if:{id:'office',op:'eq',value:'true'}}
];

// The standalone path exercises the same assets in a synthetic page before a
// running application is available. The browser suite uses the real shell.
async function standalone(page) {
    await page.route('http://127.0.0.1/test', route => route.fulfill({contentType:'text/html',
        body:'<!doctype html><html lang="fr"><meta name="viewport" content="width=device-width,initial-scale=1"><template id="fieldMicrophone"><svg></svg></template><main><article></article></main>'}));
    await page.goto('http://127.0.0.1/test');
    const asset = name => path.resolve(__dirname, '../../web', name);
    for (const name of ['app','conversation','questions','forms']) await page.addStyleTag({path:asset(name+'.css')});
    for (const name of ['voice-field','messages','form-schema','forms','questions']) await page.addScriptTag({path:asset(name+'.js')});
    await page.evaluate(({fr,schema}) => {
        Object.assign(window, {
            t:fr, blocked:false, canWrite:()=>true, rights:[], active:null, outbox:{drain(){}},
            recovery:{eligible:()=>false},
            element(tag,value,cls='') {
                const node=document.createElement(tag);
                node.textContent=value;
                node.className=cls;
                return node;
            },
            SoHubDrafts:{
                load:()=>new Promise(resolve=>{window.restoreLate=resolve}),
                save:(id,draft)=>{window.saved={id,draft}},
                clear:id=>{window.cleared=id}
            },
            request:async (operation,intent)=>{
                window.answer=intent.input;
                return {...intent.input,id:crypto.randomUUID(),deliveries:[{state:'received'}]};
            }
        });
        const row={direction:'incoming',id:crypto.randomUUID(),form:schema,text:'Visit',state:'received'};
        window.contact={queue:[],history:[row]};
        document.querySelector('article').append(questionCard(contact,row));
    }, {fr,schema});
}

async function shell(page, base) {
    const point={id:crypto.randomUUID(),name:'Office visit',capabilities:['text.receive.v1']};
    const row={id:crypto.randomUUID(),contact_point_id:point.id,direction:'incoming',
        created_at:new Date().toISOString(),question_until:new Date(Date.now()+300000).toISOString(),
        deliveries:[{state:'received'}],content:{text:'Visit',form:schema}};
    await page.route(base+'/app/v1/**',async route=>{
        const request=route.request(), url=new URL(request.url());
        let result={items:[]};
        if(url.pathname.endsWith('contacts.list.v1')) result.items=[point];
        if(url.pathname.endsWith('messages.list.v1')) result={history_scope:'office-visit',items:[row]};
        if(url.pathname.endsWith('messages.send.v1')) {
            const {input}=request.postDataJSON();
            await page.evaluate(value=>{window.answer=value},input);
            row.answered_by=crypto.randomUUID();
            result={...input,id:row.answered_by,created_at:new Date().toISOString(),deliveries:[{state:'recorded'}]};
        }
        await route.fulfill({json:{result}});
    });
    // Only the transport and the sound source are simulated. Exercise the
    // real capture, insertion, cancellation and submission owners together.
    await page.route(base+'/app/dictation',route=>route.request().method()==='GET'
        ? route.fulfill({status:204,headers:{'X-SoHub-Live':'1'}})
        : route.fulfill({json:{text:'Notes dictées'}}));
    await page.goto(base+'/app/');
    await page.evaluate(()=>{
        AudioWorklet.prototype.addModule = async()=>{};
        AudioContext.prototype.createScriptProcessor = undefined;
        navigator.mediaDevices.getUserMedia = async()=>{
            const audio = new AudioContext();
            const stream = audio.createMediaStreamDestination().stream;
            window.formTrack = stream.getTracks()[0];
            window.formAudio = audio;
            return stream;
        };
        window.AudioWorkletNode = class extends GainNode {
            constructor(audio) {
                super(audio);
                this.port = {};
                queueMicrotask(()=>this.port.onmessage({data:new Float32Array(16000).fill(.15)}));
            }
        };
    });
    await page.getByText(point.name,{exact:true}).first().tap();
}

async function dictateNotes(page, field) {
    const mic=field('notes','.fieldMic'), notes=field('notes','textarea');
    const idle=field('notes','.fieldMic[data-state=idle]');
    const meter=mic.locator('.voiceLevel');
    const draft=page.locator('#draft');
    const before=await draft.inputValue();
    const listen=async()=>{
        await mic.tap();
        await meter.waitFor();
        await page.waitForFunction(()=>document.querySelector('[data-field=notes] textarea').value==='Notes dictées');
        assert.equal(await page.locator('#dictate').getAttribute('data-state'),'idle');
        assert.equal(await page.evaluate(()=>!!window.answer),false);
    };
    await listen();
    await mic.tap();
    await idle.waitFor();
    assert.equal(await notes.inputValue(),'Notes dictées');
    assert.equal(await page.evaluate(()=>window.formTrack.readyState),'ended');
    await page.evaluate(()=>window.formAudio.close());
    await notes.fill('');
    await listen();
    await notes.fill('Correction manuelle');
    await idle.waitFor();
    assert.equal(await page.evaluate(()=>window.formTrack.readyState),'ended');
    await page.evaluate(()=>window.formAudio.close());
    assert.equal(await notes.inputValue(),'Correction manuelle');
    assert.equal(await draft.inputValue(),before);
    assert.equal(await page.evaluate(()=>!!window.answer),false);
}

async function checkForm(page, direct) {
    const card=page.locator('.questionCard');
    const shots=process.env.SOHUB_TEST_SHOTS;
    // Rendering a full card can span several viewports. It is not a tap.
    const {captureMs} = require('./browser-policy.json');
    const shot=name=>shots ? card.screenshot({
        path:path.join(shots,'forms-'+(direct?'standalone':'signed-in')+'-'+name+'.png'),
        animations:'disabled', timeout:captureMs
    }) : null;
    const field=(id, part='input')=>card.locator('[data-field='+id+'] '+part);
    const next=card.locator('.formNext'), send=card.locator('.questionSend');
    await card.waitFor();
    await shot('start');
    assert.equal(await send.isVisible(),false);
    assert.match(await card.locator('[data-field=office] .questionLabel').textContent(),/Sur place/);
    assert.equal(await card.locator('.formBlock .messageBody strong').textContent(),'one');
    assert.equal(await card.locator('.formBlock a').getAttribute('rel'),'noopener noreferrer');
    const slides=card.locator('.formSlides');
    await slides.evaluate(node=>{
        for(const [type,clientX] of [['pointerdown',126],['pointercancel',60],['pointerup',30]])
            node.dispatchEvent(new PointerEvent(type,{clientX,pointerType:'touch',pointerId:6,isPrimary:true}));
    });
    await slides.getByText('First slide').waitFor();
    await slides.press('ArrowRight');
    await slides.getByText('Second slide').waitFor();
    await slides.evaluate(node=>{
        for(const [type,clientX] of [['pointerdown',30],['pointerup',126]])
            node.dispatchEvent(new PointerEvent(type,{clientX,pointerType:'touch',pointerId:6,isPrimary:true}));
    });
    await slides.getByText('First slide').waitFor();
    await next.tap();
    assert.equal(await field('city','select').getAttribute('aria-invalid'),'true');
    await field('city','select').selectOption({label:'Nantes'});
    await field('city').fill('Lyon');
    assert.equal(await field('city','select').inputValue(),'west');
    if(direct) {
        await page.evaluate(()=>restoreLate({step:2,values:{city:['east']}}));
        assert.equal(await field('city','select').inputValue(),'west');
    }
    await field('rooms','[type=search]').fill('Montreal');
    await field('rooms','[type=checkbox]:visible').check();
    await next.tap();
    assert(await field('rooms','.questionError').isVisible());
    await field('rooms','[type=search]').fill('Paris');
    await field('rooms','[type=checkbox]').first().check();
    await field('office','select').selectOption('false');
    assert.equal(await field('rooms','[type=search]').isVisible(),false);
    assert.equal(await field('city','select').inputValue(),'');
    await field('city','select').selectOption('east');
    await next.tap();
    assert(await field('contact').isDisabled());
    await field('email').fill('xx@localhost');
    await field('site').fill('https://user@example.org');
    await field('date').fill('2026-01-01');
    await field('time').fill('18:01');
    await field('count').fill('0.2');
    await next.tap();
    for(const id of ['email','site','phone','date','time','count','rate']) assert(await field(id,'.questionError').isVisible(),id);
    assert(await field('email').evaluate(node=>node===document.activeElement));
    await shot('errors');
    await field('email').fill('lee@example.org');
    await field('site').fill('https://example.org');
    await field('phone').fill('+33 1 11 22 33 44');
    await field('date').fill('2027-01-02');
    await field('time').fill('18:00');
    await field('count').fill('0.3');
    await field('rate','[type=range]').press('ArrowRight');
    assert.equal(await field('rate','[type=number]').inputValue(),'4');
    if (!direct) await dictateNotes(page,field);
    await field('notes','textarea').fill('  First\nSecond');
    assert(await page.evaluate(()=>document.documentElement.scrollWidth <= innerWidth));
    await next.tap();
    const preview=card.locator('.formReview');
    await shot('review');
    assert.deepEqual(await preview.locator('dd').allTextContents(),['Non','Lyon','lee@example.org','https://example.org',
        '+33 1 11 22 33 44','2027-01-02','18:00','0.3','4','  First\nSecond']);
    await card.locator('.formBack').tap();
    assert.equal(await field('notes','textarea').inputValue(),'  First\nSecond');
    await page.setViewportSize({width:1024,height:740});
    await next.click();
    assert.equal(await page.evaluate(()=>!!window.answer),false);
    await send.click();
    await page.locator('.questionCard[data-state=answered]').waitFor();
    const answer=await page.evaluate(()=>window.answer);
    assert.deepEqual(answer.content.answers.slice(0,2),[{id:'office',values:['false']},{id:'city',values:['east']}]);
    assert.match(answer.content.text,/^Office: "false"\nCity: "east"/);
    assert(!/Rooms|Contact/.test(answer.content.text));
    if(direct) assert(await page.evaluate(()=>saved.id===cleared && saved.draft.step==='review'));
}

async function reusable(page) {
    const results=await page.evaluate(schema=>{
        const host=document.createElement('div');
        const picker=window.SoHubFilePicker;
        const id='12345678-1000-4010-8100-000000000002';
        let settings, pending=true, destroyed=false;
        window.SoHubFilePicker={
            mount(node,options) {
                settings=options;
                return {pending:()=>pending,validate:()=>true,setDisabled(){},destroy(){destroyed=true}};
            }
        };
        try {
            const form=SoHubForms.mount(host,{schema:[{...schema[0],review:false},schema[1],
                {kind:'file',id:'file',label:'File',required:true}],locale:'en',messageId:'sample'});
            const label=host.querySelector('[data-field=office] .questionLabel').textContent;
            const choice=host.querySelector('option[value=west]').textContent;
            form.restore({values:{office:['true'],city:['west']}});
            settings.onChange([id]);
            const whilePending=form.validate();
            pending=false;
            const afterUpload=form.validate();
            const values=form.values();
            form.setDisabled(true);
            const whileDisabled=form.validate();
            form.destroy();
            return {label,choice,whilePending,afterUpload,whileDisabled,values,destroyed};
        } finally {window.SoHubFilePicker=picker;}
    },schema);
    assert.match(results.label,/In person/);
    assert.equal(results.choice,'Nantes office');
    const selected = await page.evaluate(()=>{
        const host = document.createElement('div');
        document.body.append(host);
        const choice = {kind:'single',required:false,cards:true,label:'Choose',id:'site',options:['East','West']};
        const form=SoHubForms.mount(host,{schema:[choice,{...choice,kind:'multiple',id:'other'}],messageId:'cards'});
        const controls=host.querySelectorAll('.formCardChoice');
        for (const label of controls) label.click();
        const value=form.values();
        form.setDisabled(true);
        controls[0].click();
        const after=form.values();
        form.destroy();
        host.remove();
        return {value,after,invalid:SoHubFormSchema.valid([{id:'plain',label:'Text',kind:'text',required:true,cards:true}])};
    });
    assert.deepEqual(selected.value,{site:['West'],other:['East','West']});
    assert.deepEqual(selected.after,selected.value);
    assert.equal(selected.invalid,false);
    assert(!results.whilePending && results.afterUpload && !results.whileDisabled && results.destroyed);
    assert.deepEqual(results.values.file,['12345678-1000-4010-8100-000000000002']);
}

async function spoken(page) {
    const report = await page.evaluate(async () => {
        let finish, preview, aborted = false;
        voiceFields.connect(({signal,onPreview,onReady,onLevel})=>{
            onReady(); onLevel(6,.5);
            preview = onPreview;
            signal.addEventListener('abort',()=>{aborted=true;});
            return {stop(){},result:new Promise(resolve=>{finish=resolve;})};
        });
        voiceFields.available(true);
        const host = document.createElement('article');
        document.body.append(host);
        const schema = ['text','textarea','email','number'].map(kind=>({kind,id:kind,label:kind,required:false}));
        const form = SoHubForms.mount(host,{schema});
        const fields = host.querySelectorAll('.fieldMic');
        const text = host.querySelector('input'), area = host.querySelector('textarea');
        const pause = () => new Promise(resolve=>setTimeout(resolve,0));
        fields[0].click();
        preview('Bonjour');
        const visible = text.value;
        if (fields[0].dataset.state!=='listening' || !fields[0].querySelector('.voiceDetails').textContent.includes('0:06')) throw Error('Missing shared dictation meter');
        text.value = 'Correction';
        text.dispatchEvent(new Event('input'));
        finish('Trop tard');
        await pause();
        const kept = aborted && text.value==='Correction';
        fields[1].click();
        preview('Brouillon');
        finish('Réponse');
        await pause();
        const answers = form.payload().answers;
        const overflow = host.scrollWidth > host.clientWidth;
        // A new visit can reuse a mounted form before the next timer.
        aborted = false;
        fields[1].click();
        document.dispatchEvent(new Event('sohub-navigating'));
        if (!aborted) throw Error('Capture survived navigation');
        preview('Other visit');
        finish('Other visit');
        await pause();
        if (area.value!=='Réponse') throw Error('Late words crossed visits');
        fields[1].click();
        form.setDisabled(true,true);
        finish('Ancienne version');
        await pause();
        const locked = !fields[1].getClientRects().length && area.value==='Réponse';
        form.destroy();
        host.remove();
        return {count:fields.length,visible,kept,answers,locked,overflow};
    });
    assert.equal(report.count,2);
    assert.equal(report.visible,'Bonjour');
    assert(report.kept && report.locked && !report.overflow,JSON.stringify(report));
    assert.deepEqual(report.answers.slice(0,2),[{id:'text',values:['Correction']},{id:'textarea',values:['Réponse']}]);
}

async function boundaries(page) {
    const result=await page.evaluate(async schema=>{
        const chat={history:[],queue:[]};
        const card=(form, extra={})=>{
            const row={direction:'incoming',id:crypto.randomUUID(),form,text:'Test',state:'received',...extra};
            chat.history.push(row);
            return questionCard(chat,row);
        };
        const closed=card(schema,{resolution:'closed'});
        const closedPages=[...closed.querySelectorAll('.formEntry:not([hidden])')].length;
        const closedLocked=!closed.querySelector('input:enabled,select:enabled,textarea:enabled')
            && !closed.querySelector('.questionSend').hidden && closed.querySelector('.questionSend').disabled;
        const q={id:'team',kind:'text',required:true,label:'Team'};
        const action={id:'action',kind:'single',required:true,label:'Studio',options:['Launch'],
            action:{key:'studio',version:1}};
        const malformed=[card([{...q,kind:'future'}]),card([{...q,extra:'unknown'}]),
            card([{...action,options:['GO']}]),card([{...action,defaults:['Launch']}])];
        const long=card([{...q,kind:'textarea'}]);
        const note=long.querySelector('textarea');
        note.value='é'.repeat(4096);
        note.dispatchEvent(new Event('input'));
        const before=window.answer;
        long.querySelector('.questionSend').click();
        const refused=long.querySelector('.questionCount').classList.contains('over')
            && !!long.querySelector('[role=alert]').textContent && window.answer===before;
        const legacy=card([action,q]);
        const text=legacy.querySelector('input');
        text.value='Studio';
        text.dispatchEvent(new Event('input'));
        text.dispatchEvent(new KeyboardEvent('keydown',{bubbles:true,key:'Enter'}));
        const noImplicitAction=window.answer===before;
        legacy.querySelector('.questionSend').click();
        await Promise.resolve();
        questionForget(chat);
        return {closedPages,closedLocked,invalid:malformed.every(item=>item===null),refused,noImplicitAction,
            answers:window.answer.content.answers};
    },schema);
    assert.equal(result.closedPages,schema.length);
    assert(result.closedLocked && result.invalid && result.refused && result.noImplicitAction);
    assert.deepEqual(result.answers,[{id:'action',values:['Launch']},{id:'team',values:['Studio']}]);
}

async function management(page) {
    await page.goto('about:blank');
    await page.setContent('<template id="fieldMicrophone"><svg></svg></template><main id="access"><input id="computerName"><input type="password"></main>');
    await page.evaluate(fr=>{
        window.t=fr;
        window.stopped=false;
        window.scope='test';
        window.phone={chosen:()=>false};
        Object.defineProperty(navigator,'mediaDevices',{value:{getUserMedia:()=>{throw Error('unexpected capture');}}});
        window.AudioWorkletNode=class {};
        window.fetch=async()=>new Response(null,{status:204});
    },fr);
    for(const name of ['voice-field','dictation'])
        await page.addScriptTag({path:path.resolve(__dirname,'../../web',name+'.js')});
    await page.locator('.hasFieldVoice #access .fieldMic').waitFor();
    assert.equal(await page.locator('.fieldMic').count(),1);
    assert.equal(await page.locator('.voiceInput input').getAttribute('id'),'computerName');
}

module.exports = async function forms(context,base) {
    require('./form-schema.cjs')();
    const page=await context.newPage(), errors=[];
    page.on('pageerror',error=>errors.push(error.message));
    try {
        await page.setViewportSize({width:320,height:760});
        if(base) await shell(page,base);
        else await standalone(page);
        page.setDefaultTimeout(6000);
        await checkForm(page,!base);
        await reusable(page);
        if(!base) { await boundaries(page); await spoken(page); await management(page); }
        assert.deepEqual(errors,[]);
        console.log('Guided controls, dependent choices, slides, review, upload state and answer passed');
    } finally {await page.close();}
};

if (require.main === module) {
    (async()=>{
        const {chromium}=require(process.env.PW);
        const browser=await chromium.launch();
        try {await module.exports(await browser.newContext({locale:'fr-FR',hasTouch:true,isMobile:true}));}
        finally {await browser.close();}
    })();
}
