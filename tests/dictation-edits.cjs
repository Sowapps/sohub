// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const context = {document:{querySelector:()=>null}};
vm.runInNewContext(fs.readFileSync(require.resolve('../web/dictation.js'),'utf8'),context);
const {voiceTake,voiceOrigin,voiceTerm} = context;

const term = (value,names,from=0) => voiceTerm(value,from,value.length,names);
const found = term('Ouvre so hub demain',[undefined,'SoHub']);
assert.equal(found.word,'so hub');
assert.equal(found.name,'SoHub');
assert.equal(found.at,6);
assert.equal(found.end,12);
assert.equal(term('Voir eclair.',['Éclair']).name,'Éclair');
assert.equal(term('Ouvre SoHub',['SoHub']),null);
assert.equal(term('Ouvre sohub',[]),null);
assert.equal(term('sohub puis suite',['SoHub'],6),null);
for (const value of ['`sohub`','```\nsohub\n```','    sohub','/srv/sohub','sohub.js','a@sohub','mon_sohub','https://x.test/?q=sohub'])
    assert.equal(term(value,['SoHub']),null,value);
// Tilde and longer fences, longer inline runs, and spans left open.
for (const value of ['`a\nsohub`','``a\r\nsohub``','~~~\nsohub\n~~~','````md\n```\nsohub\n```\n````','~~~\r\n```\r\nsohub','``a ` sohub``','``sohub','Voir ```\nsohub'])
    assert.equal(term(value,['SoHub']),null,value);
for (const value of ['~~~\ncode\n~~~\nsohub','````\n```\n````\nsohub','````\n```\ncode\n```\n````\nsohub','``a ` b`` sohub','``ouvert\nsohub']) {
    const after = term(value,['SoHub']);
    assert.equal(after?.at,value.lastIndexOf('sohub'),value);
}
// A stray backtick never pairs across blocks, so later code stays code.
for (const eol of ['\n','\r\n']) {
    for (const lines of [
        ['Press the ` key.','','Run `sohub` now.'],
        ['\\`` x ``sohub``'],
        ['| A | B |','|---|---|','| ` | x |','| y | `sohub` |'],
        ['| A | B |','|---|---|','| ` | `sohub` |'],
        ['| A | B |','|---|---|','| ` | x |','Run `sohub` now.'],
        ['- Press the ` key.','- Run `sohub` now.'],
        ['1. Press the ` key.','2. Run `sohub` now.'],
        ['# The ` key','Run `sohub` now.'],
        ['> Press the ` key.','> Run `sohub` now.'],
        ['Press the ` key.','---','Run `sohub` now.'],
        ['Press the ` key.','~~~','code','~~~','Run `sohub` now.'],
        ['Press the \\` key, run `sohub` now.'],
        ['Run `a','sohub\\` now.'],
    ]) assert.equal(term(lines.join(eol),['SoHub']),null,lines.join(eol));
    for (const lines of [
        ['Press the ` key.','','Run `x` then sohub'],
        ['- Press the ` key.','- Run `x` then sohub'],
        ['Type \\` then sohub'],
        ['Type \\\\`x` then sohub'],
    ]) {
        const value = lines.join(eol);
        assert.equal(term(value,['SoHub'])?.at,value.lastIndexOf('sohub'),value);
    }
}
assert.equal(term('Demande à Foxy.',[undefined,'Foxie']).name,'Foxie');
assert.equal(term('Demande à Foxie.',['Foxy']).name,'Foxy');
assert.equal(term('Demande à Foxy.',['SoHub']),null);
assert.equal(term('Demande à Foxy.',['Foxy','Foxie']),null);
assert.equal(term('Demande à foxy.',['Foxy','Foxie']),null);
assert.equal(term('Ouvre so hub',['SoHub','So-Hub']),null);
assert.equal(term('Ouvre so hub',['SoHub','SoHub']).name,'SoHub');
for (const name of ['So_Hub','So.Hub','So/Hub','@SoHub']) assert.equal(term('Ouvre sohub',[name]),null,name);
assert.equal(term('Voir marie so phie.',['Marie-Sophie']).word,'marie so phie');

const take = voiceTake('🌿 mardi matin',3,8);
take.edit('Oui 🌿 mardi matin');
assert.deepEqual([...take.selection()],[7,12]);
take.speak('Oui 🌿 jeudi matin',7,12);
assert.equal(voiceOrigin(take.snapshot()),'mixed');
assert.equal(take.rollback(12).value,'Oui 🌿 mardi matin');
take.edit('Oui 🌿 jeudi matin !');
assert.equal(take.rollback(12).value,'Oui 🌿 mardi matin !');
take.edit('Oui 🌿 jeuDI matin !');
assert.ok(take.rollback(12).value.includes('DI'));

const pending = voiceTake('yes later',0,3);
pending.edit('no later');
assert.deepEqual([...pending.selection()],[2,2]);
assert.equal(pending.rollback(0).value,'no later');
assert.equal(voiceOrigin(pending.snapshot()),undefined);

const erase = voiceTake('Avant',5,5);
erase.speak('Avant Ancien',5,5);
erase.edit('Avant Ancien manuel');
const kept = erase.rollback(19);
assert.equal(kept.value,'Avant manuel');
assert.equal(kept.from,kept.value.length);
assert.equal(kept.to,kept.from);

const english = voiceTake('',0,0);
english.speak('Thank you.',0,0);
assert.equal(voiceOrigin(english.snapshot()),'dictated');
const second = voiceTake('Thank you.',10,10,english.snapshot());
second.speak('Thank you. Merci.',10,10);
assert.equal(second.rollback(17).value,'Thank you.');
assert.equal(voiceOrigin(second.rollback(17)),'dictated');
second.edit('Correction\nThank you. Merci. ');
assert.equal(voiceOrigin(second.snapshot()),'mixed');
second.edit('Replacement');
assert.equal(voiceOrigin(second.snapshot()),undefined);

const unicode = voiceTake('',0,0);
unicode.speak('🌿',0,0);
unicode.edit('🌵');
assert.equal(unicode.rollback(2).value,'🌵');
assert.equal(voiceOrigin(unicode.snapshot()),undefined);
