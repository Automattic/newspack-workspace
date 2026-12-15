# Newspack UI Motion

newspack-ui follows the shared Newspack motion rules in [`packages/motion/MOTION.md`](../../../../packages/motion/MOTION.md). Read those first. This file keeps only what belongs to newspack-ui's own components.

## Tokens

The `--newspack-ui-ease-*` and `--newspack-ui-duration-*` custom properties in `scss/variables/_index.scss` are generated from the `newspack-motion` package with `@include motion.custom-properties(newspack-ui)`, so they always match it. Use them inside newspack-ui. CSS that ships outside newspack-ui, where they may not be loaded, uses the package's compiled values instead.

Two tokens belong to newspack-ui alone:

| Token | Value | Use it for |
|-------|-------|------------|
| `--newspack-ui-ease-snackbar` | `ease` | Snackbars entering, leaving and stacking |
| `--newspack-ui-duration-snackbar` | 400ms | Snackbars |

## Modal steps

- On screens 600px and wider, a step that leaves fades over 120ms (the package's `$duration-exit`), and the next step fades in over `--newspack-ui-duration-reveal` after `--newspack-ui-modal-step-delay` (100ms). On phones the delay is 0ms and the leaving step is removed at once. Both are set in `scss/_modals.scss`.
- A step sets `--newspack-ui-follow-on-delay` to its own delay plus half of `--newspack-ui-duration-reveal`: 200ms on wider screens, 100ms on phones. The success icon reads it (`scss/elements/_icons.scss`). A new surface with follow-on content should set the same variable. A success icon on a screen that appears without a transition uses `var( --newspack-ui-follow-on-delay, 0ms )`, so it starts immediately.

## Scripts

- `getTransitionTime` in `js/utils` reads an element's computed transition durations and delays, so scripts wait on the transition rather than a timer.
- The bottom sheet's drag (`js/sheet-drag.js`): under reduced motion the sheet stops following the finger, but a long or quick enough swipe still closes it.

## Drawers

A modal container with `newspack-ui__modal-container--drawer` (`'drawer' => true` in `Newspack_UI::generate_modal()`) is a side drawer, run by `js/drawers.ts`.

- It slides its own width from the left or right edge on `--newspack-ui-ease-drawer`, and its backdrop fades on the same timing on `--newspack-ui-ease-out`. `openDrawer()` measures the drawer just before it opens and sets `--newspack-ui-drawer-duration` with `travelDuration()`, so a phone-wide drawer takes longer than the narrow one on wider screens. It closes on the duration it opened with. A drawer opened by setting `data-state` directly slides over the duration last measured, or `--newspack-ui-duration-modal` before `openDrawer()` has opened it.
- Under reduced motion it doesn't slide: it fades in and out over `--newspack-ui-duration-modal` on `--newspack-ui-ease-color`.
- `data-side="left"` or `"right"` sets the edge. `window.newspackUI.openDrawer( drawer, trigger )` sets it from the trigger: a trigger whose center is in the left half of the viewport opens it from the left, one in the right half from the right, and one on the center line from the end of the line of text. The side is physical, so in right-to-left text a trigger on the left still opens it from the left. With no trigger it opens from the end of the line of text. A drawer that last closed on the other side moves there without a slide before it opens, so it slides in from the side it opens on.
- Its content is `--newspack-ui-width-xs` wide, with its padding added around it, and it is the full width under 600px, where it still slides in from the side rather than rising as a bottom sheet, so it doesn't take the sheet's swipe to close. Clicking its backdrop closes it. A page restored from the back-forward cache with the drawer open closes it without the slide. Once set up, the drawer carries `data-drawer-ready`, so a trigger that opens it keeps following its link until the newspack-ui script has set it up.
- Triggers carry `aria-controls` with the drawer's ID (`window.newspackUI.connectDrawerTrigger( trigger, drawer )` sets it, with `aria-haspopup`); the script keeps their `aria-expanded` in step with the drawer.
