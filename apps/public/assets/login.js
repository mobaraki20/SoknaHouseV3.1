(()=>{'use strict';
// LOGIN-20261126-UI-01: native modal account chooser; identical Local/Public behavior.
// Native radio is the submitted identity; hidden marker keeps the current UI key only.
const root=document.querySelector('[data-login-root]');if(!root)return;
const form=root.querySelector('[data-login-form]');
const hidden=form?.querySelector('[data-login-selection]');
const fieldset=root.querySelector('[data-login-accounts]');
const grid=fieldset?.querySelector('.sc-login-account-grid');
const cards=grid?[...grid.querySelectorAll('[data-login-account]')]:[];
const key=root.dataset.loginStorageKey||'sokna.login.last-account';
const explicit=root.dataset.selectedExplicit==='1';
const accountKey=c=>c?.dataset.accountKey||c?.dataset.username||c?.querySelector('input[type="radio"]')?.value||'';
const accountName=c=>c?.querySelector('.sc-login-account__copy strong, strong')?.textContent?.trim()||'انتخاب حساب';
const password=form?.querySelector('input[name="password"]');
let preferred='';try{preferred=localStorage.getItem(key)||'';}catch{}
let currentKey='';
function selected(){return cards.find(c=>c.querySelector('input[type="radio"]')?.checked)||cards[0];}
function choose(card){
 if(!card)return;
 for(const c of cards){const on=c===card;c.classList.toggle('is-selected',on);const radio=c.querySelector('input[type="radio"]');if(radio)radio.checked=on;}
 const value=accountKey(card);currentKey=value;if(hidden)hidden.value=value;
 try{localStorage.setItem(key,value);}catch{}
 const theme=card.dataset.themePreference;
 if(theme&&window.SoknaTheme?.setPreference)window.SoknaTheme.setPreference(theme,{persist:true,announceChange:false});
}
if(cards.length){
 const checked=cards.find(c=>c.querySelector('input[type="radio"]')?.checked);
 const specified=explicit?accountKey(checked):'';
 choose((specified&&cards.find(c=>accountKey(c)===specified))||cards.find(c=>accountKey(c)===preferred)||checked||cards[0]);
}
if(fieldset&&grid&&cards.length&&typeof HTMLDialogElement!=='undefined'&&typeof HTMLDialogElement.prototype.showModal==='function'){
 const chooserId='sc-login-choose-account';
 const row=document.createElement('div');row.className='sc-login-flow-current-row';
 const display=document.createElement('div');display.className='sc-login-flow-current';
 const avatar=document.createElement('span');avatar.className='sc-login-flow-avatar';avatar.setAttribute('aria-hidden','true');
 const info=document.createElement('span');info.className='sc-login-flow-info';
 const hint=document.createElement('small');hint.textContent='حساب انتخاب‌شده';
 const name=document.createElement('strong');info.append(hint,name);display.append(avatar,info);
 const change=document.createElement('button');change.type='button';change.className='sc-login-flow-change';change.textContent='تغییر حساب';change.setAttribute('aria-controls',chooserId);change.setAttribute('aria-haspopup','dialog');change.setAttribute('aria-expanded','false');
 row.append(display,change);fieldset.insertBefore(row,grid);
 const chooser=document.createElement('dialog');chooser.className='sc-login-flow-chooser sc-login-stable-picker';chooser.id=chooserId;chooser.setAttribute('aria-labelledby',chooserId+'-title');
 const header=document.createElement('div');header.className='sc-login-flow-head';
 const back=document.createElement('button');back.type='button';back.className='sc-login-flow-back';back.textContent='بازگشت به ورود';
 const label=document.createElement('strong');label.id=chooserId+'-title';label.textContent='انتخاب حساب';header.append(label,back);
 const search=document.createElement('input');search.type='search';search.className='sc-control sc-login-flow-search';search.placeholder='جست‌وجوی نام حساب';search.setAttribute('aria-label','جست‌وجوی نام حساب');search.autocomplete='off';search.spellcheck=false;
 const status=document.createElement('small');status.className='sc-login-flow-status';status.setAttribute('aria-live','polite');
 const empty=document.createElement('p');empty.className='sc-login-flow-empty';empty.textContent='حسابی با این نام پیدا نشد.';empty.hidden=true;
 const list=document.createElement('div');list.className='sc-login-stable-list';list.append(grid,empty);
 chooser.append(header,search,status,list);fieldset.append(chooser);
 grid.setAttribute('aria-label','انتخاب حساب کاربری');
 const normalize=s=>(s||'').toLocaleLowerCase('fa').normalize('NFKC').replace(/ي/g,'ی').replace(/ك/g,'ک').replace(/[\u064B-\u065F]/g,'').trim();
 const faNumber=new Intl.NumberFormat('fa-IR',{useGrouping:false});
 const match=()=>{const q=normalize(search.value);return cards.filter(c=>normalize(accountName(c)).includes(q));};
 function render(){
  const found=match(),visible=new Set(found);
  for(const c of cards)c.hidden=!visible.has(c);
  status.textContent=found.length?`${faNumber.format(found.length)} حساب`:'نتیجه‌ای پیدا نشد';
  empty.hidden=found.length!==0;list.scrollTop=0;
 }
 const refresh=()=>{const c=selected();name.textContent=accountName(c);avatar.textContent=Array.from(accountName(c))[0]||'ح';change.setAttribute('aria-label','تغییر حساب؛ '+accountName(c));};
 let focusPasswordOnClose=false;
 function backToLogin({focusPassword=false}={}){
  if(!chooser.open)return;focusPasswordOnClose=focusPassword;chooser.close();
 }
 chooser.addEventListener('close',()=>{
  change.setAttribute('aria-expanded','false');root.classList.remove('sc-login-picker-open');
  (focusPasswordOnClose?password:change)?.focus({preventScroll:true});focusPasswordOnClose=false;
 });
 chooser.addEventListener('cancel',e=>{e.preventDefault();backToLogin();});
 function openChooser(){
  if(chooser.open)return;
  search.value='';render();chooser.showModal();root.classList.add('sc-login-picker-open');
  change.setAttribute('aria-expanded','true');back.focus({preventScroll:true});
 }
 change.addEventListener('click',openChooser);back.addEventListener('click',()=>backToLogin());
 search.addEventListener('input',render);
 search.addEventListener('keydown',e=>{
  if(e.key==='Escape'){e.preventDefault();backToLogin();}
  else if(e.key==='ArrowDown'){e.preventDefault();match()[0]?.focus();}
  if(e.key==='Enter'){e.preventDefault();const first=match()[0];if(first)selectAccount(first);}
 });
 function selectAccount(c){
  const old=currentKey,nextKey=accountKey(c);
  choose(c);if(password&&old!==nextKey)password.value='';refresh();backToLogin({focusPassword:true});
 }
 for(const card of cards){card.tabIndex=0;
  card.querySelector('input[type="radio"]')?.setAttribute('tabindex','-1');
  card.addEventListener('click',e=>{e.preventDefault();selectAccount(card);});
  card.addEventListener('keydown',e=>{
   if(e.key==='Enter'||e.key===' '){e.preventDefault();selectAccount(card);}
   else if(e.key==='ArrowDown'||e.key==='ArrowUp'){
    e.preventDefault();const visible=cards.filter(c=>!c.hidden),i=visible.indexOf(card),delta=e.key==='ArrowDown'?1:-1;
    if(visible.length&&i>=0)visible[(i+delta+visible.length)%visible.length].focus();
   }
  });
 }
 form?.addEventListener('submit',e=>{if(chooser.open){e.preventDefault();return;}});
 fieldset.classList.add('sc-login-flow-ready');if(cards.length===1)change.hidden=true;refresh();
}else{
 // Browsers without dialog support retain the native radio grid; sync on actual selection changes.
 for(const c of cards)c.querySelector('input[type="radio"]')?.addEventListener('change',()=>{
  const old=currentKey;if(!c.querySelector('input[type="radio"]')?.checked)return;
  choose(c);if(password&&old!==currentKey)password.value='';
 });
}
// With no JS at all, the checked radio is still the actual submitted account.
form?.addEventListener('submit',e=>{if(e.defaultPrevented)return;const b=form.querySelector('button[type="submit"]');if(b){b.disabled=true;b.setAttribute('aria-busy','true');}});
})();
