// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const t = require('../../web/locales/fr.json');

async function exercise(browser) {
    const page = await browser.newPage({locale:'fr-FR',viewport:{width:320,height:580},hasTouch:true});
    page.setDefaultTimeout(5000);
    const errors = [], reads = [];
    page.on('pageerror',error=>errors.push(error.message));
    const base = 'https://reader.test';
    const message = crypto.randomUUID(), contact = crypto.randomUUID();
    const link = './docs/guide.md';
    const text = '[Guide]('+link+') [Autre](https://example.test/) [Refus](../other.md) '
        +'[Caché](docs/.keys.txt) [Échappé](docs/%2e/file.txt) [Externe](//example.test/a.md) '
        +'[Exemple](a/../bad.md) ![Image](image.md) `[Code](code.md)`';
    const file = '<script>window.executed=true</script> [Nested](other.md)\n'+ 'a'.repeat(5000);
    let deny = false, release, gate;
    await page.route(base+'/**',async route=>{
        const request = route.request();
        if (request.url()===base+'/') return route.fulfill({contentType:'text/html',body:
            '<!doctype html><meta charset="utf-8"><html lang="fr"><body><main><section id="conversation">'+
            '<div id="history"></div><textarea id="draft">Brouillon</textarea></section></main></body></html>'});
        assert.equal(request.url(),base+'/app/shared-text');
        assert.equal(request.method(),'POST');
        assert.equal(request.headers()['x-sohub-view'],'phone');
        reads.push(request.postDataJSON());
        if (gate) await gate;
        if (deny) return route.fulfill({status:404});
        return route.fulfill({json:{text:file}});
    });
    const web = name=>path.join(__dirname,'../../web',name);
    try {
        await page.goto(base);
        for (const style of ['app.css','conversation.css','touch.css']) await page.addStyleTag({path:web(style)});
        const app = fs.readFileSync(web('app.js'),'utf8');
        const reveal = app.slice(app.indexOf('async function revealMessage('),app.indexOf('function renderChat('));
        await page.addScriptTag({content:
            'const $=s=>document.querySelector(s),t='+JSON.stringify(t)+',scope="phone",blocked=false;'+
            'const element=(tag,text,css="")=>Object.assign(document.createElement(tag),{textContent:text,className:css});'+
            'const touch={fillSheet:(dialog,...nodes)=>dialog.replaceChildren(...nodes)},startRead=()=>1,lateRead=()=>false;'+
            'const active={visit:1,authorized:true,point:{id:"'+contact+'"},history:[]};'+reveal});
        for (const script of ['messages.js','shared-text.js']) await page.addScriptTag({path:web(script)});
        await page.evaluate(({message,text})=>{
            const item={id:message,text,direction:'incoming'};
            active.history=[{id:'other'},item];
            window.draw=()=>{
                document.querySelector('#history').replaceChildren(...active.history.map(row=>{
                    const article=element('article','');
                    article.tabIndex=0;
                    article.append(element('p',row.text || 'other'));
                    if (row===item) messageView(article,item,active);
                    return article;
                }));
            };
            window.draw();
            if (messageView.passive(text).querySelector('button')) throw Error('Preview cannot open a document');
        },{message,text});
        const button = page.locator('.sharedTextLink');
        const dialog = page.locator('dialog.sharedText');
        const back = dialog.getByRole('button',{name:t.sharedTextBack});
        assert.equal(await button.count(),1);
        assert.equal(await page.locator('a').count(),1);
        assert.equal(await button.innerText(),'Guide · '+link);
        assert.deepEqual(reads,[]);
        await button.tap();
        await dialog.getByText(t.sharedTextRead).waitFor();
        assert.equal(await dialog.locator('pre').textContent(),file);
        assert.equal(await dialog.locator('script,a,.sharedTextLink').count(),0);
        assert(await back.evaluate(node=>node.getBoundingClientRect().bottom<=innerHeight));
        assert(await dialog.evaluate(node=>node.scrollWidth<=node.clientWidth && !window.executed));
        await page.evaluate(()=>window.draw());
        await back.tap();
        await page.waitForFunction(()=>document.activeElement.matches('#history article:last-child.highlight'));
        assert.equal(await page.locator('#draft').inputValue(),'Brouillon');
        assert.deepEqual(reads,[{contact,message,link}]);
        deny=true;
        await button.focus();
        await page.keyboard.press('Enter');
        await dialog.getByText(t.sharedTextMissing).waitFor();
        assert.equal(await dialog.locator('pre').textContent(),'');
        await page.keyboard.press('Escape');
        await dialog.waitFor({state:'detached'});
        deny=false;
        gate = new Promise(resolve=>{release=resolve;});
        await button.tap();
        await dialog.getByText(t.loading).waitFor();
        await page.evaluate(()=>document.dispatchEvent(new Event('sohub-navigating')));
        release();
        await dialog.waitFor({state:'detached'});
        assert.deepEqual(errors,[]);
        console.log('Shared text activation, literal markup, refusal, interruption and return to the redrawn message passed');
    } finally { release?.(); await page.close(); }
}

module.exports = context=>exercise(context.browser());
if (require.main===module) {
    require(process.env.PW || 'playwright').chromium.launch().then(async browser=>{
        try { await exercise(browser); } finally { await browser.close(); }
    }).catch(error=>{console.error(error);process.exitCode=1;});
}
