// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert=require('node:assert/strict');
const {execFileSync}=require('node:child_process');

module.exports=async function boreal(context) {
    const page=await context.newPage();
    try {
        const html=execFileSync('php',[require('node:path').resolve(__dirname,'../../docs/design/boreal-r30.php')],{encoding:'utf8'});
        assert.equal(new Set(html.match(/#[0-9a-f]{6}\b/ig)).size,html.match(/#[0-9a-f]{6}\b/ig).length);
        await page.setContent(html);
        const expected=require('node:fs').readFileSync(require('node:path').resolve(__dirname,'../../web/icon.svg'),'utf8');
        assert.deepEqual(await page.locator('.identity .logo svg path').evaluateAll(nodes=>nodes.map(el=>el.getAttribute('d'))),
            [...expected.matchAll(/ d="([^"]+)"/g)].map(match=>match[1]));
        const names={light:'Clair',dark:'Sombre'};
        const current=page.locator('#current');
        for(const width of [320,390,1024]){
            await page.setViewportSize({width,height:780});
            await page.locator('[data-choice=system]').click();
            for(const colorScheme of ['light','dark']){
                await page.emulateMedia({colorScheme});
                await page.waitForFunction(label=>document.querySelector('#current').textContent===label,names[colorScheme]);
                const summary=await page.evaluate(()=>{
                    const canvas=document.createElement('canvas').getContext('2d',{willReadFrequently:true});
                    const luminance=(element,property)=>{
                        canvas.fillStyle=getComputedStyle(element)[property];
                        canvas.fillRect(0,0,1,1);
                        const [r,g,b]=Array.from(canvas.getImageData(0,0,1,1).data,x=>x/255)
                            .map(c=>c<=0.04045?c/12.92:((c+0.055)/1.055)**2.4);
                        return .2126*r+.7152*g+.0722*b;
                    };
                    const score=(a,b)=>(Math.max(a,b)+.05)/(Math.min(a,b)+.05);
                    const text=[],graphics=[];
                    for(const el of document.querySelectorAll('body *')){
                        if(!el.getClientRects().length) continue;
                        let surface=el.matches('.palette i')?el.parentElement:el;
                        while(getComputedStyle(surface).backgroundColor==='rgba(0, 0, 0, 0)')surface=surface.parentElement;
                        const background=luminance(surface,'backgroundColor');
                        if(el.matches('.palette i,svg'))graphics.push(score(luminance(el,'color'),background));
                        if(el.matches('.input'))graphics.push(score(luminance(el,'borderTopColor'),background));
                        if(el.classList.contains('logo'))continue;
                        if(Array.from(el.childNodes).some(n=>n.nodeType===3 && n.textContent.trim())){
                            text.push(score(luminance(el,'color'),background));
                        }
                    }
                    return {text:Math.min(...text),graphics:Math.min(...graphics),count:text.length,
                        width:document.documentElement.scrollWidth};
                });
                assert.ok(summary.count>20 && summary.text>=4.5 && summary.graphics>=3 && summary.width<=width,
                    JSON.stringify({width,colorScheme,summary}));
                if(width===390)console.log('Boréal '+colorScheme+' minimum contrast ratios',summary.text,summary.graphics);
            }
            await page.locator('[data-choice=light]').click();
            assert.equal(await current.innerText(),names.light);
            await page.emulateMedia({colorScheme:'light'});
            await page.locator('[data-choice=dark]').click();
            assert.equal(await current.innerText(),names.dark);
        }
        await page.locator('a[href="#icons"]').click();
        await page.locator('#icons[open] li').first().waitFor();
        assert.ok(await page.locator('#icons li svg[aria-hidden=true]').count()>=40);
        const drawing = name => page.locator('#icons li').filter({has:page.getByText(name,{exact:true})});
        assert.equal(await drawing('play').count(),1);
        for (const action of ['open','firstUnread','unfile','reopen']) {
            assert.ok((await drawing('play').innerText()).includes(action+' · '));
        }
        assert.ok((await drawing('device').innerText()).includes('devices · '));
    } finally {await page.close();}
};
