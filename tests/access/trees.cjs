// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');

module.exports = async function trees(context,base) {
    const page = await context.newPage();
    page.setDefaultTimeout(6000);
    const errors = [], writes = [];
    page.on('pageerror',error => errors.push(error.message));
    const point = {id:crypto.randomUUID(),name:'Hierarchy',capabilities:['text.receive.v1']};
    const tree = {title:'Project',items:[
        {name:'SoHub',level:1,expanded:true,icon:'cube'},
        {name:'Tests',level:2,expanded:true},
        {name:'Android',level:3,expanded:true,icon:'folder'},
        {name:'Démarrage <script>',level:4,icon:'sheet'},
        {name:'Desktop',level:2,status:'online'}
    ]};
    const rows = [tree,{title:'Invalid',items:[{name:'Unknown',level:1,icon:'bogus'}]}]
        .map((data,index)=>({id:crypto.randomUUID(),contact_point_id:point.id,direction:'incoming',
            created_at:new Date(Date.now()-60000*index).toISOString(),deliveries:[{state:'received'}],
            content:{text:'Answer '+index,tree:data}}));
    await page.route(base+'/app/v1/**',async route=>{
        const request=route.request(), url=new URL(request.url()), p=url.searchParams;
        if (request.method()!=='GET') {
            writes.push(request.url());
            return route.abort();
        }
        let result={items:[]};
        if (url.pathname.endsWith('contacts.list.v1')) result.items=[point];
        if (url.pathname.endsWith('messages.list.v1')) {
            const start=Number(p.get('cursor')), limit=Number(p.get('limit'));
            result.items=rows.slice(start,start+limit);
            if (start+limit<rows.length) result.next_cursor=String(start+limit);
        }
        return route.fulfill({json:{result}});
    });
    try {
        await page.goto(base+'/app/');
        await page.getByText(point.name,{exact:true}).first().tap();
        await page.getByText('Answer 1',{exact:true}).waitFor();
        const inline=page.locator('#history .messageTree'), sheet=page.locator('#treeSheet');
        assert.equal(await inline.count(),1);
        assert.equal(await inline.locator('ul ul ul ul .treeName').textContent(),'Démarrage <script>');
        assert.equal(await inline.locator('script').count(),0);
        assert.equal(await inline.locator('button.treeRow').nth(1).locator('svg').count(),1);
        assert.ok(await inline.evaluate(node=>node.scrollWidth<=node.clientWidth));
        await inline.locator('.treeHead button').tap();
        await sheet.locator('.treeTools button').tap();
        assert.equal(await sheet.locator('.treeRow').count(),1);
        const search=sheet.getByRole('searchbox');
        // Voice feedback is a separate live region inside the search control.
        const results=sheet.locator('.treeTools').getByRole('status');
        await search.fill('demarrage');
        assert.equal(await sheet.locator('.treeRow').count(),4);
        assert.equal(await results.textContent(),'1 résultat');
        await search.fill('missing');
        assert.equal(await sheet.locator('.treeRow').count(),0);
        assert.equal(await results.textContent(),'0 résultats');
        assert.ok(await sheet.locator('.treeEmpty').isVisible());
        await search.fill('');
        assert.equal(await sheet.locator('.treeRow').count(),1);
        await sheet.locator('.treeClose').tap();
        await sheet.waitFor({state:'detached'});
        assert.equal(await inline.locator('.treeRow').count(),1);
        await inline.locator('.treeRow').press('Enter');
        assert.equal(await inline.locator('.treeRow').count(),3);
        assert.deepEqual(writes,[]);
        assert.deepEqual(errors,[]);
    } finally { await page.close(); }
};
