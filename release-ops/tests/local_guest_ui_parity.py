#!/usr/bin/env python3
"""Targeted Local guest-menu parity regression: exact source, real Chromium, no business data."""
from __future__ import annotations

import json
import math
from pathlib import Path

from playwright.sync_api import sync_playwright

ROOT = Path(__file__).resolve().parents[2]
RENDERER = ROOT / "apps/local/src/Domain/GuestLan/GuestLanPageRenderer.php"
CSS = ROOT / "apps/local/public/assets/scds/guest.css"
JS = ROOT / "apps/local/public/assets/scds/guest.js"

def require(condition: bool, code: str) -> None:
    if not condition:
        raise AssertionError(code)

def main() -> None:
    renderer = RENDERER.read_text(encoding="utf-8")
    css = CSS.read_text(encoding="utf-8")
    js = JS.read_text(encoding="utf-8")

    header_start = renderer.index("$html .= '<header class=\"sg-header\">")
    search_start = renderer.index("$html .= '<div class=\"sg-header-search\">", header_start)
    actions_start = renderer.index("$html .= '<div class=\"sg-header-actions\">", header_start)
    header_end = renderer.index("$html .= '</div></header>';", header_start)
    main_start = renderer.index("$html .= '<main class=\"sg-main\">'", header_start)
    require(header_start < search_start < actions_start < header_end < main_start,
            "LOCAL_SEARCH_MUST_BE_INSIDE_HEADER_BETWEEN_BRAND_AND_ACTIONS")
    require(renderer.count('id=\"sg-menu-search\"') == 1, "LOCAL_SEARCH_MUST_RENDER_ONCE")
    require(renderer.index("$searchIcon='") < header_start, "LOCAL_SEARCH_ICONS_MUST_BE_READY_BEFORE_HEADER")
    require("body.sg-body .sg-app .sg-header-inner" in css and
            "grid-template-areas:\"brand search actions\"" in css,
            "LOCAL_SHARED_HEADER_GRID_MISSING")
    require("body.sg-body .sg-app.sg-keyboard-open .sg-header{display:block}" in css,
            "LOCAL_KEYBOARD_SEARCH_VISIBILITY_OVERRIDE_MISSING")

    render_fn = js.index("const renderScheduleVisibility=()=>")
    category_links = js.index("const categoryLinks", render_fn)
    require("renderScheduleVisibility();" in js[render_fn:category_links],
            "LOCAL_INITIAL_FEATURED_AND_SCHEDULE_RENDER_MISSING")
    require("button.textContent = step < 0 ? '→' : '←';" in js,
            "LOCAL_CATEGORY_INITIAL_ARROW_DIRECTION_MISMATCH")
    require("prev.textContent = rtl() ? '→' : '←'; next.textContent = rtl() ? '←' : '→';" in js,
            "LOCAL_CATEGORY_RTL_ARROW_DIRECTION_MISMATCH")

    require("private function featuredItemsAcrossMenus" in renderer and
            "private function catalogRowsAcrossMenus" in renderer,
            "LOCAL_FEATURED_CANDIDATES_ACROSS_ALL_MENUS")
    require("$featuredItems = $this->featuredItemsAcrossMenus(" in renderer and
            "$catalogRows = $this->catalogRowsAcrossMenus(" in renderer,
            "LOCAL_FEATURED_GLOBAL_PROJECTION")
    require("const key='sokna:featured-rotation:v1:'+String(root.dataset.installationId||'');" in js,
            "LOCAL_FEATURED_ROTATION_PER_INSTALLATION")
    preview = (ROOT / "apps/local/public/assets/guest-content-workspace.js").read_text(encoding="utf-8")
    require("featuredItems:[...featuredItemMap.values()].sort(sortRows)" in preview and
            "previewFeaturedRows(featuredCandidates)" in preview,
            "LOCAL_PREVIEW_FEATURED_ACROSS_MENUS")

    require("private function featuredItemsAcrossMenus" in renderer and
            "private function catalogRowsAcrossMenus" in renderer,
            "LOCAL_FEATURED_CANDIDATES_ACROSS_ALL_MENUS")
    require("$featuredItems = $this->featuredItemsAcrossMenus(" in renderer and
            "$catalogRows = $this->catalogRowsAcrossMenus(" in renderer,
            "LOCAL_FEATURED_GLOBAL_PROJECTION")
    require("const key='sokna:featured-rotation:v1:'+String(root.dataset.installationId||'');" in js,
            "LOCAL_FEATURED_ROTATION_PER_INSTALLATION")
    preview = (ROOT / "apps/local/public/assets/guest-content-workspace.js").read_text(encoding="utf-8")
    require("featuredItems:[...featuredItemMap.values()].sort(sortRows)" in preview and
            "previewFeaturedRows(featuredCandidates)" in preview,
            "LOCAL_PREVIEW_FEATURED_ACROSS_MENUS")

    fixture = """<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"></head>
<body class="sg-body sg-mode-public sg-theme-v2 __VARIANT__"><div class="sg-app" data-sg-app>
<header class="sg-header"><div class="sg-header-inner">
<div class="sg-brand"><span class="sg-brand-mark" aria-hidden="true">S</span><div><strong>سکنا</strong><span>منوی عمومی</span></div></div>
<div class="sg-header-search"><section id="sg-menu-search" class="sg-search" data-sg-search-zone><div class="sg-search-panel">
<div class="sg-search-input-wrap"><button class="sg-search-open">⌕</button><input data-sg-search type="search" placeholder="جست‌وجوی منو"><button class="sg-search-clear" hidden>×</button></div>
<div class="sg-search-results" data-sg-search-results hidden>نتایج</div></div></section></div>
<div class="sg-header-actions"><button class="sg-header-events">رویدادها</button><span class="sg-table-badge">میز ۱</span></div>
</div></header>
<main class="sg-main"><section class="sg-featured"><header><strong>پیشنهادهای کافه</strong></header></section>
<div class="sg-category-rail"><nav class="sg-category-nav" data-sg-rail="category"><a>صبحانه</a><a>قهوه</a><a>غذا</a><a>نوشیدنی</a></nav></div>
</main></div></body></html>"""

    variants = ["", "sg-v-header-compact", "sg-v-header-brand-forward"]
    widths = [320, 350, 360, 375, 390, 430, 560, 720, 721, 768, 1024, 1440, 1920]
    results = []
    errors = []
    with sync_playwright() as p:
        browser = p.chromium.launch(headless=True)
        page = browser.new_page(viewport={"width": 390, "height": 900}, device_scale_factor=1)
        page.on("pageerror", lambda error: errors.append(str(error)))
        for variant in variants:
            for width in widths:
                page.set_viewport_size({"width": width, "height": 900})
                page.set_content(fixture.replace("__VARIANT__", variant), wait_until="domcontentloaded")
                page.add_style_tag(content=css)
                page.wait_for_timeout(20)
                m = page.evaluate("""() => {
                  const rect = selector => {
                    const el = document.querySelector(selector);
                    const r = el.getBoundingClientRect();
                    return {x:r.x,left:r.left,right:r.right,y:r.y,width:r.width,height:r.height,
                            display:getComputedStyle(el).display};
                  };
                  return {
                    docWidth:document.documentElement.scrollWidth,
                    header:rect('.sg-header-inner'),brand:rect('.sg-brand'),
                    search:rect('.sg-header-search'),actions:rect('.sg-header-actions'),
                    titleFont:getComputedStyle(document.querySelector('.sg-featured>header strong')).fontSize,
                    categoryDirection:getComputedStyle(document.querySelector('.sg-category-nav')).direction
                  };
                }""")
                require(m["docWidth"] <= width + 1, f"LOCAL_HORIZONTAL_OVERFLOW_{variant}_{width}")
                require(m["header"]["display"] == "grid", f"LOCAL_HEADER_NOT_GRID_{variant}_{width}")
                require(m["categoryDirection"] == "rtl", f"LOCAL_CATEGORY_RAIL_NOT_RTL_{variant}_{width}")
                require(math.isclose(float(m["titleFont"].replace("px","")), 17.6, abs_tol=0.15),
                        f"LOCAL_FEATURED_TITLE_SCALE_{variant}_{width}")
                if width > 720:
                    center = m["search"]["left"] + m["search"]["width"] / 2
                    require(abs(center - width / 2) <= 1.1, f"LOCAL_DESKTOP_SEARCH_NOT_CENTERED_{variant}_{width}")
                    require(m["brand"]["left"] > m["actions"]["left"], f"LOCAL_DESKTOP_RTL_ORDER_{variant}_{width}")
                else:
                    require(m["search"]["y"] >= m["brand"]["y"] + m["brand"]["height"] - 1,
                            f"LOCAL_MOBILE_SEARCH_NOT_SECOND_ROW_{variant}_{width}")
                    require(abs((m["brand"]["y"] + m["brand"]["height"] / 2) - (m["actions"]["y"] + m["actions"]["height"] / 2)) <= 2,
                            f"LOCAL_MOBILE_BRAND_ACTION_CENTER_MISMATCH_{variant}_{width}_{m['brand']['y']}_{m['actions']['y']}")
                    require(m["brand"]["right"] > width - 20 and m["actions"]["left"] < m["brand"]["left"],
                            f"LOCAL_MOBILE_RTL_ORDER_{variant}_{width}")
                results.append({"variant": variant or "default", "width": width, "passed": True})

        page.set_viewport_size({"width": 390, "height": 900})
        page.set_content(fixture.replace("__VARIANT__", "sg-v-header-compact"), wait_until="domcontentloaded")
        page.add_style_tag(content=css)
        page.locator(".sg-app").evaluate("(el) => el.classList.add('sg-keyboard-open')")
        keyboard = page.evaluate("""() => ({
          header:getComputedStyle(document.querySelector('.sg-header')).display,
          brand:getComputedStyle(document.querySelector('.sg-brand')).display,
          search:getComputedStyle(document.querySelector('.sg-header-search')).display,
          actions:getComputedStyle(document.querySelector('.sg-header-actions')).display,
          input:getComputedStyle(document.querySelector('[data-sg-search]')).display,
          docWidth:document.documentElement.scrollWidth
        })""")
        require(keyboard["header"] != "none" and keyboard["search"] != "none" and keyboard["input"] != "none",
                "LOCAL_KEYBOARD_SEARCH_NOT_VISIBLE")
        require(keyboard["brand"] == "none" and keyboard["actions"] == "none",
                "LOCAL_KEYBOARD_HEADER_NOT_COMPACT")
        require(keyboard["docWidth"] <= 391, "LOCAL_KEYBOARD_HORIZONTAL_OVERFLOW")
        require(not errors, "LOCAL_CHROMIUM_PAGE_ERROR")

        browser.close()

    print(json.dumps({
        "status": "PASS_LOCAL_GUEST_UI_PARITY",
        "variant_count": len(variants),
        "viewport_widths_per_variant": len(widths),
        "layout_configurations": len(results),
        "keyboard_search_visible": True,
        "category_rtl": True,
        "featured_title": "1.1rem",
        "page_errors": len(errors)
    }, ensure_ascii=False, indent=2))

if __name__ == "__main__":
    main()
