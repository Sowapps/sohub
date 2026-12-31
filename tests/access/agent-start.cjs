// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const path = require('node:path');
const asset = name => path.resolve(__dirname,'../../web',name);
const t = require('../../web/locales/fr.json');

// Keep the real folder panel. Substitute the host registry and a dropped HTTP reply.
async function exercise(browser) {
    const page = await browser.newPage({locale:'fr-FR',viewport:{width:320,height:680},hasTouch:true});
    const errors = [];
    page.on('pageerror',error=>errors.push(error.message));
    page.setDefaultTimeout(4000);
    try {
        await page.route('https://launch.test/',route=>route.fulfill({contentType:'text/html',
            body:'<!doctype html><html lang="fr"><meta charset="utf-8"><details id="placeFilter" open></details>'}));
        await page.goto('https://launch.test/');
        for (const style of ['app','sessions','folder-runs']) await page.addStyleTag({path:asset(style+'.css')});
        await page.addScriptTag({path:asset('folder-runs.js')});
        await page.evaluate(copy=>{
            const base = {id:'one',revision:'a',available:true,contract:'agent.start.v1',agent:'Review',
                folder:'Playground',scope:'target',server:'North',group:'Studio'};
            const offers = [base,{...base,id:'two',scope:'group',server:'South'},
                {...base,id:'bad',scope:'all'},{...base,id:'broad',scope:'network'},
                {...base,id:'offline',available:false}];
            const writes = [], rows = [];
            let lost = true;
            Object.assign(window,{t:copy,offers,writes,rows,view:'contacts',active:null,blocked:false,
                scope:'mobile',entered:[],select:point=>window.entered.push(point.id),
                currentSession:async id=>({id}),
                clockOffset:0,retryAt:0,startRead:()=>0,lateRead:()=>false,rights:['launches.list','launches.request','launches.respond'],
                element:(tag,text,className='')=>Object.assign(document.createElement(tag),{textContent:text,className}),
                request:async(path,body)=>{
                    if (body) {
                        writes.push(structuredClone(body));
                        const selected = offers.find(item=>item.id===body.input.offer_id);
                        if (selected.available) {
                            rows.unshift({id:crypto.randomUUID(),agent:selected.agent,kind:'agent',folder:selected.folder,
                                server:selected.server,author:'Sam',state:'recorded',percent:0,retryable:false,created_at:new Date().toISOString()});
                            selected.available = false;
                        }
                        if (lost) { lost = false; selected.server='North'; throw Error('Lost receipt'); }
                        return {items:[rows[0]]};
                    }
                    const id = new URLSearchParams(path.split('?')[1]).get('run_id');
                    if (id && window.checking) window.checkedId=id;
                    return structuredClone(id ? {items:rows.filter(item=>item.id===id),lines:[],offers:[]} : {items:rows,offers});
                }});
            folderRuns(document.querySelector('details'),()=>{}).show('','Playground');
        },t);
        const panel = page.locator('.agentLaunch');
        const select = panel.locator('select'), start = panel.getByRole('button',{name:t.runStartAgent});
        const receipt = page.locator('.runDetails');
        const refresh = ()=>page.evaluate(()=>document.dispatchEvent(new Event('resume')));
        await panel.waitFor();
        assert(await start.isDisabled());
        assert.equal(await select.locator('option').count(),4,'No network or all launch');
        assert(await select.locator('option').last().isDisabled());
        assert(!await page.getByLabel(t.runInspect).isVisible());
        await select.selectOption('two');
        await panel.getByText(/South/).waitFor();
        await start.evaluate(node=>{node.click();node.click();});
        await page.getByText(t.runChecking).waitFor();
        assert(await start.isDisabled());
        await refresh();
        await receipt.getByText('Review · Playground · South').waitFor();
        const writes = await page.evaluate(()=>window.writes);
        assert.equal(writes.length,2);
        assert.deepEqual(writes[1],writes[0]);
        assert.deepEqual(writes[0].input,{offer_id:'two',revision:'a',kind:'agent'});
        assert(await start.isDisabled());
        await page.evaluate(()=>Object.assign(rows[0],{state:'unknown',retryable:true}));
        await refresh();
        await receipt.getByText(t.runStartUnknown).waitFor();
        assert.equal(await receipt.locator('[data-response]').count(),0);
        assert(!await page.getByLabel(t.runSearch).isVisible());
        await select.selectOption('one');
        await page.evaluate(()=>{offers[0].revision='b';});
        await refresh();
        assert(await start.isDisabled(),'A changed definition requires a new choice');
        await select.blur();
        await select.selectOption('one');
        await start.click();
        await receipt.getByText('Review · Playground · North').waitFor();
        await page.evaluate(()=>Object.assign(rows[0],{state:'completed',percent:100}));
        await refresh();
        await receipt.getByText(new RegExp(t.runStarted)).waitFor();
        const join = receipt.getByRole('button',{name:t.runJoin});
        assert.equal(await join.count(),0,'No shortcut on launcher exit');
        await page.evaluate(()=>{ rows[0].ready_contact='north'; });
        await refresh();
        await join.waitFor();
        assert(await page.evaluate(()=>sessionStorage.getItem('sohub-launch-mobile')===rows[0].id));
        await page.evaluate(()=>{
            window.currentSession=async id=>{window.checking=true; rows[0].ready_contact='replacement';return {id};};
        });
        await join.click();
        await page.getByText(t.runCannotJoin).waitFor();
        assert(await page.evaluate(()=>window.checkedId===rows[0].id),'Rechecked the original run on tap');
        assert.deepEqual(await page.evaluate(()=>entered),[],'No replacement on tap');
        await page.evaluate(()=>{
            rows[0].ready_contact='north';
            window.currentSession=async id=>new Promise(resolve=>{window.completeJoin=()=>resolve({id});});
        });
        await refresh();
        await join.waitFor();
        assert.equal(await page.getByText(t.runCannotJoin).count(),0,'Recovered status supersedes the old error');
        await join.click();
        await page.evaluate(()=>{
            document.dispatchEvent(new Event('sohub-navigating'));
            window.completeJoin();
            window.currentSession=async id=>({id});
        });
        await refresh();
        await join.waitFor();
        assert.deepEqual(await page.evaluate(()=>entered),[],'Late answer after navigation ignored');
        await join.evaluate(node=>{node.click();node.click();});
        await page.waitForFunction(()=>entered.length===1);
        assert.deepEqual(await page.evaluate(()=>entered),['north']);
        await page.evaluate(()=>{ delete rows[0].ready_contact; });
        await refresh();
        await receipt.getByText(t.runNoPresence).waitFor();
        assert.equal(await join.count(),0,'Lost permission cannot survive wake');
        await page.evaluate(()=>{
            window.currentSession=async id=>({id});
            rows[0].ready_contact='north';
            document.dispatchEvent(new Event('resume'));
        });
        await join.waitFor();
        await page.evaluate(()=>{window.currentSession=async()=>null;});
        await join.click();
        await join.waitFor({state:'detached'});
        assert.deepEqual(await page.evaluate(()=>entered),['north'],'Missing directory grant stops entry');
        await receipt.getByRole('button',{name:t.close}).click();
        assert.equal(await page.evaluate(()=>sessionStorage.getItem('sohub-launch-mobile')),null);
        assert.equal(await page.evaluate(()=>rows.length),2);
        assert.equal(await page.evaluate(()=>writes.length),3);
        assert(await panel.evaluate(node=>node.scrollWidth<=node.clientWidth));
        await page.evaluate(()=>offers.splice(0));
        await refresh();
        await panel.waitFor({state:'hidden'});
        const previous=await page.evaluate(()=>{
            sessionStorage.setItem('sohub-launch-mobile',rows[0].id);
            window.addEventListener('pagehide',()=>{
                document.dispatchEvent(new Event('sohub-suspending'));
                document.dispatchEvent(new Event('sohub-ended'));
            });
            return rows[0];
        });
        await page.reload();
        await page.addScriptTag({path:asset('folder-runs.js')});
        await page.evaluate(([copy,previous])=>{
            Object.assign(window,{t:copy,scope:'mobile',view:'contacts',active:null,blocked:false,
                retryAt:0,startRead:()=>0,lateRead:()=>false,rights:['launches.list','launches.request'],
                element:(tag,text,className='')=>Object.assign(document.createElement(tag),{textContent:text,className}),
                request:async(path,body)=>{
                    if (body) throw Error('Unexpected write on resume');
                    const id=new URLSearchParams(path.split('?')[1]).get('run_id');
                    return {items:id===previous.id ? [previous] : [],offers:[],lines:[]};
                }});
            folderRuns(document.querySelector('details'),()=>{}).show('','');
        },[t,previous]);
        await join.waitFor();
        await receipt.getByText('Review · Playground · North').waitFor();
        await page.evaluate(()=>{
            window.retryAt=Date.now()+10000;
            document.dispatchEvent(new Event('freeze'));
            document.dispatchEvent(new Event('resume'));
        });
        assert.equal(await join.count(),0,'No stale presence after a throttled wake');
        await page.evaluate(()=>document.dispatchEvent(new Event('sohub-ended')));
        assert.equal(await page.evaluate(()=>sessionStorage.getItem('sohub-launch-mobile')),null,'Removed on sign out');
        assert.deepEqual(errors,[]);
        console.log('Named and group starts, receipt recovery, withdrawal and changed revision checked.');
    } finally { await page.close(); }
}

module.exports = exercise;
if (require.main===module) {
    require(process.env.PW || 'playwright').chromium.launch().then(async browser=>{
        try { await exercise(browser); } finally { await browser.close(); }
    }).catch(error=>{console.error(error); process.exitCode=1;});
}
