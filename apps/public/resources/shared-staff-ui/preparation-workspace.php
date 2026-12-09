<?php
/** Canonical Preparation workspace markup shared by Local and Public Staff hosts.
 * @var array<string,mixed> $preparationConfig
 */
$preparationConfig=is_array($preparationConfig??null)?$preparationConfig:[];
$prepE=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$prepMode=(string)($preparationConfig['mode']??'local');
$prepAttrs=[
    'data-preparation-workspace'=>'',
    'data-staff-ui-mode'=>$prepMode,
    'data-auto-load'=>(($preparationConfig['auto_load']??true)?'1':'0'),
];
foreach(['csrf'=>'data-csrf','api'=>'data-api'] as $key=>$attr){$value=(string)($preparationConfig[$key]??'');if($value!=='')$prepAttrs[$attr]=$value;}
$prepAttrHtml='';foreach($prepAttrs as $name=>$value)$prepAttrHtml.=' '.$name.($value===''?'':'="'.$prepE($value).'"');
?>
<section class="sc-workspace"<?=$prepAttrHtml?>>
  <button class="sc-button sc-button--secondary sc-refresh-action" type="button" data-refresh hidden aria-label="بازخوانی اطلاعات" title="بازخوانی اطلاعات"><svg class="sc-ui-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M20 11a8 8 0 0 0-14.1-5.2L4 8m0-5v5h5M4 13a8 8 0 0 0 14.1 5.2L20 16m0 5v-5h-5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></button>
  <section class="sc-preparation-panel">
    <div class="sc-preparation-summary" data-preparation-summary aria-live="polite"></div>
    <div class="sc-alert" role="status" aria-live="polite" data-status hidden></div>
    <div class="sc-preparation-groups" data-preparation-list></div>
  </section>
</section>
<script src="<?=\Sokna\Local\UI\ProductShell::asset('assets/staff-app/preparation-workspace.js')?>" defer></script>
