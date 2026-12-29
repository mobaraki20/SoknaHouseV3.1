const fs=require('node:fs');
const path=require('node:path');
const vm=require('node:vm');
const assert=require('node:assert/strict');

const root=path.resolve(__dirname,'../../');
const hall=fs.readFileSync(path.join(root,'apps/local/public/assets/staff-app/hall-workspace.js'),'utf8');
const adapter=fs.readFileSync(path.join(root,'apps/local/public/assets/staff-app/local-runtime-adapter.js'),'utf8');
const api=fs.readFileSync(path.join(root,'apps/local/public/staff/api.php'),'utf8');
const support=fs.readFileSync(path.join(root,'apps/local/src/Domain/System/SupportBundleWriter.php'),'utf8');

const operatorApi=fs.readFileSync(path.join(root,'apps/local/public/operator/api.php'),'utf8');
const orderWorkspace=fs.readFileSync(path.join(root,'apps/local/src/Domain/Orders/OrderWorkspaceService.php'),'utf8');
const guestOrders=fs.readFileSync(path.join(root,'apps/local/src/Domain/Orders/GuestOrderService.php'),'utf8');
const staffActions=fs.readFileSync(path.join(root,'apps/local/src/Domain/Orders/OrderStaffActionService.php'),'utf8');
const bootstrap=fs.readFileSync(path.join(root,'apps/local/src/Core/Bootstrap.php'),'utf8');
const quickOrders=fs.readFileSync(path.join(root,'apps/local/src/Domain/Orders/StaffQuickOrderService.php'),'utf8');
const hallTemplate=fs.readFileSync(path.join(root,'apps/local/resources/shared-staff-ui/hall-workspace.php'),'utf8');
const hallCss=fs.readFileSync(path.join(root,'apps/local/public/assets/product-ui.css'),'utf8');


const start=hall.indexOf('function exactOrderReadbackFailure(');
const end=hall.indexOf('\n\n// Drafts belong to one table session',start);
assert.ok(start>=0&&end>start,'readback verifier is present and bounded');
const verifierSource=hall.slice(start,end);
const sandbox=vm.createContext({});
vm.runInContext(verifierSource+'\nglobalThis.verify=exactOrderReadbackFailure;',sandbox);
const verify=sandbox.verify;

const pending={phase:'committed',table_id:5,result:{order_id:12,order_number:2,session_id:9}};
const currentRound={order_id:12,order_number:2,quantity_count:2,item_count:1,total_amount:1000,status:'accounted'};
const line={order_item_id:22,order_id:12,quantity:2,line_total:1000,paid_quantity:0};
const latest={table:{id:5,session_id:9,order_round_count:2,account_total:1000,pending_order_count:0},order_rounds:[currentRound],lines:[line]};
const snapshot={session_id:9,order_round_count:2,account_total:1000,pending_order_count:0,account_remaining_total:1000};
const financial={
 session:{id:9},signature:'a'.repeat(64),remaining_total:1000,subtotal:1000,
 orders:[
  {id:11,total_amount:0,items:[]},
  {id:12,total_amount:1000,items:[{id:22,order_id:12,quantity:2,line_total:1000}]}
 ],
 items:[{id:22,order_item_id:22,order_id:12,quantity:2,line_total:1000,paid_quantity:0}]
};
const clone=value=>JSON.parse(JSON.stringify(value));
function check(name,actual,expected){
 assert.equal(actual,expected,name);
 console.log('PASS',name);
}

check('committed order verifies when a previous zero-line accounted round is omitted from Hall display',
 verify(pending,latest,snapshot,financial,true),null);
check('readback identifies a round projection with more rounds than accounted-order count',
 verify(pending,{...latest,table:{...latest.table,order_round_count:1},order_rounds:[currentRound,currentRound]},{...snapshot,order_round_count:1},financial,true),'order_round_projection_mismatch');
check('readback identifies snapshot session mismatch',
 verify(pending,latest,{...snapshot,session_id:10},financial,true),'table_session_mismatch');
check('readback identifies a missing financial account',
 verify(pending,latest,snapshot,null,true),'finance_account_missing');
check('readback requires finance to include every accounted order, including empty zero-value rounds',
 verify(pending,latest,snapshot,{...financial,orders:[financial.orders[1]]},true),'finance_collection_mismatch');
const nonzeroOmitted=clone(financial);
nonzeroOmitted.orders[0].total_amount=100;
check('readback rejects unrepresented financial order totals',
 verify(pending,latest,snapshot,nonzeroOmitted,true),'finance_order_totals_mismatch');
const nonemptyOmitted=clone(financial);
nonemptyOmitted.orders[0].items=[{id:99,order_id:11,quantity:1,line_total:0}];
check('readback rejects an unrepresented order that still has items',
 verify(pending,latest,snapshot,nonemptyOmitted,true),'finance_unrepresented_order_mismatch');
const badLine=clone(financial);
badLine.items[0].quantity=1;
check('readback identifies item-level financial mismatch',
 verify(pending,latest,snapshot,badLine,true),'finance_item_mismatch');
const guestLatest={...latest,table:{...latest.table,pending_order_count:1}};
const guestSnapshot={...snapshot,pending_order_count:1,account_remaining_total:null};
check('concurrent guest order keeps readback available without prematurely requiring finance',
 verify(pending,guestLatest,guestSnapshot,null,true),null);
check('uncommitted intent is not treated as verified',
 verify({...pending,phase:'pending'},latest,snapshot,financial,true),'intent_not_committed');

assert.ok(adapter.includes("function traceReadback(id,stage,reasonCode='')"),'client sends bounded reason code');
assert.ok(api.includes('$readbackReasonCodes=['),'server validates reason codes');
assert.ok(support.includes("$entry['reason_code']"),'support bundle preserves allowlisted reason codes');
assert.ok(support.includes("'public/assets/staff-app/hall-workspace.js'"),'support bundle hashes installed Hall frontend');
assert.ok(support.includes("'public/assets/staff-app/local-runtime-adapter.js'"),'support bundle hashes installed intent adapter');
function quotedCodes(source,marker){
 const start=source.indexOf(marker);
 const end=source.indexOf('];',start);
 assert.ok(start>=0&&end>start,'reason-code allowlist marker '+marker);
 return [...source.slice(start,end).matchAll(/'([a-z0-9_]+)'/g)].map(m=>m[1]).sort();
}
const apiCodes=quotedCodes(api,'$readbackReasonCodes=[');
const supportCodes=quotedCodes(support,'$reasonCodes=[');
const predicateCodes=[...verifierSource.matchAll(/return '([a-z0-9_]+)'/g)].map(m=>m[1]);
predicateCodes.push('snapshot_financial_stale','snapshot_remote_stale','intent_storage_unconfirmed','readback_request_failed','readback_unclassified');
assert.deepEqual([...new Set(predicateCodes)].sort(),apiCodes,'every client reason is accepted by the server');
assert.deepEqual(apiCodes,supportCodes,'server and support-bundle allowlists stay identical');
console.log('PASS readback reason-code transport and installed-file evidence contract');

assert.ok(hall.includes("function tableCard(t,open,pendingOrder=null)"),'pending order cards use the existing table card component');
assert.ok(hall.includes("function pendingOrderCard(order)")&&hall.includes("return tableCard(cardTable,true,Number(order.id)>0?order:null)"),'one card is rendered per pending order with the table card renderer');
assert.ok(hall.includes("pendingOrders=Array.isArray(snap?.attention_orders)?snap.attention_orders.filter(o=>rows.some(t=>Number(t.id)===Number(o.table_id)&&isPending(t))):[]"),'pending cards respect the active zone filter');
assert.ok(hall.includes("const rounds=[...confirmed,...pending]"),'pending guest orders join the normal account round timeline');
assert.ok(hall.includes("function pendingApprovalFooter()")&&hall.includes("${pendingApprovalFooter()}"),'approval and rejection controls are anchored below the account bill');
assert.ok(hall.includes("function pendingOrderLine(id)")&&hall.includes("action:'pending_order_edit'"),'pending lines use the shared account editor and the dedicated pending edit action');
assert.ok(hall.includes('function pendingOrderEditable(order)')&&hall.includes('pendingOrderEditable(r)'),'ambiguous legacy rows fail closed instead of entering a lossy full replacement');
assert.ok(staffActions.includes("unset($result['old_total_amount'],$result['client_token'],$result['order_code']);"),'staff edit response never exposes guest device credentials');
assert.ok(hall.includes("if(Number(group?.pendingOrderId||0)>0){await commitPendingGuestOrderEdit"),'pending edits never use the accounted-order adjustment endpoint');
assert.ok(hall.includes("action:'order_item_adjust'"),'normal accounted-order adjustments remain available');
assert.ok(orderWorkspace.includes("GuestOrderService::editSignature")&&orderWorkspace.includes("current_catalog_price"),'pending projection includes edit signature and current-price guard data');
assert.ok(orderWorkspace.includes("o.status='accounted'")&&orderWorkspace.includes("'pending_orders'=>$pending"),'pending orders remain separate from accounted financial lines');
assert.ok(guestOrders.includes("public function staffUpdatePendingTx")&&guestOrders.includes("'_staff_guest_only'=>true"),'staff edit reuses the guest mutation transaction');
assert.ok(guestOrders.includes("public static function editSignature"),'read projection and mutation share one signature algorithm');
assert.ok(guestOrders.includes("($data['_staff_guest_only']??false)===true")&&guestOrders.includes("order_source']??'')!=='guest'"),'server locks edits to guest-origin orders');
assert.ok(guestOrders.includes("live_table_guard"),'staff edit requires the active table-session guard');
assert.ok(staffActions.includes("public function editPendingGuestOrder")&&staffActions.includes("guest_order.adjusted_before_approval"),'Local staff capability and audit trail protect pending edits');
assert.ok(operatorApi.includes("$action==='pending_order_edit'"),'operator API exposes the guarded pending edit action');
assert.ok(bootstrap.includes("$this->settlements(),$this->guestOrders()"),'the existing guest order service is injected without a parallel engine');
assert.ok(hall.includes("const items=[...calls]")&&!hall.includes("const orders=(snap?.attention_orders||[]).map(o=>"),'guest orders are not duplicated in the generic attention inbox');
assert.ok(hall.includes('Number(t.id)===Number(o.table_id)&&isPending(t)'),'only pending-only tables receive separate review cards');
assert.ok(hall.includes('open=sortTables(rows.filter(isWorking),{open:true})'),'existing active accounts remain in their normal grid even with a pending guest order');
assert.ok(hall.includes("if(!root.classList.contains('is-mobile-account-open'))showMobileAccount();await loadAccount(Number(t.id))"),'pending attention always opens the normal account on mobile');
assert.ok(hall.includes('if(os)os.textContent=L.integer(open.length)'),'in-service count matches the cards actually shown');
assert.ok(hall.includes('const needsOrder=!pendingOrder&&'),'dedicated pending-order cards do not repeat the attention badge');
assert.ok(hall.includes("pendingHeading.textContent!=='سفارش‌های در انتظار تأیید'")&&hall.includes("pendingDescription.textContent!=='سفارش مهمان تا تعیین تکلیف در این بخش نمایش داده می‌شود"),'Local Hall applies the approved prototype copy without changing shared Local/Public markup');
assert.ok(hallCss.includes(".sc-hall-pending-approval")&&hallCss.includes(".sc-hall-open-grid"),'approval footer gets compact styling while pending cards inherit Hall grid density');
assert.ok(hallCss.includes('grid-template-areas:"head" "alert" "body" "decision" "footer"')&&hallCss.includes('.sc-hall-account-card>.sc-hall-pending-approval{\n  grid-area:decision;'),'approval bar is placed after the order timeline and before checkout');
assert.ok(hall.includes('pendingOrderActionRequired=')&&hall.includes('data-account-order ${pendingOrderActionRequired?\'disabled title="ابتدا سفارش مهمان را تأیید یا رد کنید."\':\'\'}'),'Add Order is disabled while a pending order blocks the server action');
assert.ok(quickOrders.includes("throw new StaffQuickOrderException('pending_guest_order'"),'server retains the pending-order guard that the UI now reflects');
console.log('PASS pending guest order unified review, safe edit, account timeline, approval placement and action gating');

