# Mobile QA checklist — seating map (390 px screen)

Run on a real phone or a 390 × 844 viewport. Record pass/fail for each item.

## Setup
- Open an event with a coordinate-based hall (Vavilon / "Основной зал").
- Use a guest (not admin) session. Clear cart and localStorage before each run.

## Edge-row taps
- [ ] The whole hall fits on screen without horizontal scroll.
- [ ] Tap a seat in the first (top) row: it becomes selected (aria-pressed=true) and the seat chip appears in the summary.
- [ ] Tap a seat in the last (bottom) row: same result.
- [ ] Tap a seat in the leftmost and rightmost columns: same result.
- [ ] No "wrong seat selected" (tap on one seat highlights a neighbour).

## Double-tap guard
- [ ] Tap the same seat twice quickly: only one hold is created (cart count = 1, not 2).
- [ ] Tap two different seats in rapid succession: both are held; no 500/409 error.
- [ ] While a hold is in flight, tapping another seat does not crash or duplicate.

## Sticky checkout bar
- [ ] Scroll the page so the map is partially off-screen: the summary bar (chips, total, "Далее") stays visible above the bottom nav.
- [ ] The bottom nav (5 tabs) does not overlap the "Далее" button.
- [ ] Tapping "Далее" with seats selected opens the contacts step.

## Retry on network failure
- [ ] Throttle network to "Slow 3G" or disable mid-hold: a "Повторяем" toast appears.
- [ ] After recovery, the seat is held once (not duplicated) and shows as selected.
- [ ] If the hold truly failed, the seat is not marked selected and an error toast is shown.

## Accessibility
- [ ] Tab key moves focus between seats; Enter/Space selects the focused seat.
- [ ] Screen reader announces "Ряд X, место Y — свободно".

## Record
- Device / browser / date:
- Result: pass / fail (note failing items):
