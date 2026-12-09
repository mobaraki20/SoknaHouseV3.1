(()=>{'use strict';
// UI-only: canonical API and SQL amounts are always integer toman.
const toAscii=v=>String(v??'').replace(/[۰-۹]/g,d=>String('۰۱۲۳۴۵۶۷۸۹'.indexOf(d))).replace(/[٠-٩]/g,d=>String('٠١٢٣٤٥٦٧٨٩'.indexOf(d)));
const toDigits=v=>toAscii(v).replace(/[٬،,\s]/g,'');
function isEnabled(root){return root?.dataset?.finalAmountRial==='1'}
function format(toman,enabled){const value=Number(toman);if(!Number.isSafeInteger(value))return '—';if(!enabled)return `${new Intl.NumberFormat('fa-IR').format(value)} تومان`;const value10=BigInt(value)*10n;return `${new Intl.NumberFormat('fa-IR').format(value10)} ریال`}
function inputValue(toman,enabled){const v=Number(toman);if(!Number.isSafeInteger(v)||v<0)return '';return String(enabled?BigInt(v)*10n:BigInt(v))}
function parseInput(raw,enabled){const normalized=toDigits(raw);if(!/^\d+$/.test(normalized))return null;let v;try{v=BigInt(normalized)}catch{return null}if(enabled&&v%10n!==0n)return null;if(enabled)v/=10n;if(v>BigInt(Number.MAX_SAFE_INTEGER))return null;return Number(v)}
window.SoknaFinalAmountCurrency={isEnabled,format,inputValue,parseInput};
})();
