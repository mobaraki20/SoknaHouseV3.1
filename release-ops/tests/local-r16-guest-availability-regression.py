#!/usr/bin/env python3
"""Source contracts for Local R16 guest family price and live availability coherence."""
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]

def read(path: str) -> str:
    return (ROOT / path).read_text(encoding="utf-8")

renderer = read("apps/local/src/Domain/GuestLan/GuestLanPageRenderer.php")
gateway = read("apps/local/src/Domain/GuestLan/GuestLanGatewayService.php")
guest = read("apps/local/public/assets/scds/guest.js")
projection = read("apps/local/src/Domain/PublicEdge/PublicProjectionBuilder.php")

query = "SELECT id,available FROM items WHERE lifecycle_status='active' AND guest_visible=1 AND sellable_kind='menu_item'"
assert query in gateway and query in projection
assert "ORDER BY id" in gateway
assert "private function guestItemAvailabilityView(): array" in gateway
assert "guest_item_availability_version" in gateway
assert "guest_item_availability" in gateway
assert "availability_version" in gateway
for key in ("orders_accepting.cafe", "orders_accepting.kitchen", "orders_accepting.bar"):
    assert f"settingBool('{key}'" in gateway

assert "data-guest-item-availability-version" in renderer
assert "$guestItemAvailabilityVersion" in renderer
display = renderer.split("private function displayPrice(", 1)[1].split("\n    private function", 1)[0]
assert "schedule_open" in display and "schedule_visible" in display and "available" in display
assert "order_available" not in display

assert "appliedAvailabilityVersion" in guest
assert "availability_version:appliedAvailabilityVersion" in guest
assert "applyGuestAvailability(body)" in guest
assert "guest_item_availability_version" in guest
assert "guest_item_availability" in guest
assert "setItemAvailability(acceptance)" in guest
assert "refreshFamilyPriceCards()" in guest
assert "familyDisplayPrice" in guest
family_price = guest.split("const familyDisplayPrice =", 1)[1].split("const refreshFamilyPriceCards", 1)[0]
assert "member.available" in family_price and "member.schedule_open" in family_price and "member.schedule_visible" in family_price
assert "member.order_available" not in family_price
assert "const priceText=familyDisplayPrice(item)" in guest
assert "const price=familyDisplayPrice(suggested)" in guest
assert "data-sg-family-price" in renderer
availability = guest.split("const applyGuestAvailability=", 1)[1].split("let projectionCursor=", 1)[0]
assert "item.available=Boolean(state&&state.available===true)" in availability
assert "component.available=Boolean(componentState&&componentState.available===true)" in availability
assert "setItemAvailability(acceptance)" in availability
update_ui = guest.split("const setItemAvailability =", 1)[1].split("const cartLineKey", 1)[0]
assert "refreshFamilyPriceCards()" in update_ui and "renderSearchResults()" in update_ui
watch = guest.split("const projectionWatch=async()=>", 1)[1].split("const resumeProjectionWatch", 1)[0]
assert "availability_version:appliedAvailabilityVersion" in watch
assert "applyGuestAvailability(body)" in watch

print("PASS: Local R16 live availability is versioned, privacy-bounded, uses the existing Local watch, and keeps family price ranges consistent across catalog, featured cards, search and suggestions.")
