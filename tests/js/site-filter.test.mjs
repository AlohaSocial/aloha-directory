// Runs public/assets/site.js against a minimal page. Started by PublicSiteTest, or: node tests/js/site-filter.test.mjs
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

const element = (attributes = {}, extra = {}) => {
  const listeners = {};
  return {
    hidden: false, value: '', textContent: '', focused: false,
    getAttribute: (name) => attributes[name] ?? null,
    addEventListener: (type, listener) => { listeners[type] = listener; },
    fire: (type) => listeners[type]({ preventDefault() {} }),
    focus() { this.focused = true; },
    ...extra,
  };
};
const card = (text, languages, country) => element({ 'data-languages': languages, 'data-country': country }, { textContent: text });

const cards = [
  card('Köln Social koeln.example.org Treffpunkt für alle. German Germany', 'de', 'DE'),
  card('Lakeside lake.example.ch A quiet place. German, French Switzerland', 'de fr', 'CH'),
  card('Fjord fjord.example.no Norwegian Norway', 'no', 'NO'),
];
const language = element({ 'data-filter': 'languages' });
const country = element({ 'data-filter': 'country' });
const ids = {
  'server-filters': element({}, { hidden: true, querySelectorAll: () => [language, country] }),
  'server-list': element({}, { querySelectorAll: () => cards }),
  'filter-search': element(), 'server-count': element(), 'no-match': element(), 'filter-reset': element(),
};
runInNewContext(readFileSync(new URL('../../public/assets/site.js', import.meta.url), 'utf8'), { document: { getElementById: (id) => ids[id] ?? null } });

const shown = () => cards.filter((c) => !c.hidden).map((c) => c.textContent.split(' ')[0]);
const search = (text) => { ids['filter-search'].value = text; ids['filter-search'].fire('input'); return shown(); };
const all = ['Köln', 'Lakeside', 'Fjord'];

assert.equal(ids['server-filters'].hidden, false, 'the form appears');
assert.deepEqual(shown(), all);
assert.equal(ids['filter-reset'].disabled, true);
assert.deepEqual(search('koln'), ['Köln'], 'without accents');
assert.deepEqual(search('KÖLN'), ['Köln'], 'any case');
assert.deepEqual(search('example.ch'), ['Lakeside'], 'domain');
assert.deepEqual(search('  quiet   french '), ['Lakeside'], 'every word, in any order');
assert.equal(ids['server-count'].textContent, '1 server');
assert.equal(ids['filter-reset'].disabled, false);
assert.deepEqual(search('quiet norway'), [], 'every word');
assert.equal(ids['no-match'].hidden, false);
language.value = 'de'; language.fire('change');
assert.deepEqual(search('example'), ['Köln', 'Lakeside'], 'together with a filter');
assert.deepEqual(search('.*'), [], 'no patterns');
ids['filter-reset'].fire('click');
assert.deepEqual(shown(), all, 'reset empties the search too');
assert.equal(ids['filter-search'].value + language.value, '');
assert.equal(ids['filter-search'].focused, true);
console.log('ok');
