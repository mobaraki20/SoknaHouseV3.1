<?php
declare(strict_types=1);
/** Shared Reports workspace markup. */
$reportRangeEnabled=$reportRangeEnabled??true;
// Calendar presets end today in Iran; historical ranges are custom.
$reportCivilToday=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tehran')))->format('Y-m-d');
$reportRangePreset=0;
$reportFromDate=\DateTimeImmutable::createFromFormat('!Y-m-d',(string)($from??''));
$reportToDate=\DateTimeImmutable::createFromFormat('!Y-m-d',(string)($to??''));
if($reportFromDate instanceof \DateTimeImmutable && $reportToDate instanceof \DateTimeImmutable){
    $reportInterval=$reportFromDate->diff($reportToDate);
    if($reportInterval->invert===0 && $reportFromDate->format('Y-m-d')===(string)$from && $reportToDate->format('Y-m-d')===$reportCivilToday){
        $reportRangePreset=match((int)$reportInterval->days){0=>1,6=>7,29=>30,default=>0};
    }
}
?>
<section class="sc-workspace sc-reports-workspace" data-reports data-report-civil-today="<?=htmlspecialchars($reportCivilToday,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')?>" data-api="<?=htmlspecialchars($workspaceApi,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')?>" data-focus="<?= htmlspecialchars($focus,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?>" data-can-expense-document="<?=!empty($canExpenseDocument)?'1':'0'?>" data-can-inventory-document="<?=!empty($canInventoryDocument)?'1':'0'?>" data-can-inventory-cost="<?=!empty($canInventoryCost)?'1':'0'?>" data-can-staff-consumption-document="<?=!empty($canStaffConsumptionDocument)?'1':'0'?>">
  <div class="sc-toolbar sc-local-nav sc-report-nav-toolbar">
  <nav class="sc-tabs sc-report-section-nav" aria-label="بخش‌های گزارش" data-report-section-nav role="tablist">
    <a href="#report-overview" id="report-tab-overview" aria-controls="report-overview" class="sc-tab" role="tab" aria-selected="true">خلاصه</a><a href="#report-operations" id="report-tab-operations" aria-controls="report-operations" class="sc-tab" role="tab" aria-selected="false">عملیات</a><a href="#report-inventory" id="report-tab-inventory" aria-controls="report-inventory" class="sc-tab" role="tab" aria-selected="false">انبار</a><a href="#report-margin" id="report-tab-margin" aria-controls="report-margin" class="sc-tab" role="tab" aria-selected="false">حاشیه مشارکت</a><?php if(!empty($pricingEnabled)): ?><a href="#report-pricing" id="report-tab-pricing" aria-controls="report-pricing" class="sc-tab" role="tab" aria-selected="false">قیمت‌گذاری محصولات</a><?php endif; ?><a href="#report-financial" id="report-tab-financial" aria-controls="report-financial" class="sc-tab" role="tab" aria-selected="false">مشتری و اقامتگاه</a><?php if($canAudit): ?><a href="#report-activity" id="report-tab-activity" aria-controls="report-activity" class="sc-tab" role="tab" aria-selected="false">فعالیت</a><?php endif; ?><a href="#report-tenders" id="report-tab-tenders" aria-controls="report-tenders" class="sc-tab" role="tab" aria-selected="false">پرداخت‌ها</a><a href="#report-trends" id="report-tab-trends" aria-controls="report-trends" class="sc-tab" role="tab" aria-selected="false">روند</a><a href="#report-item-sales" id="report-tab-item-sales" aria-controls="report-item-sales" class="sc-tab" role="tab" aria-selected="false">فروش محصولات</a><?php if(($canInvoiceHistory??false)): ?><a href="#report-invoices" id="report-tab-invoices" aria-controls="report-invoices" class="sc-tab" role="tab" aria-selected="false">فاکتورها</a><?php endif; ?>
  </nav>
  <?php if(!empty($workspaceDepartmentReport)): ?><a class="sc-button sc-button--secondary sc-report-department-link" data-report-department data-base-href="<?=htmlspecialchars($workspaceDepartmentReport,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')?>" href="<?=htmlspecialchars($workspaceDepartmentReport,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')?>">فروش بخش‌ها</a><?php endif; ?>
  </div>
  <section class="sc-toolbar sc-report-filter-toolbar" aria-label="فیلتر بازه گزارش">
    <form class="sc-report-range" data-report-form aria-label="بازه تقویمی ایران؛ مبنای روز کاری و روز بانکی در گزارش جداست">
      <div class="sc-segmented sc-report-presets" role="group" aria-label="بازه سریع">
        <button type="button" class="<?= $reportRangePreset===1?'is-active':'' ?>" data-range-days="1" <?= $reportRangeEnabled?'':'disabled' ?>>امروز تقویمی</button><button type="button" class="<?= $reportRangePreset===7?'is-active':'' ?>" data-range-days="7" <?= $reportRangeEnabled?'':'disabled' ?>>۷ روز</button><button type="button" class="<?= $reportRangePreset===30?'is-active':'' ?>" data-range-days="30" <?= $reportRangeEnabled?'':'disabled' ?>>۳۰ روز</button>
      </div>
      <label class="sc-field sc-report-range-field"><span class="sc-field__label">تاریخ شروع</span><input id="report-range-from" class="sc-control" type="date" name="from" value="<?= htmlspecialchars($from,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?>" aria-describedby="report-range-from-hint report-range-from-error" <?= $reportRangeEnabled?'':'disabled' ?>><small id="report-range-from-hint" class="sc-field__hint">تاریخ شمسی</small><span id="report-range-from-error" class="sc-field__error" data-report-date-error="from" hidden></span></label>
      <label class="sc-field sc-report-range-field"><span class="sc-field__label">تاریخ پایان</span><input id="report-range-to" class="sc-control" type="date" name="to" value="<?= htmlspecialchars($to,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?>" aria-describedby="report-range-to-hint report-range-to-error" <?= $reportRangeEnabled?'':'disabled' ?>><small id="report-range-to-hint" class="sc-field__hint">تاریخ شمسی</small><span id="report-range-to-error" class="sc-field__error" data-report-date-error="to" hidden></span></label>
      <div class="sc-actions sc-report-range-actions"><button class="sc-button" type="submit" <?= $reportRangeEnabled?'':'disabled' ?>>نمایش گزارش</button><details class="sc-report-export-disclosure"><summary aria-controls="report-export-options">دریافت فایل گزارش</summary><div id="report-export-options" class="sc-report-export-actions" role="group" aria-label="فایل‌های خروجی گزارش"><?php if(($workspaceExportCurrent??'')!==''): ?><a class="sc-button sc-button--secondary" data-export-current href="<?=htmlspecialchars($workspaceExportCurrent,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')?>"><?= !empty($workspaceSeparateAudit)?'Excel گزارش اصلی بدون فعالیت (.xlsx)':'Excel گزارش بازه (.xlsx)' ?></a><?php if(!empty($workspaceSeparateAudit)&&$canAudit): ?><a class="sc-button sc-button--secondary" data-export-with-activity href="<?=htmlspecialchars($workspaceExportCurrent,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')?>">Excel همراه فعالیت‌ها (.xlsx)</a><small class="sc-muted">برای خروجی همراه فعالیت‌ها، در صورت بیش از ۲۰۰۰ رخداد، بازه یا فیلتر فعالیت‌ها را محدود کنید.</small><?php endif; ?><?php endif; ?><?php if($canAudit): ?><?php if(($workspaceExportAnalytical??'')!==''): ?><a class="sc-button sc-button--secondary" data-export-analytical href="<?=htmlspecialchars($workspaceExportAnalytical,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')?>">Excel تحلیلی کامل (.xlsx)</a><?php endif; ?><?php endif; ?></div></details></div>
    </form>
  </section>
  <div class="sc-report-tools-row"><details class="sc-report-view-disclosure"><summary>نماهای ذخیره‌شده گزارش</summary>
  <div class="sc-toolbar sc-report-saved-views" data-report-saved-views aria-label="نماهای ذخیره‌شده گزارش">
    <label class="sc-field"><span class="sc-field__label">نمای ذخیره‌شده</span><select class="sc-control" data-report-view-list aria-label="انتخاب نمای ذخیره‌شده"><option value="">انتخاب نما…</option></select></label>
    <label class="sc-field"><span class="sc-field__label">نام نمای جدید</span><input class="sc-control" type="text" maxlength="48" autocomplete="off" data-report-view-name placeholder="مثلاً گزارش فروش هفته"></label>
    <div class="sc-actions"><button type="button" class="sc-button sc-button--secondary" data-report-view-save>ذخیره نما</button><button type="button" class="sc-button sc-button--secondary" data-report-view-delete disabled>حذف نمای انتخابی</button></div>
    <small class="sc-muted" data-report-view-status role="status" aria-live="polite">نماها برای حساب کاربری شما در سرور همین سامانه ذخیره می‌شوند.</small>
  </div>
  </details><details class="sc-report-basis-help" data-report-basis-help><summary aria-label="راهنمای محاسبه فروش" title="راهنمای محاسبه فروش">i</summary><p class="sc-muted sc-report-sales-basis">فروش نهایی شامل مالیات، پس از تخفیف و برگشت است؛ مبلغ فروش لزوماً دریافتی نقدی یا کارتخوان نیست. برای دریافتی‌ها بخش پرداخت‌ها را ببینید.</p></details></div>
  <div class="sc-alert" role="status" aria-live="polite" data-status hidden></div>
  <div class="sc-visually-hidden" data-report-section-intro role="status" aria-live="polite" aria-atomic="true" aria-labelledby="report-current-title" aria-describedby="report-current-description"><h2 id="report-current-title" data-report-current-title>خلاصه عملکرد.</h2><p id="report-current-description" data-report-current-description>مهم‌ترین شاخص‌های فروش و تخفیف را در یک نگاه ببین.</p></div>
  <section class="sc-report-section-anchor" id="report-overview" data-report-section="overview" role="tabpanel" aria-labelledby="report-tab-overview" aria-hidden="false">
  
  <div class="sc-summary-grid sc-report-summary" data-summary></div>
  <div class="sc-report-insight-grid">
    <section class="sc-card sc-report-insight-card"><div class="sc-card__body"><div class="sc-section-head"><div><h2>ترکیب عملیات</h2><p>منبع سفارش، لغوها و وضعیت فراخوان گارسون در همین بازه.</p></div></div><div class="sc-report-compact-stats" data-order-mix></div></div></section>
    <section class="sc-card sc-report-insight-card"><div class="sc-card__body"><div class="sc-section-head"><div><h2>مقصد تسویه</h2><p>سهم پرداخت مستقیم، حساب مشتری و حساب اقامتگاه از اسناد ثبت‌شده.</p></div></div><div class="sc-report-destinations" data-destinations></div></div></section>
  </div>
  </section>
  <section class="sc-card sc-report-operations-card sc-report-section-anchor" id="report-operations" data-report-section="operations" data-operations-report role="tabpanel" aria-labelledby="report-tab-operations" hidden aria-hidden="true">
    <div class="sc-card__body">
      <div class="sc-section-head"><div><h2>عملیات و کیفیت سرویس</h2><p>زمان پذیرش سفارش مهمان، مدت نشست میز و پاسخ فراخوان؛ میانگین‌ها فقط از زمان‌های ثبت‌شده و معتبر محاسبه می‌شوند.</p></div></div>
      <div class="sc-report-service-metrics" data-service-metrics></div>
      <div class="sc-report-operations-grid">
        <section><h3>وضعیت سفارش‌ها</h3><div class="sc-report-status-list" data-order-statuses></div></section>
        <section><h3>روز کاری / شیفت</h3><div class="sc-report-shift-list" data-operation-shifts></div></section>
      </div>
    </div>
  </section>
  <section class="sc-card sc-report-inventory-card sc-report-section-anchor" id="report-inventory" data-report-section="inventory" data-inventory-report role="tabpanel" aria-labelledby="report-tab-inventory" hidden aria-hidden="true">
    <div class="sc-card__body">
      <div class="sc-section-head"><div><h2>انبار و بهای مصرف</h2><p>هزینه‌های بازه بر مبنای زمان محلی وقوع/تحویل هستند؛ هزینه نامعلوم هرگز صفر فرض نمی‌شود.</p></div></div>
      <div class="sc-report-inventory-metrics" data-inventory-metrics></div>
      <div class="sc-alert sc-alert--warning" data-inventory-coverage hidden></div>
      <section class="sc-stack" id="purchase-price-changes" data-purchase-price-changes><div class="sc-section-head"><div><h3>تغییرات قیمت خرید</h3><p>مقایسه هر خرید با آخرین خرید معتبر و میانگین موزون قبل از همان خرید؛ اطلاعات هر خرید پس از ثبت تغییر نمی‌کند.</p></div></div><form class="sc-toolbar sc-toolbar--wrap" data-purchase-price-filters><label class="sc-field sc-field--compact"><span class="sc-field__label">کالا</span><select class="sc-control" name="inventory_item_id"><option value="">همه کالاها</option></select></label><label class="sc-field sc-field--compact"><span class="sc-field__label">دسته‌بندی</span><select class="sc-control" name="category"><option value="">همه دسته‌ها</option></select></label><label class="sc-field sc-field--compact"><span class="sc-field__label">تأمین‌کننده</span><select class="sc-control" name="supplier"><option value="">همه تأمین‌کننده‌ها</option></select></label><label class="sc-field sc-field--compact"><span class="sc-field__label">جهت</span><select class="sc-control" name="direction"><option value="">همه</option><option value="increase">افزایش</option><option value="decrease">کاهش</option><option value="unchanged">بدون تغییر</option><option value="baseline">مبنای اولیه</option></select></label><label class="sc-field sc-field--compact"><span class="sc-field__label">مرتب‌سازی</span><select class="sc-control" name="sort"><option value="latest">جدیدترین</option><option value="percent">بیشترین درصد تغییر</option><option value="impact">بیشترین اثر ریالی</option></select></label></form><div class="sc-report-service-metrics" data-purchase-price-summary></div><div class="sc-table-wrap"><table class="sc-table sc-table--responsive"><thead><tr><th>زمان</th><th>کالا</th><th>قیمت جدید</th><th>نسبت به خرید قبلی</th><th>نسبت به میانگین</th><th>اثر ریالی</th><th>رسید</th></tr></thead><tbody data-purchase-price-rows></tbody></table></div><div class="sc-report-status-list" data-purchase-price-item-stats></div></section>
    </div>
  </section>
  <section class="sc-card sc-report-margin-card sc-report-section-anchor" id="report-margin" data-report-section="margin" data-margin-report role="tabpanel" aria-labelledby="report-tab-margin" hidden aria-hidden="true">
    <div class="sc-card__body">
      <div class="sc-section-head"><div><h2>حاشیه مشارکت سفارش‌ها</h2><p>محور گزارش روز کاری سفارش است. درآمد و بهای مصرف با همان شناسهٔ آیتم سفارش تطبیق داده می‌شوند؛ مبنای قطعی، برآوردی و ناقص جداست. این عدد سود خالص کسب‌وکار نیست.</p></div></div>
      <div class="sc-report-service-metrics" data-margin-metrics></div>
      <div class="sc-alert sc-alert--warning" data-margin-coverage hidden></div>
      <div class="sc-report-operations-grid">
        <section><h3>آیتم‌ها</h3><div class="sc-report-status-list" data-margin-items></div></section>
        <section><h3>دسته‌بندی‌ها</h3><div class="sc-report-status-list" data-margin-categories></div></section>
      </div>
    </div>
  </section>
<?php if(!empty($pricingEnabled)): ?>
  <section class="sc-card sc-report-section-anchor" id="report-pricing" data-report-section="pricing" data-foodcost-pricing role="tabpanel" aria-labelledby="report-tab-pricing" hidden aria-hidden="true">
    <div class="sc-card__body sc-stack">
      <div class="sc-section-head"><div><h2>هزینه مواد و قیمت فروش محصولات</h2><p>مقایسه قیمت فروش با مواد مصرفی هر محصول، بر اساس قیمت‌های فعلی انبار. این عدد سود خالص نیست.</p></div></div>
      <div class="sc-alert sc-alert--warning" data-pricing-status role="status" aria-live="polite" hidden></div><div class="sc-pricing-overview" data-pricing-overview aria-label="خلاصه وضعیت هزینه مواد"></div>
      <div class="sc-toolbar sc-toolbar--wrap"><label class="sc-field"><span class="sc-field__label">جست‌وجو</span><input class="sc-control" type="search" data-pricing-search placeholder="نام محصول، سایز یا کد…"></label><label class="sc-field"><span class="sc-field__label">وضعیت هزینه</span><select class="sc-control" data-pricing-filter><option value="all">همه محصولات</option><option value="known">هزینه معتبر</option><option value="estimated">برآوردی</option><option value="needs_review">بدون رسپی یا ناقص</option></select></label><label class="sc-field"><span class="sc-field__label">مرتب‌سازی</span><select class="sc-control" data-pricing-sort><option value="ratio">بیشترین سهم هزینه مواد</option><option value="name">نام محصول</option><option value="price">بیشترین قیمت فروش</option></select></label><button type="button" class="sc-button sc-button--secondary sc-refresh-action" data-pricing-refresh aria-label="بازخوانی قیمت‌ها" title="بازخوانی قیمت‌ها"><svg class="sc-ui-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M20 11a8 8 0 0 0-14.1-5.2L4 8m0-5v5h5M4 13a8 8 0 0 0 14.1 5.2L20 16m0 5v-5h-5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></button><button type="button" class="sc-button sc-button--secondary" data-pricing-export disabled>دریافت فهرست قیمت‌ها</button></div>
      <p class="sc-muted" data-pricing-count role="status" aria-live="polite">در انتظار اطلاعات قیمت‌گذاری…</p>
      <p id="report-pricing-table-hint" class="sc-muted sc-pricing-table-hint">برای دیدن همه ستون‌ها، جدول را افقی جابه‌جا کنید؛ سرستون هنگام پیمایش ثابت می‌ماند.</p>
      <div class="sc-table-wrap sc-pricing-table-wrap" tabindex="0" role="region" aria-label="جدول قیمت‌گذاری محصولات" aria-describedby="report-pricing-table-hint"><table class="sc-table sc-table--responsive"><thead><tr><th>محصول / سایز</th><th>قیمت فروش</th><th>هزینه مواد</th><th>سهم هزینه مواد</th><th>فاصله قیمت و مواد</th><th>کیفیت داده</th><th>تاریخ مبنا</th></tr></thead><tbody data-pricing-rows></tbody></table></div>
      <div class="sc-actions" data-pricing-pager role="group" aria-label="صفحه‌بندی فهرست قیمت‌گذاری"></div>
    </div>
  </section>
  <?php endif; ?>
  <section class="sc-card sc-report-financial-context-card sc-report-section-anchor" id="report-financial" data-report-section="financial" data-financial-context-report role="tabpanel" aria-labelledby="report-tab-financial" hidden aria-hidden="true">
    <div class="sc-card__body">
      <div class="sc-section-head"><div><h2>حساب مشتری و اقامتگاه</h2><p>خالص مبلغ ثبت‌شده در اسناد این بازه است، نه مانده فعلی مشتری یا اقامتگاه. وضعیت انتقال‌ها مربوط به زمان مشاهده گزارش است.</p></div></div>
      <div class="sc-report-financial-context" data-financial-context></div>
      <div class="sc-alert sc-alert--warning" data-accommodation-attention hidden></div>
    </div>
  </section>
  <?php if($canAudit): ?>
  <section class="sc-card sc-report-activity-card sc-report-section-anchor" id="report-activity" data-report-section="activity" data-activity-report role="tabpanel" aria-labelledby="report-tab-activity" hidden aria-hidden="true">
    <div class="sc-card__body">
      <div class="sc-section-head"><div><h2>فعالیت کاربران و رخدادهای سامانه</h2><p>رخدادهای قابل ممیزی در بازه انتخابی؛ اطلاعات خصوصی دستگاه و اتصال در این نما نمایش داده نمی‌شود.</p></div></div>
      <form class="sc-report-activity-filters" data-activity-form>
        <label class="sc-field"><span class="sc-field__label">کاربر</span><select class="sc-control" name="actor_id"><option value="">همه کاربران</option></select></label>
        <label class="sc-field"><span class="sc-field__label">حوزه</span><select class="sc-control" name="family"><option value="">همه حوزه‌ها</option></select></label>
        <label class="sc-field sc-report-activity-search"><span class="sc-field__label">جستجو</span><input class="sc-control" type="search" name="q" maxlength="120" placeholder="نام کاربر، عملیات یا شناسه"></label>
        <button class="sc-button sc-button--secondary" type="submit">اعمال فیلتر</button>
      </form>
      <div class="sc-report-activity-summary" data-activity-summary></div>
      <div class="sc-alert sc-alert--danger" data-activity-error hidden></div>
      <div class="sc-report-activity-list" data-activity-list></div>
      <?php if(!empty($canActivityDetail)): ?>
      <section class="sc-report-activity-detail" data-activity-detail role="region" aria-label="سند مرتبط با رخداد" hidden>
        <div class="sc-report-activity-detail__head"><strong>سند مرتبط — فقط‌خواندنی</strong><button class="sc-button sc-button--secondary" type="button" data-activity-detail-close>بستن</button></div>
        <div data-activity-detail-body aria-live="polite"></div>
      </section>
      <?php endif; ?>
      <div class="sc-actions sc-report-activity-more"><button class="sc-button sc-button--secondary" type="button" data-activity-more hidden>نمایش بیشتر</button></div>
    </div>
  </section>
  <?php endif; ?>
  <section class="sc-card sc-report-tender-card sc-report-section-anchor" id="report-tenders" data-report-section="tenders" data-tender-report role="tabpanel" aria-labelledby="report-tab-tenders" hidden aria-hidden="true">
    <div class="sc-card__body">
      <div class="sc-section-head"><div><h2>روش‌های پرداخت</h2><p>روز کاری برای عملیات کافه؛ روز بانکی ایران برای تطبیق کارتخوان و انتقال بانکی.</p></div></div>
      <div class="sc-report-tender-axes">
        <section><div class="sc-report-axis-head"><strong>بر مبنای روز کاری</strong><small>با ساعت پایان روز کاری مجموعه</small></div><div class="sc-report-tender-totals" data-tender-business></div></section>
        <section><div class="sc-report-axis-head"><strong>بر مبنای روز بانکی ایران</strong><small>۰۰:۰۰ تا ۲۳:۵۹:۵۹ به وقت ایران</small></div><div class="sc-report-tender-totals" data-tender-civil></div></section>
      </div>
      <div class="sc-report-tender-breakdowns">
        <section><h3>تفکیک روز کاری / شیفت</h3><div data-tender-shifts></div></section>
        <section><h3>تفکیک روز بانکی</h3><div data-tender-civil-daily></div></section>
      </div>
      <div class="sc-alert sc-alert--warning" data-tender-coverage hidden></div>
      <div class="sc-report-cross-day" data-tender-cross-day></div>
    </div>
  </section>
  <section class="sc-card sc-report-section-anchor" id="report-item-sales" data-report-section="item-sales" role="tabpanel" aria-labelledby="report-tab-item-sales" hidden aria-hidden="true">
    <div class="sc-card__body sc-stack sc-item-sales-workspace">
      <div class="sc-section-head"><div><h2>فروش یک یا چند محصول</h2><p>انتخاب دسته، خانواده یا چند کالا؛ فروش تسویه‌شده به روز افتتاح حساب تعلق دارد و پس از برگشت محاسبه می‌شود.</p></div></div>
      <div class="sc-entity-editor__fields sc-item-sales-group-filters" aria-label="گزارش گروهی محصولات">
        <label class="sc-field"><span class="sc-field__label">دسته محصولات</span><select class="sc-control" data-item-sales-category><option value="">انتخاب دسته</option></select></label>
        <label class="sc-field"><span class="sc-field__label">خانواده کالا (اختیاری)</span><select class="sc-control" data-item-sales-family><option value="">تمام کالاهای دسته</option></select></label>
        <div class="sc-actions"><button type="button" class="sc-button sc-button--secondary" data-item-sales-group-run disabled>نمایش فروش دسته / خانواده</button></div>
      </div>
      <div class="sc-actions"><small class="sc-muted" data-item-groups-status role="status" aria-live="polite" hidden></small><button type="button" class="sc-button sc-button--secondary" data-item-groups-retry hidden>تلاش دوباره برای دریافت دسته‌ها</button></div>
      <div class="sc-entity-editor__fields sc-item-sales-keyword" aria-label="گزارش عبارت مشترک بین دسته‌ها">
        <label class="sc-field"><span class="sc-field__label">جمع محصولات با نام مشترک (مثلاً همه چای‌ها)</span><input type="search" class="sc-control" data-item-sales-keyword placeholder="مثلاً چای" maxlength="60" autocomplete="off"></label>
        <div class="sc-actions"><button type="button" class="sc-button sc-button--secondary" data-item-sales-keyword-run disabled>نمایش همه نام‌های مشابه</button></div>
      </div>
      <p class="sc-muted sc-item-sales-keyword-note">همه کالاهایی که عبارت واردشده در نامشان باشد، حتی در دسته‌های مختلف، محاسبه می‌شوند. این یک گروه موقت است؛ اقلام تحت پوشش در نتیجه مشخص‌اند.</p>
      <details class="sc-item-sales-individual">
        <summary>انتخاب محصولات مشخص (پیشرفته)</summary>
        <p class="sc-muted">برای مقایسه چند محصول خاص، نام یا کد را جست‌وجو و تا ۳۰ قلم انتخاب کنید.</p>
        <label class="sc-field"><span class="sc-field__label">جست‌وجوی محصول (نام یا کد)</span><input type="search" class="sc-control" data-item-sales-search placeholder="نام یا کد محصول" autocomplete="off" aria-controls="sc-item-sales-options"></label>
        <div data-item-sales-options id="sc-item-sales-options" class="sc-item-sales-options" aria-live="polite"></div>
        <div class="sc-item-sales-selection" data-item-sales-selection aria-label="محصولات انتخاب‌شده"></div>
        <div class="sc-entity-editor__fields sc-analytic-groups" data-analytic-groups aria-label="گروه‌های تحلیلی مستقل از دسته منو">
          <label class="sc-field"><span class="sc-field__label">گروه تحلیلی ذخیره‌شده</span><select class="sc-control" data-analytic-group-list><option value="">انتخاب گروه…</option></select></label>
          <label class="sc-field"><span class="sc-field__label">نام گروه تحلیلی</span><input class="sc-control" maxlength="48" type="text" autocomplete="off" data-analytic-group-name placeholder="مثلاً نوشیدنی‌های بدون کافئین"></label>
          <div class="sc-actions"><button type="button" class="sc-button sc-button--secondary" data-analytic-group-save>ذخیره این محصولات به‌عنوان گروه</button><button type="button" class="sc-button sc-button--secondary" data-analytic-group-run disabled>نمایش فروش گروه</button><button type="button" class="sc-button sc-button--secondary" data-analytic-group-delete disabled>حذف گروه</button></div>
          <small class="sc-muted" data-analytic-group-status role="status" aria-live="polite">گروه با شناسه محصولات در تنظیمات حساب همین میزبان ذخیره می‌شود؛ فروش هر بار از اسناد تسویه محاسبه خواهد شد.</small>
        </div>
        <div class="sc-actions"><button type="button" class="sc-button sc-button--secondary" data-item-sales-run disabled>مقایسه محصولات انتخابی</button></div>
      </details>
      <div class="sc-actions"><button type="button" class="sc-button sc-button--secondary" data-item-sales-export disabled aria-disabled="true">خروجی CSV همین گزارش</button></div>
      <div class="sc-alert sc-alert--info" data-item-sales-status role="status" aria-live="polite">دسته یا خانواده محصول را انتخاب کنید. برای مقایسه چند محصول مشخص، بخش پیشرفته را باز کنید.</div>
      <div data-item-sales-results class="sc-item-sales-results"></div>
      <details class="sc-item-sales-period-compare" data-item-sales-period-compare>
        <summary>مقایسه فروش با یک بازه زمانی دیگر</summary>
        <p class="sc-muted">همان کالاها یا گروه آخرین گزارش، با دو بازه مستقل بررسی می‌شوند. مبنا روز شروع حساب میز و فقط اسناد تسویه و برگشت است؛ Public تنها در محدوده همگام‌شده پاسخ می‌دهد.</p>
        <div class="sc-entity-editor__fields sc-item-sales-period-fields">
          <label class="sc-field"><span class="sc-field__label">شروع بازه مقایسه</span><input class="sc-control" type="date" data-item-sales-compare-from></label>
          <label class="sc-field"><span class="sc-field__label">پایان بازه مقایسه</span><input class="sc-control" type="date" data-item-sales-compare-to></label>
        </div>
        <div class="sc-actions"><button type="button" class="sc-button sc-button--secondary" data-item-sales-compare-run disabled>مقایسه با گزارش بالا</button></div>
        <div class="sc-muted" data-item-sales-compare-status role="status" aria-live="polite">ابتدا گزارش یک دسته، خانواده یا محصول را دریافت کنید.</div>
        <div data-item-sales-compare-results class="sc-item-sales-results" aria-live="polite"></div>
      </details>
    </div>
  </section>
  <div class="sc-report-grid sc-report-section-anchor" id="report-trends" data-report-section="trends" role="tabpanel" aria-labelledby="report-tab-trends" hidden aria-hidden="true">
    <section class="sc-card sc-report-panel sc-report-panel--trend"><div class="sc-card__body"><div class="sc-section-head"><div><h2>روند روزانه</h2><p><?=!empty($reportUsesSplitDayBasis)?'فروش بر اساس روز افتتاح حساب و دریافت‌ها بر اساس تاریخ پرداخت در بازه انتخابی.':'فروش خالص و تعداد تسویه در بازه انتخابی.'?></p></div></div><div class="sc-report-trends" data-daily></div></div></section>
    <section class="sc-card sc-report-panel"><div class="sc-card__body"><div class="sc-section-head"><div><h2>آیتم‌های برتر</h2><p>آیتم‌هایی که بیشترین فروش را در این بازه ساخته‌اند.</p></div></div><div class="sc-report-ranking" data-top></div><div class="sc-report-top-pager sc-actions" data-top-pager hidden aria-label="صفحه‌بندی آیتم‌های برتر"></div></div></section>
  </div>
<?php if(($canInvoiceHistory??false)): ?>
  <section class="sc-card sc-report-section-anchor" id="report-invoices" data-report-section="invoices" data-public-invoices data-api="<?=htmlspecialchars($workspaceApi,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')?>" role="tabpanel" aria-labelledby="report-tab-invoices" hidden aria-hidden="true">
    <div class="sc-card__body sc-stack sc-invoice-history">
      <div class="sc-section-head"><div><h2>آرشیو فاکتورها</h2><p>جست‌وجوی شماره یا میز؛ برای نام مشتری و تاریخچه کامل از مالی Local استفاده کنید.</p></div></div>
      <div class="sc-alert sc-alert--warning" data-invoice-scope role="status">در حال دریافت محدوده اسناد…</div>
      <form class="sc-toolbar sc-toolbar--wrap" data-invoice-history-form>
        <label class="sc-field"><span class="sc-field__label">شماره فاکتور یا میز</span><input class="sc-control" type="search" name="q" maxlength="100" placeholder="جست‌وجوی سند"></label>
        <label class="sc-field"><span class="sc-field__label">از روز کاری دریافت</span><input class="sc-control" type="date" name="from"></label>
        <label class="sc-field"><span class="sc-field__label">تا روز کاری دریافت</span><input class="sc-control" type="date" name="to"></label>
        <button type="submit" class="sc-button sc-button--secondary">جست‌وجو</button>
      </form>
      <div class="sc-alert sc-alert--danger" data-invoice-error hidden role="alert"></div>
      <div class="sc-invoice-history__list" data-invoice-list></div>
      <div class="sc-actions"><button type="button" class="sc-button sc-button--secondary" data-invoice-more hidden>نمایش بیشتر</button></div>
      <div class="sc-invoice-history__detail" data-invoice-detail hidden></div>
    </div>
  </section>
<?php endif; ?>
</section><script src="<?=htmlspecialchars($workspaceAsset('assets/staff-app/data-panels.js'),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')?>" defer></script>
<script src="<?=htmlspecialchars($workspaceAsset('assets/reports-workspace.js'),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')?>" defer></script>
<?php if(!empty($pricingEnabled)): ?><script src="<?=htmlspecialchars($workspaceAsset('assets/foodcost-pricing.js'),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')?>" defer></script><?php endif; ?>
