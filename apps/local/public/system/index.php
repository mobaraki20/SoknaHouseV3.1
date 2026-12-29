<?php
declare(strict_types=1);
use Sokna\Local\UI\LocalPage;
use Sokna\Local\UI\ProductShell;
use Sokna\Local\UI\WebAction;
use Sokna\Local\UI\LocalUrl;
$core=require dirname(__DIR__).'/_app.php';
$user=LocalPage::requireAdmin($core);
$csrf=WebAction::csrfToken();
ProductShell::start($core,$user,'پشتیبانی و نگهداری','system','سلامت سامانه، به‌روزرسانی و پشتیبان‌گیری در یک فضای ساده و قابل‌فهم.',true);
?>
<section class="sc-workspace" data-system-workspace data-api="system/api.php" data-update-api="system/update-chunk.php" data-csrf="<?= htmlspecialchars($csrf,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?>">
  <div class="sc-toolbar sc-local-nav">
    <div class="sc-tabs" role="tablist" aria-label="بخش‌های نگهداری">
      <button class="sc-tab" type="button" role="tab" aria-selected="true" data-tab="health">سلامت سامانه</button>
      <button class="sc-tab" type="button" role="tab" aria-selected="false" data-tab="updates">به‌روزرسانی</button>
      <button class="sc-tab" type="button" role="tab" aria-selected="false" data-tab="recovery">پشتیبان‌گیری</button>
    </div>
    <div class="sc-actions"><button class="sc-button sc-button--secondary sc-refresh-action" type="button" data-refresh aria-label="بازخوانی اطلاعات" title="بازخوانی اطلاعات"><svg class="sc-ui-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M20 11a8 8 0 0 0-14.1-5.2L4 8m0-5v5h5M4 13a8 8 0 0 0 14.1 5.2L20 16m0 5v-5h-5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></button><a class="sc-button sc-button--secondary" href="<?= htmlspecialchars(LocalUrl::path('/integrations/'),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?>">مدیریت اتصال‌ها</a><a class="sc-button sc-button--secondary" href="<?= htmlspecialchars(LocalUrl::path('/printing/'),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?>">مدیریت چاپ</a><button class="sc-button sc-button--secondary" type="button" data-support data-page-action aria-label="دریافت بسته پشتیبانی">دریافت بسته پشتیبانی</button></div>
  </div>
  <div class="sc-alert" role="status" aria-live="polite" data-status hidden></div>
  <div class="sc-alert sc-alert--info" role="status" aria-live="polite" data-support-download hidden></div>

  <div class="sc-system-health-stack" data-panel="health">
    <section class="sc-data-panel sc-system-health-panel"><div class="sc-card__body sc-stack">
      <div class="sc-section-head"><div><h2>وضعیت کلی</h2><p data-health-summary-copy>بخش‌های مستقل سامانه در حال بررسی‌اند؛ نتیجه هر بخش به‌محض آماده‌شدن نمایش داده می‌شود.</p></div><span class="sc-badge" data-overall>در حال بررسی</span></div>
      <small class="sc-muted" data-health-probe-state>۰ از ۴ بررسی آماده است.</small>
      <div class="sc-readiness-strip" data-health-dimensions aria-label="لایه‌های آمادگی سامانه">
        <article class="sc-readiness-item"><span>دردسترس‌بودن سامانه</span><strong>در حال بررسی</strong><small>سامانه و اطلاعات کافه</small></article>
        <article class="sc-readiness-item"><span>آمادگی وابستگی‌ها</span><strong>در حال بررسی</strong><small>سرویس‌های دستگاه، زمان و بازیابی</small></article>
        <article class="sc-readiness-item"><span>قابل‌اجرا بودن گردش‌کارها</span><strong>در حال بررسی</strong><small>وب عمومی و چاپ</small></article>
      </div>
      <div class="sc-system-action-list" data-health-issues><div class="sc-empty">هنوز مورد نیازمند اقدام پیدا نشده است.</div></div>
    </div></section>
    <details class="sc-data-panel sc-system-technical" data-health-technical>
      <summary class="sc-disclosure__summary">جزئیات فنی و بررسی‌های سالم</summary>
      <div class="sc-card__body sc-stack"><div class="sc-maintenance-grid" data-components></div><div class="sc-card-grid" data-checks></div></div>
    </details>
  </div>

  <div class="sc-stack" data-panel="updates" hidden>
    <div class="sc-alert sc-alert--warning" role="status" aria-live="polite" data-updates-partial hidden></div>
    <div class="sc-system-split-grid">
    <section class="sc-card sc-system-operation-card"><div class="sc-card__body sc-stack">
      <div class="sc-section-head"><div><h2>به‌روزرسانی سامانه محلی</h2><p>فایل را انتخاب کن، بررسی کن و نصب کن.</p></div><span class="sc-badge sc-version-badge" data-local-current-version aria-label="نسخه نصب‌شده">—</span></div>
      <form data-update-upload class="sc-stack" enctype="multipart/form-data" hidden inert><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?>"><div class="sc-field"><label class="sc-field__label" for="sc-local-update-package">فایل به‌روزرسانی</label><div class="sc-file-picker" data-file-picker><input class="sc-file-picker__input" id="sc-local-update-package" type="file" name="package" accept=".zip,application/zip" required><button class="sc-button sc-button--secondary" type="button" data-file-trigger aria-controls="sc-local-update-package">انتخاب فایل</button><span class="sc-file-picker__name" data-file-name aria-live="polite">فایلی انتخاب نشده است</span></div></div><div class="sc-actions"><button class="sc-button" type="submit">بررسی فایل</button></div></form>
      <form data-maintenance-upload class="sc-stack" enctype="multipart/form-data">
        <div class="sc-field"><label class="sc-field__label" for="sc-maintenance-release-set">فایل به‌روزرسانی لوکال</label>
          <div class="sc-file-picker" data-file-picker>
            <input class="sc-file-picker__input" type="file" id="sc-maintenance-release-set" name="release_set" accept=".zip,application/zip" disabled required>
            <button class="sc-button sc-button--secondary" type="button" data-file-trigger aria-controls="sc-maintenance-release-set" disabled>انتخاب فایل</button>
            <span class="sc-file-picker__name" data-file-name aria-live="polite">فایلی انتخاب نشده است</span>
          </div>
        </div>
        <div class="sc-actions"><button class="sc-button sc-button--secondary" type="submit" disabled>بررسی فایل</button>
          <button class="sc-button" type="button" data-maintenance-activate disabled>نصب به‌روزرسانی</button></div>
      </form>
      <div class="sc-alert sc-alert--info" role="status" aria-live="polite" data-maintenance-upload-message hidden></div>
      <div class="sc-alert sc-event-feedback sc-alert--info" role="status" aria-live="polite" data-local-update-feedback hidden></div>
      <div class="sc-alert sc-alert--info" role="status" aria-live="polite" data-unified-updater-readiness>در حال بررسی آمادگی سرویس به‌روزرسانی…</div>
      <div class="sc-stack" data-maintenance-progress hidden aria-live="polite">
        <strong>وضعیت آخرین به‌روزرسانی</strong>
        <div class="sc-alert sc-alert--info" data-maintenance-progress-message>در حال بررسی وضعیت ثبت‌شده…</div>
        <button class="sc-button sc-button--secondary" type="button" data-maintenance-progress-refresh hidden>بررسی مجدد وضعیت</button>
      </div>
      <div class="sc-alert sc-alert--danger sc-stack" role="alert" data-local-update-last-failure hidden></div>
      <div class="sc-list-item" data-staged hidden>فایلی برای نصب آماده نشده است.</div>
      <details class="sc-system-advanced-maintenance"><summary>جزئیات فنی و بازیابی</summary><div class="sc-stack sc-system-advanced-maintenance__body">      <div class="sc-update-recovery-state" data-local-rollback-state><strong>امکان بازگشت</strong><span>در حال بررسی آخرین وضعیت سالم…</span></div><p class="sc-muted" data-maintenance-operation-detail></p><p class="sc-muted sc-canonical-id" data-maintenance-target-detail></p><p class="sc-muted">در نصب معمولی نیازی به این بخش نیست؛ هنگام عیب‌یابی استفاده می‌شود.</p><div class="sc-actions"><button class="sc-button sc-button--secondary" type="button" data-maintenance-connection-check>آزمایش اتصال</button></div><div class="sc-alert sc-alert--info" role="status" aria-live="polite" data-maintenance-connection-result hidden></div></div></details>
      <div class="sc-actions" data-legacy-local-actions hidden inert><button class="sc-button" type="button" data-activate>نصب به‌روزرسانی</button><button class="sc-button sc-button--secondary" type="button" data-repair>ترمیم نصب فعلی</button><button class="sc-button sc-button--secondary" type="button" data-discard-staged>لغو بسته آماده‌شده</button><button class="sc-button sc-button--danger" type="button" data-rollback>بازگشت به آخرین وضعیت سالم</button></div>
    </div></section>

    <section class="sc-card sc-system-operation-card"><div class="sc-card__body sc-stack">
      <div class="sc-section-head"><div><h2>به‌روزرسانی وب عمومی</h2><p>فایل را انتخاب کن، بررسی کن و نصب کن. اگر ارتباط قطع شود، ارسال قابل ادامه است.</p></div><span class="sc-badge sc-version-badge" data-public-current-version aria-label="نسخه گزارش‌شده وب عمومی">—</span><small class="sc-muted" data-public-build-version aria-label="شناسه ساخت وب عمومی" hidden></small></div><p class="sc-muted" data-public-version-evidence role="status" aria-live="polite">در انتظار استعلام نسخه زنده.</p>
      <form data-public-update-upload class="sc-stack" enctype="multipart/form-data"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?>"><div class="sc-field"><label class="sc-field__label" for="sc-public-update-package">فایل به‌روزرسانی وب عمومی</label><div class="sc-file-picker" data-file-picker><input class="sc-file-picker__input" id="sc-public-update-package" type="file" name="package" accept=".zip,application/zip" required><button class="sc-button sc-button--secondary" type="button" data-file-trigger aria-controls="sc-public-update-package">انتخاب فایل</button><span class="sc-file-picker__name" data-file-name aria-live="polite">فایلی انتخاب نشده است</span></div></div><div class="sc-actions sc-system-update-actions"><button class="sc-button" type="submit">بررسی فایل</button><button class="sc-button" type="button" data-public-activate>نصب به‌روزرسانی</button></div></form>
      <div class="sc-alert sc-event-feedback sc-alert--info" role="status" aria-live="polite" data-public-update-feedback hidden></div>
      <div class="sc-list-item" data-public-staged>فایلی برای نصب آماده نشده است.</div>
      <details class="sc-disclosure sc-system-emergency-disclosure"><summary><span>گزینه‌های پیشرفته و بازیابی</span></summary><div class="sc-stack sc-details-body">
        <div class="sc-update-recovery-state" data-public-rollback-state><strong>وضعیت بازگشت</strong><span>در حال بررسی آخرین وضعیت سالم…</span></div>
        <div class="sc-actions"><button class="sc-button sc-button--secondary" type="button" data-public-repair>ترمیم وب عمومی</button><button class="sc-button sc-button--danger" type="button" data-public-rollback>بازگشت به آخرین وضعیت سالم</button></div>
      </div></details>
      <details class="sc-disclosure sc-system-emergency-disclosure"><summary><span>دسترسی اضطراری وب عمومی</span></summary><div class="sc-stack sc-details-body"><p class="sc-muted">این بخش فقط زمانی استفاده می‌شود که دسترسی عادی به وب عمومی ممکن نباشد.</p><div class="sc-actions"><button class="sc-button sc-button--secondary" type="button" data-public-emergency-code>ساخت کد دسترسی اضطراری</button><a class="sc-button sc-button--secondary" data-public-emergency-link aria-disabled="true" tabindex="-1" target="_blank" rel="noopener">باز کردن صفحه اضطراری</a></div><div class="sc-alert sc-alert--warning sc-hidden sc-secret" data-public-emergency-secret></div></div></details>
    </div></section>
  </div>

  </div>

  <div class="sc-system-recovery-grid" data-panel="recovery" hidden>
    <section class="sc-card sc-system-operation-card sc-system-backup-card"><div class="sc-card__body sc-stack">
      <div class="sc-section-head"><div><h2>ساخت نسخه پشتیبان</h2><p>اطلاعات کسب‌وکار در یک فایل رمزگذاری‌شده ذخیره می‌شود.</p></div></div>
      <div class="sc-alert sc-alert--warning" role="status" aria-live="polite" data-auto-backup-status>در حال بررسی وضعیت پشتیبان‌گیری خودکار…</div>
      <details class="sc-disclosure" data-backup-automation-settings>
        <summary>تنظیم پشتیبان‌گیری خودکار (فقط مدیر)</summary>
        <div class="sc-stack sc-details-body">
          <p class="sc-muted">این امکان تا پایان آزمون ایمنی و بازیابی غیرفعال است. برای راه‌اندازی، اتصال امن یا استفاده مستقیم روی رایانه کافه لازم است.</p>
          <form data-backup-automation-form class="sc-stack" autocomplete="off">
            <label class="sc-field"><span class="sc-field__label">رمز بازیابی متعلق به مالک</span><input type="password" class="sc-control" data-auto-recovery-pass minlength="16" maxlength="1024" autocomplete="new-password"><small class="sc-help">حداقل ۱۶ نویسه؛ باید خارج از کامپیوتر کافه نگهداری شود.</small></label>
            <label class="sc-field"><span class="sc-field__label">تکرار رمز بازیابی</span><input type="password" class="sc-control" data-auto-recovery-repeat minlength="16" maxlength="1024" autocomplete="new-password"></label>
            <label class="sc-field"><span class="sc-field__label">رمز مدیر وب عمومی (فقط همین بار)</span><input type="password" class="sc-control" data-auto-public-admin-pass maxlength="1024" autocomplete="off"><small class="sc-help">فقط برای تمدید دسترسی امن به نسخه پشتیبان وب عمومی است؛ رمز در مرورگر نگهداری نمی‌شود.</small></label>
            <label class="sc-field"><input type="checkbox" data-auto-recovery-ack> تأیید می‌کنم نسخه مستقل رمز بازیابی را خارج از دستگاه کافه نگه داشته‌ام.</label>
            <div class="sc-actions"><button class="sc-button" type="button" data-auto-configure disabled>فعال‌سازی پس از تأیید نهایی</button><button class="sc-button sc-button--secondary" type="button" data-auto-renew disabled>تمدید اعتبارنامه آپلود</button><button class="sc-button sc-button--danger" type="button" data-auto-disable disabled>غیرفعال‌سازی</button></div>
          </form>
          <div class="sc-alert sc-alert--info" role="status" aria-live="polite" data-auto-backup-action-message hidden></div>
        </div>
      </details>
      <label class="sc-field"><span class="sc-field__label">رمز فایل پشتیبان</span><input class="sc-control" type="password" minlength="12" data-backup-pass autocomplete="new-password"><small class="sc-help">حداقل ۱۲ نویسه؛ این رمز برای بازیابی لازم است.</small></label>
      <label class="sc-field"><input type="checkbox" data-backup-disaster> پشتیبان حادثه با تاریخچه و تنظیمات چاپ (بدون بازاجرای صف تاریخی)</label>
      <p class="sc-muted" data-disaster-verification role="status">هنوز شاهد احراز محتوای پشتیبان حادثه خوانده نشده است.</p>
      <div class="sc-actions"><button class="sc-button" type="button" data-backup-create>ساخت و دانلود نسخه پشتیبان</button></div>
      <div class="sc-table-wrap"><table class="sc-table sc-table--responsive"><thead><tr><th>نسخه پشتیبان</th><th>حجم</th><th>عمل</th></tr></thead><tbody data-backups></tbody></table></div><p class="sc-muted" data-backup-history-status="manual" role="status"></p><button type="button" class="sc-button sc-button--secondary" data-backup-history-more="manual" hidden>نمایش فایل‌های قدیمی‌تر</button>
    </div></section>

    <section class="sc-card sc-system-operation-card"><div class="sc-card__body sc-stack">
      <div class="sc-section-head"><div><h2>بازیابی از فایل پشتیبان</h2><p>برای حفاظت اطلاعات، بازیابی فقط روی مقصد خالی یا نصب تازه‌ای که بدون تغییر بودن داده‌های اولیه آن تأیید شود انجام می‌شود.</p></div></div>
      <form data-recovery-upload class="sc-stack" enctype="multipart/form-data"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?>"><div class="sc-field"><label class="sc-field__label" for="sc-recovery-backup-file">فایل پشتیبان</label><div class="sc-file-picker" data-file-picker><input class="sc-file-picker__input" id="sc-recovery-backup-file" type="file" name="backup" required><button class="sc-button sc-button--secondary" type="button" data-file-trigger aria-controls="sc-recovery-backup-file">انتخاب فایل</button><span class="sc-file-picker__name" data-file-name aria-live="polite">فایلی انتخاب نشده است</span></div></div><div class="sc-actions"><button class="sc-button sc-button--secondary" type="submit">بارگذاری فایل پشتیبان</button></div></form>
      <details class="sc-disclosure"><summary>فایل‌های قبلاً بارگذاری‌شده برای بازیابی</summary><p class="sc-muted">وجود فایل به معنی بررسی یا آمادگی بازیابی نیست. فایل و رمز باید در فرایند بازیابی بررسی شوند.</p><div class="sc-table-wrap"><table class="sc-table sc-table--responsive"><thead><tr><th>فایل بارگذاری‌شده</th><th>حجم</th><th>عمل</th></tr></thead><tbody data-uploaded-backups></tbody></table></div><p class="sc-muted" data-backup-history-status="uploaded" role="status"></p><button type="button" class="sc-button sc-button--secondary" data-backup-history-more="uploaded" hidden>نمایش فایل‌های قدیمی‌تر</button></details>
      <input type="hidden" data-restore-id>
      <label class="sc-field"><span class="sc-field__label">رمز فایل پشتیبان</span><input class="sc-control" type="password" data-restore-pass autocomplete="off"></label>
      <div class="sc-actions"><button class="sc-button sc-button--secondary" type="button" data-backup-inspect disabled>بررسی فایل</button><button class="sc-button sc-button--danger" type="button" data-backup-restore disabled>بازیابی اطلاعات</button></div>
      <div class="sc-alert sc-alert--info" role="status" aria-live="polite" data-backup-manifest>ابتدا فایل پشتیبان را انتخاب و بارگذاری کن.</div>
    </div></section>
  </div>
</section>
<script src="<?=ProductShell::asset('assets/system-diagnostics.js')?>" defer></script>
<?php ProductShell::end(); ?>
