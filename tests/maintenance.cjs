// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const {chromium} = require(process.env.PW);

(async () => {
    const url = process.argv[2]+'#exact-screen';
    assert.match(url,/^http:\/\/127\.0\.0\.1:[0-9]+\//);
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage({viewport:{width:320,height:560},locale:'fr-FR'});
        const errors = [];
        page.on('pageerror',error => errors.push(error.message));
        page.setDefaultTimeout(16000);
        const first = await page.goto(url);
        assert.equal(first.status(),503, JSON.stringify({url:first.url(),headers:first.headers(), page:await page.title()}));
        await page.getByText('Mise à jour de SoHub').waitFor();
        assert.equal(await page.getByRole('img',{name:'SoHub'}).count(),1);
        assert(await page.evaluate(()=>document.documentElement.scrollWidth <= innerWidth));
        await page.getByText('Connexion à SoHub interrompue').waitFor();
        assert.equal(page.url(),url);
        await page.getByText('Restored').waitFor();
        assert.equal(page.url(),url);
        assert.deepEqual(errors,[]);
    } finally { await browser.close(); }
})();
