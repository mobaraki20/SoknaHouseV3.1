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

/* Preview adapter: execute the exact admin helper with the already loaded guest selector. */
const previewSource=fs.readFileSync('apps/local/public/assets/guest-content-workspace.js','utf8');
const previewStart=previewSource.indexOf('  function previewDisplayRows(');
const previewEnd=previewSource.indexOf('  function previewGuestMarkup()',previewStart);
assert.ok(previewStart>0&&previewEnd>previewStart);
const preview={
  previewCatalog:{featured_order:[10,4,5,6,7,8,9],variant_families:[{id:1,name:'Family',featured:true,members:[{item_id:10,label:'Small'},{item_id:11,label:'Medium'},{item_id:12,label:'Large'},{item_id:13,label:'Closed'}]}],campaigns:[]},
  window:{SoknaFeaturedRotation:{select:selector}},
  previewAttr:s=>String(s).replace(/[&<>"']/g,'_'),
  previewMediaMarkup:(row,placeholder)=>row.image_path?'<img src="test">':placeholder
};
vm.createContext(preview);vm.runInContext(previewSource.slice(previewStart,previewEnd),preview);
const row=(id,price,available=true)=>({id,price,available,featured:true,category_id:id>=10?1:id,name:'Item '+id});
const previewRows=preview.previewDisplayRows([row(10,100,false),row(11,235000),row(12,290000),...Array.from({length:6},(_,i)=>row(4+i,1000+i))]);
assert.equal(previewRows.length,7);
assert.equal(preview.previewCardPrice(previewRows[0]),'۲۳۵٬۰۰۰ تا ۲۹۰٬۰۰۰ تومان');
assert.equal(previewRows[0].name,'Family');assert.equal(previewRows[0].featured_position,0);
assert.equal(preview.previewCardPrice(preview.previewDisplayRows([row(10,100,false),row(11,235000)])[0]),'۲۳۵٬۰۰۰ تومان');
assert.equal(preview.previewCardPrice(preview.previewDisplayRows([row(10,235000),row(11,235000)])[0]),'۲۳۵٬۰۰۰ تومان');
assert.equal(preview.previewCardPrice(preview.previewDisplayRows([row(10,100,false),row(11,null)])[0]),'');
assert.equal(preview.previewCardPrice(row(6,350000)),'۳۵۰٬۰۰۰ تومان');
const previewSelected=preview.previewFeaturedRows(previewRows);
assert.equal(previewSelected.length,5);assert.equal(previewSelected[0].id,10);
assert.equal(preview.previewFeaturedRows(preview.previewDisplayRows([row(10,100,false),row(11,200,false),row(4,200)])).length,1);
assert.equal(preview.previewCampaignMarkup(),'');
preview.previewCatalog.campaigns=[{headline:'Now <today>',cover_image_path:'media:cover'},{headline:'Second'},{headline:'Third'},{headline:'Fourth'}];
const previewBanner=preview.previewCampaignMarkup();
assert.match(previewBanner,/sg-marketing-strip__rail/);assert.match(previewBanner,/Now _today_/);assert.match(previewBanner,/<img/);assert.match(previewBanner,/sg-marketing-strip__controls/);assert.doesNotMatch(previewBanner,/Fourth|sg-promo-card/);
console.log('PASS: read-only preview family ranges, featured selector integration and compact campaign strip.');
