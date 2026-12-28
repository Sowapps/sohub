// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

module.exports = function checkSchema() {
    const window = {};
    vm.runInNewContext(fs.readFileSync(__dirname + '/../../web/form-schema.js', 'utf8'), {window, URL});
    const {valid, resolve, issue, payload} = window.SoHubFormSchema;
    const form = [
        {id:'a', label:'Choices', kind:'multiple', required:false, options:['x','y']},
        {id:'b', label:'Count', kind:'number', required:false, enabled_if:{id:'a', op:'contains', value:'y'}},
        {id:'c', label:'Reason', kind:'text', required:false, visible_if:{id:'b', op:'ne', value:'0'}},
        {id:'d', label:'City', kind:'single', required:false, required_if:{any:[{id:'b',op:'set'},{id:'c',op:'set'}]},
            choices:[{value:'fr',label:'Paris',visible_if:{all:[{id:'b',op:'eq',value:'2'},{id:'c',op:'set'}]}},
                {value:'ca',label:'Montréal',visible_if:{not:{id:'b',op:'set'}}}]}
    ];
    assert(valid(form));
    const raw = {a:['y','x'],b:['2'],c:[' Travel '],d:['fr']};
    let rows = resolve(form, raw);
    assert.equal(payload(rows).text, 'Choices: "x", "y"\nCount: "2"\nReason: "Travel"\nCity: "fr"');
    assert.equal(rows[3].required, true);
    assert.equal(rows[3].choices.length, 1);
    rows = resolve(form, {...raw, a:['x']});
    assert.equal(rows[1].enabled, false);
    assert.equal(rows[2].visible, false);
    assert.equal(rows[3].required, false);
    assert.equal(rows[3].choices[0].value, 'ca');
    assert.equal(payload(rows).text, 'Choices: "x"\nCity: (no answer)');
    assert.equal(payload(rows).answers.length, 1);
    for (const patch of [
        {kind:'unknown'}, {id:'a'}, {review:true}, {page:3}, {min:'0',max:'-1'}, {step:'0'},
        {visible_if:{id:'c',op:'set'}}, {enabled_if:{id:'a',op:'eq',value:'y'}},
        {required_if:{all:[{not:{id:'a',op:'set'}}]}}, {labels:{fr:'Compter'}}, {extra:'unsupported'},
        {blocks:[{kind:'markdown',text:'<b>Markup</b>'}]}, {defaults:['1e7']},
        {blocks:[{kind:'markdown',text:'[Map](http://example.org)'}]},
        {kind:'slider',min:'0',max:'1',step:'2'}, {kind:'text',min:'02'}, {kind:'text',max:'0'},
        {kind:'single',choices:[{value:'a',label:'A',labels:{fr:'B',en:'A'}},{value:'b',label:'B'}]}
    ]) assert.equal(valid([form[0],{...form[1],...patch}]), false, JSON.stringify(patch));
    for (const [kind, options, ok, bad] of [
        ['text',{min:'2',max:'2'},'é😀','😀'],
        ['textarea',{},'first\nsecond\tline','\u200dhidden'],
        ['email',{},'lee@example.org','lee@localhost'],
        ['url',{},'https://example.org','https://user@example.org'],
        ['tel',{},'+33 1 01 02 03 04','44-'],
        ['number',{min:'-0.1',step:'0.2'},'0.3','0.2'],
        ['date',{max:'2028-03-01'},'2028-02-29','2027-02-29'],
        ['time',{min:'16:00'},'17:30','15:59'],
        ['boolean',{},'false','yes'],
        ['slider',{min:'0.1',max:'1',step:'0.01'},'0.29','1.01'],
        ['file',{},'12345678-1000-4010-8100-000000000002','path/to/file']
    ]) {
        const field = {id:'f',kind,label:'Field',required:true,...options};
        assert(valid([field]), kind);
        assert.equal(issue(field,[ok],true), null, kind);
        assert(issue(field,[bad],true), kind);
        assert(issue(field,[],true), kind);
        assert.equal(issue(field,[],false), null, kind);
    }
    const files=new Set(), file={id:'proof',kind:'file',required:true,label:'Proof'};
    const id='12345678-1000-4010-8100-000000000002';
    assert.equal(issue(file,[id],true,files),null);
    assert(issue(file,[id],true,files));
    const named=[{id:'constructor',kind:'text',required:true,label:'Name'}];
    assert(valid(named));
    assert.equal(payload(resolve(named,{})).answers.length,0);
    assert.equal(payload(resolve(named,{constructor:['Léa']})).text,'Name: "Léa"');
    console.log('Typed form bounds, earlier-field rules, omission and canonical order passed');
};
if (require.main === module) module.exports();
