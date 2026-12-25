'use strict';
const assert=require('node:assert/strict');
const fs=require('node:fs');
const vm=require('node:vm');
const source=fs.readFileSync('apps/local/public/assets/scds/guest.js','utf8');
const sandbox={window:{},document:{querySelector:()=>null},Math,Map,Set,Array,Object,Number,JSON};
vm.runInNewContext(source,sandbox,{filename:'guest.js'});
const selector=sandbox.window.SoknaFeaturedRotation?.select;
assert.equal(typeof selector,'function','guest.js must expose its pure featured selector');
const rows=[
 {id:1,category:'breakfast',position:1},{id:2,category:'breakfast',position:2},
 {id:3,category:'coffee',position:3},{id:4,category:'dessert',position:4},
 {id:5,category:'pizza',position:5},{id:6,category:'drink',position:6},
 {id:7,category:'tea',position:7}
];
const random=()=>0;
const first=selector(rows,{},random);
assert.equal(first.selected.length,5,'exactly five items are selected when enough candidates exist');
assert.deepEqual(Array.from(first.selected,x=>x.id),[1,3,4,5,6],'selected cards follow manager position');
const second=selector(rows,first.state,random);
assert.deepEqual(Array.from(second.selected,x=>x.id),[3,4,5,6,7],'category start rotates so previously omitted category is served');
const third=selector(rows,second.state,random);
assert.ok(third.selected.some(x=>x.id===2),'second item in the same category gets its turn');
assert.ok(!third.selected.some(x=>x.id===1),'same category does not repeatedly choose the same first item');
assert.equal(new Set(third.selected.map(x=>x.id)).size,5,'no duplicate item is selected');
const fewer=selector(rows.slice(0,3),{},random);
assert.equal(fewer.selected.length,3,'fewer than five candidates are all shown');
console.log('PASS: five-slot limit, category rotation, within-category fairness, manager ordering, no duplicates, and short lists.');
