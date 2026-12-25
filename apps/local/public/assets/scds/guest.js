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
    ph.textContent = 'س';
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
  // Display-only menus are informational: no size, bundle or cart controls.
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
  const waiterPolicyEnabled = root.dataset.waiterPolicyEnabled === '1';
  const analyticsEnabled = root.dataset.analyticsEnabled === '1';
  const metric = (event, meta = {}) => {
    if (!analyticsEnabled || !endpoints.metric || !event) return;
    postJson(endpoints.metric, {event:String(event),meta}, 5000).catch(() => {});
  };
  let sessionToken = root.dataset.sessionToken || '';
  let orderingEnabled = root.dataset.orderingEnabled === '1';
  let connectivityState = root.dataset.connectivityState || (orderingEnabled ? 'fresh' : 'stale');
  let lastSyncAt = root.dataset.lastSyncAt || '';
  const unsafeAllowed = () => connectivityState === 'fresh';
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
  const publicTables = jsonScript('[data-sg-public-tables-json]', []);
  const itemMap = new Map(catalogRows.map((item) => [Number(item.id), {...item}]));
  // The server owns the Iran-time schedule. Keep hidden rows in the map for
  // existing bundle dependencies, saved cart lines and committed order history.
  const scheduleVisible = item => Boolean(item) && item.schedule_visible!==false && item.snapshot_from_order!==true && item.draft_only!==true;
  const renderedScheduleVersion = root.dataset.scheduleViewVersion || '';
  let appliedScheduleVersion = renderedScheduleVersion, scheduleClosedByView = new Set(renderedScheduleVersion?catalogRows.filter(i=>i.schedule_open===false).map(i=>Number(i.id)):[]), scheduleNoticeVersion='';
let appliedAvailabilityVersion = String(root.dataset.guestItemAvailabilityVersion||'');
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
  const saveGuestDraft=()=>{if(!guestDraftKey||!sessionToken)return false;const lines=[...cart.values()].filter(line=>Number(line?.quantity||0)>0).map(line=>({id:Number(line.id||0),item_name:String(itemMap.get(Number(line.id))?.name||'').slice(0,160),quantity:Number(line.quantity||0),takeaway_quantity:Number(line.takeaway_quantity||0),note:String(line.note||''),takeaway_note:String(line.takeaway_note||''),bundle_choice_item_id:Number(line.bundle_choice_item_id||0),unit_price:Number(line.unit_price||0),snapshot_from_order:line.snapshot_from_order===true,original_quantity:Number(line.original_quantity||line.quantity||0)}));const note=String(customerNote?.value||'');if(!lines.length&&!note.trim()){clearGuestDraft();return true;}const now=Date.now(),value={v:1,table_token:tableToken,session_token:String(sessionToken),device_token:String(deviceToken),updated_at:now,expires_at:now+guestDraftMaxAgeMs,customer_note:note,editing_order:editingOrder?{order_code:String(editingOrder.order_code||''),edit_signature:String(editingOrder.edit_signature||''),order_number:Number(editingOrder.order_number||0)}:null,lines};const encoded=JSON.stringify(value);try{localStorage.setItem(guestDraftKey,encoded);try{sessionStorage.removeItem(guestDraftKey);}catch(_){}return true;}catch(_){try{sessionStorage.setItem(guestDraftKey,encoded);return true;}catch(__){return false;}}};
  const loadGuestDraft=()=>{if(!guestDraftKey||!sessionToken)return null;let value=null;try{value=JSON.parse(localStorage.getItem(guestDraftKey)||'null');if(!value){value=JSON.parse(sessionStorage.getItem(guestDraftKey)||'null');if(value){try{localStorage.setItem(guestDraftKey,JSON.stringify(value));}catch(_){}}}}catch(_){try{value=JSON.parse(sessionStorage.getItem(guestDraftKey)||'null')}catch(__){value=null}}if(!value||typeof value!=='object')return null;const now=Date.now(),valid=value.v===1&&String(value.table_token||'')===String(tableToken)&&String(value.session_token||'')===String(sessionToken)&&String(value.device_token||'')===String(deviceToken)&&Number(value.expires_at||0)>now&&Array.isArray(value.lines);if(!valid){clearGuestDraft();return null;}return value;};
  const restoreGuestDraft=()=>{if(guestDraftRestoreDone||!sessionToken||loadPendingSubmission())return false;const saved=loadGuestDraft();guestDraftRestoreDone=true;if(!saved)return false;cart.clear();for(const row of saved.lines){const id=Number(row?.id||0);if(!Number.isSafeInteger(id)||id<1||Number(row.quantity||0)<=0)continue;let item=itemMap.get(id);if(!item){item={id,name:String(row.item_name||'قلم پیش‌نویس قبلی').slice(0,160),price:Number(row.unit_price||0),available:false,order_available:false,schedule_open:false,schedule_visible:false,draft_only:true,takeaway_allowed:true};itemMap.set(id,item);}const choice=Number(row.bundle_choice_item_id||0),key=cartLineKey(id,choice),qty=clampInt(row.quantity,1,99);cart.set(key,{id,quantity:qty,takeaway_quantity:clampInt(row.takeaway_quantity||0,0,qty),note:clampInt(row.takeaway_quantity||0,0,qty)===qty&&row.takeaway_note==null?'':String(row.note||'').slice(0,300),takeaway_note:row.takeaway_note!=null?String(row.takeaway_note||'').slice(0,300):(clampInt(row.takeaway_quantity||0,0,qty)===qty?String(row.note||'').slice(0,300):''),bundle_choice_item_id:choice,unit_price:Number(row.unit_price??item.price??0),snapshot_from_order:row.snapshot_from_order===true,original_quantity:Math.max(0,Number(row.original_quantity||qty))});}if(customerNote)customerNote.value=String(saved.customer_note||'').slice(0,500);const edit=saved.editing_order&&typeof saved.editing_order==='object'?saved.editing_order:null;editingOrder=edit&&String(edit.order_code||'')?{order_code:String(edit.order_code),edit_signature:String(edit.edit_signature||''),order_number:Number(edit.order_number||0),items:[],customer_note:String(saved.customer_note||'')}:null;renderCart();if(cart.size||String(saved.customer_note||'').trim())toast('پیش‌نویس ارسال‌نشده بازیابی شد؛ قبل از ارسال بررسی‌اش کن.');return true;};

  const operationTokenMaxAgeMs=30*60*1000;
  const operationToken = (key, signature) => {
    let saved=null;
    try{saved=JSON.parse(localStorage.getItem(key)||'null');}catch(_){}
    if(!saved){try{saved=JSON.parse(sessionStorage.getItem(key)||'null');if(saved){try{localStorage.setItem(key,JSON.stringify(saved));}catch(_){}}}catch(_){saved=null;}}
    const fresh=saved&&saved.signature===signature&&typeof saved.token==='string'&&saved.token.length>=16&&Date.now()-Number(saved.created_at||0)<=operationTokenMaxAgeMs;
    if(fresh)return saved.token;
    const token=randomToken(),value=JSON.stringify({token,signature,created_at:Date.now()});
    try{localStorage.setItem(key,value);try{sessionStorage.removeItem(key);}catch(_){}return token;}catch(_){try{sessionStorage.setItem(key,value);return token;}catch(__){return token;}}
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
  // Keep the scroll position of the guest menu when a sheet or dialog opens.
  // The lock is shared between all nested dialogs and released only at top-level close.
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
    const html=document.documentElement;
    const oldBehavior=html.style.getPropertyValue('scroll-behavior');
    const oldPriority=html.style.getPropertyPriority('scroll-behavior');
    html.style.setProperty('scroll-behavior','auto','important');
    void document.body.offsetHeight;
    globalThis.scrollTo({left:0,top:restoreY,behavior:'instant'});
    globalThis.requestAnimationFrame(() => {
      if (layerScrollPosition===null) globalThis.scrollTo({left:0,top:restoreY,behavior:'instant'});
      if(oldBehavior)html.style.setProperty('scroll-behavior',oldBehavior,oldPriority);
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
  // Full-screen image viewer uses the existing nested sheet and focus/history lifecycle.
  const openImageViewer=(source,alt,trigger)=>{
    let layer=q('[data-sg-image-viewer]');
    if(!layer){
      layer=document.createElement('section');layer.className='sg-modal sg-image-viewer';layer.dataset.sgImageViewer='';layer.setAttribute('role','dialog');layer.setAttribute('aria-modal','true');layer.setAttribute('aria-label','نمایش کامل تصویر');layer.hidden=true;
      layer.innerHTML='<div class="sg-image-viewer-card"><button type="button" class="sg-image-viewer-close" data-sg-close-layer aria-label="بستن تصویر">×</button><img data-sg-viewer-image alt=""><p data-sg-viewer-error role="status" hidden>تصویر در دسترس نیست.</p></div>';
      root.append(layer);
    }
    const img=q('[data-sg-viewer-image]',layer),err=q('[data-sg-viewer-error]',layer);
    img.hidden=false;err.hidden=true;img.alt=String(alt||'تصویر آیتم');img.onerror=()=>{img.hidden=true;err.hidden=false;};img.src=source;
    openLayer(layer,trigger,{nested:true});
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
    if (event.target.closest('[data-sg-confirm-ok]')) { closeLayer('confirm'); return; }
    if (event.target.closest('[data-sg-close-layer]')) closeLayer('cancel');
  });
  document.addEventListener('click',(event)=>{const button=event.target.closest('[data-sg-open-events]');if(!button)return;event.preventDefault();openLayer(q('[data-sg-events-modal]'),button)});
  qa('[data-sg-banner-rail]').forEach((rail)=>{
    const section=rail.closest('.sg-marketing-strip'),slides=Array.from(rail.querySelectorAll('[data-sg-banner-slide]'));
    if(!section||slides.length<2)return;
    const controls=section.querySelector('[data-sg-banner-controls]'),dots=Array.from(controls?.querySelectorAll('[data-sg-banner-index]')||[]);
    const previous=controls?.querySelector('[data-sg-banner-prev]'),next=controls?.querySelector('[data-sg-banner-next]');
    let active=0,scrollFrame=0;
    const setActive=(value,scroll=false)=>{
      active=Math.max(0,Math.min(slides.length-1,Math.trunc(Number(value)||0)));
      section.dataset.activeBannerIndex=String(active);
      dots.forEach((dot,index)=>{if(index===active)dot.setAttribute('aria-current','true');else dot.removeAttribute('aria-current');});
      if(previous)previous.disabled=active===0;
      if(next)next.disabled=active===slides.length-1;
      if(scroll&&typeof slides[active].scrollIntoView==='function'){
        const reduced=window.matchMedia?.('(prefers-reduced-motion: reduce)')?.matches===true;
        slides[active].scrollIntoView({behavior:reduced?'auto':'smooth',block:'nearest',inline:'start'});
      }
    };
    const syncFromScroll=()=>{
      scrollFrame=0;const bounds=rail.getBoundingClientRect(),center=bounds.left+bounds.width/2;let nearest=0,distance=Infinity;
      slides.forEach((slide,index)=>{const rect=slide.getBoundingClientRect(),d=Math.abs(rect.left+rect.width/2-center);if(d<distance){distance=d;nearest=index;}});
      setActive(nearest,false);
    };
    rail.addEventListener('scroll',()=>{if(!scrollFrame)scrollFrame=requestAnimationFrame(syncFromScroll);},{passive:true});
    rail.addEventListener('keydown',(event)=>{
      if(event.key==='Home'){event.preventDefault();setActive(0,true);return;}
      if(event.key==='End'){event.preventDefault();setActive(slides.length-1,true);return;}
      if(event.key!=='ArrowLeft'&&event.key!=='ArrowRight')return;
      event.preventDefault();const rtl=window.getComputedStyle(rail).direction==='rtl';
      const delta=event.key==='ArrowRight'?(rtl?-1:1):(rtl?1:-1);setActive(active+delta,true);
    });
    previous?.addEventListener('click',()=>setActive(active-1,true));
    next?.addEventListener('click',()=>setActive(active+1,true));
    dots.forEach((dot,index)=>dot.addEventListener('click',()=>setActive(index,true)));
    setActive(0,false);
  });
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
  const featured = q('.sg-featured');let featuredRotationSignature=null;
const applyFeaturedRotation=()=>{
 if(!featured||!window.SoknaFeaturedRotation)return;
 const cards=qa('[data-sg-featured-item]',featured),eligibleCards=cards.filter(card=>{const item=itemMap.get(Number(card.dataset.itemId));return card.dataset.featuredFamily==='1'||typeof scheduleVisible!=='function'||(!!item&&scheduleVisible(item));}),rows=eligibleCards.map(card=>({id:Number(card.dataset.itemId),category:String(card.dataset.featuredCategory||'0'),position:Number(card.dataset.featuredPosition||999999999)})).filter(row=>Number.isSafeInteger(row.id)&&row.id>0);
 const signature=rows.map(row=>row.id+':'+row.category+':'+row.position).sort().join('|');if(signature===featuredRotationSignature)return;featuredRotationSignature=signature;
 const key='sokna:featured-rotation:v1:'+String(root.dataset.installationId||'')+':'+String(root.dataset.scheduleMenuKey||'main');let state={};
 try{state=JSON.parse(window.localStorage.getItem(key)||'{}')}catch{}
 const result=window.SoknaFeaturedRotation.select(rows,state),selected=new Set(result.selected.map(item=>String(item.id)));
 cards.forEach(card=>{const show=selected.has(String(card.dataset.itemId));card.hidden=!show;card.setAttribute('aria-hidden',show?'false':'true')});
 featured.hidden=selected.size===0;
 try{window.localStorage.setItem(key,JSON.stringify(result.state))}catch{}
};
  const renderScheduleVisibility=()=>{
    menuCards.forEach(card=>{card.hidden=!scheduleVisible(itemMap.get(Number(card.dataset.itemId)));});
    categories.forEach(category=>{const hidden=!category.querySelector('[data-sg-item]:not([hidden])');category.hidden=hidden;const count=category.querySelectorAll('[data-sg-item]:not([hidden])').length;const caption=category.querySelector('header>span');if(caption)caption.textContent=numberFa(count)+' انتخاب';const id=category.id.replace('sg-category-','');const nav=q(`[data-sg-category-link="${CSS.escape(id)}"]`);if(nav)nav.hidden=hidden;});
    if(featured){applyFeaturedRotation();featured.hidden=!featured.querySelector('[data-sg-featured-item]:not([hidden])');}
  };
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
      button.textContent = step < 0 ? '›' : '‹';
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
      prev.textContent = rtl() ? '›' : '‹'; next.textContent = rtl() ? '‹' : '›';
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
    const familyState=familyAvailabilityState(item);
    const card=document.createElement('article');card.className='sg-search-result-card'+(!familyState.available?' is-unavailable':(!familyState.order_available&&orderingEnabled?' is-service-paused':''));card.dataset.itemId=String(item.id);
    const hit=document.createElement('button');hit.type='button';hit.className='sg-search-result-hit';hit.dataset.sgOpenDetail=String(item.id);hit.setAttribute('aria-label',`دیدن جزئیات ${item.name||'آیتم'}`);card.append(hit);
    const media=document.createElement('div');media.className='sg-search-result-media';if(item.image){const img=document.createElement('img');img.src=item.image;img.alt=item.image_alt||item.name||'';if(item.image_focal){const x=Math.round(Math.max(0,Math.min(1,Number(item.image_focal.x??.5)))*100),y=Math.round(Math.max(0,Math.min(1,Number(item.image_focal.y??.5)))*100);img.classList.add(`sg-focal-x-${x}`,`sg-focal-y-${y}`);}img.addEventListener('error',()=>{if(img.isConnected)img.replaceWith(mediaPlaceholder());},{once:true});media.append(img);}else media.append(mediaPlaceholder());card.append(media);
    const copy=document.createElement('div');copy.className='sg-search-result-copy';const name=document.createElement('strong');name.textContent=faDigits(item.name||'آیتم منو');const cat=document.createElement('small');cat.textContent=faDigits(item.category||'');const priceText=familyDisplayPrice(item);copy.append(name,cat);if(priceText!==''){const price=document.createElement('b');price.textContent=priceText;copy.append(price);}if(!familyState.available||!familyState.order_available){const state=document.createElement('span');state.className='sg-search-result-state';state.textContent=!familyState.available?'فعلاً موجود نیست':(familyState.message||'این بخش فعلاً سفارش تازه نمی‌پذیرد.');copy.append(state);}card.append(copy);renderCardSaving(card,item);
    if(hasOrderContext&&orderingEnabled&&familyState.available&&item.catalog_available!==false){const requiresChoice=Boolean((Number(item.variant_family_id||0)>0&&Array.isArray(item.variant_members)&&item.variant_members.length>0)||(item.is_bundle&&Array.isArray(item.bundle_components)&&item.bundle_components.some(c=>String(c.mode||'')==='choice')));if(requiresChoice){const select=document.createElement('button');select.type='button';select.className='sg-choice-cta';select.dataset.sgOpenDetail=String(item.id);select.textContent='انتخاب اندازه / نوع';select.disabled=!unsafeAllowed()||!item.order_available;card.append(select);return card;}const controls=document.createElement('div');controls.className='sg-item-order-controls';controls.dataset.sgItemControls=String(item.id);const qty=document.createElement('div');qty.className='sg-quantity';qty.dataset.sgQuantity=String(item.id);qty.classList.toggle('has-items',itemQty(item.id)>0);const dec=document.createElement('button');dec.type='button';dec.dataset.sgQtyDec=String(item.id);dec.textContent='−';dec.disabled=!unsafeAllowed()||!item.order_available||itemQty(item.id)<=0;const out=document.createElement('output');out.dataset.sgQtyValue=String(item.id);out.textContent=numberFa(lineFor(item.id)?.quantity||0);const inc=document.createElement('button');inc.type='button';inc.dataset.sgQtyInc=String(item.id);inc.innerHTML='<span aria-hidden="true">+</span><span class="sg-add-label">افزودن</span>';inc.disabled=!unsafeAllowed()||!item.order_available;qty.append(dec,out,inc);controls.append(qty);card.append(controls);}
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
    if(needle===''){if(searchResults)searchResults.hidden=true;if(searchCount)searchCount.textContent='';renderScheduleVisibility();return;}
    const matches=searchCatalogCards().filter(item=>guestSearchMatches(item,needle));
    menuCards.forEach((card)=>{card.hidden=!matches.some(item=>Number(item.id)===Number(card.dataset.itemId));});categories.forEach((category)=>{category.hidden=category.querySelectorAll('[data-sg-item]:not([hidden])').length===0;});if(featured)featured.hidden=true;
    if(searchResults)searchResults.hidden=false;if(searchCount)searchCount.textContent=`${numberFa(matches.length)} نتیجه`;
    if(matches.length){matches.forEach(item=>searchList.append(createSearchResult(item)));}else{const empty=document.createElement('div');empty.className='sg-search-result-empty';const strong=document.createElement('strong');strong.textContent='نتیجه‌ای پیدا نشد.';const small=document.createElement('small');small.textContent='عبارت دیگری را امتحان کن.';empty.append(strong,small);searchList.append(empty);}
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
  // Search has one history entry, so Android Back exits search instead of leaving the menu.
  // Restoring the former position is not a category navigation: never scroll to menu start.
  let searchHistoryActive=false, searchReturnY=null;
  const restoreSearchHistory=()=>{
    if(!searchHistoryActive)return;
    searchHistoryActive=false;
    ignoredGuestHistoryPops++;
    try{globalThis.history.back();}catch(_){ignoredGuestHistoryPops--;}
  };
  const openSearch=()=>{
    if(!searchZone)return;
    if(!root.classList.contains('sg-search-active')) searchReturnY=Math.max(0,globalThis.scrollY || document.documentElement.scrollTop || 0);
    root.classList.add('sg-search-active');searchZone.classList.add('is-engaged');
    if(!searchHistoryActive && globalThis.location.protocol!=='about:' && globalThis.location.protocol!=='file:'){
      try{globalThis.history.pushState({soknaGuestSearch:true},'',globalThis.location.href);searchHistoryActive=true;}catch(_){}
    }
    search?.focus?.({preventScroll:true});renderSearchResults();
  };
  const closeSearch=({keepFocus=false,fromHistory=false}={})=>{
    root.classList.remove('sg-search-active');searchZone?.classList.remove('is-engaged');
    if(search)search.value='';if(searchClear)searchClear.hidden=true;
    if(searchResults)searchResults.hidden=true;searchList?.replaceChildren();
    renderScheduleVisibility();setActiveCategory('all');
    if(!keepFocus)search?.blur?.();
    if(fromHistory)searchHistoryActive=false;else restoreSearchHistory();
    const restoreY=searchReturnY;searchReturnY=null;
    if(restoreY!==null)globalThis.requestAnimationFrame(()=>globalThis.scrollTo({left:0,top:restoreY,behavior:'instant'}));
  };
  q('[data-sg-search-open]')?.addEventListener('click',openSearch);
  q('[data-sg-search-close]')?.addEventListener('click',()=>closeSearch());
  q('[data-sg-search-back]')?.addEventListener('click',()=>closeSearch());
  searchClear?.addEventListener('click',()=>closeSearch({keepFocus:true}));
  search?.addEventListener('focus',openSearch);
  search?.addEventListener('input',()=>{
    if(normalize(search?.value||'')!=='')openSearch();
    else if(root.classList.contains('sg-search-active'))closeSearch({keepFocus:true});
    else renderSearchResults();
  });
  document.addEventListener('keydown',(event)=>{
    if(event.defaultPrevented||currentLayer)return;
    if(event.key==='Escape' && root.classList.contains('sg-search-active')){event.preventDefault();closeSearch();}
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
  const applyGuestSchedule = (ids) => {
    // Missing fields from older or stale projections must not clear a known restriction.
    if (!Array.isArray(ids)) return;
    const closed = new Set(ids.map(Number));
    itemMap.forEach((item,id) => { item.schedule_open = !item.draft_only && !closed.has(id) && !scheduleClosedByView.has(id); });
  };
  const setItemAvailability = (acceptance = {}) => {
    const cafeOpen = acceptance.cafe !== false;
    itemMap.forEach((item, id) => {
      const scope = itemScope(item);
      const scopeOpen = acceptance[scope] !== false;
      // Keep stock availability distinct from accepting new orders, including
      // fixed and choice components of a bundle (same semantics as Public).
      const components = item.is_bundle && Array.isArray(item.bundle_components) ? item.bundle_components : [];
      let fixedOrderOpen = true, hasChoice = false, choiceOrderOpen = false, componentBlockedScope = '';
      for (const component of components) {
        const physical = component.available !== false;
        const cScope = itemScope(component);
        const accepted = physical && cafeOpen && acceptance[cScope] !== false;
        component.order_available = accepted;
        if (String(component.mode || 'fixed') === 'choice') {
          hasChoice = true;
          if (accepted) choiceOrderOpen = true;
        } else if (!accepted) fixedOrderOpen = false;
        if (physical && !accepted && !componentBlockedScope) componentBlockedScope = !cafeOpen ? 'cafe' : cScope;
      }
      item.order_available = item.schedule_open !== false && Boolean(item.available) && cafeOpen && (item.is_bundle ? fixedOrderOpen && (!hasChoice || choiceOrderOpen) : scopeOpen);
      item.blocked_scope = !cafeOpen ? 'cafe' : (!item.order_available && item.available && item.is_bundle ? componentBlockedScope : (!scopeOpen && !item.is_bundle ? scope : ''));
      if (item.available && item.schedule_open === false) {
        item.unavailable_message = 'این آیتم در زمان سرو فعلی قابل سفارش نیست.';
      } else if (item.blocked_scope) {
        item.unavailable_message = item.blocked_scope === 'kitchen' ? 'آشپزخانه فعلاً سفارش تازه نمی‌پذیرد.' : item.blocked_scope === 'bar' ? 'بار فعلاً سفارش تازه نمی‌پذیرد.' : 'سفارش‌گیری فعلاً متوقف است.';
      } else item.unavailable_message = '';
      const familyState=familyAvailabilityState(item);
      qa(`[data-item-id="${CSS.escape(String(id))}"]`).forEach((card) => {
        card.classList.toggle('is-unavailable', !familyState.available);
        card.classList.toggle('is-service-paused', familyState.available && !familyState.order_available);
      });
      qa(`[data-sg-item-controls="${CSS.escape(String(id))}"]`).forEach((controls) => {
        qa('button', controls).forEach((button) => { button.disabled = !unsafeAllowed() || !orderingEnabled || !familyState.order_available; });
        let state = q(`[data-sg-item-state="${CSS.escape(String(id))}"]`, controls);
        if (!familyState.available || !familyState.order_available) {
          if (!state) {
            state = document.createElement('span');
            state.className = 'sg-item-state';
            state.dataset.sgItemState = String(id);
            controls.append(state);
          }
          state.textContent = familyState.message || 'این بخش فعلاً سفارش تازه نمی‌پذیرد.';
          state.classList.toggle('is-unavailable-state',!familyState.available);
        } else state?.remove();
      });
      qa(`[data-sg-item-state="${CSS.escape(String(id))}"]`).forEach((state) => {
        if(state.closest('[data-sg-item-controls]'))return;
        if(!familyState.available || !familyState.order_available){state.hidden=false;state.textContent=familyState.message || 'این بخش فعلاً سفارش تازه نمی‌پذیرد.';state.classList.toggle('is-unavailable-state',!familyState.available);}else state.remove();
      });
      qa(`.sg-choice-cta[data-sg-open-detail="${CSS.escape(String(id))}"]`).forEach((button)=>{button.disabled=!unsafeAllowed()||!orderingEnabled||!familyState.order_available;});
    });
    refreshFamilyPriceCards();
    if (root.classList.contains('sg-search-active')) renderSearchResults();
    refreshCardSavings();
    if (currentDetailId) renderDetail(currentDetailId, false);
    renderCart();
  };

  const cartLineKey=(id,choice=0)=>`${Number(id)}|${Number(choice||0)}`;
  const rowsForItem=(id)=>Array.from(cart.values()).filter(line=>Number(line.id)===Number(id));
  const lineFor=(id,choice=null)=>{const rows=rowsForItem(id);if(choice===null)return rows[0]||null;return cart.get(cartLineKey(id,choice))||null;};
  const itemQty=(id)=>rowsForItem(id).reduce((sum,line)=>sum+Number(line.quantity||0),0);
  const setCartQty = (id, quantity, options = {}) => {
    if(!hasOrderContext)return; // no cart changes in informational guest menu
    id = Number(id);
    const item = itemMap.get(id);
    if (!item) return;
    const choice=Number(options.bundle_choice_item_id ?? 0);
    const key=cartLineKey(id,choice);
    const previous=cart.get(key);
    const maxAllowed = previous?.snapshot_from_order && !item.order_available ? Number(previous.original_quantity || previous.quantity || 0) : 99;
    const qty = clampInt(quantity, 0, maxAllowed);
    if (qty <= 0) { cart.delete(key); saveGuestDraft(); renderCart(); return; }
    if (!item.order_available && (!previous || qty > Number(previous.quantity || 0))) {
      toast(item.unavailable_message || 'این آیتم فعلاً قابل افزایش نیست.', true);
      return;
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
    saveGuestDraft();renderCart();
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

  const basket = q('[data-sg-basket]');
  const basketTotal = q('[data-sg-basket-total]');
  const basketCount = q('[data-sg-basket-count]');
  const orderMessage = q('[data-sg-order-message]');
  const cartLines = q('[data-sg-cart-lines]');
  const customerNote = q('[data-sg-customer-note]');
  const submit = q('[data-sg-order-submit]');
  const quickSubmit = q('[data-sg-quick-submit]');
  const quantityOutputs = (id) => qa(`[data-sg-qty-value="${CSS.escape(String(id))}"]`);
  const quantityControls = (id) => qa(`[data-sg-quantity="${CSS.escape(String(id))}"]`);

  const cartHasClosedNewLines=()=>[...cart.values()].some(line=>itemMap.get(Number(line.id))?.schedule_open===false&&(!line.snapshot_from_order||Number(line.quantity)>Number(line.original_quantity||0)));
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
    });
    if (submit) submit.disabled = submit.dataset.busy === '1' || count === 0 || cartHasClosedNewLines() || !unsafeAllowed() || !orderingEnabled || !endpoints.order;
    if (quickSubmit) quickSubmit.disabled = count === 0 || cartHasClosedNewLines() || !unsafeAllowed() || !orderingEnabled || !endpoints.order;
    if (root.classList.contains('sg-search-active')) renderSearchResults();
    if (!cartLines) return;
    cartLines.replaceChildren();
    if (count === 0) {
      const empty = document.createElement('p'); empty.className = 'sg-cart-empty'; empty.textContent = 'هنوز چیزی انتخاب نکرده‌ای.'; cartLines.append(empty); return;
    }
    cart.forEach((line, key) => {
      const id=Number(line.id);
      const item = itemMap.get(id); if (!item) return;
      const row = document.createElement('article'); row.className = 'sg-cart-line'; row.dataset.id = String(id); row.dataset.cartKey=String(key);
      const head = document.createElement('div'); head.className = 'sg-cart-line-head';
      const copy = document.createElement('div'); const title = document.createElement('strong'); const choiceName=bundleChoiceName(item,line.bundle_choice_item_id);title.textContent = faDigits(`${item.name || 'آیتم'}${choiceName?` · ${choiceName}`:''}`);
      const price = document.createElement('small'); price.textContent = formatMoney(Number(line.unit_price ?? item.price) * Number(line.quantity)); copy.append(title, price);if(item.schedule_open===false&&(!line.snapshot_from_order||Number(line.quantity)>Number(line.original_quantity||0))){const warning=document.createElement('small');warning.className='sg-item-state';warning.textContent=item.draft_only?'این قلم در منوی فعلی قابل تأیید نیست؛ منوی مربوط را باز کن یا آن را از سبد کم کن.':'زمان سرو پایان یافته است؛ قبل از ارسال، این قلم یا تعداد اضافه را کم کن.';copy.append(warning);}
      const qty = document.createElement('div'); qty.className = 'sg-mini-qty';
      const dec = document.createElement('button'); dec.type='button'; dec.dataset.sgCartDelta='-1'; dec.dataset.cartKey=String(key); dec.textContent='−'; dec.setAttribute('aria-label','کم کردن');
      const out = document.createElement('output'); out.textContent=numberFa(line.quantity);
      const inc = document.createElement('button'); inc.type='button'; inc.dataset.sgCartDelta='1'; inc.dataset.cartKey=String(key); inc.textContent='+'; inc.setAttribute('aria-label','افزودن');
      const canIncrease = unsafeAllowed() && orderingEnabled && item.order_available && (!line.snapshot_from_order || Number(line.quantity) < 99);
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
        const tinc=document.createElement('button');tinc.type='button';tinc.dataset.sgTakeawayDelta='1';tinc.dataset.cartKey=String(key);tinc.textContent='+';tinc.setAttribute('aria-label','افزودن تعداد بیرون‌بر');tinc.disabled=!unsafeAllowed()||!orderingEnabled||Number(line.takeaway_quantity||0)>=Number(line.quantity||0);
        controls.append(tdec,tout,tinc);fulfillment.append(label,controls);row.append(fulfillment);
      }
      cartLines.append(row);
    });
  };

  root.addEventListener('click', (event) => {
    const inc = event.target.closest('[data-sg-qty-inc]');
    const dec = event.target.closest('[data-sg-qty-dec]');
    if (inc) { const id=Number(inc.dataset.sgQtyInc); const line=lineFor(id,0); setCartQty(id,(line?.quantity||0)+1,{bundle_choice_item_id:0}); return; }
    if (dec) { const id=Number(dec.dataset.sgQtyDec); const line=lineFor(id,0); setCartQty(id,(line?.quantity||0)-1,{bundle_choice_item_id:0}); return; }
    const cartDelta = event.target.closest('[data-sg-cart-delta]');
    if (cartDelta) { const key=String(cartDelta.dataset.cartKey||'');const line=cart.get(key);if(!line)return;setCartQty(line.id,Number(line.quantity||0)+Number(cartDelta.dataset.sgCartDelta||0),{bundle_choice_item_id:Number(line.bundle_choice_item_id||0)});return; }
    const takeawayDelta = event.target.closest('[data-sg-takeaway-delta]');
    if (takeawayDelta) {
      const key=String(takeawayDelta.dataset.cartKey||''), line=cart.get(key); if(!line)return;
      const beforeDine=Number(line.quantity||0)-Number(line.takeaway_quantity||0);
      line.takeaway_quantity=clampInt(Number(line.takeaway_quantity||0)+Number(takeawayDelta.dataset.sgTakeawayDelta||0),0,line.quantity);
      const afterDine=Number(line.quantity||0)-Number(line.takeaway_quantity||0);
      // If the only remaining unit becomes takeaway, keep a previously entered single-mode note with that unit.
      if(beforeDine>0&&afterDine===0&&line.note&&!line.takeaway_note){line.takeaway_note=line.note;line.note='';}
      cart.set(key,line);saveGuestDraft();renderCart();refreshQuote();return;
    }
  });
  root.addEventListener('input', (event) => {
    const input = event.target.closest('[data-sg-line-note]');
    if (!input) return;
    const key=String(input.dataset.sgLineNote||''), line=cart.get(key);if(!line)return;
    const mode=input.dataset.sgLineNoteMode==='takeaway'?'takeaway':'dine_in',field=mode==='takeaway'?'takeaway_note':'note';
    line[field]=String(input.value||'');cart.set(key,line);saveGuestDraft();
    const noteSummary=input.closest('details.sg-line-note')?.querySelector('summary');
    if(noteSummary){const label=input.getAttribute('aria-label')||'یادداشت این قلم';noteSummary.textContent=String(line[field]||'').trim()?`${label}: ${String(line[field]).trim().slice(0,75)}`:label;}
  });

  const cartDrawer = q('[data-sg-cart-drawer]');
  const openCart = (trigger) => { renderCart(); openLayer(cartDrawer, trigger); refreshQuote(); };
  q('[data-sg-open-cart]')?.addEventListener('click', (event) => openCart(event.currentTarget));
  quickSubmit?.addEventListener('click', (event) => openCart(event.currentTarget));

  const quoteEls = {
    subtotal:q('[data-sg-quote-subtotal]'), subtotalRow:q('[data-sg-quote-subtotal-row]'), discount:q('[data-sg-quote-discount]'), discountRow:q('[data-sg-quote-discount-row]'),
    tax:q('[data-sg-quote-tax]'), taxRow:q('[data-sg-quote-tax-row]'), total:q('[data-sg-quote-total]'), state:q('[data-sg-quote-state]'),
  };
  const refreshQuote = async () => {
    const lines=payloadLines(); if(!lines.length)return;
    const localTotal=cartTotal();if(quoteEls.subtotal)quoteEls.subtotal.textContent=formatMoney(localTotal);if(quoteEls.total)quoteEls.total.textContent=formatMoney(localTotal);if(quoteEls.subtotalRow)quoteEls.subtotalRow.hidden=true;
    if(!unsafeAllowed()||!orderingEnabled){if(quoteEls.state)quoteEls.state.textContent='برای به‌روزرسانی مبلغ و ثبت سفارش، اتصال دوباره لازم است.';return;}
    if(quoteEls.state)quoteEls.state.textContent=endpoints.quote?'در حال تطبیق مبلغ نهایی…':'مبلغ بر اساس قیمت‌های فعلی منو است.';
    if(!endpoints.quote)return;const seq=++quoteSeq;
    try {
      const payload={quote_mode:editingOrder?'update':'create',table_token:tableToken,session_token:sessionToken,device_token:deviceToken,client_token:'',customer_note:customerNote?.value||'',items:lines};
      if(editingOrder){payload.order_code=editingOrder.order_code;payload.expected_signature=editingOrder.edit_signature;}
      const body=apiOk(await postJson(endpoints.quote,payload,10000),'پیش‌نمایش مبلغ در دسترس نیست.');
      if(seq!==quoteSeq)return;const f=body.financial_preview||{};
      quoteEls.subtotal&&(quoteEls.subtotal.textContent=formatMoney(f.subtotal||0));
      quoteEls.discount&&(quoteEls.discount.textContent=`− ${formatMoney(f.discount||0)}`); if(quoteEls.discountRow)quoteEls.discountRow.hidden=!(Number(f.discount)>0);
      quoteEls.tax&&(quoteEls.tax.textContent=formatMoney(f.tax||0)); if(quoteEls.taxRow)quoteEls.taxRow.hidden=!(Number(f.tax)>0);
      if(quoteEls.subtotalRow)quoteEls.subtotalRow.hidden=!(Number(f.discount||0)>0||Number(f.tax||0)>0||Number(f.subtotal??cartTotal())!==Number(f.total??cartTotal()));quoteEls.total&&(quoteEls.total.textContent=formatMoney(f.total??cartTotal())); if(quoteEls.state)quoteEls.state.textContent='مبلغ با وضعیت فعلی حساب محاسبه شد.';
    } catch(error) { if(seq!==quoteSeq)return;if(quoteEls.state)quoteEls.state.textContent=error?.code==='price_changed'?'قیمت منو تغییر کرده است؛ هنگام ثبت می‌توانی مبلغ جدید را تأیید کنی.':(error?.message||'پیش‌نمایش مبلغ در دسترس نیست.'); }
  };
  customerNote?.addEventListener('input', () => { saveGuestDraft();globalThis.clearTimeout(customerNote.__quoteTimer); customerNote.__quoteTimer=globalThis.setTimeout(refreshQuote,300); });

  const detailModal=q('[data-sg-item-modal]'), detailMedia=q('[data-sg-detail-media]'), detailTitle=q('[data-sg-detail-title]'), detailPrice=q('[data-sg-detail-price]'), detailDescription=q('[data-sg-detail-description]'), detailState=q('[data-sg-detail-state]'), detailOptions=q('[data-sg-detail-options]'), detailControls=q('[data-sg-detail-controls]'), detailQty=q('[data-sg-detail-qty]'), detailNoteWrap=q('[data-sg-detail-note-wrap]'), detailNote=q('[data-sg-detail-note]'), detailAdd=q('[data-sg-detail-add]'), suggestions=q('[data-sg-suggestions]');
  const familyMembers = (item) => {
    if(!Number(item?.variant_family_id||0))return [];
    const configured=Array.isArray(item.variant_members)?item.variant_members:[];
    return configured.map((m)=>{const row=itemMap.get(Number(m.item_id));return scheduleVisible(row)?{...row,variant_label:String(m.label||row.variant_label||'')}:null}).filter(Boolean);
  };
  const familyAvailabilityState = (item) => {
    if(!Number(item?.variant_family_id||0))return {available:Boolean(item?.available),order_available:Boolean(item?.order_available),message:String(item?.unavailable_message||'')};
    const members=familyMembers(item);
    const available=members.filter(m=>m.available===true);
    const orderable=available.filter(m=>m.order_available===true&&m.schedule_open===true&&m.schedule_visible===true);
    const message=available.length?(available.find(m=>m.order_available!==true)?.unavailable_message||'این بخش فعلاً سفارش تازه نمی‌پذیرد.'):'فعلاً موجود نیست';
    return {available:available.length>0,order_available:orderable.length>0,message};
  };
  const familyDisplayPrice = (item) => {
    if(!Number(item?.variant_family_id||0))return formatMoney(item?.price);
    const members=familyMembers(item);
    if(!members.length)return '';
    const prices=[];
    for(const member of members){
      if(typeof member.available!=='boolean'||typeof member.order_available!=='boolean'||typeof member.schedule_open!=='boolean'||typeof member.schedule_visible!=='boolean')return '';
      if(member.catalog_available===false||!member.available||!member.order_available||!member.schedule_open||!member.schedule_visible)continue;
      if(!Number.isSafeInteger(member.price)||member.price<0)return '';
      prices.push(member.price);
    }
    if(!prices.length)return '';
    const min=Math.min(...prices),max=Math.max(...prices);
    return min===max?formatMoney(min):numberFa(min)+' تا '+formatMoney(max);
  };
  const refreshFamilyPriceCards = () => {
    qa('[data-sg-family-price]',root).forEach(node=>{
      const item=itemMap.get(Number(node.dataset.sgFamilyPrice||0));
      const value=familyDisplayPrice(item);
      node.textContent=value;
      node.hidden=value==='';
    });
  };
  const bundleChoices = (item) => (Array.isArray(item?.bundle_components)?item.bundle_components:[]).filter((c)=>String(c.mode||'')==='choice');
  const fixedBundleParts = (item) => (Array.isArray(item?.bundle_components)?item.bundle_components:[]).filter((c)=>String(c.mode||'')==='fixed');
  const bundleChoiceName=(item,choice)=>{const row=bundleChoices(item).find(c=>Number(c.item_id)===Number(choice||0));return String(row?.name||'');};
  const fixedBundleDelta=(item)=>(Array.isArray(item?.bundle_components)?item.bundle_components:[]).filter((c)=>String(c.mode||'')==='fixed').reduce((sum,c)=>sum+Number(c.price_delta||0),0);
  // Informational only: compare like-for-like units from the same published
  // guest catalog. Never use these values for a cart, quote or order payload.
  const bundleSavingRows=(item, choiceId=null)=>{
    const validMoney=v=>Number.isSafeInteger(v)&&v>=0;
    if(!item?.is_bundle||item.bundle_comparison_valid!==true||!item.available||item.schedule_open===false||!validMoney(item.comparison_price))return null;
    const parts=item.bundle_components;
    if(!Array.isArray(parts)||!parts.length)return null;
    const fixed=fixedBundleParts(item),choices=bundleChoices(item);
    if(fixed.length+choices.length!==parts.length)return null;
    const eligible=choices.filter(c=>c.available===true&&(!hasOrderContext||c.order_available===true));
    const selected=choices.length?(choiceId===null?eligible:eligible.filter(c=>Number(c.item_id)===Number(choiceId))):[null];
    if(!selected.length)return null;
    const rows=[];
    for(const choice of selected){
      let reference=0n,plus=0n,minus=0n;
      for(const component of choice?[...fixed,choice]:fixed){
        const separate=itemMap.get(Number(component.item_id));
        if(component.available!==true||!separate||separate.is_bundle||!separate.available||separate.schedule_open===false||!validMoney(separate.comparison_price)||!Number.isSafeInteger(component.quantity)||component.quantity<1||!Number.isSafeInteger(component.price_delta))return null;
        reference+=BigInt(separate.comparison_price)*BigInt(component.quantity);
        const delta=BigInt(component.price_delta);if(delta>=0n)plus+=delta;else minus+=delta;
      }
      // Same per-component delta semantics and bounds as BundlePricePolicy.
      const price=BigInt(item.comparison_price)+plus+minus;
      if(reference>9007199254740991n||plus>9007199254740991n||minus< -9007199254740991n||price<0n||price>90071992547409n||reference<=price)return null;
      const saved=reference-price;
      rows.push({reference:Number(reference),price:Number(price),saved:Number(saved),percentTenths:Number(saved*1000n/reference)});
    }
    return rows;
  };
  const itemSavingRows=(item, choiceId=null)=>{
    if(item?.is_bundle)return bundleSavingRows(item,choiceId);
    if(!item?.available||item.schedule_open===false)return null;
    const reference=item.discount_reference_price,price=item.comparison_price;
    if(!Number.isSafeInteger(reference)||!Number.isSafeInteger(price)||price<0||reference<=price)return null;
    const saved=reference-price;
    return [{reference,price,saved,percentTenths:Number(BigInt(saved)*1000n/BigInt(reference))}];
  };
  const menuBundleSavingRows=item=>{
    const members=familyMembers(item);
    if(!members.length)return itemSavingRows(item);
    const eligible=members.filter(m=>m.available&&m.schedule_open!==false);
    if(!eligible.length)return null;
    const rows=eligible.map(m=>itemSavingRows(m));
    return rows.every(Boolean)?rows.flat():null;
  };
  const savingRange=(rows,key)=>[Math.min(...rows.map(r=>r[key])),Math.max(...rows.map(r=>r[key]))];
  const savingMoneyRange=(min,max)=>min===max?formatMoney(min):`${numberFa(min)} تا ${formatMoney(max)}`;
  const savingPriceText=rows=>savingMoneyRange(...savingRange(rows,'price'));
  const savingDisplay=['price','percent','amount','none'].includes(root.dataset.bundleSavingsDisplay)?root.dataset.bundleSavingsDisplay:'price';
  const exactComparison=rows=>{const [r0,r1]=savingRange(rows,'reference'),[p0,p1]=savingRange(rows,'price');return r0===r1&&p0===p1;};
  // One comparison at most, inline with the actual price. An ambiguous reference
  // is never presented as a previous price. Percentages are floored, not inflated.
  const savingNode=(rows)=>{
    if(!rows||savingDisplay==='none')return null;
    const [min,max]=savingRange(rows,'saved'),[lo,hi]=savingRange(rows,'percentTenths');
    let node;
    if(savingDisplay==='price'){
      if(!exactComparison(rows))return null;
      node=document.createElement('s');node.className='sg-bundle-saving sg-bundle-saving-reference';
      node.textContent=numberFa(rows[0].reference);node.setAttribute('aria-label',`خرید جداگانه: ${formatMoney(rows[0].reference)}`);node.title=`خرید جداگانه: ${formatMoney(rows[0].reference)}`;
    }else if(savingDisplay==='percent'){
      if(lo<=0)return null;
      node=document.createElement('span');node.className='sg-bundle-saving';node.textContent=lo===hi?`${numberFa(lo/10)}٪ تخفیف`:`${numberFa(lo/10)}–${numberFa(hi/10)}٪ تخفیف`;
    }else{
      node=document.createElement('span');node.className='sg-bundle-saving';node.textContent=`${savingMoneyRange(min,max)} کمتر`;
    }
    return node;
  };
  const writeSavingPrice=(price,rows,kind,show=true)=>{
    if(!rows)return;
    price.textContent=savingPriceText(rows);
    const node=show?savingNode(rows):null;
    if(!node)return;
    node.setAttribute(`data-sg-bundle-saving-${kind}`,'1');
    const current=document.createElement('span');current.className='sg-bundle-current';current.textContent=price.textContent;
    price.replaceChildren(node,current);price.classList.add('sg-bundle-price');
  };
  const renderCardSaving=(card,item)=>{
    const price=q('.sg-item-meta > strong, .sg-featured-meta > strong, .sg-search-result-copy > b',card);if(!price)return;
    if(price.dataset.sgOriginalPrice!==undefined)price.textContent=price.dataset.sgOriginalPrice;
    price.classList.remove('sg-bundle-price');
    const rows=menuBundleSavingRows(item);if(!rows)return;
    if(price.dataset.sgOriginalPrice===undefined)price.dataset.sgOriginalPrice=price.textContent;
    writeSavingPrice(price,rows,'card');
  };
  const refreshCardSavings=()=>qa('[data-sg-item], [data-sg-featured-item], .sg-search-result-card').forEach(card=>renderCardSaving(card,itemMap.get(Number(card.dataset.itemId))));
  const renderDetailSaving=(item)=>{
    if(!detailPrice)return;
    detailPrice.classList.remove('sg-bundle-price');
    const members=familyMembers(item),selected=members.length?itemMap.get(Number(detailSelectedItemId)):item;
    const rows=selected?itemSavingRows(selected,detailBundleChoiceItemId||null):menuBundleSavingRows(item);
    // In the read-only menu, choices cannot be selected. Show distinct comparisons
    // in the option rows instead of repeating them above the list.
    writeSavingPrice(detailPrice,rows,'detail',hasOrderContext||(!members.length&&!bundleChoices(item).length));
  };
  const renderSuggestions=(item)=>{
    if(!suggestions)return;const ids=Array.isArray(item?.suggested_item_ids)&&item.suggested_item_ids.length?item.suggested_item_ids:(item?.suggested_item_id?[item.suggested_item_id]:[]);suggestions.replaceChildren();
    ids.slice(0,2).forEach((raw)=>{const suggested=itemMap.get(Number(raw));if(!scheduleVisible(suggested)||!familyAvailabilityState(suggested).available)return;const b=document.createElement('button');b.type='button';b.className='sg-suggestion';b.dataset.sgSuggestionItem=String(suggested.id);const price=familyDisplayPrice(suggested);b.textContent=faDigits('کنارش خوبه با '+suggested.name+(price?' · '+price:''));suggestions.append(b);});suggestions.hidden=!suggestions.childElementCount;
  };
  // The purchasable SKU is the selected family member, never the family header.
  // Bundle options, price deltas and availability must all belong to that SKU.
  const detailBundleItem=(item)=>{const members=familyMembers(item);return members.length?(itemMap.get(Number(detailSelectedItemId))||(hasOrderContext?null:item)):item;};
  const renderDetailOptions=(item,resetDraft)=>{
    if(!detailOptions)return;
    detailOptions.replaceChildren();detailOptions.hidden=true;
    const members=familyMembers(item);
    if(!resetDraft&&members.length&&!members.some(m=>Number(m.id)===Number(detailSelectedItemId))){detailSelectedItemId=0;detailBundleChoiceItemId=0;}
    if(resetDraft){
      const remembered=hasOrderContext?detailChoiceMemory.get(Number(item.id)||0):null;
      detailSelectedItemId=members.length?(members.some(m=>Number(m.id)===Number(remembered?.variant||0)&&m.order_available)?Number(remembered.variant):0):Number(item.id||0);
      const selectedBundle=members.length?itemMap.get(Number(detailSelectedItemId)):item;
      const availableChoices=bundleChoices(selectedBundle);
      detailBundleChoiceItemId=availableChoices.some(c=>Number(c.item_id)===Number(remembered?.bundle||0)&&c.order_available)?Number(remembered.bundle):0;
    }
    const activeBundle=detailBundleItem(item),choices=bundleChoices(activeBundle),fixedParts=fixedBundleParts(activeBundle);
    if(members.length){
      detailOptions.hidden=false;
      const title=document.createElement('strong');title.textContent=hasOrderContext?'اندازه / نوع را انتخاب کن':'اندازه‌ها و قیمت‌ها';detailOptions.append(title);
      const row=document.createElement('div');row.className='sg-detail-option-row'+(hasOrderContext?'':' sg-detail-option-row--static');
      members.forEach((member)=>{
        const option=document.createElement(hasOrderContext?'button':'div');option.className='sg-detail-option'+(hasOrderContext?'':' sg-detail-option--static');
        if(hasOrderContext){option.type='button';option.disabled=!member.order_available;option.dataset.sgVariantItem=String(member.id);}
        const copy=document.createElement('span');copy.className='sg-detail-option-copy';
        const name=document.createElement('span');name.textContent=faDigits(member.variant_label||member.name);copy.append(name);
        if(member.available===false||(hasOrderContext&&!member.order_available)){const state=document.createElement('small');state.className='sg-detail-option-status';state.textContent=member.available===false?'ناموجود':'فعلاً قابل سفارش نیست';copy.append(state);}
        const price=document.createElement('small');price.textContent=formatMoney(member.price);
        option.append(copy,price);if(!hasOrderContext){const saving=itemSavingRows(member);if(saving)writeSavingPrice(price,saving,'option');}if(hasOrderContext&&Number(detailSelectedItemId)===Number(member.id))option.classList.add('is-selected');row.append(option);
      });detailOptions.append(row);
    }
    if(fixedParts.length){
      detailOptions.hidden=false;const heading=document.createElement('strong');heading.textContent='این ترکیب شامل';detailOptions.append(heading);
      const row=document.createElement('div');row.className='sg-bundle-fixed-list';
      for(const part of fixedParts){const line=document.createElement('div');line.className='sg-bundle-fixed-part';
        const name=document.createElement('span');name.textContent=faDigits(`${part.name||'جزء ترکیب'}${Number(part.quantity||1)>1?' × '+numberFa(part.quantity):''}`);line.append(name);
        if(Number(part.price_delta||0)!==0){const price=document.createElement('small');price.textContent=`تغییر قیمت: ${formatMoney(Math.abs(Number(part.price_delta)))}`;line.append(price);}
        row.append(line);
      }detailOptions.append(row);
    }
    if(activeBundle?.is_bundle&&choices.length){
      detailOptions.hidden=false;const title=document.createElement('strong');title.textContent=hasOrderContext?(activeBundle.bundle_choice_label||'یک انتخاب'):(activeBundle.bundle_choice_label||'مدل‌ها و قیمت‌ها');detailOptions.append(title);
      const row=document.createElement('div');row.className='sg-detail-option-row'+(hasOrderContext?'':' sg-detail-option-row--static');
      choices.forEach((choice)=>{
        const option=document.createElement(hasOrderContext?'button':'div');option.className='sg-detail-option'+(hasOrderContext?'':' sg-detail-option--static');
        const final=Number(activeBundle.base_price??activeBundle.price??0)+fixedBundleDelta(activeBundle)+Number(choice.price_delta||0);
        if(hasOrderContext){option.type='button';option.disabled=!choice.order_available;option.dataset.sgBundleChoice=String(choice.item_id);option.dataset.finalPrice=String(final);}
        const name=document.createElement('span');name.textContent=faDigits(choice.name||'مدل');const price=document.createElement('small');price.textContent=formatMoney(final);
        option.append(name,price);if(!hasOrderContext&&(!members.length||detailSelectedItemId)){const saving=bundleSavingRows(activeBundle,Number(choice.item_id));if(saving)writeSavingPrice(price,saving,'option');}if(hasOrderContext&&Number(detailBundleChoiceItemId)===Number(choice.item_id))option.classList.add('is-selected');row.append(option);
      });detailOptions.append(row);
    }
    const selectedChoice=choices.find(c=>Number(c.item_id)===Number(detailBundleChoiceItemId||0));
    detailDraftUnitPrice=Number(activeBundle?.base_price??activeBundle?.price??0)+fixedBundleDelta(activeBundle)+Number(selectedChoice?.price_delta||0);
  };
  const renderDetail = (id, resetDraft = true) => {
    const item=itemMap.get(Number(id));if(!scheduleVisible(item))return false;currentDetailId=Number(id);if(resetDraft)detailDraftQty=Math.max(1,Number(lineFor(id)?.quantity||1));renderDetailOptions(item,resetDraft);
    if(resetDraft&&detailSelectedItemId>0&&familyMembers(item).length)detailDraftQty=Math.max(1,Number(lineFor(detailSelectedItemId,0)?.quantity||1));
    const members=familyMembers(item),selected=members.length?itemMap.get(Number(detailSelectedItemId)):item;const displayName=members.length?(item.variant_family_name||item.name):item.name;const displayDescription=members.length?(item.variant_family_description||item.description):item.description;
    if(detailMedia){detailMedia.replaceChildren();const mediaItem=selected||item;detailModal?.querySelector('.sg-item-detail-card')?.classList.toggle('sg-item-detail-card--no-media',!mediaItem.image);if(mediaItem.image){const img=document.createElement('img');img.src=mediaItem.image;img.alt=mediaItem.image_alt||displayName||'';if(mediaItem.image_focal){const x=Math.round(Math.max(0,Math.min(1,Number(mediaItem.image_focal.x??.5)))*100),y=Math.round(Math.max(0,Math.min(1,Number(mediaItem.image_focal.y??.5)))*100);img.classList.add(`sg-focal-x-${x}`,`sg-focal-y-${y}`);}const zoom=document.createElement('button');zoom.type='button';zoom.className='sg-detail-image-zoom';zoom.dataset.sgImageZoom='';zoom.setAttribute('aria-label','نمایش کامل تصویر '+String(displayName||''));zoom.append(img);const hint=document.createElement('span');hint.className='sg-detail-image-zoom-hint';hint.textContent='نمایش کامل تصویر';zoom.append(hint);zoom.addEventListener('click',()=>openImageViewer(img.currentSrc||img.src,img.alt,zoom));img.addEventListener('error',()=>{if(zoom.isConnected)zoom.replaceWith(mediaPlaceholder());},{once:true});detailMedia.append(zoom);}else detailMedia.append(mediaPlaceholder());}
    detailTitle&&(detailTitle.textContent=faDigits(displayName||'آیتم منو'));if(detailPrice){const needsVariantSelection=members.length>0&&!detailSelectedItemId;detailPrice.hidden=needsVariantSelection;detailPrice.textContent=needsVariantSelection?'':formatMoney(detailDraftUnitPrice??item.price);}detailDescription&&(detailDescription.textContent=faDigits(displayDescription||''));detailQty&&(detailQty.textContent=numberFa(detailDraftQty));
    const selectedItem=members.length?itemMap.get(Number(detailSelectedItemId)):item;const selectedBundle=detailBundleItem(item),choices=bundleChoices(selectedBundle),choiceRequired=Boolean(selectedBundle?.is_bundle&&choices.length);const selectedChoice=choices.find(c=>Number(c.item_id)===Number(detailBundleChoiceItemId||0));const selectionReady=(!members.length||detailSelectedItemId>0)&&(!choiceRequired||Boolean(selectedChoice?.order_available));const canAdd=hasOrderContext&&unsafeAllowed()&&orderingEnabled&&selectionReady&&Boolean((selectedItem||item).order_available);
    if(detailControls)detailControls.hidden=!hasOrderContext;const detailFooter=q('.sg-item-detail-footer',detailModal);if(detailFooter)detailFooter.hidden=!hasOrderContext;if(detailAdd){const existingLine=lineFor(detailSelectedItemId||item.id,item.is_bundle?detailBundleChoiceItemId:0);detailAdd.hidden=!hasOrderContext;detailAdd.disabled=!canAdd;detailAdd.textContent=members.length&&!detailSelectedItemId?'ابتدا یک گزینه انتخاب کن':(choiceRequired&&!detailBundleChoiceItemId?'ابتدا یک گزینه انتخاب کن':(existingLine?'به‌روزرسانی سبد':'افزودن به سفارش'));}
    if(detailNoteWrap)detailNoteWrap.hidden=!hasOrderContext||!selectionReady;if(detailNote){const noteKey=cartLineKey(detailSelectedItemId||item.id,item.is_bundle?detailBundleChoiceItemId:0);if(resetDraft||detailNote.dataset.sgDraftNoteKey!==noteKey){const existing=lineFor(detailSelectedItemId||item.id,item.is_bundle?detailBundleChoiceItemId:0);detailNote.value=existing?.note||'';detailNote.dataset.sgDraftNoteKey=noteKey;}}
    if(detailState){detailState.textContent=!hasOrderContext?(item.available?'':'این آیتم فعلاً ناموجود است.'):(!item.available?'این آیتم فعلاً ناموجود است.':(!selectionReady?'انتخاب یکی از گزینه‌ها الزامی است.':(!((selectedItem||item).order_available)?((selectedItem||item).unavailable_message||'این بخش فعلاً سفارش تازه نمی‌پذیرد.') : '')));detailState.hidden=detailState.textContent==='';}
    renderDetailSaving(item);
    renderSuggestions(selectedItem||item);
    return true;
  };
  root.addEventListener('click',(event)=>{const opener=event.target.closest('[data-sg-open-detail]');if(!opener)return;event.preventDefault();event.stopPropagation();if(renderDetail(Number(opener.dataset.sgOpenDetail)))openLayer(detailModal,opener);});
  detailOptions?.addEventListener('click',(event)=>{if(!hasOrderContext)return;const variant=event.target.closest('[data-sg-variant-item]');if(variant){detailSelectedItemId=Number(variant.dataset.sgVariantItem||0);detailBundleChoiceItemId=0;detailChoiceMemory.set(Number(currentDetailId),{variant:detailSelectedItemId,bundle:0});detailDraftQty=Math.max(1,Number(lineFor(detailSelectedItemId,0)?.quantity||1));renderDetail(currentDetailId,false);return;}const choice=event.target.closest('[data-sg-bundle-choice]');if(choice&&!choice.disabled){detailBundleChoiceItemId=Number(choice.dataset.sgBundleChoice||0);detailChoiceMemory.set(Number(currentDetailId),{variant:detailSelectedItemId,bundle:detailBundleChoiceItemId});detailDraftQty=Math.max(1,Number(lineFor(currentDetailId,detailBundleChoiceItemId)?.quantity||1));detailDraftUnitPrice=Number(choice.dataset.finalPrice||0);renderDetail(currentDetailId,false);}});
  q('[data-sg-detail-inc]')?.addEventListener('click',()=>{if(!hasOrderContext)return;detailDraftQty=clampInt(detailDraftQty+1,1,99);detailQty&&(detailQty.textContent=numberFa(detailDraftQty));});
  q('[data-sg-detail-dec]')?.addEventListener('click',()=>{if(!hasOrderContext)return;detailDraftQty=clampInt(detailDraftQty-1,1,99);detailQty&&(detailQty.textContent=numberFa(detailDraftQty));});
  detailAdd?.addEventListener('click',()=>{if(!hasOrderContext||detailAdd.disabled)return;const rootItem=itemMap.get(Number(currentDetailId));if(!rootItem||familyMembers(rootItem).length&&!detailSelectedItemId)return;const id=detailSelectedItemId||Number(rootItem.id);if(!id)return;setCartQty(id,detailDraftQty,{note:detailNote?.value||lineFor(id,detailBundleItem(rootItem)?.is_bundle?detailBundleChoiceItemId:0)?.note||'',bundle_choice_item_id:detailBundleItem(rootItem)?.is_bundle?detailBundleChoiceItemId:0,unit_price:detailDraftUnitPrice??itemMap.get(id)?.price??0});closeLayer();});
  detailNote?.addEventListener('keydown',(event)=>{
    if(event.key!=='Enter'||event.isComposing)return;
    event.preventDefault();event.stopPropagation();
    if(!hasOrderContext)return;
    if(!detailAdd||detailAdd.disabled){toast('ابتدا اندازه یا مدل را انتخاب کن.',true);return;}
    detailAdd.click();
  });
  root.addEventListener('keydown',(event)=>{
    if(event.key!=='Enter'||event.isComposing||!event.target.matches?.('[data-sg-line-note]'))return;
    event.preventDefault();event.stopPropagation();
    event.target.blur(); // the input handler has already saved the note
  });
  suggestions?.addEventListener('click',(event)=>{const b=event.target.closest('[data-sg-suggestion-item]');const id=Number(b?.dataset.sgSuggestionItem||0);if(!id)return;const suggested=itemMap.get(id);if(!scheduleVisible(suggested))return;const needsChoice=Boolean(familyMembers(suggested).length||(suggested.is_bundle&&bundleChoices(suggested).length));if(!hasOrderContext||needsChoice){if(renderDetail(id))openLayer(detailModal,b);return;}setCartQty(id,(lineFor(id)?.quantity||0)+1);});

  const trackerKey = tableToken ? `sokna.guest.latest-order.${tableToken}` : '';
  const saveTracker=(value)=>{if(!trackerKey)return;try{value?sessionStorage.setItem(trackerKey,JSON.stringify(value)):sessionStorage.removeItem(trackerKey);}catch(_){}};
  const loadTracker=()=>{if(!trackerKey)return null;try{return JSON.parse(sessionStorage.getItem(trackerKey)||'null')}catch(_){return null}};
  const orderTokenKey = tableToken ? `sokna.guest.pending-order.${tableToken}` : '';
  const pendingSubmissionKey = tableToken ? `sokna.guest.submission.${tableToken}` : '';
  const pendingSubmissionMaxAgeMs = 24*60*60*1000;
  const preparedSubmissionMaxAgeMs = 15*60*1000;
  const savePendingSubmission=(value)=>{if(!pendingSubmissionKey)return false;const encoded=value?JSON.stringify(value):'';try{if(value){localStorage.setItem(pendingSubmissionKey,encoded);}else{localStorage.removeItem(pendingSubmissionKey);}try{sessionStorage.removeItem(pendingSubmissionKey);}catch(_){}return true;}catch(_){try{value?sessionStorage.setItem(pendingSubmissionKey,encoded):sessionStorage.removeItem(pendingSubmissionKey);return true;}catch(__){return false;}}};
  const loadPendingSubmission=()=>{if(!pendingSubmissionKey)return null;let value=null;try{value=JSON.parse(localStorage.getItem(pendingSubmissionKey)||'null');if(!value){value=JSON.parse(sessionStorage.getItem(pendingSubmissionKey)||'null');if(value){try{localStorage.setItem(pendingSubmissionKey,JSON.stringify(value));}catch(_){}}}}catch(_){try{value=JSON.parse(sessionStorage.getItem(pendingSubmissionKey)||'null')}catch(__){value=null}}if(!value||typeof value!=='object')return null;const requestId=String(value.request_id||''),clientToken=String(value.client_token||''),createdAt=Number(value.created_at||0),traceId=/^skt1-[a-f0-9]{32}$/.test(String(value.trace_id||''))?String(value.trace_id):'',stage=String(value.stage||'accepted')==='prepared'?'prepared':'accepted',intent=value.intent&&typeof value.intent==='object'?value.intent:null,replayAttempts=Math.max(0,Math.trunc(Number(value.replay_attempts||0)));const maxAge=stage==='prepared'?preparedSubmissionMaxAgeMs:pendingSubmissionMaxAgeMs;if(!clientToken||!Number.isFinite(createdAt)||createdAt<=0||Date.now()-createdAt>maxAge||(stage==='accepted'&&!requestId)){savePendingSubmission(null);return null;}return {v:2,request_id:requestId,client_token:clientToken,created_at:createdAt,trace_id:traceId,stage,intent,replay_attempts:replayAttempts};};
  const preparePendingSubmission=(clientToken,lines)=>{const intent={session_token:String(sessionToken||''),device_token:String(deviceToken||''),customer_note:String(customerNote?.value||''),items:JSON.parse(JSON.stringify(lines||[]))};const pending={v:2,request_id:'',client_token:String(clientToken||''),created_at:Date.now(),trace_id:'',stage:'prepared',intent,replay_attempts:0};if(!pending.client_token||!savePendingSubmission(pending)){const error=new Error('برای جلوگیری از ثبت تکراری، امکان ذخیره وضعیت ارسال روی این دستگاه وجود ندارد.');error.code='recovery_storage_unavailable';throw error;}return pending;};
  const markPendingAccepted=(pending,body)=>{const requestId=String(body?.request_id||pending?.request_id||''),traceId=/^skt1-[a-f0-9]{32}$/.test(String(body?.trace_id||''))?String(body.trace_id):String(pending?.trace_id||'');if(!requestId)return pending;const next={v:2,request_id:requestId,client_token:String(body?.client_token||pending?.client_token||''),created_at:Number(pending?.created_at||Date.now()),trace_id:traceId,stage:'accepted',intent:null,replay_attempts:Number(pending?.replay_attempts||0)};savePendingSubmission(next);return next;};
  const successModal=q('[data-sg-success-modal]'),successCode=q('[data-sg-success-code]'),successMessage=q('[data-sg-success-message]'),successProgress=q('[data-sg-success-progress]'),successLive=q('[data-sg-order-live-status]');

  const pendingMutationKey=tableToken?`sokna.guest.order-mutation.v1.${tableToken}`:'';
  const pendingMutationMaxAgeMs=2*60*60*1000;
  let pendingMutationRecoveryRunning=false,pendingMutationRecoveryTimer=0;
  const savePendingMutation=(value)=>{if(!pendingMutationKey)return false;const encoded=value?JSON.stringify(value):'';try{value?localStorage.setItem(pendingMutationKey,encoded):localStorage.removeItem(pendingMutationKey);try{sessionStorage.removeItem(pendingMutationKey);}catch(_){}return true;}catch(_){try{value?sessionStorage.setItem(pendingMutationKey,encoded):sessionStorage.removeItem(pendingMutationKey);return true;}catch(__){return false;}}};
  const loadPendingMutation=()=>{if(!pendingMutationKey)return null;let value=null;try{value=JSON.parse(localStorage.getItem(pendingMutationKey)||'null');if(!value){value=JSON.parse(sessionStorage.getItem(pendingMutationKey)||'null');if(value){try{localStorage.setItem(pendingMutationKey,JSON.stringify(value));}catch(_){}}}}catch(_){try{value=JSON.parse(sessionStorage.getItem(pendingMutationKey)||'null')}catch(__){value=null}}if(!value||typeof value!=='object')return null;const valid=value.v===1&&['update','cancel'].includes(String(value.action||''))&&value.payload&&typeof value.payload==='object'&&String(value.table_token||'')===String(tableToken)&&String(value.device_token||'')===String(deviceToken)&&Number(value.expires_at||0)>Date.now();if(!valid){savePendingMutation(null);return null;}return value;};
  const preparePendingMutation=(action,payload)=>{const now=Date.now(),value={v:1,action,table_token:String(tableToken),device_token:String(deviceToken),created_at:now,expires_at:now+pendingMutationMaxAgeMs,payload};if(!savePendingMutation(value))throw new Error('بازیابی امن این تغییر در مرورگر ذخیره نشد؛ دوباره تلاش کن.');return value;};
  const setMutationButtonsDisabled=(disabled)=>{qa('[data-sg-edit-order],[data-sg-cancel-order]').forEach(button=>{button.disabled=disabled||!unsafeAllowed();});};
  const schedulePendingMutationRecovery=(delay=1600)=>{if(pendingMutationRecoveryTimer)globalThis.clearTimeout(pendingMutationRecoveryTimer);pendingMutationRecoveryTimer=globalThis.setTimeout(()=>{pendingMutationRecoveryTimer=0;recoverPendingMutation().catch(()=>{});},delay);};
  const recoverPendingMutation=async()=>{const pending=loadPendingMutation();if(!pending||pendingMutationRecoveryRunning||document.hidden||!unsafeAllowed()||!endpoints.orders)return false;pendingMutationRecoveryRunning=true;setMutationButtonsDisabled(true);try{const body=apiOk(await postJson(endpoints.orders,pending.payload,pending.action==='cancel'?12000:15000),pending.action==='cancel'?'لغو سفارش انجام نشد.':'ذخیره تغییرات سفارش انجام نشد.');savePendingMutation(null);clearGuestDraft();editingOrder=null;cart.clear();if(customerNote)customerNote.value='';renderCart();toast(pending.action==='cancel'?(body.status==='unchanged'?'وضعیت سفارش تازه شد.':'سفارش لغو شد.'):'تغییرات سفارش ثبت شد.');await refreshContext();await refreshOrders(false);return true;}catch(error){if(definitiveClientFailure(error)){savePendingMutation(null);if(error?.code==='order_changed'||error?.code==='pending_order_exists'){clearGuestDraft();editingOrder=null;cart.clear();if(customerNote)customerNote.value='';renderCart();await refreshOrders(false);toast('وضعیت سفارش از کافه تازه شد؛ قبل از تغییر دوباره آن را بررسی کن.');return true;}toast(error?.message||(pending.action==='cancel'?'لغو سفارش انجام نشد.':'ذخیره تغییرات سفارش انجام نشد.'),true);return false;}schedulePendingMutationRecovery(3500);return false;}finally{pendingMutationRecoveryRunning=false;const stillPending=Boolean(loadPendingMutation());setMutationButtonsDisabled(stillPending);if(submit&&!stillPending)submit.dataset.busy='0';renderCart();}};

  // Append only the new selections to an existing pending order. Never serialize
  // or rewrite its original lines: historical prices, notes and tax snapshots
  // are authoritative in Local. Local locks the order and verifies its signature.
  const pendingMergePayload=(order, additions)=>{
    if(!order||!String(order.edit_signature||'')||!String(order.order_code||''))throw new Error('سفارش قبلی برای افزودن اقلام آماده نیست.');
    const old=Array.isArray(order.items)?order.items:[];
    const lines=Array.isArray(additions)?additions.map(line=>({...line})):[];
    const allQty=[...old,...lines].reduce((sum,line)=>sum+Number(line.quantity||0),0);
    if(!lines.length||old.length+lines.length>30||allQty>100||[...old,...lines].some(line=>!Number.isSafeInteger(Number(line.id))||Number(line.id)<1||!Number.isSafeInteger(Number(line.quantity))||Number(line.quantity)<1||Number(line.quantity)>50)){
      throw new Error('جمع سفارش از ظرفیت مجاز بیشتر است یا اقلام نامعتبرند؛ سفارش قبلی را بررسی کن.');
    }
    const previous=String(order.customer_note||'').trim(),extra=String(customerNote?.value||'').trim();
    const note=previous&&extra&&previous!==extra?[previous,extra].join(' | '):previous||extra;
    if(note.length>1000)throw new Error('یادداشت سفارش از حد مجاز بیشتر است.');
    return {action:'append',append_only:true,table_token:tableToken,session_token:sessionToken,device_token:deviceToken,order_code:String(order.order_code),expected_signature:String(order.edit_signature),customer_note:note,items:lines};
  };
  // A definitive price-conflict is *not* an order receipt. Before any new
  // mutation, collect all current prices through read-only Local quotes and
  // require the guest to approve the new amount; keep the cart if declined.
  const priceRecoverySignature=()=>JSON.stringify({session_token:sessionToken,editing_order:editingOrder?.order_code||'',cart:Array.from(cart.entries()).map(([key,line])=>[key,line.id,line.quantity,line.takeaway_quantity,line.note,line.takeaway_note,line.bundle_choice_item_id,line.unit_price])});
  const resolveCartPriceConflict=async(initialError)=>{
    if(initialError?.code!=='price_changed'||editingOrder||!endpoints.quote||!unsafeAllowed()||loadPendingMutation()||loadPendingSubmission())return 'unavailable';
    const before=priceRecoverySignature(),lines=payloadLines().map(line=>({...line}));
    if(!lines.length)return 'unavailable';
    const replacements=new Map();let conflict=initialError,preview=null;
    // A read-only quote can discover another changed line; never probe forever.
    for(let attempt=0;attempt<=cart.size;attempt++){
      if(conflict){
        const details=conflict?.body?.details||{};
        const itemId=Number(details.item_id),price=Number(details.current_price);
        if(!Number.isSafeInteger(itemId)||itemId<1||!Number.isSafeInteger(price)||price<0)return 'unavailable';
        const possible=Array.from(cart.entries()).filter(([,line])=>Number(line.id)===itemId);
        const specified=Object.prototype.hasOwnProperty.call(details,'bundle_choice_item_id');
        const choiceId=Number(details.bundle_choice_item_id||0);
        const matching=specified?possible.filter(([,line])=>Number(line.bundle_choice_item_id||0)===choiceId):possible;
        // Older Local releases do not include the choice id. Reprice only
        // when the choice can be determined unambiguously.
        const unique=new Set(matching.map(([,line])=>Number(line.bundle_choice_item_id||0)));
        if(matching.length!==1||unique.size!==1)return 'unavailable';
        const [cartKey,line]=matching[0],key=`${itemId}|${Number(line.bundle_choice_item_id||0)}`;
        if(replacements.has(key)||price===Number(line.unit_price))return 'unavailable';
        replacements.set(key,{cartKey,itemId,choiceId:Number(line.bundle_choice_item_id||0),price,name:String(itemMap.get(itemId)?.name||'آیتم')});
        lines.forEach(row=>{if(Number(row.id)===itemId&&Number(row.bundle_choice_item_id||0)===Number(line.bundle_choice_item_id||0))row.expected_price=price;});
      }
      if(!endpoints.quote||!unsafeAllowed()||before!==priceRecoverySignature())return 'unavailable';
      try{
        const body=apiOk(await postJson(endpoints.quote,{quote_mode:'create',table_token:tableToken,session_token:sessionToken,device_token:deviceToken,client_token:'',customer_note:customerNote?.value||'',items:lines},10000),'مبلغ جدید سفارش دریافت نشد.');
        preview=body.financial_preview;break;
      }catch(error){if(error?.code!=='price_changed'||!definitiveClientFailure(error))return 'unavailable';conflict=error;}
    }
    if(!preview||!Number.isSafeInteger(Number(preview.total))||Number(preview.total)<0||!replacements.size)return 'unavailable';
    const names=Array.from(replacements.values()).map(x=>x.name).slice(0,3).join('، ');
    const accepted=await guestConfirm('تأیید مبلغ جدید سفارش',`قیمت ${names} به‌روز شده است. جمع نهایی سفارش ${formatMoney(preview.total)} است. با این مبلغ ثبت کنیم؟`,{confirmLabel:'تأیید مبلغ و ثبت سفارش'});
    if(!accepted){if(orderMessage){orderMessage.classList.remove('is-error');orderMessage.textContent='سبد حفظ شد؛ می‌توانی مبلغ جدید را بررسی و دوباره ثبت کنی.';}return 'declined';}
    if(!unsafeAllowed()||before!==priceRecoverySignature()||loadPendingMutation()||loadPendingSubmission())return 'unavailable';
    for(const x of replacements.values()){
      const line=cart.get(x.cartKey);
      if(!line||Number(line.id)!==x.itemId||Number(line.bundle_choice_item_id||0)!==x.choiceId)return 'unavailable';
    }
    for(const x of replacements.values())cart.get(x.cartKey).unit_price=x.price;
    saveGuestDraft();renderCart();return 'accepted';
  };
  const submitOrder = async (priceRetry=false) => {
    const lines=payloadLines();if(cartHasClosedNewLines()){toast('زمان سرو بعضی اقلام پایان یافته است؛ ابتدا سبد را بررسی کن.',true);return;}if(!lines.length||!unsafeAllowed()||!orderingEnabled||loadPendingSubmission()||loadPendingMutation())return;
    let keepBusy=false, submittedAsCreate=false;
    if(submit){submit.dataset.busy='1';submit.disabled=true;} if(orderMessage){orderMessage.classList.remove('is-error');orderMessage.textContent=editingOrder?'در حال ذخیره تغییرات…':'در حال ارسال سفارش…';}
    try {
      let body;let autoMerged=false;
      const existingOrders=!editingOrder?await refreshOrders(false):[];
      const pending=!editingOrder?existingOrders.find(o=>['pending_approval','new'].includes(String(o.status||''))&&o.can_edit&&String(o.edit_signature||'')):null;
      if(pending){
        const payload=pendingMergePayload(pending,lines);
        preparePendingMutation('update',payload);
        try{body=apiOk(await postJson(endpoints.orders,payload,15000),'افزودن اقلام به سفارش انجام نشد.');savePendingMutation(null);autoMerged=true;}
        catch(error){if(definitiveClientFailure(error)){savePendingMutation(null);throw error;}keepBusy=true;closeLayer();toast('نتیجه افزودن اقلام در حال بازیابی است؛ سفارش را دوباره نفرست.');schedulePendingMutationRecovery();return;}
      }else if(editingOrder){
        const payload={action:'update',table_token:tableToken,session_token:sessionToken,device_token:deviceToken,order_code:editingOrder.order_code,expected_signature:editingOrder.edit_signature,customer_note:customerNote?.value||'',items:lines};
        preparePendingMutation('update',payload);
        try{body=apiOk(await postJson(endpoints.orders,payload,15000),'ذخیره تغییرات سفارش انجام نشد.');savePendingMutation(null);}catch(error){if(definitiveClientFailure(error)){savePendingMutation(null);throw error;}keepBusy=true;closeLayer();if(orderMessage)orderMessage.textContent='نتیجه ذخیره تغییرات در حال بازیابی است؛ تغییر را دوباره نفرست.';toast('وضعیت تغییر سفارش در حال بازیابی است.');schedulePendingMutationRecovery();return;}
      }else{
        submittedAsCreate=true;
        const clientToken=randomToken();
        const prepared=preparePendingSubmission(clientToken,lines);
        try{
          body=apiOk(await postJson(endpoints.order,{table_token:tableToken,session_token:prepared.intent.session_token,device_token:prepared.intent.device_token,client_token:clientToken,customer_note:prepared.intent.customer_note,items:prepared.intent.items},5000),'ارسال سفارش انجام نشد.');
        }catch(error){
          if(definitiveClientFailure(error)){savePendingSubmission(null);throw error;}
          keepBusy=true;closeLayer();if(successCode)successCode.textContent='در حال بازیابی';applySuccessStatus('submitting');if(successModal)openLayer(successModal,submit);if(orderMessage)orderMessage.textContent='نتیجه ارسال در حال بازیابی است؛ سفارش را دوباره ارسال نکن.';if(!successModal)toast('وضعیت ارسال در حال بررسی است.');startSubmissionTracking();return;
        }
        if(body.terminal===false&&body.request_id&&!isBusinessCommittedResponse(body)){
          keepBusy=true;markPendingAccepted(prepared,body);
          closeLayer();if(successCode)successCode.textContent='در حال ارسال';applySuccessStatus('submitting');if(successModal)openLayer(successModal,submit);if(orderMessage)orderMessage.textContent='سفارش ارسال شد؛ نتیجه در حال ثبت است.';if(!successModal)toast('سفارش ارسال شد.');startSubmissionTracking();return;
        }
        if(isBusinessCommittedResponse(body)){
          keepBusy=await finishPendingSubmission(body);
          return;
        }
        savePendingSubmission(null);clearGuestDraft();clearOperationToken(orderTokenKey);
        saveTracker({order_code:body.order_code,client_token:body.client_token||clientToken,order_number:body.order_number||0,status:body.status||'new'});
      }
      const wasEditing=Boolean(editingOrder||autoMerged);clearGuestDraft();const msg=autoMerged?'اقلام جدید به سفارش منتظر تأیید اضافه شد.':wasEditing?'تغییرات سفارش ذخیره شد.':(body.status==='pending_approval'?'سفارش ثبت شد؛ منتظر تأیید حضور هستیم.':'سفارش با موفقیت ثبت شد.');
      editingOrder=null;cart.clear();if(customerNote)customerNote.value='';renderCart();closeLayer();if(wasEditing)toast(msg);if(orderMessage)orderMessage.textContent=msg;
      if(!wasEditing&&successModal){if(successCode)successCode.textContent=body.order_number?`سفارش ${numberFa(body.order_number)}`:(body.order_code?`کد ${body.order_code}`:'');applySuccessStatus(body.status||'new');openLayer(successModal,submit);metric('order_success',{status:String(body.status||'')});}
      await refreshContext();await refreshOrders(false);startOrderTracking();
    } catch(error) {
      if(!priceRetry&&submittedAsCreate&&definitiveClientFailure(error)&&error?.code==='price_changed'){
        const resolution=await resolveCartPriceConflict(error);
        if(resolution==='accepted'){
          if(orderMessage){orderMessage.classList.remove('is-error');orderMessage.textContent='قیمت‌ها تأیید شدند؛ سفارش با مبلغ جدید در حال ثبت است.';}
          globalThis.setTimeout(()=>submitOrder(true),0);return;
        }
        if(resolution==='declined')return;
      }
      const msg=error?.message||'ثبت سفارش انجام نشد.';if(orderMessage){orderMessage.classList.add('is-error');orderMessage.textContent=msg;}toast(msg,true);
      if(error?.code==='pending_order_exists'){closeLayer();await refreshOrders(true);}
      if(error?.code==='order_changed'){clearGuestDraft();editingOrder=null;cart.clear();if(customerNote)customerNote.value='';renderCart();await refreshOrders(true);}
    } finally {if(submit&&!keepBusy)submit.dataset.busy='0';renderCart();}
  };
  submit?.addEventListener('click',submitOrder);

  const ordersModal=q('[data-sg-orders-modal]'), ordersList=q('[data-sg-orders-list]'), ordersState=q('[data-sg-orders-state]'), ordersBadge=q('[data-sg-orders-badge]'), ordersBar=q('[data-sg-recent-orders]');
  const ordersLiveTitle=q('[data-sg-order-live-title]'), ordersLiveBody=q('[data-sg-order-live-body]'), orderProgressSteps=qa('[data-sg-order-step]'), ordersAction=q('[data-sg-orders-action]'), confirmationState=q('.sg-action-state.is-waiting');
  const terminalOrderStatuses=new Set(['cancelled','completed','session_closed']);
  const activeOrderPresentation=(order)=>{
    const status=String(order?.status||'');
    if(status==='pending_approval')return {stage:1,title:'سفارش در انتظار تأیید',body:'کافه سفارش را بررسی می‌کند.'};
    if(status==='new')return {stage:1,title:'سفارش در انتظار تأیید',body:'کافه سفارش را بررسی می‌کند.'};
    if(status==='accounted')return {stage:3,title:'سفارش تأیید شد',body:'سفارش شما تأیید شده و در حال آماده‌سازی است.'};
    const label=String(order?.status_label||'').trim();
    return {stage:2,title:label?`وضعیت سفارش: ${label}`:'سفارش فعال است',body:'آخرین وضعیت سفارش از کافه دریافت شده است.'};
  };
  let ordersReadGeneration=0;
  const refreshOrders = async (open = false) => {
    if(!tableToken||!endpoints.orders)return [];
    const generation=++ordersReadGeneration,requestSession=sessionToken,tracker=loadTracker();
    const knownCode=tracker&&!terminalOrderStatuses.has(String(tracker.status||''))?String(tracker.order_code||''):'';
    const stillCurrent=()=>{const current=loadTracker(),currentCode=current&&!terminalOrderStatuses.has(String(current.status||''))?String(current.order_code||''):'';return generation===ordersReadGeneration&&sessionToken===requestSession&&currentCode===knownCode;};
    if(ordersState)ordersState.textContent='در حال دریافت سفارش‌ها…';
    try{
      const body=apiOk(await postJson(endpoints.orders,{action:'list',table_token:tableToken,session_token:requestSession,device_token:deviceToken,known_order_code:knownCode},10000),'فهرست سفارش‌ها دریافت نشد.');
      if(!stillCurrent())return [];
      const orders=uniqueVisibleOrders(body.orders);renderOrders(orders);if(ordersState)ordersState.textContent=orders.length?'':'هنوز سفارشی از این دستگاه ثبت نشده است.';if(open)openLayer(ordersModal,q('[data-sg-open-orders]'));return orders;
    }catch(error){if(!stillCurrent())return [];if(ordersState)ordersState.textContent=error?.message||'فهرست سفارش‌ها دریافت نشد.';if(open)openLayer(ordersModal,q('[data-sg-open-orders]'));return[];}
  };
  // R157 / GM-011: projection refreshes may repeat the same order in a list.
  // Collapse only identical, non-empty stable order codes for presentation.
  // Never merge separate orders by table, display number, or item names.
  // Keep the newest snapshot when an order appears more than once; no writes.
  const uniqueVisibleOrders=(rows)=>{
    const seen=new Map(), unique=[];
    for(const order of Array.isArray(rows)?rows:[]){
      if(!order||typeof order!=='object')continue;
      const code=String(order.order_code||'').trim();
      if(!code){unique.push(order);continue;}
      const position=seen.get(code);
      if(position===undefined){seen.set(code,unique.length);unique.push(order);continue;}
      const previous=unique[position];
      const timestamp=(row)=>{
        const raw=String(row.updated_at||row.status_updated_at||row.created_at||'');
        const parsed=Date.parse(raw);return Number.isFinite(parsed)?parsed:0;
      };
      // On equal/unknown timestamps, choose the latest supplied snapshot.
      if(timestamp(order)>=timestamp(previous))unique[position]=order;
    }
    return unique;
  };
  const renderOrders=(receivedOrders)=>{
    const orders=uniqueVisibleOrders(receivedOrders);
    if(!ordersList)return;ordersList.replaceChildren();
    const active=orders.filter((order)=>!terminalOrderStatuses.has(String(order?.status||'')));
    const latestActive=active.length?active[active.length-1]:null;
    const historyOnly=!latestActive&&orders.length>0;
    if(ordersBadge){ordersBadge.hidden=active.length===0;ordersBadge.textContent=`${numberFa(active.length)} سفارش`;}
    if(ordersBar){ordersBar.hidden=orders.length===0;ordersBar.classList.toggle('is-history-only',historyOnly);}
    if(ordersAction)ordersAction.textContent=historyOnly?'مشاهده سفارش‌های قبلی':'مشاهده';
    if(confirmationState)confirmationState.hidden=orders.length>0;
    if(latestActive){
      const presentation=activeOrderPresentation(latestActive);
      if(ordersLiveTitle)ordersLiveTitle.textContent=presentation.title;
      if(ordersLiveBody)ordersLiveBody.textContent=presentation.body;
      orderProgressSteps.forEach((step,index)=>step.classList.toggle('is-active',index<presentation.stage));
    }else{
      orderProgressSteps.forEach((step)=>step.classList.remove('is-active'));
    }
    orders.slice().reverse().forEach((order)=>{
      const card=document.createElement('article');card.className='sg-order-card';card.dataset.orderCode=order.order_code||'';
      const head=document.createElement('header');const title=document.createElement('strong');title.textContent=`سفارش ${order.order_number?numberFa(order.order_number):order.order_code||''}`;const status=document.createElement('span');status.className=`sg-order-status is-${String(order.status||'')}`;status.textContent=order.status_label||order.status||'';head.append(title,status);card.append(head);
      const lines=document.createElement('div');lines.className='sg-order-lines';(order.items||[]).slice(0,5).forEach(line=>{const row=document.createElement('div');const name=document.createElement('span');name.textContent=faDigits(`${line.name||'آیتم'} × ${numberFa(line.quantity||0)}${line.fulfillment_mode==='takeaway'?' · بیرون‌بر':''}`);const price=document.createElement('strong');price.textContent=formatMoney(line.line_total||Number(line.unit_price||0)*Number(line.quantity||0));row.append(name,price);lines.append(row);});card.append(lines);
      const total=document.createElement('div');total.className='sg-order-total';total.innerHTML='<span>مبلغ سفارش</span>';const totalStrong=document.createElement('strong');totalStrong.textContent=formatMoney(order.final_amount??order.total_amount??0);total.append(totalStrong);card.append(total);
      if(order.customer_note){const note=document.createElement('p');note.textContent=`یادداشت: ${order.customer_note}`;card.append(note);}
      if(order.can_edit||order.can_cancel){const actions=document.createElement('div');actions.className='sg-order-actions';if(order.can_edit){const edit=document.createElement('button');edit.type='button';edit.dataset.sgEditOrder=order.order_code;edit.textContent='ویرایش سفارش';edit.disabled=!unsafeAllowed();actions.append(edit);}if(order.can_cancel){const cancel=document.createElement('button');cancel.type='button';cancel.dataset.sgCancelOrder=order.order_code;cancel.textContent='لغو سفارش';cancel.className='is-danger';cancel.disabled=!unsafeAllowed();actions.append(cancel);}card.append(actions);}
      card.__order=order;ordersList.append(card);
    });
  };
  q('[data-sg-open-orders]')?.addEventListener('click',async(event)=>{await refreshContext();await refreshOrders(true);layerTrigger=event.currentTarget;});
  ordersList?.addEventListener('click',async(event)=>{
    const edit=event.target.closest('[data-sg-edit-order]');const cancel=event.target.closest('[data-sg-cancel-order]');const card=event.target.closest('.sg-order-card');const order=card?.__order;if(!order)return;
    if(edit){clearGuestDraft();guestDraftRestoreDone=true;editingOrder=order;cart.clear();for(const row of order.items||[]){const id=Number(row.id),choice=Number(row.bundle_choice_item_id||0),known=itemMap.get(id);if(!known){itemMap.set(id,{id,name:row.name||'آیتم سفارش',description:'',category:'',price:Number(row.unit_price||0),available:false,order_available:false,takeaway_allowed:true,snapshot_from_order:true});}const key=cartLineKey(id,choice),line=cart.get(key)||{id,quantity:0,takeaway_quantity:0,note:'',takeaway_note:'',snapshot_from_order:true,original_quantity:0,bundle_choice_item_id:choice,unit_price:Number(row.unit_price??known?.price??0)};line.quantity+=Number(row.quantity||0);line.original_quantity+=Number(row.quantity||0);line.bundle_choice_item_id=choice;line.unit_price=Number(row.unit_price??line.unit_price??known?.price??0);if(row.fulfillment_mode==='takeaway'){line.takeaway_quantity+=Number(row.quantity||0);line.takeaway_note=String(row.note||'');}else{line.note=String(row.note||'');}cart.set(key,line);}if(customerNote)customerNote.value=order.customer_note||'';renderCart();closeLayer();openCart(edit);toast(`در حال ویرایش سفارش ${order.order_number?numberFa(order.order_number):''}`);return;}
    if(cancel){if(!await guestConfirm('لغو سفارش','این سفارش لغو شود؟',{confirmLabel:'لغو سفارش'}))return;cancel.disabled=true;const payload={action:'cancel',table_token:tableToken,session_token:sessionToken,device_token:deviceToken,order_code:order.order_code,expected_signature:order.edit_signature,items:[]};try{preparePendingMutation('cancel',payload);const body=apiOk(await postJson(endpoints.orders,payload,12000),'لغو سفارش انجام نشد.');savePendingMutation(null);toast(body.status==='unchanged'?'وضعیت سفارش تازه شد.':'سفارش لغو شد.');await refreshContext();await refreshOrders(false);}catch(error){if(definitiveClientFailure(error)){savePendingMutation(null);toast(error?.message||'لغو سفارش انجام نشد.',true);}else{toast('نتیجه لغو در حال بازیابی است؛ دوباره لغو را نزن.');schedulePendingMutationRecovery();}}finally{cancel.disabled=Boolean(loadPendingMutation())||!unsafeAllowed();}}
  });

  const refreshContext=async()=>{
    if(!tableToken||!endpoints.context)return null;
    try{
      const body=apiOk(await postJson(endpoints.context,{table_token:tableToken,device_token:deviceToken},9000),'وضعیت میز تازه نشد.');
      applyGuestSchedule(body.guest_schedule_closed_ids);
      setConnectivityState(body.degraded===true?'stale':'fresh',body.last_sync_at||lastSyncAt);
      const previousSession=String(sessionToken||''),nextToken=body.session?.token||body.pending_session?.token||'';if(nextToken){sessionToken=String(nextToken);root.dataset.sessionToken=sessionToken;}if(previousSession&&sessionToken&&previousSession!==sessionToken&&(cart.size||String(customerNote?.value||'').trim())){clearGuestDraft();guestDraftRestoreDone=true;editingOrder=null;cart.clear();if(customerNote)customerNote.value='';renderCart();toast('نشست میز تغییر کرده؛ پیش‌نویس قبلی برای جلوگیری از ثبت روی حساب جدید کنار گذاشته شد.',true);}
      orderingEnabled=body.can_order===true&&unsafeAllowed();root.dataset.orderingEnabled=orderingEnabled?'1':'0';setItemAvailability(body.order_acceptance||{});if(sessionToken)restoreGuestDraft();
      // A delayed Public projection is not proof that a call is still active.
      // Adopt only a complete, fresh receipt, then confirm it against the
      // authoritative status endpoint. Never replace a locally owned receipt.
      if(body.active_call&&!waiterState&&body.model_stale!==true){
        const callCode=String(body.active_call.public_code||body.active_call.call_code||'').trim();
        const callStatus=String(body.active_call.status||'');
        if(callCode&&['new','accepted'].includes(callStatus)){
          waiterState={call_code:callCode,status:callStatus,owned:false,public_table_id:0,client_token:''};
          saveWaiter();renderWaiter();startWaiterTracking();
        }
      }
      return body;
    }catch(_){setConnectivityState('offline',lastSyncAt);return null;}
  };
  const scheduleContext=()=>{if(contextTimer)globalThis.clearInterval(contextTimer);if(tableToken&&endpoints.context)contextTimer=globalThis.setInterval(()=>refreshContext(),30000);};

  const statusLabel=(status)=>({submitting:'در حال ارسال به کافه',pending_approval:'منتظر تأیید کافه',new:'منتظر تأیید کافه',accounted:'سفارش تأیید شده',completed:'سفارش تسویه شده',cancelled:'سفارش لغو شده',session_closed:'نشست میز پایان یافته'}[status]||status||'در حال دریافت وضعیت سفارش…');
  const successStatusText=(status)=>({submitting:'سفارش ارسال شد؛ نتیجه در حال ثبت در کافه است.',pending_approval:'سفارش ثبت شد و منتظر تأیید کافه است.',new:'سفارش ثبت شد و منتظر تأیید کافه است.',accounted:'سفارش تأیید و به حساب میز اضافه شد.',completed:'حساب میز تسویه و بسته شد.',cancelled:'سفارش لغو شد.',session_closed:'نشست این میز پایان یافته است.'}[status]||'در حال دریافت وضعیت سفارش…');
  const applySuccessStatus=(status)=>{const value=String(status||'new');if(successProgress)successProgress.dataset.status=value;if(successMessage)successMessage.textContent=successStatusText(value);successLive?.classList.toggle('is-confirmed',['accounted','completed'].includes(value));successLive?.classList.toggle('is-cancelled',['cancelled','session_closed'].includes(value));};
  const pollOrderStatus=async()=>{const tracker=loadTracker();if(!tracker||!endpoints.status)return false;try{const body=apiOk(await postJson(endpoints.status,{order_code:tracker.order_code,client_token:tracker.client_token},9000),'');const previous=tracker.status;tracker.status=body.status;saveTracker(tracker);applySuccessStatus(body.status);if(body.status&&body.status!==previous)toast(statusLabel(body.status));if(['completed','cancelled','session_closed'].includes(body.status)){saveTracker(null);return false;}return true;}catch(error){if(error?.code==='order_not_found'){saveTracker(null);return false;}if(successMessage)successMessage.textContent='فعلاً نمی‌تونیم وضعیت رو تازه کنیم؛ سفارشت قبلاً ارسال شده.';return true;}};
  const startOrderTracking=()=>{if(orderPollTimer)globalThis.clearInterval(orderPollTimer);if(!loadTracker())return;pollOrderStatus();orderPollTimer=globalThis.setInterval(async()=>{if(!(await pollOrderStatus())){globalThis.clearInterval(orderPollTimer);orderPollTimer=null;}},12000);};

  const isBusinessCommittedResponse=(body)=>String(body?.state||'')==='committed'&&(body?.business_terminal===true||body?.terminal===true);
  const finishPendingSubmission=async(body)=>{
    const pending=loadPendingSubmission();if(!pending)return false;
    if(isBusinessCommittedResponse(body)){
      const visibility=body.visibility&&typeof body.visibility==='object'?body.visibility:{state:'not_required',visible:true};
      const visibilityPending=String(visibility.state||'')==='pending'||visibility.visible===false;
      const result=body.result&&typeof body.result==='object'?body.result:{};
      savePendingSubmission(null);clearGuestDraft();clearOperationToken(orderTokenKey);if(submit)submit.dataset.busy='0';
      const tracker={order_code:String(result.order_code||''),client_token:String(result.client_token||body.client_token||pending.client_token||''),order_number:Number(result.order_number||0),status:String(result.status||'pending_approval')};
      if(tracker.order_code)saveTracker(tracker);
      editingOrder=null;cart.clear();if(customerNote)customerNote.value='';renderCart();closeLayer();
      if(successCode)successCode.textContent=tracker.order_number?`سفارش ${numberFa(tracker.order_number)}`:(tracker.order_code?`کد ${tracker.order_code}`:'ثبت شد');
      applySuccessStatus(tracker.status);
      if(visibilityPending){
        if(successMessage)successMessage.textContent='سفارش در کافه ثبت شد؛ نمایش در حال تازه‌شدن است.';
        if(orderMessage){orderMessage.classList.remove('is-error');orderMessage.textContent='سفارش در کافه ثبت شد؛ نمایش منو و حساب در پس‌زمینه تازه می‌شود.';}
      }else if(orderMessage){orderMessage.classList.remove('is-error');orderMessage.textContent='سفارش ثبت شد و منتظر تأیید کافه است.';}
      if(successModal)openLayer(successModal,submit);else toast(visibilityPending?'سفارش در کافه ثبت شد.':'سفارش ثبت شد.');metric('order_success',{status:tracker.status,visibility:visibilityPending?'pending':'visible'});
      startOrderTracking();
      Promise.resolve().then(async()=>{await refreshContext();await refreshOrders(false);}).catch(()=>{});
      return false;
    }
    if(body.terminal!==true)return true;
    savePendingSubmission(null);if(submit)submit.dataset.busy='0';clearOperationToken(orderTokenKey);const result=body.result&&typeof body.result==='object'?body.result:{};const msg=String(result.message||body.error_code||'سفارش ثبت نشد؛ دوباره بررسی کن.');
    closeLayer();if(orderMessage){orderMessage.classList.add('is-error');orderMessage.textContent=msg;}toast(msg,true);renderCart();return false;
  };
  const submissionPollDelay=(pending,failed=false)=>{const age=Math.max(0,Date.now()-Number(pending?.created_at||Date.now()));if(failed){const step=Math.min(5,submissionPollFailures);return Math.min(8000,750*(2**Math.max(0,step-1)));}if(age<15000)return 450;if(age<60000)return 1000;if(age<5*60000)return 2000;return 5000;};
  const stopSubmissionTracking=()=>{submissionPollGeneration++;if(submissionPollTimer)globalThis.clearTimeout(submissionPollTimer);submissionPollTimer=null;submissionPollFailures=0;};
  const replayPreparedSubmission=async(pending)=>{if(pending?.stage!=='prepared'||!pending.intent||Number(pending.replay_attempts||0)>=2)return null;const next={...pending,replay_attempts:Number(pending.replay_attempts||0)+1};if(!savePendingSubmission(next))return null;try{const result=apiOk(await postJson(endpoints.order,{table_token:tableToken,session_token:String(next.intent.session_token||''),device_token:String(next.intent.device_token||deviceToken),client_token:next.client_token,customer_note:String(next.intent.customer_note||''),items:Array.isArray(next.intent.items)?next.intent.items:[]},5000),'ارسال سفارش انجام نشد.');if(isBusinessCommittedResponse(result))return {terminal_body:result,pending:next};if(result.terminal===false&&result.request_id)return markPendingAccepted(next,result);if(result.terminal===true){return {terminal_body:result,pending:next};}return next;}catch(error){if(definitiveClientFailure(error)){savePendingSubmission(null);throw error;}return next;}};
  const pollSubmissionStatus=async(pending,generation)=>{if(!pending||!endpoints.orders)return false;try{const statusSession=String(pending.intent?.session_token||sessionToken),statusDevice=String(pending.intent?.device_token||deviceToken);const body=apiOk(await postJson(endpoints.orders,{action:'submission_status',table_token:tableToken,session_token:statusSession,device_token:statusDevice,client_token:pending.client_token,request_id:pending.request_id||''},2500),'');if(generation!==submissionPollGeneration)return true;let current=loadPendingSubmission();if(!current||current.client_token!==pending.client_token||(pending.request_id&&current.request_id!==pending.request_id))return false;if(body.request_id&&!current.request_id)current=markPendingAccepted(current,body);const traceId=/^skt1-[a-f0-9]{32}$/.test(String(body.trace_id||''))?String(body.trace_id):current.trace_id||'';if(traceId!==current.trace_id)savePendingSubmission({...current,trace_id:traceId});submissionPollFailures=0;return await finishPendingSubmission(body);}catch(error){if(generation!==submissionPollGeneration)return true;submissionPollFailures++;if(error?.code==='submission_not_found'){const current=loadPendingSubmission();const age=Math.max(0,Date.now()-Number(current?.created_at||Date.now()));if(current?.stage==='prepared'&&current.intent&&age>=1200&&Number(current.replay_attempts||0)<2){try{const replayed=await replayPreparedSubmission(current);if(replayed?.terminal_body){submissionPollFailures=0;return await finishPendingSubmission(replayed.terminal_body);}if(replayed&&orderMessage){orderMessage.classList.remove('is-error');orderMessage.textContent='ارسال با همان شناسه بازیابی شد؛ نتیجه در حال پیگیری است.';}return true;}catch(replayError){if(orderMessage){orderMessage.classList.add('is-error');orderMessage.textContent=replayError?.message||'ارسال سفارش رد شد.';}return false;}}if(orderMessage){orderMessage.classList.remove('is-error');orderMessage.textContent='نتیجه ارسال هنوز پیدا نشده؛ برای جلوگیری از ثبت دوباره، سفارش را دوباره ارسال نکن.';}return true;}if(orderMessage&&!localLanTransport&&navigator.onLine===false){orderMessage.textContent='اینترنت در دسترس نیست؛ وضعیت ارسال پس از اتصال دوباره پیگیری می‌شود.';}return true;}};
  const scheduleSubmissionPoll=(generation,delay)=>{if(generation!==submissionPollGeneration)return;if(submissionPollTimer)globalThis.clearTimeout(submissionPollTimer);submissionPollTimer=globalThis.setTimeout(()=>runSubmissionPoll(generation),Math.max(0,delay));};
  const runSubmissionPoll=async(generation)=>{if(generation!==submissionPollGeneration)return;const pending=loadPendingSubmission();if(!pending){stopSubmissionTracking();return;}if(document.hidden||(!localLanTransport&&navigator.onLine===false)){scheduleSubmissionPoll(generation,1000);return;}if(submissionPollInFlight){scheduleSubmissionPoll(generation,250);return;}submissionPollInFlight=true;let keep=true;try{keep=await pollSubmissionStatus(pending,generation);}finally{submissionPollInFlight=false;}if(generation!==submissionPollGeneration)return;if(!keep){stopSubmissionTracking();return;}const current=loadPendingSubmission();if(!current){stopSubmissionTracking();return;}scheduleSubmissionPoll(generation,submissionPollDelay(current,submissionPollFailures>0));};
  function startSubmissionTracking(){if(submissionPollTimer)globalThis.clearTimeout(submissionPollTimer);const pending=loadPendingSubmission();if(!pending)return;const generation=++submissionPollGeneration;if(submit){submit.dataset.busy='1';submit.disabled=true;}applySuccessStatus('submitting');scheduleSubmissionPoll(generation,0);}
  document.addEventListener('visibilitychange',()=>{if(!document.hidden&&loadPendingSubmission())startSubmissionTracking();});

  const waiter=q('[data-sg-waiter]'),waiterLabel=q('[data-sg-waiter-label]'),tableModal=q('[data-sg-table-modal]'),tableGrid=q('[data-sg-public-table-grid]'),waiterConfirmModal=q('[data-sg-waiter-confirm-modal]'),waiterConfirm=q('[data-sg-waiter-confirm]'),publicTableConfirm=q('[data-sg-public-table-confirm]'),publicTableSelection=q('[data-sg-public-table-selection]'),waiterStatusTitle=q('[data-sg-waiter-status-title]'),waiterStatusCopy=q('[data-sg-waiter-status-copy]');
  const waiterSentLabel=root.dataset.waiterSentLabel||'گارسون خبر شده',waiterAcceptedLabel=root.dataset.waiterAcceptedLabel||'همکارمون در راهه';let selectedPublicTable=0;
  const waiterStoreKey=`sokna.guest.waiter.${tableToken||'public'}`,waiterStoreMaxAgeMs=24*60*60*1000;
  const saveWaiter=()=>{const encoded=waiterState?JSON.stringify({v:1,table_token:String(tableToken),device_token:String(deviceToken),updated_at:Date.now(),expires_at:Date.now()+waiterStoreMaxAgeMs,state:waiterState}):'';try{waiterState?localStorage.setItem(waiterStoreKey,encoded):localStorage.removeItem(waiterStoreKey);try{sessionStorage.removeItem(waiterStoreKey);}catch(_){}return;}catch(_){try{waiterState?sessionStorage.setItem(waiterStoreKey,encoded):sessionStorage.removeItem(waiterStoreKey);}catch(__){}}};
  const loadWaiter=()=>{let value=null;try{value=JSON.parse(localStorage.getItem(waiterStoreKey)||'null');if(!value){value=JSON.parse(sessionStorage.getItem(waiterStoreKey)||'null');if(value){try{localStorage.setItem(waiterStoreKey,JSON.stringify(value));}catch(_){}}}}catch(_){try{value=JSON.parse(sessionStorage.getItem(waiterStoreKey)||'null')}catch(__){value=null}}if(!value)return null;if(value.v===1&&value.state){const valid=String(value.table_token||'')===String(tableToken)&&String(value.device_token||'')===String(deviceToken)&&Number(value.expires_at||0)>Date.now();if(!valid){waiterState=null;saveWaiter();return null;}return value.state;}if(value.call_code){return value;}return null;};
  waiterState=loadWaiter();if(waiterState?.call_code)saveWaiter();
  // Keep the same guest device's waiter receipt consistent across tabs/windows.
  // A terminal update from another tab must not resurrect an old request from sessionStorage.
  globalThis.addEventListener?.('storage',(event)=>{if(event.key!==waiterStoreKey||event.storageArea!==localStorage)return;
    if(event.newValue===null){try{sessionStorage.removeItem(waiterStoreKey);}catch(_){};if(!waiterState)return;waiterState=null;renderWaiter();startWaiterTracking();return;}
    const next=loadWaiter();const prev=waiterState;
    if((next?.call_code||'')===(prev?.call_code||'')&&(next?.client_token||'')===(prev?.client_token||'')&&(next?.status||'')===(prev?.status||'')&&(next?.owned??null)===(prev?.owned??null))return;
    waiterState=next;renderWaiter();startWaiterTracking();
  });
  const renderWaiter=()=>{if(!waiter||!waiterLabel)return;const status=String(waiterState?.status||'none');const isActive=status==='new'||status==='accepted';waiter.hidden=(!waiterPolicyEnabled||!endpoints.waiter||!unsafeAllowed())&&!isActive;const dock=waiter.closest('.sg-action-dock');if(dock&&!tableToken)dock.hidden=waiter.hidden;if(status==='new'){waiterLabel.textContent=waiterSentLabel;waiter.disabled=!endpoints.waiter;}else if(status==='accepted'){waiterLabel.textContent=waiterAcceptedLabel;waiter.disabled=!endpoints.waiter;}else{waiterLabel.textContent='فراخوان گارسون';waiter.disabled=!endpoints.waiter||!waiterPolicyEnabled;}if(waiterConfirm)waiterConfirm.disabled=!unsafeAllowed()||!waiterPolicyEnabled;};
  const createWaiter=async(publicTableId=0)=>{const tokenKey=`sokna.guest.pending-waiter.${tableToken||publicTableId}`;const signature=JSON.stringify({table:tableToken,public_table_id:publicTableId,action:'create'});const clientToken=operationToken(tokenKey,signature);const body=apiOk(await postJson(endpoints.waiter,{action:'create',table_token:tableToken,public_table_id:publicTableId,session_token:sessionToken,device_token:deviceToken,client_token:clientToken},15000),'ارسال فراخوان انجام نشد.');const confirmedCode=String(body.call_code||'').trim();if(!confirmedCode)throw new Error('رسید فراخوان کامل دریافت نشد؛ برای جلوگیری از ثبت دوباره، همان درخواست باید بررسی شود.');clearOperationToken(tokenKey);waiterState={call_code:confirmedCode,status:body.status||'new',owned:body.owned!==false,public_table_id:publicTableId,client_token:clientToken};saveWaiter();renderWaiter();toast(body.shared?'گارسون از قبل برای این میز فراخوان شده بود.':'گارسون مطلع شد.');startWaiterTracking();};
  const cancelWaiter=async()=>{const tracked=waiterState;if(!waiterState?.owned||!waiterState.call_code)return;const body=apiOk(await postJson(endpoints.waiter,{action:'cancel',table_token:tableToken,public_table_id:waiterState.public_table_id||0,session_token:sessionToken,device_token:deviceToken,client_token:waiterState.client_token||'',call_code:waiterState.call_code},10000),'لغو فراخوان انجام نشد.');if(!waiterState||waiterState.call_code!==tracked.call_code||waiterState.client_token!==tracked.client_token)return;if(body.status==='cancelled'){waiterState=null;saveWaiter();renderWaiter();toast('فراخوان لغو شد.');}else if(body.status==='unchanged'){await pollWaiter();toast('فراخوان دیگر قابل لغو نیست یا وضعیت آن تغییر کرده؛ وضعیت تازه بررسی شد.');}};
  const pollWaiter=async()=>{const tracked=waiterState;if(!tracked?.call_code||!endpoints.waiter)return false;try{const body=apiOk(await postJson(endpoints.waiter,{action:'status',table_token:tableToken,public_table_id:tracked.public_table_id||0,session_token:sessionToken,device_token:deviceToken,client_token:tracked.client_token||'',call_code:tracked.call_code},8000),'');if(!waiterState||waiterState.call_code!==tracked.call_code||waiterState.client_token!==tracked.client_token)return !!waiterState?.call_code;if(['none','done','completed','cancelled'].includes(body.status)){waiterState=null;saveWaiter();renderWaiter();return false;}if(!['new','accepted'].includes(body.status)||(tracked.status==='accepted'&&body.status==='new'))return true;waiterState.status=body.status;waiterState.owned=body.owned??waiterState.owned;saveWaiter();renderWaiter();return true;}catch(_){return true;}};
  const startWaiterTracking=()=>{if(waiterPollTimer)globalThis.clearInterval(waiterPollTimer);if(!waiterState?.call_code)return;pollWaiter();waiterPollTimer=globalThis.setInterval(async()=>{if(!(await pollWaiter())){globalThis.clearInterval(waiterPollTimer);waiterPollTimer=null;}},12000);};
  if(tableGrid){try{selectedPublicTable=Number(localStorage.getItem('sokna.guest.public-waiter-table')||0);}catch(_){};publicTables.forEach(t=>{const button=document.createElement('button');button.type='button';button.dataset.sgPublicTable=String(t.id);button.textContent=faDigits(t.name||`میز ${t.code||t.id}`);button.classList.toggle('is-selected',Number(t.id)===selectedPublicTable);tableGrid.append(button);});const updatePublicSelection=()=>{const table=publicTables.find(t=>Number(t.id)===Number(selectedPublicTable));if(publicTableSelection)publicTableSelection.textContent=table?faDigits(table.name||`میز ${table.code||table.id}`):'میزت را انتخاب کن';if(publicTableConfirm)publicTableConfirm.disabled=!unsafeAllowed()||!table;qa('[data-sg-public-table]',tableGrid).forEach(b=>b.classList.toggle('is-selected',Number(b.dataset.sgPublicTable)===Number(selectedPublicTable)));};tableGrid.addEventListener('click',(event)=>{const button=event.target.closest('[data-sg-public-table]');if(!button)return;selectedPublicTable=Number(button.dataset.sgPublicTable||0);try{localStorage.setItem('sokna.guest.public-waiter-table',String(selectedPublicTable));}catch(_){}updatePublicSelection();});updatePublicSelection();}
  publicTableConfirm?.addEventListener('click',async()=>{if(!selectedPublicTable)return;publicTableConfirm.disabled=true;try{await createWaiter(selectedPublicTable);closeLayer();}catch(error){toast(error?.message||'ارسال فراخوان انجام نشد.',true);}finally{publicTableConfirm.disabled=false;}});
  // Keep the note field inside the Android/iOS visual viewport while the keyboard is open.
  const guestVisualViewport=globalThis.visualViewport;
  const syncGuestKeyboardViewport=()=>{
    const height=Number(guestVisualViewport?.height||0);
    if(height>0)document.documentElement.style.setProperty('--sg-visual-height',`${Math.round(height)}px`);
    const note=document.activeElement;
    if(note?.matches?.('[data-sg-detail-note]')&&!detailModal?.hidden){
      note.scrollIntoView?.({block:'nearest',behavior:'instant'});
    }
  };
  guestVisualViewport?.addEventListener?.('resize',syncGuestKeyboardViewport,{passive:true});
  document.addEventListener('focusin',(event)=>{
    if(!event.target?.matches?.('[data-sg-detail-note]'))return;
    syncGuestKeyboardViewport();
    globalThis.setTimeout?.(syncGuestKeyboardViewport,180);
  });
  const showWaiterStatus=(anchor)=>{
    if(!waiterConfirmModal)return;
    const status=String(waiterState?.status||'none'),active=status==='new'||status==='accepted';
    const own=waiterState?.owned===true,checking=false;
    if(waiterStatusTitle)waiterStatusTitle.textContent=!active?'گارسون رو صدا کنیم؟':status==='accepted'?'همکارمون در راهه':'گارسون خبر شده';
    if(waiterStatusCopy)waiterStatusCopy.textContent=!active?'فقط درخواست حضور گارسون فرستاده می‌شود.':status==='accepted'?'درخواستت پذیرفته شده است؛ بعد از پذیرش دیگر قابل لغو نیست.':checking?'درخواست ثبت شده است. در حال بررسی امکان لغو از همین دستگاه هستیم.':own?'درخواست ثبت شده و منتظر پاسخ است. می‌توانی تا پیش از پذیرش آن را لغو کنی.':'درخواست ثبت شده، اما لغو از این دستگاه مجاز نیست.';
    const closeButton=waiterConfirmModal.querySelector('[data-sg-close-layer]');
    if(closeButton)closeButton.textContent=active?'بستن':'نه، فعلاً';
    if(waiterConfirm){
      const canCancel=active&&status==='new'&&own&&!checking;
      waiterConfirm.hidden=active&&status==='accepted';
      waiterConfirm.textContent=!active?'آره، خبرش کن':checking?'در حال بررسی لغو…':own?'لغو فراخوان':'لغو از این دستگاه مجاز نیست';
      waiterConfirm.disabled=active?!canCancel||!unsafeAllowed():!unsafeAllowed()||!waiterPolicyEnabled;
    }
    openLayer(waiterConfirmModal,anchor);
    // Refresh only authorization/status, never issue another create/cancel request.
    if(active&&status==='new'&&checking){void pollWaiter().then(()=>{
      if(!waiterConfirmModal.hidden&&waiterState?.status==='new'){
        const canCancel=waiterState?.owned===true;
        if(waiterConfirm){waiterConfirm.disabled=!canCancel||!unsafeAllowed();waiterConfirm.textContent=canCancel?'لغو فراخوان':false?'در حال بررسی لغو…':'لغو از این دستگاه مجاز نیست';}
        if(waiterStatusCopy)waiterStatusCopy.textContent=canCancel?'درخواست ثبت شده و منتظر پاسخ است. می‌توانی تا پیش از پذیرش آن را لغو کنی.':'درخواست ثبت شده، اما لغو از این دستگاه مجاز نیست.';
      }
    });}
  };
  waiterConfirm?.addEventListener('click',async()=>{waiterConfirm.disabled=true;try{if(waiterState?.status==='new'&&waiterState?.owned){await cancelWaiter();closeLayer();}else if(!waiterState){await createWaiter(0);closeLayer();}}catch(error){toast(error?.message||'عملیات فراخوان انجام نشد.',true);}finally{renderWaiter();}});
  waiter?.addEventListener('click',(event)=>{if(!endpoints.waiter)return;if(waiterState){showWaiterStatus(event.currentTarget);return;}if(!tableToken){openLayer(tableModal,event.currentTarget);return;}showWaiterStatus(event.currentTarget);});

  const connectivityBanner=q('[data-sg-action-state]'),connectivityTitle=q('[data-sg-action-title]'),connectivityCopy=q('[data-sg-action-copy]'),connectivitySync=q('[data-sg-last-sync]');
  const setConnectivityState=(state,syncAt='')=>{
    const next=['fresh','stale','offline'].includes(String(state))?String(state):'stale';
    connectivityState=next;root.dataset.connectivityState=next;
    if(syncAt){lastSyncAt=String(syncAt);root.dataset.lastSyncAt=lastSyncAt;}
    if(next!=='fresh'){orderingEnabled=false;root.dataset.orderingEnabled='0';}
    if(connectivityBanner){
      connectivityBanner.dataset.state=next;
      connectivityBanner.classList.toggle('is-ready',next==='fresh');
      connectivityBanner.classList.toggle('is-degraded',next!=='fresh');
      connectivityBanner.classList.toggle('is-offline',next==='offline');
      connectivityBanner.hidden=true; // R109: never expose staff-only connectivity details to guests
    }
    if(connectivityTitle)connectivityTitle.textContent=next==='offline'?'ارتباط موقتاً قطع شده':'منو در حالت فقط‌خواندنی است';
    if(connectivityCopy)connectivityCopy.textContent=next==='offline'?'منو همچنان قابل مشاهده است؛ برای ثبت سفارش منتظر اتصال دوباره باشید.':'اطلاعات ذخیره‌شده منو نمایش داده می‌شود؛ سفارش تازه موقتاً غیرفعال است.';
    if(connectivitySync){const label=syncAgeLabel(lastSyncAt);connectivitySync.textContent=label;connectivitySync.hidden=!label;}
    qa('[data-sg-item-controls] button').forEach(button=>{const controls=button.closest('[data-sg-item-controls]');const id=Number(controls?.dataset.sgItemControls||0),item=itemMap.get(id);button.disabled=!unsafeAllowed()||!orderingEnabled||!item?.order_available;});
    qa('[data-sg-edit-order],[data-sg-cancel-order]').forEach(button=>{button.disabled=!unsafeAllowed()||Boolean(loadPendingMutation());});
    renderCart();renderWaiter();
    if(tableGrid){const table=publicTables.find(t=>Number(t.id)===Number(selectedPublicTable));if(publicTableConfirm)publicTableConfirm.disabled=!unsafeAllowed()||!table;}
    if(currentDetailId)renderDetail(currentDetailId,false);
  };

  root.addEventListener('click',(event)=>{const target=event.target.closest('[data-sg-metric]');if(target)metric(target.dataset.sgMetric||'guest_click',{href:target.getAttribute('href')||''});});

  // Reload the server-rendered catalog only when it is safe to do so. While
  // a draft, note or mutation is active, hide closed rows immediately, preserve
  // every cart line and let the existing order flow finish; never auto-submit.
  const applyScheduledView=(body)=>{
    const version=typeof body.guest_schedule_view_version==='string'?body.guest_schedule_view_version:'';
    const map=body.guest_schedule_menu_item_ids;
    if(!version||!map||typeof map!=='object'||!Array.isArray(body.guest_schedule_closed_ids)||!Array.isArray(body.guest_schedule_open_menu_keys))return false;
    if(version!==appliedScheduleVersion){
      appliedScheduleVersion=version;scheduleClosedByView=new Set(body.guest_schedule_closed_ids.map(Number));
      const lists=root.dataset.scheduleMerged==='1'?Object.values(map):[map[root.dataset.scheduleMenuKey]||[]];
      const visible=new Set(lists.flatMap(ids=>Array.isArray(ids)?ids.map(Number):[]));
      applyGuestSchedule(body.guest_schedule_closed_ids);
      itemMap.forEach((item,id)=>{item.schedule_visible=visible.has(id);if(item.schedule_open===false){item.order_available=false;item.unavailable_message='این آیتم در زمان سرو فعلی قابل سفارش نیست.';}});
      if(body.guest_order_acceptance&&typeof body.guest_order_acceptance==='object')setItemAvailability(body.guest_order_acceptance);
      const openKeys=new Set(body.guest_schedule_open_menu_keys.map(String));
      const links=qa('a[data-schedule-menu-key]',root);links.forEach(link=>link.hidden=!openKeys.has(link.dataset.scheduleMenuKey));const picker=q('.sg-menu-picker-shell');if(picker){picker.hidden=links.every(link=>link.hidden);if(!openKeys.has(root.dataset.scheduleMenuKey)){const summary=q('summary',picker);if(summary?.firstChild?.nodeType===3)summary.firstChild.textContent='منوهای فعلی';}}
      renderScheduleVisibility();
      if(root.classList.contains('sg-search-active'))renderSearchResults();
      if(currentDetailId){if(!scheduleVisible(itemMap.get(currentDetailId))){if(currentLayer===detailModal)closeLayer();currentDetailId=0;}else renderDetail(currentDetailId,false);}
      renderCart();
    }
    if(version===renderedScheduleVersion)return false;
    const draftPresent=Boolean(cart.size||String(customerNote?.value||'').trim());
    const busy=Boolean(editingOrder||loadPendingSubmission()||loadPendingMutation()||submit?.dataset.busy==='1'||currentLayer||(tableToken&&sessionToken&&!guestDraftRestoreDone));
    if(!busy&&(!draftPresent||saveGuestDraft())){projectionWatchStopped=true;globalThis.location.reload();return true;}
    if(scheduleNoticeVersion!==version){scheduleNoticeVersion=version;toast('زمان سرو تغییر کرده است. اقلام خارج از زمان مخفی شدند؛ سبد شما حفظ شده و منو پس از پایان کارتان تازه می‌شود.');}
    return false;
  };
  const applyGuestAvailability=(body)=>{
    const version=typeof body.guest_item_availability_version==='string'?body.guest_item_availability_version:'';
    const rows=body.guest_item_availability,acceptance=body.guest_order_acceptance;
    if(!version||!rows||typeof rows!=='object'||Array.isArray(rows)||!acceptance||typeof acceptance!=='object'||version===appliedAvailabilityVersion)return false;
    itemMap.forEach((item,id)=>{
      if(item.snapshot_from_order===true||item.draft_only===true)return;
      const state=rows[String(id)];
      item.available=Boolean(state&&state.available===true);
      if(Array.isArray(item.bundle_components))item.bundle_components.forEach(component=>{
        const componentState=rows[String(component.item_id||0)];
        component.available=Boolean(componentState&&componentState.available===true);
      });
    });
    appliedAvailabilityVersion=version;
    setItemAvailability(acceptance);
    return true;
  };

  let projectionCursor='',projectionWatchStopped=false,projectionWatchRunning=false,projectionWatchGeneration=0,projectionWatchAbort=null;
  const refreshProjectedGuestState=async()=>{
    if(document.hidden)return;
    await refreshContext();
    await refreshOrders(false);
    if(loadTracker())await pollOrderStatus();
    if(waiterState?.call_code)await pollWaiter();
  };
  const stopProjectionWatch=(reason='lifecycle')=>{projectionWatchStopped=true;projectionWatchGeneration++;if(projectionWatchAbort){try{projectionWatchAbort.abort(reason);}catch(_){}projectionWatchAbort=null;}};
  const projectionWatch=async()=>{
    if(!endpoints.changes||projectionWatchStopped||projectionWatchRunning||document.hidden)return;
    projectionWatchRunning=true;const generation=projectionWatchGeneration;
    try{
      while(!projectionWatchStopped&&!document.hidden&&generation===projectionWatchGeneration){
        const controller=typeof AbortController!=='undefined'?new AbortController():null;projectionWatchAbort=controller;
        try{
          const body=apiOk(await postJson(endpoints.changes,{cursor:projectionCursor,wait_ms:9000,availability_version:appliedAvailabilityVersion},12000,controller?{signal:controller.signal}:{}),'');
          if(generation!==projectionWatchGeneration||projectionWatchStopped||document.hidden)break;
          const nextState=body.stale===true?'stale':'fresh',recovering=nextState==='fresh'&&connectivityState!=='fresh';
          if(recovering&&tableToken){if(body.last_sync_at){lastSyncAt=String(body.last_sync_at);root.dataset.lastSyncAt=lastSyncAt;}await refreshContext();}else{setConnectivityState(nextState,body.last_sync_at||lastSyncAt);}
          const next=String(body.cursor||'');const changed=body.changed===true&&projectionCursor!=='';
          projectionCursor=next||projectionCursor;
          const scheduleChanged=typeof body.guest_schedule_view_version==='string'&&body.guest_schedule_view_version!==appliedScheduleVersion;
          if(applyScheduledView(body))return;
          applyGuestAvailability(body);
          try{root.dispatchEvent(new CustomEvent('sokna:guest-watch-meta',{detail:body.watch||{}}));}catch(_){}
          if((changed||scheduleChanged)&&tableToken)await refreshProjectedGuestState();
          else{const retry=Math.max(0,Math.min(1500,Number(body.watch?.retry_after_ms||0)));if(retry)await new Promise(resolve=>globalThis.setTimeout(resolve,retry));}
        }catch(error){if(controller?.signal?.aborted||generation!==projectionWatchGeneration||projectionWatchStopped||document.hidden)break;setConnectivityState('offline',lastSyncAt);await new Promise(resolve=>globalThis.setTimeout(resolve,1200));}
        finally{if(projectionWatchAbort===controller)projectionWatchAbort=null;}
      }
    }finally{projectionWatchRunning=false;if(!projectionWatchStopped&&!document.hidden)queueMicrotask(()=>projectionWatch());}
  };
  const resumeProjectionWatch=(refresh=false)=>{projectionWatchStopped=false;projectionWatchGeneration++;if(refresh&&tableToken)refreshProjectedGuestState().catch(()=>{});projectionWatch();};
  document.addEventListener('visibilitychange',()=>{if(document.hidden)stopProjectionWatch('hidden');else resumeProjectionWatch(true);});
  globalThis.addEventListener('offline',()=>{
    // OS/browser "offline" describes Internet reachability, not the cafe LAN.
    // In local_lan mode the Guest API itself decides availability; do not disable
    // ordering merely because WAN disappeared. A failed LAN probe/watch will move
    // connectivity to offline through the normal request error path.
    if(localLanTransport){resumeProjectionWatch(true);if(loadPendingSubmission())startSubmissionTracking();return;}
    setConnectivityState('offline',lastSyncAt);stopProjectionWatch('offline');
  });
  globalThis.addEventListener('online',()=>{setConnectivityState('stale',lastSyncAt);if(loadPendingSubmission())startSubmissionTracking();if(loadPendingMutation())schedulePendingMutationRecovery(250);if(tableToken)refreshContext().catch(()=>{});resumeProjectionWatch(false);});
  globalThis.addEventListener('pagehide',()=>stopProjectionWatch('pagehide'));
  globalThis.addEventListener('pageshow',()=>{resumeProjectionWatch(true);if(loadPendingMutation())schedulePendingMutationRecovery(250);});

  // Restore inline state from catalog and make the initial browser surface useful immediately.
  bindMediaFallbacks();refreshCardSavings();renderCart();renderWaiter();startSubmissionTracking();startOrderTracking();startWaiterTracking();if(loadPendingMutation())schedulePendingMutationRecovery(900);scheduleContext();setConnectivityState(connectivityState,lastSyncAt);
  if(tableToken)refreshContext().then(()=>refreshOrders(false));
  projectionWatch();
})();
