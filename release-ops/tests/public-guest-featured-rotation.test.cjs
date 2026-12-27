'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const source = fs.readFileSync(path.resolve(__dirname, '../../apps/public/assets/scds/guest.js'), 'utf8');
const sandbox = { window: {}, document: { querySelector: () => null } };
vm.runInNewContext(source, sandbox, { filename: 'apps/public/assets/scds/guest.js' });
const select = sandbox.window.SoknaFeaturedRotation && sandbox.window.SoknaFeaturedRotation.select;

test('featured rail selects five with category priority and rotates family members across visits', () => {
  assert.equal(typeof select, 'function');
  const rows = [];
  for (let category = 1; category <= 5; category += 1) {
    rows.push({ id: category * 10 + 1, category: String(category), position: category * 10 + 1 });
    rows.push({ id: category * 10 + 2, category: String(category), position: category * 10 + 2 });
  }
  const categoryById = new Map(rows.map(row => [row.id, row.category]));
  const first = select(rows, { next_category_index: 0, last_by_category: {} }, () => 0);
  const firstIds = Array.from(first.selected, row => Number(row.id));
  assert.deepEqual(firstIds, [11, 21, 31, 41, 51]);
  assert.equal(new Set(firstIds.map(id => categoryById.get(id))).size, 5);
  assert.equal(first.state.next_category_index, 1);

  const second = select(rows, first.state, () => 0);
  const secondIds = Array.from(second.selected, row => Number(row.id));
  assert.deepEqual(secondIds, [12, 22, 32, 42, 52]);
  assert.equal(new Set(secondIds.map(id => categoryById.get(id))).size, 5);
  assert.equal(second.state.next_category_index, 2);
});

test('featured selector returns fewer than five when fewer candidates exist', () => {
  const rows = [
    { id: 1, category: 'a', position: 1 },
    { id: 2, category: 'b', position: 2 },
    { id: 3, category: 'c', position: 3 }
  ];
  const result = select(rows, {}, () => 0);
  assert.equal(result.selected.length, 3);
});
