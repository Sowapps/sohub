// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const context = {document:{querySelector:()=>null}};
vm.runInNewContext(fs.readFileSync(require.resolve('../web/dictation.js'),'utf8'),context);
const {voiceTake,voiceOrigin} = context;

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
