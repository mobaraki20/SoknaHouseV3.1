#!/usr/bin/env python3
"""Source-only regression assertions for Local R15. No install or database mutation."""
from pathlib import Path
import re

ROOT = Path(__file__).resolve().parents[2]

def read(path: str) -> str:
    return (ROOT / path).read_text(encoding="utf-8")

inventory = read("apps/local/resources/local-managed-files-v1.json")
assert "database/migrations/0101_local_followups_marketing_subscribers.sql" in inventory

prep = read("apps/local/src/Domain/Preparation/PreparationService.php")
assert "closeOldOrderFollowups" in prep
assert "order_preparation_adjustment_followups" in prep
assert "preparation_ack_status_preserved'=>'pending'" in prep
assert "ORDER BY o.created_at DESC,o.id DESC" in prep
assert "can_manage_carryover" in prep
assert "table_session_status" in prep and "table_session_ended_reason" in prep
assert "account_closed" in prep
close_method = prep[prep.index("public function closeOldOrderFollowups"):prep.index("public function acknowledgeAdjustment")]
assert "$order['status']!=='completed'" in close_method
assert "$session['status']!=='closed'" in close_method and "$session['ended_reason']!=='checkout'" in close_method
assert "order_account_not_closed" in close_method

local_preparation_ui = read("apps/local/public/assets/staff-app/preparation-workspace.js")
assert "order.account_closed===true" in local_preparation_ui
assert "حساب هنوز بسته نشده؛ پیگیری باز می‌ماند." in local_preparation_ui

for path in (
    "apps/local/public/assets/staff-app/preparation-workspace.js",
    "apps/public/assets/staff-app/preparation-workspace.js",
):
    source = read(path)
    assert "carryover" in source and "روزهای قبل" in source
    assert "String(b.created_at" in source
    assert "String(b.created_at||'').localeCompare(String(a.created_at||''))" in source

reports = read("apps/local/src/Domain/Reporting/ReportingService.php")
assert "ORDER BY net_sales DESC,l.item_id_snapshot" in reports
assert not re.search(r"ORDER BY net_sales DESC,l\.item_id_snapshot LIMIT 20", reports)
archive = read("apps/public/src/Http/PublicReportArchiveRange.php")
assert "'top_items'=>$top" in archive and "array_slice($top,0,20)" not in archive
for path in (
    "apps/local/public/assets/reports-workspace.js",
    "apps/public/assets/reports-workspace.js",
    "apps/local/resources/shared-staff-ui/reports-workspace.php",
    "apps/public/resources/shared-staff-ui/reports-workspace.php",
):
    assert "data-top-pager" in read(path)

subscribers = read("apps/local/src/Domain/Integrations/SubscriberService.php")
assert "public function archive(" in subscribers and "public function restore(" in subscribers
assert "subscriber_balance_not_zero" in subscribers and "balanceTx($subscriberId)" in subscribers
assert "SELECT id,name,active,archived_at FROM subscribers WHERE id=? FOR UPDATE" in subscribers
assert "subscriber['archived_at']!==null" in subscribers and "subscriber_archived" in subscribers
assert "SELECT id,archived_at FROM subscribers WHERE id=? FOR UPDATE" in subscribers
assert "WHERE id=? AND archived_at IS NULL" in subscribers
catalog = read("apps/local/src/Domain/Sellables/CatalogAdminService.php")
for method, following in (("retireItem", "restoreItem"), ("restoreItem", "retireCategory")):
    body = catalog[catalog.index(f"public function {method}("):catalog.index(f"public function {following}(", catalog.index(f"public function {method}("))]
    assert "$this->lockFeaturedSlotsTx();" in body

finance = read("apps/local/src/Domain/Finance/FinanceWorkspaceService.php")
assert "archived_at IS NOT NULL" in finance and "'archived_count'" in finance
assert "archived_at IS NULL" in finance
assert "archived" in read("apps/local/resources/shared-staff-ui/subscribers-workspace.php")
for path in ("apps/local/public/assets/staff-app/data-panels.js","apps/public/assets/staff-app/data-panels.js"):
    assert "sc-subscriber-row" in read(path)

marketing = read("apps/local/src/Domain/Marketing/MarketingService.php")
assert "target_url" in marketing and "LIMIT 3" in marketing and "targetUrl(" in marketing
assert "invalid_target_url" in marketing
assert "name=\"target_url\"" in read("apps/local/public/marketing/index.php")
api = read("apps/local/public/subscribers/api.php")
assert "دسترسی به آرشیو مشتریان مجاز نیست" in api and "دسترسی به پرونده آرشیوشده مجاز نیست" in api

assert "category-aware round-robin" in catalog
assert "featuredCandidateIds" in catalog and "featured_candidate_ids" in catalog
assert "count+$additional>5" not in catalog
projection = read("apps/local/src/Domain/PublicEdge/PublicProjectionBuilder.php")
assert "'featured_order'=>$this->featuredOrderSnapshot()" in projection
assert "private function featuredOrderSnapshot()" in projection
assert "count+$additional>5" not in catalog
catalog_ui = read("apps/local/public/assets/catalog-workspace.js")
assert "guest_schedule_view" in catalog and "guestScheduleView()" in catalog
assert "featuredScheduleContext" in catalog_ui and "featuredCandidateStatus" in catalog_ui
assert "اکنون در دست‌کم یک منوی فعال قابل نمایش" in catalog_ui
assert "خارج از ساعت سرو" in catalog_ui and "پنهان از مهمان" in catalog_ui and "ناموجود" in catalog_ui

assert "function featuredItemsSorted()" in catalog_ui and "snap.featured_order" in catalog_ui
assert "featured_family_id" in catalog_ui and "snap.variant_families" in catalog_ui
assert "function featuredLimitInfo()" in catalog_ui and "پنج مورد واجد شرایط" in catalog_ui
assert "function renderOrderDialog()" in catalog_ui and "function openOrdering(kind)" in catalog_ui

assert "حداکثر ۵ آیتم ویژه" not in catalog_ui

for path in (
    "apps/local/src/Domain/GuestLan/GuestLanPageRenderer.php",
    "apps/public/src/Guest/GuestPageRenderer.php",
):
    source = read(path)
    assert "campaignStripHtml" in source and "safeCampaignTarget" in source
    assert "featuredScheduleEligible" in source and "displayPrice" in source
    assert "catalogAvailable" in source and "scheduleOpen" in source
    assert "data-sg-open-events" in source
    assert "data-featured-category" in source and "data-featured-position" in source
    assert "featuredOrderMap" in source and "familyPosition" in source
    assert "array_slice($featuredItems,0,5)" not in source
    assert "از '.self::money" not in source
    assert "data-schedule-menu-key" in source

for path in ("apps/local/public/assets/scds/guest.js","apps/public/assets/scds/guest.js"):
    source = read(path)
    assert "selectFeaturedItems" in source and "last_by_category" in source
    assert "applyFeaturedRotation" in source
    assert "document.addEventListener('click'" in source
    assert "featuredRotationSignature" in source
migration = read("apps/local/database/migrations/0101_local_followups_marketing_subscribers.sql")
assert "order_preparation_adjustment_followups" in migration
assert "archived_at" in migration and "target_url" in migration

for path in ("apps/local/public/assets/scds/guest.css","apps/public/assets/scds/guest.css"):
    assert "block-size:clamp(48px,12vw,60px)" in read(path)
guest_renderer = read("apps/local/src/Domain/GuestLan/GuestLanPageRenderer.php")
guest_js = read("apps/local/public/assets/scds/guest.js")
guest_css = read("apps/local/public/assets/scds/guest.css")
marketing_js = read("apps/local/public/assets/marketing-workspace.js")
product_css = read("apps/local/public/assets/product-ui.css")
assert "data-sg-banner-controls" in guest_renderer and "data-sg-banner-index" in guest_renderer
assert "aria-roledescription=\"carousel\"" in guest_renderer and "data-sg-banner-prev" in guest_renderer and "data-sg-banner-next" in guest_renderer
assert "ArrowLeft" in guest_js and "ArrowRight" in guest_js and "scrollIntoView" in guest_js
banner_controls = guest_js.split("qa('[data-sg-banner-rail]')",1)[1].split("document.addEventListener('keydown'",1)[0]
assert "setInterval" not in banner_controls
assert ".sg-marketing-strip__controls" in guest_css and "object-fit:contain" in guest_css
assert "variant==='master'?'master':'card'" in marketing_js and "width_px" in marketing_js and "height_px" in marketing_js
assert "sc-marketing-ratio-warning" in marketing_js and ".sc-marketing-cover-preview.is-campaign-cover" in product_css
assert ".sc-featured-status--ready" in product_css
assert "ناموجود" in guest_js and "detailPrice.hidden=needsVariantSelection" in guest_js

print("PASS: Local R15C source contracts, closed-account preparation followups, archive safety, report paging, compact campaign links, featured rotation, and price-range rendering.")
