(() => {
  'use strict';

  const selectFeaturedItems=(rows,state={},random=Math.random)=>{
    const source=Array.isArray(rows)?rows:[];
    const byCategory=new Map();
    for(const row of source){
      const id=Number(row&&row.id),position=Number(row&&row.position);
      if(!Number.isSafeInteger(id)||id<1)continue;
      const key=String(row.category??'0');
      if(!byCategory.has(key))byCategory.set(key,[]);
      byCategory.get(key).push({id,position:Number.isFinite(position)?position:999999999});
    }
    const groups=Array.from(byCategory.entries()).map(([key,items])=>({key,items:items.sort((a,b)=>a.position-b.position||a.id-b.id)})).sort((a,b)=>a.items[0].position-b.items[0].position||a.key.localeCompare(b.key));
    if(!groups.length)return {selected:[],state:{v:1,next_category_index:0,last_by_category:{}}};
    const lastByCategory={...(state&&state.last_by_category&&typeof state.last_by_category==='object'?state.last_by_category:{})};
    const rawStart=Number(state&&state.next_category_index||0),start=((Number.isFinite(rawStart)?Math.trunc(rawStart):0)%groups.length+groups.length)%groups.length;
    const order=groups.slice(start).concat(groups.slice(0,start)),selected=[],used=new Set();
    const randomIndex=max=>{const value=Number(random());return Math.floor(Math.min(0.999999,Math.max(0,Number.isFinite(value)?value:0))*max)};
    const choose=group=>{
      const items=group.items;if(!items.length)return null;
      const previous=Number(lastByCategory[group.key]||0);let startIndex=items.findIndex(item=>item.id===previous);
      startIndex=startIndex<0?randomIndex(items.length):(startIndex+1)%items.length;
      for(let offset=0;offset<items.length;offset++){const item=items[(startIndex+offset)%items.length];if(used.has(item.id))continue;used.add(item.id);lastByCategory[group.key]=item.id;return item;}
      return null;
    };
    const maxRounds=Math.max(...groups.map(group=>group.items.length));
    for(let round=0;round<maxRounds&&selected.length<5;round++){
      let added=false;
      for(const group of order){if(selected.length>=5)break;const item=choose(group);if(item){selected.push(item);added=true;}}
      if(!added)break;
    }
    selected.sort((a,b)=>a.position-b.position||a.id-b.id);
    return {selected,state:{v:1,next_category_index:(start+1)%groups.length,last_by_category:lastByCategory}};
  };
  if(typeof window!=='undefined')window.SoknaFeaturedRotation=Object.freeze({select:selectFeaturedItems});

  const root = document.querySelector('[data-sg-app]');
  if (!root) return;

  const q = (selector, scope = root) => scope?.querySelector?.(selector) ?? null;
  const qa = (selector, scope = root) => Array.from(scope?.querySelectorAll?.(selector) ?? []);
  const faDigits = (value) => String(value).replace(/[0-9٠-٩]/g, (digit) => '۰۱۲۳۴۵۶۷۸۹'[/[٠-٩]/.test(digit)?digit.charCodeAt(0)-0x0660:Number(digit)]);
  const numberFa = (value) => new Intl.NumberFormat('fa-IR').format(Number(value) || 0);
  const formatMoney = (value) => `${numberFa(Math.max(0, Number(value) || 0))} تومان`;
  const menuPriceText = (item) => {
    const min = Math.max(0, Number(item?.price_min ?? item?.price ?? 0));
    const max = Math.max(min, Number(item?.price_max ?? item?.price ?? min));
    if (max > min) {
      const minLabel = formatMoney(min).replace(/\s*تومان\s*$/u, '');
      return `از ${minLabel} تا ${formatMoney(max)}`;
    }
    return formatMoney(min);
  };
  const normalize = (value) => String(value || '').trim().toLocaleLowerCase('fa-IR');
  const clampInt = (value, min, max) => Math.max(min, Math.min(max, Math.trunc(Number(value) || 0)));
  const sleep = (ms) => new Promise((resolve) => globalThis.setTimeout(resolve, ms));
  const randomToken = () => (globalThis.crypto?.randomUUID?.() || `${Date.now()}-${Math.random()}-${Math.random()}`).replace(/[^A-Za-z0-9._:-]/g, '');
  const jsonScript = (selector, fallback) => {
    try { return JSON.parse(q(selector)?.textContent || '') ?? fallback; } catch (_) { return fallback; }
  };

  const mediaPlaceholder = (className = 'sg-item-placeholder') => {
    const ph = document.createElement('span');
    ph.className = className;
    ph.textContent = className === 'sg-item-placeholder' ? 'بدون تصویر' : 'س';
    ph.setAttribute('aria-hidden', 'true');
    return ph;
  };
  const replaceBrokenMedia = (img) => {
    if (!img || img.dataset.sgMediaFallback === '1') return;
    img.dataset.sgMediaFallback = '1';
    const isCategory = img.classList.contains('sg-category-media');
    const isFeatured = Boolean(img.closest('.sg-featured-media'));
    const ph = mediaPlaceholder(isCategory ? 'sg-category-fallback' : (isFeatured ? 'sg-featured-placeholder' : 'sg-item-placeholder'));
    img.replaceWith(ph);
  };
  const bindMediaFallbacks = (scope = root) => {
    qa('img.sg-item-media, img.sg-category-media, .sg-featured-media img', scope).forEach((img) => {
      if (img.dataset.sgMediaBound === '1') return;
      img.dataset.sgMediaBound = '1';
      img.addEventListener('error', () => replaceBrokenMedia(img), {once:true});
      if (img.complete && img.naturalWidth === 0) replaceBrokenMedia(img);
    });
  };

  const installationId = root.dataset.installationId || '';
  const transportMode = root.dataset.transportMode || 'public_edge';
  const localLanTransport = transportMode === 'local_lan';
  const tableToken = root.dataset.tableToken || '';
  // A public catalog without a validated QR/table is always read-only.
  const hasOrderContext = Boolean(tableToken) && document.body.classList.contains('sg-mode-table');
  const endpoints = {
    order: root.dataset.orderEndpoint || '',
    orders: root.dataset.ordersEndpoint || '',
    quote: root.dataset.quoteEndpoint || '',
    status: root.dataset.statusEndpoint || '',
    context: root.dataset.contextEndpoint || '',
    waiter: root.dataset.waiterEndpoint || '',
    changes: root.dataset.changesEndpoint || '',
    metric: root.dataset.metricEndpoint || '',
  };
  const analyticsEnabled = root.dataset.analyticsEnabled === '1';
  const metric = (event, meta = {}) => {
    if (!analyticsEnabled || !endpoints.metric || !event) return;
    postJson(endpoints.metric, {event:String(event),meta}, 5000).catch(() => {});
  };
  let sessionToken = root.dataset.sessionToken || '';
  let orderIntakeEnabled = root.dataset.orderIntakeEnabled === '1';
  let waiterPolicyEnabled = root.dataset.waiterPolicyEnabled === '1';
  let orderingEnabled = root.dataset.orderingEnabled === '1';
  let connectivityState = root.dataset.connectivityState || (orderingEnabled ? 'fresh' : 'stale');
  let mutationReady = root.dataset.mutationReady === '1' || orderingEnabled;
  let modelFresh = root.dataset.modelFresh !== '0';
  let lastSyncAt = root.dataset.lastSyncAt || '';
  const unsafeAllowed = () => mutationReady && connectivityState !== 'offline';
  const cartComposeAllowed = () => hasOrderContext && (editingOrder ? true : orderingEnabled);
  const orderCommitAllowed = () => unsafeAllowed() && cartComposeAllowed();
  const parseSyncEpoch = (value) => {
    const raw=String(value||'').trim(); if(!raw)return 0;
    const normalized=/(?:Z|[+\-]\d{2}:?\d{2})$/i.test(raw)?raw:`${raw.replace(' ','T')}Z`;
    const epoch=Date.parse(normalized); return Number.isFinite(epoch)?epoch:0;
  };
  const syncAgeLabel = (value) => {
    const epoch=parseSyncEpoch(value); if(!epoch)return '';
    const age=Math.max(0,Date.now()-epoch);
    if(age<60000)return 'آخرین همگام‌سازی: کمتر از یک دقیقه پیش';
    if(age<3600000)return `آخرین همگام‌سازی: ${numberFa(Math.max(1,Math.floor(age/60000)))} دقیقه پیش`;
    if(age<86400000)return `آخرین همگام‌سازی: ${numberFa(Math.max(1,Math.floor(age/3600000)))} ساعت پیش`;
    return `آخرین همگام‌سازی: ${numberFa(Math.max(1,Math.floor(age/86400000)))} روز پیش`;
  };
  const catalogRows = jsonScript('[data-sg-items-json]', []);
  let currentAcceptance = jsonScript('[data-sg-acceptance-json]', {});
  const publicTables = jsonScript('[data-sg-public-tables-json]', []);
  const itemMap = new Map(catalogRows.map((item) => [Number(item.id), {...item}]));
  // The server owns the Iran-time schedule. Keep hidden rows in the map for
  // existing bundle dependencies, saved cart lines and committed order history.
  const scheduleVisible = item => Boolean(item) && item.schedule_visible!==false && item.snapshot_from_order!==true && item.draft_only!==true;
  const renderedScheduleVersion = root.dataset.scheduleViewVersion || '';
  let appliedScheduleVersion = renderedScheduleVersion, scheduleClosedByView = new Set(renderedScheduleVersion?catalogRows.filter(i=>i.schedule_open===false).map(i=>Number(i.id)):[]), scheduleNoticeVersion='';
  const cart = new Map();
  let editingOrder = null;
  let quoteSeq = 0;
  let currentDetailId = 0;
  let detailSelectedItemId = 0;
  let detailBundleChoiceItemId = 0;
  let detailDraftUnitPrice = 0;
  let detailDraftQty = 1;
  // R156: explicit guest choice is scoped to its root SKU, not to the last modal.
  const detailChoiceMemory = new Map();
  let currentLayer = null;
  let layerTrigger = null;
  let layerCloseHandler = null;
  let layerInertState = [];
  let nestedLayerParent = null;
  let waiterState = null;
  let toastTimer = null;
  let contextTimer = null;
  let orderPollTimer = null;
  let submissionPollTimer = null;
  let submissionPollGeneration = 0;
  let submissionPollInFlight = false;
  let submissionPollFailures = 0;
  let waiterPollTimer = null;
  // Invalidates old status responses after a new poll, receipt or table selection.
  let waiterStatusSequence=0;

  const stableDeviceToken = () => {
    const key = 'sokna.guest.device.v1';
    try {
      const existing = localStorage.getItem(key);
      if (existing && existing.length >= 16) return existing;
      const generated = randomToken();
      localStorage.setItem(key, generated);
      return generated;
    } catch (_) { return randomToken(); }
  };
  const deviceToken = stableDeviceToken();
  const guestDraftKey=tableToken?`sokna.guest.draft.v1.${tableToken}`:'';
  const guestDraftMaxAgeMs=6*60*60*1000;
  let guestDraftRestoreDone=false;
  const clearGuestDraft=()=>{if(!guestDraftKey)return;try{localStorage.removeItem(guestDraftKey);}catch(_){}try{sessionStorage.removeItem(guestDraftKey);}catch(_){}};
  const saveGuestDraft=()=>{if(!guestDraftKey||!sessionToken)return false;const lines=[...cart.values()].filter(line=>Number(line?.quantity||0)>0).map(line=>({id:Number(line.id||0),quantity:Number(line.quantity||0),takeaway_quantity:Number(line.takeaway_quantity||0),note:String(line.note||''),takeaway_note:String(line.takeaway_note||''),bundle_choice_item_id:Number(line.bundle_choice_item_id||0),unit_price:Number(line.unit_price||0),item_name:String(itemMap.get(Number(line.id))?.name||line.item_name||''),snapshot_from_order:line.snapshot_from_order===true,original_quantity:Number(line.original_quantity||line.quantity||0)}));const note=String(customerNote?.value||'');if(!lines.length&&!note.trim()){clearGuestDraft();return true;}const now=Date.now(),value={v:1,table_token:tableToken,session_token:String(sessionToken),device_token:String(deviceToken),updated_at:now,expires_at:now+guestDraftMaxAgeMs,customer_note:note,editing_order:editingOrder?{order_code:String(editingOrder.order_code||''),edit_signature:String(editingOrder.edit_signature||''),order_number:Number(editingOrder.order_number||0)}:null,lines};const encoded=JSON.stringify(value);try{localStorage.setItem(guestDraftKey,encoded);try{sessionStorage.removeItem(guestDraftKey);}catch(_){}return true;}catch(_){try{sessionStorage.setItem(guestDraftKey,encoded);return true;}catch(__){return false;}}};
  const loadGuestDraft=()=>{if(!guestDraftKey||!sessionToken)return null;let value=null;try{value=JSON.parse(localStorage.getItem(guestDraftKey)||'null');if(!value){value=JSON.parse(sessionStorage.getItem(guestDraftKey)||'null');if(value){try{localStorage.setItem(guestDraftKey,JSON.stringify(value));}catch(_){}}}}catch(_){try{value=JSON.parse(sessionStorage.getItem(guestDraftKey)||'null')}catch(__){value=null}}if(!value||typeof value!=='object')return null;const now=Date.now(),valid=value.v===1&&String(value.table_token||'')===String(tableToken)&&String(value.session_token||'')===String(sessionToken)&&String(value.device_token||'')===String(deviceToken)&&Number(value.expires_at||0)>now&&Array.isArray(value.lines);if(!valid){clearGuestDraft();return null;}return value;};
  const restoreGuestDraft=()=>{if(guestDraftRestoreDone||!sessionToken||loadPendingSubmission())return false;const saved=loadGuestDraft();guestDraftRestoreDone=true;if(!saved)return false;cart.clear();for(const row of saved.lines){const id=Number(row?.id||0),item=itemMap.get(id);if(!id||Number(row.quantity||0)<=0)continue;const choice=Number(row.bundle_choice_item_id||0),key=cartLineKey(id,choice),qty=clampInt(row.quantity,1,99);cart.set(key,{id,quantity:qty,takeaway_quantity:clampInt(row.takeaway_quantity||0,0,qty),note:clampInt(row.takeaway_quantity||0,0,qty)===qty&&row.takeaway_note==null?'':String(row.note||'').slice(0,300),takeaway_note:row.takeaway_note!=null?String(row.takeaway_note||'').slice(0,300):(clampInt(row.takeaway_quantity||0,0,qty)===qty?String(row.note||'').slice(0,300):''),bundle_choice_item_id:choice,unit_price:Number(row.unit_price??item?.price??0),item_name:String(row.item_name||item?.name||''),snapshot_from_order:row.snapshot_from_order===true,original_quantity:Math.max(0,Number(row.original_quantity||qty))});}if(customerNote)customerNote.value=String(saved.customer_note||'').slice(0,500);const edit=saved.editing_order&&typeof saved.editing_order==='object'?saved.editing_order:null;editingOrder=edit&&String(edit.order_code||'')?{order_code:String(edit.order_code),edit_signature:String(edit.edit_signature||''),order_number:Number(edit.order_number||0),items:[],customer_note:String(saved.customer_note||'')}:null;renderCart();const missing=Array.from(cart.values()).filter(line=>!itemMap.has(Number(line.id))).length;if(missing)toast(`${numberFa(missing)} قلم از پیش‌نویس در منوی فعلی یافت نشد؛ آن‌ها را در سبد بررسی و اصلاح کن.`,true);else if(cart.size||String(saved.customer_note||'').trim())toast('پیش‌نویس ارسال‌نشده بازیابی شد؛ قبل از ارسال بررسی‌اش کن.');return true;};

  const operationTokenMaxAgeMs=30*60*1000;
  const operationToken = (key, signature) => {
    let saved=null;
    try{saved=JSON.parse(localStorage.getItem(key)||'null');}catch(_){}
    if(!saved){try{saved=JSON.parse(sessionStorage.getItem(key)||'null');if(saved){try{localStorage.setItem(key,JSON.stringify(saved));}catch(_){}}}catch(_){saved=null;}}
    const fresh=saved&&saved.signature===signature&&typeof saved.token==='string'&&saved.token.length>=16&&Date.now()-Number(saved.created_at||0)<=operationTokenMaxAgeMs;
    if(fresh)return saved.token;
    const token=randomToken(),value=JSON.stringify({token,signature,created_at:Date.now()});
    try{localStorage.setItem(key,value);try{sessionStorage.removeItem(key);}catch(_){}return token;}catch(_){try{sessionStorage.setItem(key,value);return token;}catch(__){throw new Error('ذخیره شناسه امن فراخوان روی این دستگاه ممکن نیست؛ تا فعال شدن حافظه مرورگر، فراخوان ارسال نمی‌شود.');}}
  };
  const clearOperationToken = (key) => {try{localStorage.removeItem(key);}catch(_){}try{sessionStorage.removeItem(key);}catch(_){} };

  const postJson = async (url, payload, timeoutMs = 15000, options = {}) => {
    if (!url) throw new Error('این قابلیت هنوز به سرویس متصل نشده است.');
    const controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
    const externalSignal = options?.signal || null;
    let forwardAbort = null;
    if (controller && externalSignal) {
      forwardAbort = () => controller.abort(externalSignal.reason || 'cancelled');
      if (externalSignal.aborted) forwardAbort(); else externalSignal.addEventListener('abort', forwardAbort, {once:true});
    }
    const timer = controller ? globalThis.setTimeout(() => controller.abort('deadline'), timeoutMs) : null;
    try {
      let response;
      try {
        response = await fetch(url, {
          method: 'POST',
          headers: {'Content-Type': 'application/json', 'Accept': 'application/json'},
          credentials: 'same-origin',
          cache: 'no-store',
          body: JSON.stringify({installation_id: installationId, ...payload}),
          ...(controller ? {signal: controller.signal} : {}),
        });
      } catch (error) {
        if (controller?.signal?.aborted) { error.code = 'request_timeout'; error.unknown_outcome = true; }
        else { error.code = error?.code || 'request_failed'; error.unknown_outcome = true; }
        throw error;
      }
      let body = {}, parseError = false;
      try { body = await response.json(); } catch (_) { parseError = true; }
      return {response, body, parseError};
    } finally {
      if (timer) globalThis.clearTimeout(timer);
      if (externalSignal && forwardAbort) externalSignal.removeEventListener('abort', forwardAbort);
    }
  };

  const messageOf = (body, fallback) => typeof body?.message === 'string' && body.message.trim() !== '' ? body.message : fallback;
  const apiOk = ({response, body, parseError = false}, fallback) => {
    if (parseError || !response.ok || body.success !== true) {
      const err = new Error(parseError ? 'پاسخ سرور کامل دریافت نشد؛ نتیجه همان درخواست باید پیگیری شود.' : messageOf(body, fallback));
      err.code = String(parseError ? 'invalid_response' : (body?.code || 'request_failed'));
      err.body = body;
      err.status = response.status;
      err.unknown_outcome = parseError || response.status >= 500 || [408,425,429].includes(response.status);
      throw err;
    }
    return body;
  };
  const definitiveClientFailure = (error) => {
    const status = Number(error?.status || 0);
    return !error?.unknown_outcome && status >= 400 && status < 500 && ![408,425,429].includes(status);
  };

  const toast = (message, bad = false) => {
    const el = q('[data-sg-toast]');
    if (!el || !message) return;
    el.textContent = message;
    el.classList.toggle('is-error', bad);
    el.hidden = false;
    if (toastTimer) globalThis.clearTimeout(toastTimer);
    toastTimer = globalThis.setTimeout(() => { el.hidden = true; }, bad ? 5500 : 3200);
  };

  const backdrop = q('[data-sg-backdrop]');
  const layers = qa('[data-sg-cart-drawer],[data-sg-item-modal],[data-sg-orders-modal],[data-sg-table-modal],[data-sg-events-modal],[data-sg-success-modal],[data-sg-waiter-confirm-modal]');
  const layerFocusable='a[href],button:not([disabled]),input:not([type="hidden"]):not([disabled]),select:not([disabled]),textarea:not([disabled]),[tabindex]:not([tabindex="-1"])';
  const setLayerBackgroundInert = (layer, active) => {
    if (active) {
      if (layerInertState.length) return;
      let current=layer;
      while(current&&current!==document.body){
        const parent=current.parentElement;if(!parent)break;
        for(const sibling of parent.children){
          if(sibling===current||sibling===backdrop)continue;
          const had=sibling.hasAttribute('inert');layerInertState.push([sibling,had]);if(!had)sibling.setAttribute('inert','');
        }
        current=parent;
      }
      return;
    }
    for(const [node,had] of layerInertState){if(node?.isConnected&&!had)node.removeAttribute('inert')}
    layerInertState=[];
  };
  const visibleLayerFocusables = () => currentLayer ? qa(layerFocusable,currentLayer).filter((node)=>!node.hidden&&node.getAttribute('aria-hidden')!=='true'&&node.getClientRects().length>0) : [];
  // Preserve the actual reading position while a dialog is open.  In Firefox
  // overflow:hidden alone removes the scrollbar; on mobile it can also move
  // the scrolled document.  Freeze the background only for the top-level layer.
  let layerScrollPosition = null;
  const lockLayerScroll = () => {
    if (layerScrollPosition !== null) return;
    layerScrollPosition = Math.max(0,globalThis.scrollY || document.documentElement.scrollTop || 0);
    document.body.style.setProperty('--sg-layer-scroll-y', `-${layerScrollPosition}px`);
    document.body.classList.add('sg-layer-scroll-locked');
  };
  const unlockLayerScroll = () => {
    if (layerScrollPosition === null) return;
    const restoreY = layerScrollPosition;
    layerScrollPosition = null;
    document.body.classList.remove('sg-layer-scroll-locked');
    document.body.style.removeProperty('--sg-layer-scroll-y');
    // Restoration is not navigation.  Force an INSTANT return even when an
    // imported theme or the menu's anchor styles request smooth scrolling.
    // Keep the override through one paint so the browser never animates from 0.
    const html=document.documentElement;
    const oldBehavior=html.style.getPropertyValue('scroll-behavior');
    const oldPriority=html.style.getPropertyPriority('scroll-behavior');
    html.style.setProperty('scroll-behavior','auto','important');
    void document.body.offsetHeight;
    globalThis.scrollTo({left:0,top:restoreY,behavior:'instant'});
    globalThis.requestAnimationFrame(() => {
      if (layerScrollPosition===null) globalThis.scrollTo({left:0,top:restoreY,behavior:'instant'});
      if (oldBehavior) html.style.setProperty('scroll-behavior',oldBehavior,oldPriority);
      else html.style.removeProperty('scroll-behavior');
    });
  };
  // R144: one temporary history entry for the currently visible guest sheet.
  // Do not create a separate entry for a nested confirmation, or undo a slot
  // during a synchronous close/open replacement (order -> success dialog).
  let guestLayerHistoryActive=false;
  let guestLayerHistoryReleasePending=false;
  let ignoredGuestHistoryPops=0;
  const guestHistorySupported=()=>globalThis.location.protocol==='http:'||globalThis.location.protocol==='https:';
  const pushGuestLayerHistory=()=>{
    guestLayerHistoryReleasePending=false;
    if(guestLayerHistoryActive||!guestHistorySupported())return;
    try{globalThis.history.pushState({soknaGuestLayer:true},'',globalThis.location.href);guestLayerHistoryActive=true;}catch(_){/* preserve dialog without history on unsupported browsers */}
  };
  const releaseGuestLayerHistory=()=>{
    if(!guestLayerHistoryActive)return;
    guestLayerHistoryReleasePending=true;
    // Closing the cart and opening success in the same turn reuses the entry.
    Promise.resolve().then(()=>{
      if(!guestLayerHistoryReleasePending||currentLayer)return;
      guestLayerHistoryReleasePending=false;
      guestLayerHistoryActive=false;
      ignoredGuestHistoryPops++;
      try{globalThis.history.back();}catch(_){ignoredGuestHistoryPops--;}
    });
  };
  const closeLayer = (result = 'dismiss') => {
    if (!currentLayer) return;
    resetSheetSwipe();
    const closing=currentLayer,trigger=layerTrigger,onClose=layerCloseHandler;
    closing.hidden = true;
    closing.setAttribute('aria-hidden', 'true');
    if (nestedLayerParent && nestedLayerParent.child === closing) {
      closing.setAttribute('inert', '');
      const parent=nestedLayerParent;
      nestedLayerParent=null;
      currentLayer=parent.layer;
      layerTrigger=parent.trigger;
      layerCloseHandler=parent.onClose;
      if (!parent.hadInert) parent.layer.removeAttribute('inert');
      parent.layer.hidden=parent.wasHidden;
      parent.layer.setAttribute('aria-hidden', 'false');
      requestAnimationFrame(() => {
        const target=parent.returnFocus?.isConnected?parent.returnFocus:q(layerFocusable,parent.layer)||parent.layer;
        target?.focus?.({preventScroll:true});
      });
      if(typeof onClose==='function')onClose(result);
      return;
    }
    backdrop && (backdrop.hidden = true);
    setLayerBackgroundInert(closing,false);
    document.documentElement.classList.remove('sg-layer-open');
    unlockLayerScroll();
    currentLayer = null;
    layerTrigger = null;
    layerCloseHandler = null;
    if(result!=='history' && result!=='replaced')releaseGuestLayerHistory();
    if (trigger?.isConnected) trigger.focus?.({preventScroll: true});
    if(typeof onClose==='function')onClose(result);
  };
  const openLayer = (layer, trigger = null, {onClose=null,nested=false} = {}) => {
    if (!layer) return;
    if(currentLayer===layer){requestAnimationFrame(()=>q(layerFocusable,layer)?.focus?.({preventScroll:true}));return;}
    const opener=trigger||document.activeElement;
    if (nested && currentLayer && currentLayer !== layer) {
      nestedLayerParent={layer:currentLayer,trigger:layerTrigger,onClose:layerCloseHandler,returnFocus:opener,hadInert:currentLayer.hasAttribute('inert'),wasHidden:currentLayer.hidden,child:layer};
      currentLayer.setAttribute('aria-hidden','true');
      currentLayer.setAttribute('inert','');
      currentLayer.hidden=true;
      layer.removeAttribute('inert');
    } else if (currentLayer && currentLayer !== layer) {
      closeLayer('replaced');
    }
    currentLayer = layer;
    layerTrigger = opener;
    layerCloseHandler = onClose;
    pushGuestLayerHistory();
    layer.hidden = false;
    layer.setAttribute('aria-hidden', 'false');
    if (backdrop) backdrop.hidden = false;
    if (!nestedLayerParent) setLayerBackgroundInert(layer,true);
    lockLayerScroll();
    document.documentElement.classList.add('sg-layer-open');
    requestAnimationFrame(() => q(layerFocusable, layer)?.focus?.({preventScroll: true}));
  };
  const ensureGuestConfirm = () => {
    let layer=q('[data-sg-confirm-modal]');if(layer)return layer;
    layer=document.createElement('section');layer.className='sg-modal sg-confirm-modal';layer.dataset.sgConfirmModal='';layer.setAttribute('role','dialog');layer.setAttribute('aria-modal','true');layer.setAttribute('aria-labelledby','sgConfirmTitle');layer.hidden=true;
    layer.innerHTML='<div class="sg-modal-card sg-confirm-card"><div class="sg-confirm-icon" aria-hidden="true">!</div><h2 id="sgConfirmTitle" data-sg-confirm-title></h2><p data-sg-confirm-message></p><div class="sg-modal-actions"><button type="button" class="sg-button sg-button--danger" data-sg-confirm-ok>تأیید</button><button type="button" class="sg-button sg-button--secondary" data-sg-close-layer>انصراف</button></div></div>';
    root.append(layer);return layer;
  };
  const guestConfirm=(title,message,{confirmLabel='تأیید'}={})=>new Promise((resolve)=>{const layer=ensureGuestConfirm();q('[data-sg-confirm-title]',layer).textContent=String(title||'تأیید');q('[data-sg-confirm-message]',layer).textContent=String(message||'');const ok=q('[data-sg-confirm-ok]',layer);ok.textContent=String(confirmLabel||'تأیید');openLayer(layer,document.activeElement,{nested:true,onClose:(result)=>resolve(result==='confirm')});});
  backdrop?.addEventListener('click', () => closeLayer('backdrop'));
  root.addEventListener('click', (event) => {
    // The full-viewport .sg-modal sits ABOVE the backdrop. Only the empty
    // overlay itself dismisses, never a click inside .sg-modal-card.
    if (currentLayer && event.target === currentLayer && currentLayer.classList.contains('sg-modal')) {
      closeLayer('outside');
    }
  });

  // Dev26 interaction parity: a downward pull closes a mobile bottom sheet.
  // Keep tap targets, text input and genuine inner scrolling untouched.
  let sheetSwipe = null;
  const mobileSheetViewport = () => typeof matchMedia === 'function' && matchMedia('(max-width: 560px)').matches;
  const gestureLayer = (target) => target?.closest?.('[data-sg-item-modal],[data-sg-orders-modal],[data-sg-cart-drawer],[data-sg-table-modal],[data-sg-events-modal]');
  const resetSheetSwipe = () => {
    if (!sheetSwipe) return;
    const {card} = sheetSwipe;
    if (card?.isConnected) {
      card.style.transform = '';
      card.style.transition = '';
      card.style.willChange = '';
    }
    sheetSwipe = null;
  };
  root.addEventListener('touchstart', (event) => {
    if (!mobileSheetViewport() || !currentLayer || event.touches.length !== 1) return;
    const target = event.target;
    const layer = gestureLayer(target);
    if (layer !== currentLayer) return;
    if (target.closest('button,a,input,textarea,select,[role="button"],[contenteditable="true"]')) return;
    const card = layer.matches('[data-sg-cart-drawer]') ? layer : layer.querySelector('.sg-modal-card');
    if (!card || !card.contains(target)) return;
    const scrolling = target.closest('.sg-item-detail-scroll,.sg-drawer-body,.sg-orders-list,[data-sg-orders-list],[data-sg-detail-options]');
    if (scrolling?.scrollTop > 0) return;
    const finger = event.touches[0];
    sheetSwipe = {layer, card, x:finger.clientX, y:finger.clientY, started:Date.now(), dragging:false, delta:0, scrolling};
  }, {passive:true});
  root.addEventListener('touchmove', (event) => {
    if (!sheetSwipe || event.touches.length !== 1 || currentLayer !== sheetSwipe.layer) return;
    const finger=event.touches[0], dx=finger.clientX-sheetSwipe.x, dy=finger.clientY-sheetSwipe.y;
    if (dy < 9 || Math.abs(dx) > Math.abs(dy)*0.85) {
      if (!sheetSwipe.dragging && (dy < -12 || Math.abs(dx) > 16)) resetSheetSwipe();
      return;
    }
    if (sheetSwipe.scrolling?.scrollTop > 0) { resetSheetSwipe(); return; }
    sheetSwipe.dragging=true;
    sheetSwipe.delta=Math.min(dy,window.innerHeight*0.75);
    sheetSwipe.card.style.transition='none';
    sheetSwipe.card.style.willChange='transform';
    sheetSwipe.card.style.transform=`translate3d(0, ${sheetSwipe.delta}px, 0)`;
    if (event.cancelable) event.preventDefault();
  }, {passive:false});
  root.addEventListener('touchend', () => {
    if (!sheetSwipe) return;
    const {dragging,delta,started,layer} = sheetSwipe;
    const dismissed=dragging&&(delta >= 88 || (delta >= 44 && Date.now()-started < 260));
    resetSheetSwipe();
    if (dismissed && currentLayer === layer) closeLayer('swipe');
  }, {passive:true});
  root.addEventListener('touchcancel', resetSheetSwipe, {passive:true});
  root.addEventListener('click', (event) => {
    if (event.target.closest('[data-sg-confirm-ok]')) { closeLayer('confirm'); return; }
    if (event.target.closest('[data-sg-close-layer]')) closeLayer('cancel');
  });
  q('[data-sg-open-events]')?.addEventListener('click', (event) => openLayer(q('[data-sg-events-modal]'), event.currentTarget));
  document.addEventListener('keydown', (event) => {
    if (!currentLayer) return;
    if (event.key === 'Escape') { event.preventDefault(); closeLayer('escape'); return; }
    if(event.key==='Tab'){
      const nodes=visibleLayerFocusables();if(!nodes.length){event.preventDefault();currentLayer.focus?.({preventScroll:true});return}
      const first=nodes[0],last=nodes[nodes.length-1],active=document.activeElement;
      if(event.shiftKey&&(active===first||!currentLayer.contains(active))){event.preventDefault();last.focus({preventScroll:true});return}
      if(!event.shiftKey&&(active===last||!currentLayer.contains(active))){event.preventDefault();first.focus({preventScroll:true});return}
    }
  });

  const search = q('[data-sg-search]');
  const searchZone = q('[data-sg-search-zone]');
  const searchResults = q('[data-sg-search-results]');
  const searchList = q('[data-sg-search-result-list]');
  const searchCount = q('[data-sg-search-count]');
  const searchClear = q('[data-sg-search-clear]');
  const noResults = q('[data-sg-no-results]');
  const menuCards = qa('[data-sg-item]');
  const categories = qa('.sg-category');
  const featured = q('.sg-featured');
  let featuredRotationSignature = null;
  const applyFeaturedRotation = () => {
    if (!featured || !window.SoknaFeaturedRotation) return;
    const cards = qa('[data-sg-featured-item]', featured);
    const eligibleCards = cards.filter(card => {
      const item = itemMap.get(Number(card.dataset.itemId));
      return card.dataset.featuredFamily === '1' || typeof scheduleVisible !== 'function' || (!!item && scheduleVisible(item));
    });
    const rows = eligibleCards.map(card => ({
      id: Number(card.dataset.itemId),
      category: String(card.dataset.featuredCategory || '0'),
      position: Number(card.dataset.featuredPosition || 999999999)
    })).filter(row => Number.isSafeInteger(row.id) && row.id > 0);
    const signature = rows.map(row => row.id + ':' + row.category + ':' + row.position).sort().join('|');
    if (signature === featuredRotationSignature) return;
    featuredRotationSignature = signature;
    const key = 'sokna:featured-rotation:v1:' + String(root.dataset.installationId || '') + ':' + String(root.dataset.scheduleMenuKey || 'main');
    let state = {};
    try { state = JSON.parse(window.localStorage.getItem(key) || '{}'); } catch (_) {}
    const result = window.SoknaFeaturedRotation.select(rows, state);
    const selected = new Set(result.selected.map(item => String(item.id)));
    cards.forEach(card => {
      const show = selected.has(String(card.dataset.itemId));
      card.hidden = !show;
      card.setAttribute('aria-hidden', show ? 'false' : 'true');
    });
    featured.hidden = selected.size === 0;
    try { window.localStorage.setItem(key, JSON.stringify(result.state)); } catch (_) {}
  };
  const renderScheduleVisibility=()=>{
    menuCards.forEach(card=>{card.hidden=!scheduleVisible(itemMap.get(Number(card.dataset.itemId)));});
    categories.forEach(category=>{const hidden=!category.querySelector('[data-sg-item]:not([hidden])');category.hidden=hidden;const count=category.querySelectorAll('[data-sg-item]:not([hidden])').length;const caption=category.querySelector('header>span');if(caption)caption.textContent=numberFa(count)+' انتخاب';const id=category.id.replace('sg-category-','');const nav=q(`[data-sg-category-link="${CSS.escape(id)}"]`);if(nav)nav.hidden=hidden;});
    if(featured){applyFeaturedRotation();featured.hidden=!featured.querySelector('[data-sg-featured-item]:not([hidden])');}
  };
  // Apply the published schedule and featured-card rotation on the first paint too.
  // Without this initial pass, server-rendered featured cards stay hidden until a later event.
  renderScheduleVisibility();
  const categoryLinks = qa('[data-sg-category-link]');
  const revealCategoryLink = (link) => {
    const nav = link?.closest?.('.sg-category-nav');
    if (!nav) return;
    const navRect = nav.getBoundingClientRect();
    const linkRect = link.getBoundingClientRect();
    const margin = 8;
    let delta = 0;
    if (linkRect.left < navRect.left + margin) delta = linkRect.left - navRect.left - margin;
    else if (linkRect.right > navRect.right - margin) delta = linkRect.right - navRect.right + margin;
    if (Math.abs(delta) > 1) nav.scrollBy({left:delta, behavior:'smooth'});
  };
  // OPS-07: explicit category navigation for mouse and keyboard, preserving touch scrolling.
  qa('[data-sg-rail="category"]').forEach((nav) => {
    const rail = nav.closest('.sg-category-rail');
    if (!rail) return;
    const makeButton = (step, label) => {
      const button = document.createElement('button');
      button.type = 'button'; button.className = 'sg-category-scroll';
      button.dataset.sgCategoryStep = String(step); button.hidden = true;
      button.setAttribute('aria-label', label); button.title = label;
      button.textContent = step < 0 ? '→' : '←';
      return button;
    };
    const prev = makeButton(-1, 'دسته‌های قبلی');
    const next = makeButton(1, 'دسته‌های بعدی');
    nav.before(prev); nav.after(next);
    const rtl = () => getComputedStyle(nav).direction === 'rtl';
    const range = () => Math.max(0, nav.scrollWidth - nav.clientWidth);
    const offset = () => Math.max(0, Math.min(range(), rtl() ? -nav.scrollLeft : nav.scrollLeft));
    const update = () => {
      // Measure against the full rail to avoid a self-sustaining overflow caused by buttons.
      const overflow = nav.scrollWidth > rail.clientWidth - 4 + 1;
      prev.hidden = next.hidden = !overflow;
      prev.textContent = rtl() ? '→' : '←'; next.textContent = rtl() ? '←' : '→';
      prev.setAttribute('aria-disabled', String(offset() <= 2));
      next.setAttribute('aria-disabled', String(offset() >= range() - 2));
    };
    const move = (step, edge = false) => {
      const goal = edge ? (step < 0 ? 0 : range()) : offset() + step * Math.max(80, nav.clientWidth * .8);
      nav.scrollTo({left: (rtl() ? -1 : 1) * Math.max(0, Math.min(range(), goal)),
        behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth'});
    };
    [prev,next].forEach((button) => button.addEventListener('click', () => {
      if (button.getAttribute('aria-disabled') !== 'true') move(Number(button.dataset.sgCategoryStep));
    }));
    nav.addEventListener('scroll', update, {passive:true});
    nav.addEventListener('focusin', (event) => {
      if (event.target.matches('[data-sg-category-link]')) revealCategoryLink(event.target);
    });
    rail.addEventListener('keydown', (event) => {
      if (!['ArrowLeft','ArrowRight','Home','End'].includes(event.key) || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
      if (range() <= 2) return;
      event.preventDefault();
      const step = event.key === 'Home' ? -1 : event.key === 'End' ? 1 : (event.key === 'ArrowLeft' ? (rtl() ? 1 : -1) : (rtl() ? -1 : 1));
      move(step, event.key === 'Home' || event.key === 'End');
    });
    // Native horizontal trackpad and Shift-wheel scrolling remain available.
    if ('ResizeObserver' in globalThis) {
      const observer = new ResizeObserver(update); observer.observe(rail); observer.observe(nav);
    } else globalThis.addEventListener('resize', update, {passive:true});
    document.fonts?.ready?.then(update); update();
  });
  const setActiveCategory = (key, reveal = false) => {
    let activeLink = null, activeChanged = false;
    categoryLinks.forEach((link) => {
      const active = String(link.dataset.sgCategoryLink || '') === String(key || 'all');
      if (active && !link.classList.contains('is-active')) activeChanged = true;
      link.classList.toggle('is-active', active);
      if (active) { link.setAttribute('aria-current', 'true'); activeLink = link; } else link.removeAttribute('aria-current');
    });
    if (reveal && activeLink && activeChanged) revealCategoryLink(activeLink);
  };
  categoryLinks.forEach((link) => link.addEventListener('click', () => setActiveCategory(link.dataset.sgCategoryLink || 'all')));
  if ('IntersectionObserver' in globalThis && categories.length) {
    const updateActiveCategoryFromViewport = () => {
      if (normalize(search?.value) !== '' || root.classList.contains('sg-search-active')) return;
      const viewportHeight = Number(globalThis.visualViewport?.height || globalThis.innerHeight || document.documentElement.clientHeight || 0);
      const scrollBottom = Number(globalThis.scrollY || document.documentElement.scrollTop || 0) + viewportHeight;
      const pageHeight = Math.max(document.documentElement.scrollHeight, document.body?.scrollHeight || 0);
      const atPageEnd = pageHeight > 0 && scrollBottom >= pageHeight - 4;
      const focusY = viewportHeight * .28;
      const current = atPageEnd ? categories[categories.length - 1] : categories.find((category) => {
        const rect = category.getBoundingClientRect();
        return rect.top <= focusY && rect.bottom > focusY;
      });
      if (current?.id) setActiveCategory(current.id.replace(/^sg-category-/, ''), true);
    };
    const observer = new IntersectionObserver(() => updateActiveCategoryFromViewport(), {rootMargin: '-28% 0px -58% 0px', threshold: [0, 0.01]});
    categories.forEach((category) => observer.observe(category));
    let categoryScrollFrame = 0;
    globalThis.addEventListener('scroll', () => {
      if (categoryScrollFrame) return;
      categoryScrollFrame = globalThis.requestAnimationFrame(() => {
        categoryScrollFrame = 0;
        updateActiveCategoryFromViewport();
      });
    }, {passive:true});
    const menuStart = q('#sg-menu-start');
    if (menuStart) {
      const topObserver = new IntersectionObserver((entries) => { if (entries.some((entry) => entry.isIntersecting) && normalize(search?.value) === '' && !root.classList.contains('sg-search-active')) setActiveCategory('all', true); }, {rootMargin:'0px 0px -72% 0px'});
      topObserver.observe(menuStart);
    }
  }
  const createSearchResult = (item) => {
    const card=document.createElement('article');card.className='sg-search-result-card'+(!item.available?' is-unavailable':(!item.order_available&&orderingEnabled?' is-service-paused':''));card.dataset.itemId=String(item.id);
    const hit=document.createElement('button');hit.type='button';hit.className='sg-search-result-hit';hit.dataset.sgOpenDetail=String(item.id);hit.setAttribute('aria-label',`دیدن جزئیات ${item.name||'آیتم'}`);card.append(hit);
    const media=document.createElement('div');media.className='sg-search-result-media';if(item.image){const img=document.createElement('img');img.src=item.image;img.alt=item.image_alt||item.name||'';if(item.image_focal){const x=Math.round(Math.max(0,Math.min(1,Number(item.image_focal.x??.5)))*100),y=Math.round(Math.max(0,Math.min(1,Number(item.image_focal.y??.5)))*100);img.classList.add(`sg-focal-x-${x}`,`sg-focal-y-${y}`);}img.addEventListener('error',()=>{if(img.isConnected)img.replaceWith(mediaPlaceholder());},{once:true});media.append(img);}else media.append(mediaPlaceholder());card.append(media);
    const copy=document.createElement('div');copy.className='sg-search-result-copy';const name=document.createElement('strong');name.textContent=faDigits(item.name||'آیتم منو');const cat=document.createElement('small');cat.textContent=faDigits(item.category||'');const price=document.createElement('b');price.textContent=menuPriceText(item);copy.append(name,cat,price);if(!item.available||!item.order_available){const state=document.createElement('span');state.className='sg-search-result-state';state.textContent=!item.available?'فعلاً موجود نیست':(item.unavailable_message||'این بخش فعلاً سفارش تازه نمی‌پذیرد.');copy.append(state);}card.append(copy);renderCardSaving(card,item);
    if(hasOrderContext&&item.catalog_available!==false){const requiresChoice=Boolean((Number(item.variant_family_id||0)>0&&Array.isArray(item.variant_members)&&item.variant_members.length>0)||(item.is_bundle&&Array.isArray(item.bundle_components)&&item.bundle_components.some(c=>String(c.mode||'')==='choice')));if(requiresChoice){const select=document.createElement('button');select.type='button';select.className='sg-choice-cta';select.dataset.sgOpenDetail=String(item.id);select.textContent='انتخاب اندازه / نوع';select.disabled=!cartComposeAllowed()||!item.order_available;card.append(select);return card;}const controls=document.createElement('div');controls.className='sg-item-order-controls';controls.dataset.sgItemControls=String(item.id);const qty=document.createElement('div');qty.className='sg-quantity';qty.dataset.sgQuantity=String(item.id);qty.classList.toggle('has-items',itemQty(item.id)>0);const dec=document.createElement('button');dec.type='button';dec.dataset.sgQtyDec=String(item.id);dec.textContent='−';dec.disabled=!cartComposeAllowed()||itemQty(item.id)<=0;const out=document.createElement('output');out.dataset.sgQtyValue=String(item.id);out.textContent=numberFa(itemQty(item.id));const inc=document.createElement('button');inc.type='button';inc.dataset.sgQtyInc=String(item.id);inc.innerHTML='<span aria-hidden="true">+</span><span class="sg-add-label">افزودن</span>';inc.disabled=!cartComposeAllowed()||!item.order_available;qty.append(dec,out,inc);controls.append(qty);card.append(controls);}
    return card;
  };
  // R156: only a rendered catalog card counts as one result.  Variant members
  // are indexed as synonyms of their visible family card, never as ghost rows.
  const searchCatalogCards = () => {
    const visibleIds = new Set(menuCards.map(card=>Number(card.dataset.itemId||0)).filter(id=>id>0));
    return [...visibleIds].map(id=>itemMap.get(id)).filter(scheduleVisible);
  };
  const guestSearchMatches = (item,needle) => {
    const variants=Array.isArray(item.variant_members)?item.variant_members.filter(m=>scheduleVisible(itemMap.get(Number(m.item_id)))):[];
    const words=[item.name,item.category,item.description,item.variant_family_name,
      ...variants.map(m=>[m.label,itemMap.get(Number(m.item_id))?.name].join(' '))];
    return normalize(words.join(' ')).includes(needle);
  };
  const renderSearchResults = () => {
    if(!search||!searchList)return;const needle=normalize(search.value);if(searchClear)searchClear.hidden=needle==='';searchList.replaceChildren();
    const hasQuery=needle!=='';
    root.classList.toggle('sg-search-active',hasQuery);
    searchZone?.classList.toggle('is-engaged',hasQuery);
    if(!hasQuery){if(searchResults)searchResults.hidden=true;if(searchCount)searchCount.textContent='';renderScheduleVisibility();return;}
    const matches=searchCatalogCards().filter(item=>guestSearchMatches(item,needle));
    menuCards.forEach((card)=>{card.hidden=!matches.some(item=>Number(item.id)===Number(card.dataset.itemId));});categories.forEach((category)=>{category.hidden=category.querySelectorAll('[data-sg-item]:not([hidden])').length===0;});if(featured)featured.hidden=true;
    if(searchResults)searchResults.hidden=false;if(searchCount)searchCount.textContent=`${numberFa(matches.length)} نتیجه`;
    if(matches.length){matches.forEach(item=>searchList.append(createSearchResult(item)));}else{const empty=document.createElement('div');empty.className='sg-search-result-empty';const strong=document.createElement('strong');strong.textContent='محصولی پیدا نشد';const small=document.createElement('small');small.textContent='عبارت دیگری جست‌وجو کنید یا به منو برگردید.';const back=document.createElement('button');back.type='button';back.className='sg-search-empty-reset';back.textContent='نمایش همه منو';back.addEventListener('click',()=>closeSearch());empty.append(strong,small,back);searchList.append(empty);}
    metric('search_query',{search_term:String(search.value||'').trim(),result_count:matches.length});
  };

  const syncKeyboardViewport = () => {
    const vv = globalThis.visualViewport;
    if (!vv) return;
    const keyboardOpen = Math.max(0, globalThis.innerHeight - vv.height) > 120;
    root.classList.toggle('sg-keyboard-open', keyboardOpen);
    root.style.setProperty('--sg-visual-height', `${Math.round(vv.height)}px`);
  };
  globalThis.visualViewport?.addEventListener?.('resize', syncKeyboardViewport, {passive:true});
  globalThis.visualViewport?.addEventListener?.('scroll', syncKeyboardViewport, {passive:true});
  syncKeyboardViewport();
  let searchHistoryActive = false;
  const restoreSearchHistory = () => {
    if(!searchHistoryActive)return;
    searchHistoryActive=false;
    ignoredGuestHistoryPops++;
    try{globalThis.history.back();}catch(_){ignoredGuestHistoryPops--;}
  };
  const openSearch = () => { if(!searchZone)return;search?.focus?.({preventScroll:true}); };
  const closeSearch = ({keepFocus=false,fromHistory=false} = {}) => {
    if(search)search.value='';
    renderSearchResults();
    setActiveCategory('all');
    if(!keepFocus)search?.blur?.();
    if(!fromHistory)restoreSearchHistory();
    else searchHistoryActive=false;
    // Do not scrollIntoView: it caused the menu to jump on exit.
  };
  q('[data-sg-search-open]')?.addEventListener('click',openSearch);
  q('[data-sg-search-close]')?.addEventListener('click',()=>closeSearch());
  q('[data-sg-search-back]')?.addEventListener('click',()=>closeSearch());
  searchClear?.addEventListener('click',()=>closeSearch({keepFocus:true}));
  const onSearchInput = () => {
    renderSearchResults();
    if(normalize(search?.value)===''){restoreSearchHistory();return;}
    if(!searchHistoryActive && globalThis.location.protocol!=='about:' && globalThis.location.protocol!=='file:'){
      try{globalThis.history.pushState({soknaGuestSearch:true},'',globalThis.location.href);searchHistoryActive=true;}catch(_){}
    }
  };
  search?.addEventListener('input',onSearchInput);
  search?.addEventListener('search',onSearchInput);
  document.addEventListener('keydown',(event)=>{
    if(event.defaultPrevented)return; // an open product dialog owns Escape first
    if(event.key==='Escape' && !currentLayer && root.classList.contains('sg-search-active')){
      event.preventDefault();closeSearch();
    }
  });
  // R144: the browser Back button closes the topmost visible dialog first;
  // the underlying search stays open until a *subsequent* Back. A consumed
  // history event from an on-page close must not close the next UI layer.
  globalThis.addEventListener('popstate',()=>{
    if(ignoredGuestHistoryPops>0){ignoredGuestHistoryPops--;return;}
    if(guestLayerHistoryActive&&currentLayer){
      guestLayerHistoryActive=false;
      closeLayer('history');
      if(currentLayer)pushGuestLayerHistory(); // nested confirmation -> parent
      return;
    }
    if(searchHistoryActive)closeSearch({fromHistory:true});
  });

  const itemScope = (item) => item?.preparation_station === 'kitchen' ? 'kitchen' : (['hot_bar', 'cold_bar'].includes(String(item?.preparation_station || '')) ? 'bar' : 'cafe');
  const projectedPhysicalAvailable = (entry) => {
    const catalogAvailable = Object.prototype.hasOwnProperty.call(entry || {}, 'catalog_available') ? entry.catalog_available === true : entry?.available !== false;
    if (!modelFresh) return catalogAvailable;
    if (entry?.availability_projection_present === true) return entry.projected_available === true;
    return catalogAvailable;
  };
  const scopeAccepting = (station, acceptance = currentAcceptance) => {
    if (!modelFresh) return true;
    const scope = itemScope({preparation_station:station});
    return acceptance?.cafe !== false && acceptance?.[scope] !== false;
  };
  const applyGuestSchedule = (ids) => {
    // Missing fields from older or stale projections must not clear a known restriction.
    if (!Array.isArray(ids)) return;
    const closed = new Set(ids.map(Number));
    itemMap.forEach((item,id) => { item.schedule_open = !closed.has(id) && !scheduleClosedByView.has(id); });
  };
  const computeItemAvailability = (item, acceptance = currentAcceptance) => {
    let physical = projectedPhysicalAvailable(item);
    let orderAvailable = physical && scopeAccepting(item?.preparation_station, acceptance);
    let blockedScope = '';
    const components = Array.isArray(item?.bundle_components) ? item.bundle_components : [];
    if (item?.is_bundle && components.length) {
      let fixedPhysical = true, fixedOrder = true, hasChoice = false, choicePhysical = false, choiceOrder = false;
      for (const component of components) {
        const cPhysical = projectedPhysicalAvailable(component);
        const cOrder = cPhysical && scopeAccepting(component?.preparation_station, acceptance);
        if (String(component?.mode || 'fixed') === 'choice') {
          hasChoice = true;
          if (cPhysical) choicePhysical = true;
          if (cOrder) choiceOrder = true;
        } else {
          fixedPhysical = fixedPhysical && cPhysical;
          fixedOrder = fixedOrder && cOrder;
          if (modelFresh && cPhysical && !cOrder && !blockedScope) blockedScope = itemScope(component);
        }
        component.available = cPhysical;
        component.order_available = cOrder;
      }
      physical = physical && fixedPhysical && (!hasChoice || choicePhysical);
      orderAvailable = physical && fixedOrder && (!hasChoice || choiceOrder) && (!modelFresh || acceptance?.cafe !== false);
      if (modelFresh && physical && !orderAvailable && !blockedScope) {
        const blockedChoice = components.find((component) => String(component?.mode || 'fixed') === 'choice' && projectedPhysicalAvailable(component) && !scopeAccepting(component?.preparation_station, acceptance));
        if (blockedChoice) blockedScope = itemScope(blockedChoice);
      }
    } else if (modelFresh && physical && !orderAvailable) {
      const scope = itemScope(item);
      blockedScope = acceptance?.cafe === false ? 'cafe' : (acceptance?.[scope] === false ? scope : '');
    }
    item.available = physical;
    item.order_available = orderAvailable && item.schedule_open !== false;
    item.blocked_scope = blockedScope;
    if (!physical) item.unavailable_message = item?.is_bundle ? 'این ترکیب یا یکی از اجزای آن فعلاً قابل سفارش نیست.' : 'این آیتم فعلاً ناموجود است.';
    else if (item.schedule_open === false) item.unavailable_message = 'این آیتم در زمان سرو فعلی قابل سفارش نیست.';
    else if (blockedScope) item.unavailable_message = blockedScope === 'kitchen' ? 'آشپزخانه فعلاً سفارش تازه نمی‌پذیرد.' : blockedScope === 'bar' ? 'بار فعلاً سفارش تازه نمی‌پذیرد.' : 'سفارش‌گیری فعلاً متوقف است.';
    else item.unavailable_message = '';
  };
  const syncItemControls = (id) => {
    const item = itemMap.get(Number(id)); if (!item) return;
    const quantity = itemQty(id);
    qa(`[data-sg-item-controls="${CSS.escape(String(id))}"]`).forEach((controls) => {
      qa('button', controls).forEach((button) => {
        if (button.matches('[data-sg-qty-dec]')) button.disabled = !cartComposeAllowed() || quantity <= 0;
        else button.disabled = !cartComposeAllowed() || !item.order_available;
      });
      let state = q(`[data-sg-item-state="${CSS.escape(String(id))}"]`, controls);
      if (!item.order_available) {
        if (!state) {
          state = document.createElement('span');
          state.className = 'sg-item-state';
          state.dataset.sgItemState = String(id);
          controls.append(state);
        }
        state.classList.toggle('is-unavailable-state', !item.available);
        state.textContent = item.unavailable_message || (item.available ? 'این بخش فعلاً سفارش تازه نمی‌پذیرد.' : 'ناموجود');
      } else state?.remove();
    });
  };
  const setItemAvailability = (acceptance = currentAcceptance, fresh = modelFresh) => {
    currentAcceptance = acceptance && typeof acceptance === 'object' ? acceptance : {};
    modelFresh = fresh === true;
    root.dataset.modelFresh = modelFresh ? '1' : '0';
    itemMap.forEach((item, id) => {
      computeItemAvailability(item, currentAcceptance);
      qa(`[data-item-id="${CSS.escape(String(id))}"]`).forEach((card) => {
        card.classList.toggle('is-unavailable', !item.available);
        card.classList.toggle('is-service-paused', Boolean(item.available) && !item.order_available);
      });
      syncItemControls(id);
    });
    refreshCardSavings();
    if (currentDetailId) renderDetail(currentDetailId, false);
    const editingNote=document.activeElement;
    if (cartLines?.contains(editingNote) && editingNote?.matches?.('[data-sg-line-note]')) {
      // Preserve focus/caret and the in-progress Persian IME composition.
      // Only update the affected controls; no cartLines.replaceChildren().
      qa('[data-cart-key]',cartLines).forEach(row=>{
        const line=cart.get(String(row.dataset.cartKey||''));
        if(!line)return;
        const item=itemMap.get(Number(line.id));
        const plus=q('[data-sg-cart-delta="1"]',row);
        if(plus)plus.disabled=!cartComposeAllowed()||!item?.order_available||Number(line.quantity)>=99;
        const takeawayPlus=q('[data-sg-takeaway-delta="1"]',row);
        if(takeawayPlus)takeawayPlus.disabled=!cartComposeAllowed()||Number(line.takeaway_quantity||0)>=Number(line.quantity||0);
      });
    } else renderCart();
  };

  const cartLineKey=(id,choice=0)=>`${Number(id)}|${Number(choice||0)}`;
  const rowsForItem=(id)=>Array.from(cart.values()).filter(line=>Number(line.id)===Number(id));
  const lineFor=(id,choice=null)=>{const rows=rowsForItem(id);if(choice===null)return rows[0]||null;return cart.get(cartLineKey(id,choice))||null;};
  const itemQty=(id)=>rowsForItem(id).reduce((sum,line)=>sum+Number(line.quantity||0),0);
  const setCartQty = (id, quantity, options = {}) => {
    if (!cartComposeAllowed()) return false;
    id = Number(id);
    const item = itemMap.get(id);
    if (!item) return false;
    const choice=Number(options.bundle_choice_item_id ?? 0);
    const choiceComponent=item.is_bundle&&choice>0?(Array.isArray(item.bundle_components)?item.bundle_components:[]).find((component)=>String(component?.mode||'')==='choice'&&Number(component?.item_id||0)===choice):null;
    const lineOrderAvailable=Boolean(item.order_available)&&(!item.is_bundle||choice<=0||Boolean(choiceComponent?.order_available));
    const key=cartLineKey(id,choice);
    const previous=cart.get(key);
    const maxAllowed = previous?.snapshot_from_order && !lineOrderAvailable ? Number(previous.original_quantity || previous.quantity || 0) : 99;
    const qty = clampInt(quantity, 0, maxAllowed);
    if(qty>0&&item.is_bundle&&Array.isArray(item.bundle_components)&&item.bundle_components.some(c=>String(c.mode||'')==='choice')&&!choice){toast('برای این محصول ابتدا یک گزینه انتخاب کن.',true);return false;}
    if (qty <= 0) { cart.delete(key); saveGuestDraft(); renderCart(); return true; }
    if (!lineOrderAvailable && (!previous || qty > Number(previous.quantity || 0))) {
      toast(item.unavailable_message || 'این آیتم یا انتخاب فعلی آن قابل افزایش نیست.', true);
      return false;
    }
    const existingTakeaway = Number(previous?.takeaway_quantity || 0);
    cart.set(key, {
      id,
      quantity: qty,
      takeaway_quantity: item.takeaway_allowed ? Math.min(qty, options.takeaway_quantity ?? existingTakeaway) : 0,
      note: options.note ?? previous?.note ?? '',
      takeaway_note: options.takeaway_note ?? previous?.takeaway_note ?? '',
      snapshot_from_order: options.snapshot_from_order ?? previous?.snapshot_from_order ?? false,
      original_quantity: options.original_quantity ?? previous?.original_quantity ?? qty,
      bundle_choice_item_id: choice,
      unit_price: Number(options.unit_price ?? previous?.unit_price ?? item.price ?? 0),
    });
    saveGuestDraft();renderCart();return true;
  };
  const cartCount = () => Array.from(cart.values()).reduce((sum, line) => sum + Number(line.quantity || 0), 0);
  const cartTotal = () => Array.from(cart.values()).reduce((sum, line) => sum + Number(line.quantity || 0) * Number(line.unit_price ?? itemMap.get(Number(line.id))?.price ?? 0), 0);
  const payloadLines = () => {
    const lines = [];
    cart.forEach((line, key) => {
      const id=Number(line.id);
      const item = itemMap.get(id);
      if (!item || Number(line.quantity) < 1) return;
      const take = item.takeaway_allowed ? clampInt(line.takeaway_quantity, 0, line.quantity) : 0;
      const dine = Number(line.quantity) - take;
      const base = {id: Number(id), expected_price: Number(line.unit_price ?? item.price), bundle_choice_item_id: Number(line.bundle_choice_item_id || 0)};
      // Preparation notes belong to a fulfillment line, not to the catalog product.
      if (dine > 0) lines.push({...base, note: String(line.note || ''), quantity: dine, fulfillment_mode: 'dine_in'});
      if (take > 0) lines.push({...base, note: String(line.takeaway_note || (dine === 0 ? line.note : '') || ''), quantity: take, fulfillment_mode: 'takeaway'});
    });
    return lines;
  };

  const cartLineIssue=(line)=>{const item=itemMap.get(Number(line.id));if(!item)return 'این قلم دیگر در منوی فعلی موجود نیست.';const choices=item.is_bundle&&Array.isArray(item.bundle_components)?item.bundle_components.filter(c=>String(c?.mode||'')==='choice'):[];if(choices.length&&!choices.some(c=>Number(c.item_id)===Number(line.bundle_choice_item_id||0)))return 'انتخاب نوع این قلم معتبر نیست.';return '';};
  const cartPayloadLimitIssue=()=>{
    // Mirror the R93 Local OrderCatalogService::normalizeRows hard limits.
    // Fulfillment splits count as separate rows, not just distinct cart items.
    if(cartCount()>100)return 'حداکثر ۱۰۰ عدد در یک سفارش مجاز است؛ تعداد را کمتر کن.';
    const lines=payloadLines();
    if(lines.length>30)return 'حداکثر ۳۰ ردیف در یک سفارش مجاز است؛ اقلام را کمتر کن.';
    if(lines.some(line=>Number(line.quantity)>50))return 'حداکثر ۵۰ عدد برای هر ردیفِ سرو مجاز است؛ تعداد یا روش سرو را اصلاح کن.';
    return '';
  };
  const cartHasClosedNewLines=()=>[...cart.values()].some(line=>itemMap.get(Number(line.id))?.schedule_open===false&&(!line.snapshot_from_order||Number(line.quantity)>Number(line.original_quantity||0)));
  const cartPayloadConsistent=()=>{
    if(cartHasClosedNewLines())return false;
    const count=cartCount();
    if(count<1||cartPayloadLimitIssue())return false;
    const lines=payloadLines();
    if(lines.some(line=>!Number.isSafeInteger(Number(line.quantity))||Number(line.quantity)<1))return false;
    if(lines.reduce((sum,line)=>sum+Number(line.quantity||0),0)!==count)return false;
    return Array.from(cart.values()).every(line=>Number.isSafeInteger(Number(line.quantity))&&Number(line.quantity)>0&&!cartLineIssue(line));
  };
  const basket = q('[data-sg-basket]');
  const basketTotal = q('[data-sg-basket-total]');
  const basketCount = q('[data-sg-basket-count]');
  const orderMessage = q('[data-sg-order-message]');
  const cartLines = q('[data-sg-cart-lines]');
  const customerNote = q('[data-sg-customer-note]');
  const fulfillmentReview = q('[data-sg-fulfillment-review]');
  const fulfillmentSummary = q('[data-sg-fulfillment-summary]');
  const fulfillmentCounts = q('[data-sg-fulfillment-counts]');
  const submit = q('[data-sg-order-submit]');
  const quickSubmit = q('[data-sg-quick-submit]');
  const quantityOutputs = (id) => qa(`[data-sg-qty-value="${CSS.escape(String(id))}"]`);
  const quantityControls = (id) => qa(`[data-sg-quantity="${CSS.escape(String(id))}"]`);

  const renderCart = () => {
    const count = cartCount();
    const total = cartTotal();
    if (basket) basket.hidden = count === 0;
    if (basketTotal) basketTotal.textContent = formatMoney(total);
    if (basketCount) basketCount.textContent = numberFa(count);
    itemMap.forEach((_, id) => {
      const quantity = itemQty(id);
      quantityOutputs(id).forEach((output) => { output.textContent = numberFa(quantity); });
      quantityControls(id).forEach((control) => control.classList.toggle('has-items', quantity > 0));
      syncItemControls(id);
    });
    const invalidLines=Array.from(cart.values()).filter(line=>Boolean(cartLineIssue(line)));
    const limitIssue=cartHasClosedNewLines()?'زمان سرو بعضی اقلام پایان یافته است؛ قبل از ارسال، قلم یا تعداد اضافه را کم کن.':cartPayloadLimitIssue();
    // An unavailable submit button must explain *which* safe readiness gate is pending.
    // No gate is bypassed: do not infer readiness from an old projection or a live catalog.
    const readinessIssue=count>0&&!invalidLines.length&&!limitIssue&&!orderCommitAllowed()
      ?(!unsafeAllowed()?'ارتباط زنده با کافه هنوز آماده نیست؛ سبد شما حفظ شده است.'
        :!cartComposeAllowed()?'ثبت سفارش این میز فعلاً فعال نیست؛ سبد شما حفظ شده است.':'')
      :'';
    if(orderMessage&&(invalidLines.length||limitIssue)){
      orderMessage.dataset.sgCartValidation='1';orderMessage.dataset.sgCartReadiness='0';
      orderMessage.classList.add('is-error');
      orderMessage.textContent=invalidLines.length?`${numberFa(invalidLines.length)} قلم نیاز به اصلاح دارد؛ تا اصلاح سبد امکان ثبت سفارش نیست.`:limitIssue;
    }else if(orderMessage&&readinessIssue&&submit?.dataset.busy!=='1'&&(!orderMessage.classList.contains('is-error')||orderMessage.dataset.sgCartValidation==='1')){
      orderMessage.dataset.sgCartValidation='0';orderMessage.dataset.sgCartReadiness='1';
      orderMessage.classList.remove('is-error');orderMessage.textContent=readinessIssue;
    }else if(orderMessage&&(orderMessage.dataset.sgCartValidation==='1'||orderMessage.dataset.sgCartReadiness==='1')){
      orderMessage.dataset.sgCartValidation='0';orderMessage.dataset.sgCartReadiness='0';
      orderMessage.classList.remove('is-error');orderMessage.textContent='';
    }
    if (submit) submit.disabled = submit.dataset.busy === '1' || !cartPayloadConsistent() || !orderCommitAllowed() || !endpoints.order;
    if (quickSubmit) quickSubmit.disabled = count === 0;
    if (root.classList.contains('sg-search-active')) renderSearchResults();
    let takeawayCount=0,takeawayEligibleCount=0;
    cart.forEach(line=>{const item=itemMap.get(Number(line.id));if(!item)return;const qty=Math.max(0,Number(line.quantity||0));const take=item.takeaway_allowed?clampInt(line.takeaway_quantity||0,0,qty):0;takeawayCount+=take;if(item.takeaway_allowed)takeawayEligibleCount+=qty;});
    const dineInCount=Math.max(0,count-takeawayCount);
    if(fulfillmentReview)fulfillmentReview.hidden=count===0;
    if(fulfillmentSummary)fulfillmentSummary.textContent=takeawayCount===0?'همین‌جا در سکنا':(dineInCount===0?'همه بیرون‌بر':'ترکیبی · همین‌جا و بیرون‌بر');
    if(fulfillmentCounts)fulfillmentCounts.textContent=takeawayCount>0?`${numberFa(dineInCount)} همین‌جا · ${numberFa(takeawayCount)} بیرون‌بر`:`${numberFa(count)} همین‌جا`;
    qa('[data-sg-fulfillment-all]').forEach(button=>{const mode=button.dataset.sgFulfillmentAll;const active=(mode==='dinein'&&takeawayCount===0)||(mode==='takeaway'&&takeawayEligibleCount>0&&takeawayCount===takeawayEligibleCount&&dineInCount===0);button.classList.toggle('is-active',active);button.setAttribute('aria-pressed',active?'true':'false');button.disabled=count===0||!cartComposeAllowed()||(mode==='takeaway'&&takeawayEligibleCount!==count);});
    if (!cartLines) return;
    cartLines.replaceChildren();
    if (count === 0) {
      const empty = document.createElement('p'); empty.className = 'sg-cart-empty'; empty.textContent = 'هنوز چیزی انتخاب نکرده‌ای.'; cartLines.append(empty); return;
    }
    cart.forEach((line, key) => {
      const id=Number(line.id);
      const item = itemMap.get(id);const invalidReason=cartLineIssue(line);
      if(invalidReason){const bad=document.createElement('article');bad.className='sg-cart-line sg-cart-line--invalid';bad.dataset.cartKey=String(key);const title=document.createElement('strong');title.textContent=faDigits(item?.name||line.item_name||`قلم شماره ${numberFa(id)}`);const state=document.createElement('p');state.textContent=invalidReason+' حذفش کن و در صورت نیاز دوباره از منو انتخاب کن.';const remove=document.createElement('button');remove.type='button';remove.className='sg-button sg-button--secondary';remove.dataset.sgCartRemoveInvalid=String(key);remove.textContent='حذف قلم نامعتبر';bad.append(title,state,remove);cartLines.append(bad);return;}
      const row = document.createElement('article'); row.className = 'sg-cart-line'; row.dataset.id = String(id); row.dataset.cartKey=String(key);
      const head = document.createElement('div'); head.className = 'sg-cart-line-head';
      const copy = document.createElement('div'); const title = document.createElement('strong'); const choiceName=bundleChoiceName(item,line.bundle_choice_item_id);title.textContent = faDigits(`${item.name || 'آیتم'}${choiceName?` · ${choiceName}`:''}`);
      const price = document.createElement('small'); price.textContent = formatMoney(Number(line.unit_price ?? item.price) * Number(line.quantity)); copy.append(title, price);if(item.schedule_open===false&&(!line.snapshot_from_order||Number(line.quantity)>Number(line.original_quantity||0))){const warning=document.createElement('small');warning.className='sg-item-state';warning.textContent='زمان سرو پایان یافته است؛ قلم یا تعداد اضافه را کم کن.';copy.append(warning);}
      const qty = document.createElement('div'); qty.className = 'sg-mini-qty';
      const dec = document.createElement('button'); dec.type='button'; dec.dataset.sgCartDelta='-1'; dec.dataset.cartKey=String(key); dec.textContent='−'; dec.setAttribute('aria-label','کم کردن');
      const out = document.createElement('output'); out.textContent=numberFa(line.quantity);
      const inc = document.createElement('button'); inc.type='button'; inc.dataset.sgCartDelta='1'; inc.dataset.cartKey=String(key); inc.textContent='+'; inc.setAttribute('aria-label','افزودن');
      const canIncrease = cartComposeAllowed() && item.order_available && (!line.snapshot_from_order || Number(line.quantity) < 99);
      inc.disabled=!canIncrease; qty.append(dec,out,inc); head.append(copy,qty); row.append(head);
      const takeCount=clampInt(line.takeaway_quantity||0,0,line.quantity), dineCount=Number(line.quantity)-takeCount;
      const renderItemNote=(mode,label,value)=>{const note=document.createElement('details');note.className='sg-line-note';const summary=document.createElement('summary');summary.textContent=String(value||'').trim()?`${label}: ${String(value).trim().slice(0,75)}`:label;const input=document.createElement('input');input.maxLength=300;input.value=value||'';input.placeholder='مثلاً بدون یخ';input.setAttribute('aria-label',label);input.dataset.sgLineNote=String(key);input.dataset.sgLineNoteMode=mode;note.append(summary,input);row.append(note);};
      if(dineCount>0)renderItemNote('dine_in',takeCount>0?'یادداشت داخل کافه':'یادداشت این قلم',line.note);
      if(takeCount>0)renderItemNote('takeaway',dineCount>0?'یادداشت بیرون‌بر':'یادداشت این قلم',line.takeaway_note||(dineCount===0?line.note:''));
      if (item.takeaway_allowed) {
        const fulfillment = document.createElement('details'); fulfillment.className='sg-fulfillment';
        const label=document.createElement('summary');label.textContent=`بیرون‌بر: ${numberFa(Number(line.takeaway_quantity||0))} از ${numberFa(Number(line.quantity||0))}`;
        const controls=document.createElement('div');controls.className='sg-mini-qty';
        const tdec=document.createElement('button');tdec.type='button';tdec.dataset.sgTakeawayDelta='-1';tdec.dataset.cartKey=String(key);tdec.textContent='−';tdec.setAttribute('aria-label','کم کردن تعداد بیرون‌بر');
        const tout=document.createElement('output');tout.textContent=numberFa(line.takeaway_quantity||0);
        const tinc=document.createElement('button');tinc.type='button';tinc.dataset.sgTakeawayDelta='1';tinc.dataset.cartKey=String(key);tinc.textContent='+';tinc.setAttribute('aria-label','افزودن تعداد بیرون‌بر');tinc.disabled=!cartComposeAllowed()||Number(line.takeaway_quantity||0)>=Number(line.quantity||0);
        controls.append(tdec,tout,tinc);fulfillment.append(label,controls);row.append(fulfillment);
      }
      cartLines.append(row);
    });
  };

  root.addEventListener('click', (event) => {
    const inc = event.target.closest('[data-sg-qty-inc]');
    const dec = event.target.closest('[data-sg-qty-dec]');
    if (inc) { const id=Number(inc.dataset.sgQtyInc); const item=itemMap.get(id);const requiresChoice=Boolean((Number(item?.variant_family_id||0)>0&&Array.isArray(item?.variant_members)&&item.variant_members.length>0)||(item?.is_bundle&&Array.isArray(item.bundle_components)&&item.bundle_components.some(c=>String(c.mode||'')==='choice')));if(requiresChoice){renderDetail(id);openLayer(detailModal,inc);return;}const line=lineFor(id,0); setCartQty(id,(line?.quantity||0)+1,{bundle_choice_item_id:0}); return; }
