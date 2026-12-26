/**
 * The browser side of "places left" and full days: notice.js and checkout.js, no WordPress and no DOM.
 *
 * Run: node tests/js-places-test.js (part of npm run test:places)
 */
'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const root = path.join(__dirname, '..');
let fail = 0;

function check(label, got, want) {
  const ok = JSON.stringify(got) === JSON.stringify(want);
  fail += ok ? 0 : 1;
  console.log((ok ? 'OK  ' : 'FAIL') + '  ' + label.padEnd(48) + ' ' + JSON.stringify(got) + (ok ? '' : '  (expected: ' + JSON.stringify(want) + ')'));
}

/** Runs a script and returns the named functions of its closure. */
function load(file, names) {
  const source = fs.readFileSync(path.join(root, file), 'utf8');
  const end = source.lastIndexOf('})(');
  const code = source.slice(0, end) + 'globalThis.__exports = {' + names.join(',') + '};\n' + source.slice(end);
  const chain = () => new Proxy(function () {}, { get: () => chain(), apply: () => chain() });
  const context = {
    jQuery: chain(),
    document: { body: {}, readyState: 'loading', addEventListener() {}, querySelectorAll: () => [] },
    window: {},
    Intl, Date, setInterval() {}, clearInterval() {}
  };
  vm.runInNewContext(code, context);
  return context.__exports;
}

const { renderText } = load('assets/js/notice.js', ['renderText']);
const words = { today: 'dziś', tomorrow: 'jutro', relative: '%1$s do %2$s', until: 'do %1$s %2$s', dated: '%1$s, %2$s' };
for (const row of require('./fixtures/places-token.json')) {
  const slot = { ship_ymd: '2027-03-01', ship_day: 'w poniedziałek', ship_date: '01.03', cutoff_ymd: '2027-03-01', cutoff_time: '14:00', delivery_ymd: '' };
  if (row.places) {
    slot.places_left = row.places;
  }
  check('widget JS: ' + row.label, renderText(row.text, slot, '2027-03-01', '2027-03-02', words), row.expected);
}

const { freeTiles, fullTiles } = load('assets/js/checkout.js', ['freeTiles', 'fullTiles']);
const tile = (value, cutoff, full) => Object.assign({ value, cutoff }, full ? { full: true } : {});
const cfg = {
  count: 2,
  tiles: [tile('2027-03-01', 100, true), tile('2027-03-02', 200), tile('2027-03-03', 300, true), tile('2027-03-04', 400), tile('2027-03-05', 500, true), tile('2027-03-08', 800)]
};
const values = (tiles) => tiles.map((t) => t.value);
check('tiles: full days do not take a free place', values(freeTiles(cfg, 0)), ['2027-03-02', '2027-03-04']);
check('tiles: full days up to the last free one', values(fullTiles(cfg, 0)), ['2027-03-01', '2027-03-03']);
check('tiles: a full day goes at its cutoff', values(fullTiles(cfg, 100)), ['2027-03-03']);
check('tiles: a later slot brings its full days', [values(freeTiles(cfg, 200)), values(fullTiles(cfg, 200))], [['2027-03-04', '2027-03-08'], ['2027-03-03', '2027-03-05']]);
check('tiles: no free slot, no full ones', values(fullTiles({ count: 2, tiles: [tile('2027-03-01', 100, true)] }, 0)), []);

console.log(fail ? '\n' + fail + ' failed' : '\nAll JS cases OK');
process.exitCode = fail ? 1 : 0;
