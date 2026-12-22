# Newspack UI Utility Classes

All utility classes must be used inside a `.newspack-ui` wrapper element.

---

## Stack Layout

Stack is the primary layout primitive. It uses flexbox and automatically resets child margins so spacing is controlled by `gap` alone.

**Base class:** `newspack-ui__stack`
Default direction is `row`, default gap is `spacer-2` (12px).

### Direction

| Class | Effect |
|-------|--------|
| `newspack-ui__stack--horizontal` | `flex-direction: row` |
| `newspack-ui__stack--vertical` | `flex-direction: column` |
| `newspack-ui__stack--vertical-below-mobile` | `flex-direction: column` under 600px; combine with `--horizontal` to switch to a row from 600px |

### Gap

`newspack-ui__stack--gap-{n}` — overrides the default gap. `n` is `0–12` or `half`.

| Step | Value |
|------|-------|
| 0 | 0 |
| half | 4px |
| 1 | 8px |
| 2 | 12px |
| 3 | 16px |
| 4 | 20px |
| 5 | 24px |
| 6 | 32px |
| 7 | 36px |
| 8 | 40px |
| 9 | 48px |
| 10 | 56px |
| 11 | 64px |
| 12 | 72px |

### Alignment

`newspack-ui__stack--align-{value}` — sets `align-items`.

| Class | Value |
|-------|-------|
| `--align-start` | `flex-start` |
| `--align-center` | `center` |
| `--align-end` | `flex-end` |
| `--align-stretch` | `stretch` |
| `--align-baseline` | `baseline` |

### Justify

`newspack-ui__stack--justify-{value}` — sets `justify-content`.

| Class | Value |
|-------|-------|
| `--justify-start` | `flex-start` |
| `--justify-center` | `center` |
| `--justify-end` | `flex-end` |
| `--justify-between` | `space-between` |

### Wrap

| Class | Effect |
|-------|--------|
| `newspack-ui__stack--wrap` | `flex-wrap: wrap` |

### Example

```html
<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-3 newspack-ui__stack--align-center">
  <p>Item one</p>
  <p>Item two</p>
</div>
```

---

## Link

`newspack-ui__link` styles a quiet text link for minor actions (small, medium weight, underline at 50% of the text color). It works on `<a>` and `<button>`, and pads its hit area to at least 24px tall, 44px under a coarse pointer, without changing layout.

| Class | Effect |
|-------|--------|
| `newspack-ui__link` | Text link in the text color |
| `newspack-ui__link--muted` | Muted color, no underline (e.g. secondary navigation such as Sign out). Disabled links, such as a resend countdown, also turn muted, at regular weight |

```html
<a class="newspack-ui__link" href="#">Forgot password?</a>
<button type="button" class="newspack-ui__link">Change</button>
```

---

## Meter

`newspack-ui__meter` is a thin bar that shows an amount out of a known total, such as gifts left in a period. Set the fill's width with an inline `width` percentage, not `inline-size`, which `wp_kses_post()` strips. The bar fills from the start edge, so it mirrors in right-to-left languages.

| Class | Fill color |
|-------|------------|
| `newspack-ui__meter` | Text color, on a border-color track |
| `newspack-ui__meter--primary` | `--newspack-ui-color-mark`, the color of a checked checkbox or radio. With the Theme style (the block theme), it is the button background from the global styles, or the accent color when no button color is set; a color too pale to read against the background (APCA Lc under 45) falls back to the text color. Without the Theme style (the classic theme), it is the text color, like a primary button |
| `newspack-ui__meter--success` | `--newspack-ui-color-success` |
| `newspack-ui__meter--warning` | `--newspack-ui-color-warning-dot` |
| `newspack-ui__meter--error` | `--newspack-ui-color-error` |

To use another color, set `--newspack-ui-meter-color` on the meter or on any ancestor. It wins over the modifiers, and newspack-ui never sets it itself. Never let the color carry meaning on its own: the text next to the bar states the value, and the state when there is one.

Always show the value as visible text next to the bar: a bar alone cannot be read to an exact amount. Then pick the markup for what assistive technology should hear.

When the visible text reads as the value, hide the bar from assistive technology:

```html
<p>7 of 10 left</p>
<div class="newspack-ui__meter" aria-hidden="true">
	<span class="newspack-ui__meter__fill" style="width: 70%"></span>
</div>
```

When the text next to the bar is only a name, make the bar a `meter` that carries the value, and hide the visible value so it is not read twice:

```html
<p id="gifts-label">Gift articles</p>
<p aria-hidden="true">7 of 10 left</p>
<div class="newspack-ui__meter newspack-ui__meter--primary" role="meter" aria-labelledby="gifts-label" aria-valuemin="0" aria-valuemax="10" aria-valuenow="7" aria-valuetext="7 of 10 left">
	<span class="newspack-ui__meter__fill" style="width: 70%"></span>
</div>
```

In content filtered by `wp_kses_post()`, such as notice messages and modal content, use the first pattern: kses keeps `role` and `aria-labelledby` but strips the `aria-value*` attributes, so a `meter` there would have no value.

---

## Range slider

A plain `input[type="range"]` inside `.newspack-ui` needs no class. It draws the browser's native slider with no field box, full width in a 20px control area, tinted with the text color (`--newspack-ui-color-text`). It sets `appearance: auto`, so a theme rule that strips native range styling, such as the classic theme's `appearance: none`, cannot remove the track. The track and thumb follow the scheme of the surface the slider sits on (`--newspack-ui-surface-color-scheme`), which the Theme style prints only when the page's scheme differs from the fields'; otherwise they follow `--newspack-ui-color-scheme`. Number, date, time, color and select controls follow `--newspack-ui-color-scheme`, the field's scheme. Keyboard focus draws the focus ring and halo; a disabled slider takes the disabled ink.

Unlike a `meter`, a slider is a control: give it a visible `<label>`, and show the current value as text when the reader needs the exact number.

```html
<label for="text-size">Text size</label>
<input id="text-size" type="range" min="80" max="140" step="10" value="100">
```

---

## Switch

A checkbox with the switch role and a drawn track, for a setting that applies at once. It works with or without a `.newspack-ui` container. Print it with the PHP helper, which prints nothing without a label and falls back to the plain switch when only one icon is given:

```php
Newspack_UI::print_switch(
	[
		'label'      => __( 'Dark mode', 'newspack-plugin' ),
		'hide_label' => true,      // Screen readers only.
		'icon_off'   => 'shadow',  // Any Newspack_UI_Icons name. Both icons or neither.
		'icon_on'    => 'moon',
		'class'      => 'newspack-ui__switch--inherit-color',
	]
);
```

`get_switch()` returns the same markup. Both also take `id`, `name`, `value`, `checked` and `disabled`. The input has `autocomplete="off"`. A modal strips the switch role and the icons from its `content` unless you pass `content_is_safe`, which prints all of `content` as it is, so escape everything else in it.

| Class | Description |
|-------|-------------|
| `newspack-ui__switch` | The `<label>` around the text, the input and the track |
| `newspack-ui__switch__label` | The text; add `screen-reader-text` to hide it |
| `newspack-ui__switch__input` | The native checkbox, `role="switch"` |
| `newspack-ui__switch__track` | The drawing, hidden from screen readers |
| `newspack-ui__switch--icons` | Larger track with an icon for each state, read from `--newspack-ui-switch-icon-off` and `--newspack-ui-switch-icon-on` |
| `newspack-ui__switch--inherit-color` | Takes the color of the surrounding text, for headers and other colored surfaces |

---

## Spacing (Margin)

`newspack-ui__spacing-{side}--{n}` — sets margin on one side. `n` is `0–12` (same scale as stack gaps above).

Sides: `top`, `bottom`, `left`, `right`.

```html
<h4 class="newspack-ui__font--m newspack-ui__spacing-top--0">No top margin</h4>
<div class="newspack-ui__spacing-bottom--5">24px bottom margin</div>
```

> **Note:** Spacing classes are only necessary when overriding margins outside of a stack context. Prefer using stack gap for spacing between sibling elements.

---

## Typography

`newspack-ui__font--{size}` — sets font size and matching line height.

| Class | Size | Type role |
|-------|------|-----------|
| `newspack-ui__font--2xs` | 12px / 16px | caption |
| `newspack-ui__font--xs` | 14px / 20px | small |
| `newspack-ui__font--s` | 16px / 24px (default) | body |
| `newspack-ui__font--m` | 20px / 28px | title-m |
| `newspack-ui__font--l` | 24px / 32px, 28px / 36px from 782px | title-l |
| `newspack-ui__font--xl` | 32px / 40px | display |
| `newspack-ui__font--2xl` | 34px to 42px | |
| `newspack-ui__font--3xl` | 36px to 48px | |
| `newspack-ui__font--4xl` | 40px to 64px | |
| `newspack-ui__font--5xl` | 42px to 80px | |
| `newspack-ui__font--6xl` | 44px to 96px | |

`2xl` to `6xl` scale with the viewport width between those sizes. `m`, `l` and `xl` also set letter spacing (`--newspack-ui-letter-spacing-title-m`, `-title-l` and `-display`).

The type roles are also available as tokens: `--newspack-ui-font-size-{role}` and `--newspack-ui-line-height-{role}` (unitless).

Headings without a size class get a role by level: `h1` gets title-l, `h2` title-m, and `h3` to `h6` body. This applies inside any `.newspack-ui` element and, when `.newspack-ui` is on `<body>` (logged-in My Account), only inside the My Account content and modals, so the theme's own headings keep their sizes.

Weight modifiers:

| Class | Effect |
|-------|--------|
| `newspack-ui__font--bold` | `font-weight: var(--newspack-ui-font-weight-strong)` |
| `newspack-ui__font--medium` | `font-weight: var(--newspack-ui-font-weight-medium)` |
| `newspack-ui__font--normal` | `font-weight: var(--newspack-ui-font-weight-regular)` |

---

## Color

`newspack-ui__color--{scale}-{step}` — sets `color`.

| Scale | Steps available |
|-------|----------------|
| `neutral` | 0, 5, 10, 20, 30, 40, 50, 60, 70, 80, 90, 100 |
| `primary` | 0, 5, 10, 20, 30, 40, 50, 60, 70, 80, 90, 100 |
| `success` | 0, 5, 50, 60 |
| `error` | 0, 5, 50, 60, 70, 80 |
| `warning` | 0, 5, 30, 40, 50, 60 |

```html
<p class="newspack-ui__color--neutral-70">Muted text</p>
```

---

## Position

| Class | Effect |
|-------|--------|
| `position-relative` | `position: relative` |
| `position-absolute` | `position: absolute` |
| `position-fixed` | `position: fixed` |
| `position-sticky` | `position: sticky` |
| `position-static` | `position: static` |
| `position-inherit` | `position: inherit` |
| `position-initial` | `position: initial` |

---

## Visibility

| Class | Effect |
|-------|--------|
| `hidden` | `display: none` |
| `overflow-hidden` | `overflow: hidden` |
