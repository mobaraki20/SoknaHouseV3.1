#!/usr/bin/env python3
"""Public guest-home UI parity: Local-aligned RTL layout and first-paint behavior."""
from __future__ import annotations
import json, math
from pathlib import Path
from playwright.sync_api import sync_playwright
ROOT=Path(__file__).resolve().parents[2]
RENDERER=ROOT/"apps/public/src/Guest/GuestPageRenderer.php"
CSS=ROOT/"apps/public/assets/scds/guest.css"
JS=ROOT/"apps/public/assets/scds/guest.js"
def require(ok: bool, code: str) -> None:
    if not ok: raise AssertionError(code)
def main() -> None:
    renderer=RENDERER.read_text(encoding="utf-8"); css=CSS.read_text(encoding="utf-8"); js=JS.read_text(encoding="utf-8")
    header=renderer.index("$html .= '<header class=\"sg-header\">")
    search=renderer.index("$html .= '<div class=\"sg-header-search\">",header)
    actions=renderer.index("$html .= '<div class=\"sg-header-actions\">",header)
    end=renderer.index("$html .= '</div></header>';",header)
    main_at=renderer.index("$html .= '<main class=\"sg-main\">'",header)
    require(header<search<actions<end<main_at,"PUBLIC_SEARCH_HEADER_ORDER")
    require(renderer.count('id=\"sg-menu-search\"')==1,"PUBLIC_SEARCH_MUST_RENDER_ONCE")
    require("data-sg-featured-item" in renderer and 'hidden aria-hidden=\"true\"' in renderer,"PUBLIC_FEATURED_INITIAL_HIDDEN_STATE")
    start=js.index("const renderScheduleVisibility=()=>"); links=js.index("const categoryLinks",start)
    require("renderScheduleVisibility();" in js[start:links],"PUBLIC_FEATURED_FIRST_PAINT")
    require("private function featuredItemsAcrossMenus" in renderer and "private function catalogRowsAcrossMenus" in renderer,"PUBLIC_FEATURED_CANDIDATES_ACROSS_ALL_MENUS")
    require("$featuredItems = $this->featuredItemsAcrossMenus(" in renderer and "$catalogRows = $this->catalogRowsAcrossMenus(" in renderer,"PUBLIC_FEATURED_GLOBAL_PROJECTION")
    require("const key = 'sokna:featured-rotation:v1:' + String(root.dataset.installationId || '');" in js,"PUBLIC_FEATURED_ROTATION_PER_INSTALLATION")
    require("card.hidden = !show;" in js and "featured.hidden = selected.size === 0;" in js,"PUBLIC_FEATURED_VISIBILITY_BINDING")
    require("button.textContent = step < 0 ? '→' : '←';" in js,"PUBLIC_CATEGORY_ARROW_INIT")
    require("prev.textContent = rtl() ? '→' : '←'; next.textContent = rtl() ? '←' : '→';" in js,"PUBLIC_CATEGORY_ARROW_RTL")
    require("body.sg-body .sg-app .sg-header-inner" in css and 'grid-template-areas:\"brand search actions\"' in css,"PUBLIC_HEADER_GRID")
    require("body.sg-body .sg-app .sg-featured>header strong{font-size:1.1rem;line-height:1.5}" in css,"PUBLIC_FEATURED_TITLE_SIZE")
    fixture="""<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"></head>
<body class="sg-body sg-mode-public __THEME__" style="--sg-content:1120px;--sg-line:#ddd;--sg-surface:#fff;--sg-canvas:#fff;--sg-text:#222;--sg-primary:#246;--sg-accent:#864;--sg-shadow-raised:0 6px 12px rgba(0,0,0,.1)">
<div class="sg-app"><header class="sg-header"><div class="sg-header-inner">
<div class="sg-brand"><span class="sg-brand-mark">S</span><div><strong>سکنا</strong><span>منوی عمومی</span></div></div>
<div class="sg-header-search"><section id="sg-menu-search" class="sg-search" data-sg-search-zone><div class="sg-search-panel">
<div class="sg-search-input-wrap"><button class="sg-search-open">⌕</button><input data-sg-search type="search"><button class="sg-search-clear" hidden>×</button></div>
<div class="sg-search-results" data-sg-search-results hidden>نتایج</div></div></section></div>
<div class="sg-header-actions"><button class="sg-header-events">رویدادها</button><span class="sg-table-badge">میز ۱</span></div>
</div></header><main class="sg-main"><section class="sg-featured"><header><strong>پیشنهادهای کافه</strong></header></section>
<div class="sg-category-rail"><nav class="sg-category-nav"><a>صبحانه</a><a>قهوه</a><a>غذا</a><a>نوشیدنی</a></nav></div></main></div></body></html>"""
    themes=["sg-theme-v2","sg-theme-v2 sg-v-header-compact","sg-theme-v2 sg-v-header-brand-forward","sg-theme-r2 sg-v-header-centered sg-v-typography-display"]
    widths=[320,350,360,375,390,430,560,600,640,720,721,768,1024,1440,1920]
    results=[]; errors=[]
    with sync_playwright() as p:
        browser=p.chromium.launch(headless=True); page=browser.new_page(viewport={"width":390,"height":900})
        page.on("pageerror",lambda e:errors.append(str(e)))
        for theme in themes:
            for width in widths:
                page.set_viewport_size({"width":width,"height":900})
                page.set_content(fixture.replace("__THEME__",theme),wait_until="domcontentloaded")
                page.add_style_tag(content=css)
                m=page.evaluate("""() => {
                  const r=s=>{const e=document.querySelector(s),b=e.getBoundingClientRect();return {left:b.left,right:b.right,top:b.top,width:b.width,height:b.height,display:getComputedStyle(e).display};};
                  const results=document.querySelector('[data-sg-search-results]');results.hidden=false;
                  return {doc:document.documentElement.scrollWidth,clientWidth:document.documentElement.clientWidth,header:r('.sg-header-inner'),brand:r('.sg-brand'),search:r('.sg-header-search'),actions:r('.sg-header-actions'),title:getComputedStyle(document.querySelector('.sg-featured>header strong')).fontSize,dir:getComputedStyle(document.querySelector('.sg-category-nav')).direction,popover:getComputedStyle(results).position};
                }""")
                require(m["doc"]<=width+1,f"PUBLIC_OVERFLOW_{theme}_{width}")
                require(m["header"]["display"]=="grid",f"PUBLIC_HEADER_GRID_{theme}_{width}")
                require(m["dir"]=="rtl",f"PUBLIC_CATEGORY_RTL_{theme}_{width}")
                require(m["popover"]=="absolute",f"PUBLIC_SEARCH_POPOVER_{theme}_{width}")
                require(math.isclose(float(m["title"].replace("px","")),17.6,abs_tol=.15),f"PUBLIC_TITLE_SIZE_{theme}_{width}")
                if width>720:
                    require(abs((m["search"]["left"]+m["search"]["width"]/2)-(m["header"]["left"]+m["header"]["width"]/2))<=1.1,f"PUBLIC_SEARCH_CENTER_{theme}_{width}: header={m['header']}, search={m['search']}, brand={m['brand']}, actions={m['actions']}")
                    require(m["brand"]["left"]>m["actions"]["left"],f"PUBLIC_DESKTOP_RTL_ORDER_{theme}_{width}")
                else:
                    require(m["search"]["top"]>=m["brand"]["top"]+m["brand"]["height"]-1,f"PUBLIC_MOBILE_SEARCH_ROW_{theme}_{width}")
                    require(abs((m["brand"]["top"]+m["brand"]["height"]/2)-(m["actions"]["top"]+m["actions"]["height"]/2))<=2,f"PUBLIC_MOBILE_ROW_ALIGN_{theme}_{width}")
                    require(m["brand"]["right"]>m["header"]["right"]-20 and m["actions"]["left"]<m["brand"]["left"],f"PUBLIC_MOBILE_RTL_ORDER_{theme}_{width}: brand={m['brand']}, actions={m['actions']}, header={m['header']}")
                results.append({"theme":theme,"width":width,"passed":True})
        page.set_viewport_size({"width":390,"height":900})
        page.set_content(fixture.replace("__THEME__","sg-theme-r2 sg-v-header-centered sg-v-typography-display"))
        page.add_style_tag(content=css)
        page.locator(".sg-app").evaluate("(el)=>el.classList.add('sg-keyboard-open','sg-search-active')")
        k=page.evaluate("""() => ({header:getComputedStyle(document.querySelector('.sg-header')).display,brand:getComputedStyle(document.querySelector('.sg-brand')).display,search:getComputedStyle(document.querySelector('.sg-header-search')).display,actions:getComputedStyle(document.querySelector('.sg-header-actions')).display,input:getComputedStyle(document.querySelector('[data-sg-search]')).display,width:document.documentElement.scrollWidth})""")
        require(k["header"]!="none" and k["search"]!="none" and k["input"]!="none","PUBLIC_KEYBOARD_SEARCH_VISIBLE")
        require(k["brand"]=="none" and k["actions"]=="none","PUBLIC_KEYBOARD_HEADER_COMPACT")
        require(k["width"]<=391,"PUBLIC_KEYBOARD_OVERFLOW")
        require(not errors,"PUBLIC_CHROMIUM_PAGE_ERROR")
        browser.close()
    print(json.dumps({"status":"PASS_PUBLIC_GUEST_UI_PARITY","themes":len(themes),"widths_per_theme":len(widths),"layout_configurations":len(results),"keyboard_search_visible":True,"featured_title":"1.1rem","featured_initial_render":True,"page_errors":len(errors)},ensure_ascii=False,indent=2))
if __name__=="__main__": main()
