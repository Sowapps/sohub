// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert=require('node:assert/strict');

// Two pages with a single identity, real Web Locks and an isolated subscription.
// Test-only permission and delivery records never reach a push provider.
module.exports=async function foregroundChecks(context,base) {
    const pages=[];
    const setup=async (settings,owner='alice')=>{
        const page=await context.newPage();
        pages.push(page);
        await page.route(base+'/foreground-test',route=>route.fulfill({contentType:'text/html',
            body:'<body data-scope="test-view" data-owner="'+owner+'">'+(settings
                ? '<div id="install"><select id="foregroundMode"><option>toast</option><option>system</option><option>none</option></select></div>'
                : '')+'</body>'}));
        await page.goto(base+'/foreground-test');
        await page.evaluate(()=>{
            window.blocked=window.stopped=false;
            window.intents=[];
            window.calls=[];
            window.t={pushTitle:'Message',pushReply:'Request'};
            Object.defineProperty(window,'Notification',{value:{permission:'granted'}});
            const ready=Promise.resolve({pushManager:{getSubscription:async()=>({endpoint:'test'})}});
            window.fetch=async (_,options)=>{
                const data=JSON.parse(options.body);
                calls.push([data.action,options.headers['X-SoHub-View'],data.endpoint,options.keepalive]);
            };
            Object.defineProperty(navigator.serviceWorker,'ready',{value:ready});
            Object.defineProperty(navigator.serviceWorker,'controller',{value:{postMessage:m=>intents.push(m)}});
        });
        await page.addScriptTag({path:__dirname+'/../../web/foreground.js'});
        return page;
    };
    const exercise=page=>page.evaluate(async()=>{
        intents.length=0;
        foreground.route('peer',mode=>{
            if (mode==='system') foreground.system({id:'peer',name:'Studio'},{content:{text:'private',form:[{}]}});
            else intents.push(mode);
        });
        await new Promise(resolve=>setTimeout(resolve,35));
        return intents;
    });
    try {
        const chat=await setup(false), settings=await setup(true);
        await chat.evaluate(async()=>{
            document.dispatchEvent(new Event('sohub-inbox-ok'));
            await new Promise(r=>setTimeout(r,10));
            document.dispatchEvent(new Event('sohub-inbox-ok'));
        });
        assert.deepEqual(await chat.evaluate(()=>calls),[['visible','test-view','test',false]]);
        for (const mode of ['toast','none','system']) {
            await settings.selectOption('select',mode);
            await chat.waitForFunction(mode=>foreground.mode()===mode,mode);
            for (const page of [chat,settings]) {
                const shown=await exercise(page);
                if (mode==='system') {
                    assert.equal(shown.length,1);
                    assert.equal(shown[0].type,'sohub-system');
                    assert.equal(shown[0].reply,true);
                    assert(!JSON.stringify(shown).includes('private'));
                } else assert.deepEqual(shown,mode==='none'?[]:['toast']);
            }
            await chat.evaluate(()=>{
                window.active={point:{id:'peer'}};
                document.dispatchEvent(new Event('sohub-contact'));
            });
            assert.deepEqual(await exercise(chat),[]);
            assert.deepEqual(await exercise(settings),[]);
            await chat.evaluate(()=>{
                window.active=null;
                document.dispatchEvent(new Event('sohub-left-contact'));
            });
        }
        const other=await setup(false,'bob');
        assert.deepEqual(await exercise(other),['toast']);
        await chat.evaluate(()=>{
            Object.defineProperty(document,'hidden',{value:true});
            document.dispatchEvent(new Event('visibilitychange'));
        });
        assert.deepEqual(await exercise(chat),[]);
        assert.deepEqual(await chat.evaluate(()=>calls.at(-1)),['hidden','test-view','test',true]);
        console.log('Three choices, live cross-window preference, single reader, owner separation and lease release passed');
    } finally {await Promise.all(pages.map(page=>page.close()));}
};
