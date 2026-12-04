# Email Renderers

The **WooCommerce (WC) rendering engine** for Newspack newsletters — a second renderer that turns a newsletter's Gutenberg blocks into email-safe HTML, running alongside the legacy MJML renderer and selected per-site by a feature flag.

It's built on the [WooCommerce Email Editor package](https://github.com/woocommerce/woocommerce/tree/trunk/packages/php/email-editor), so newsletters render through real WordPress block output instead of a bespoke MJML template. The legacy `Newspack_Newsletters_Renderer` stays in place; the flag decides which engine a site uses at runtime, so the WC engine can roll out gradually and roll back instantly.

Everything here is in the `Newspack\Newsletters\Email_Renderers` namespace, autoloaded via the Composer classmap on `includes/`. The `blocks/` override files are classmapped too, but the registry also loads them eagerly so they self-register without anything referencing them by name — see [Adding an override](#adding-an-override).

### Package version

This code targets `woocommerce/email-editor` **`2.20.1`** (pinned in `composer.json`). It depends on the exact rendered markup and renderer APIs of that release — `Full_Bleed_Sections` and the `blocks/` overrides in particular parse the package's canvas output. On a WooCommerce site the same package is also shipped by Woo core through its own jetpack-autoloader, which loads the single highest version site-wide, so the actually-loaded classes may be **newer** than the pin. The render path degrades gracefully (structure mismatch → no-op band, bad override → fail closed), so a drift produces plain-but-correct email rather than a fatal — but a future Woo bump that reshapes the canvas markup can silently disable full-bleed banding or an override. When bumping the pin (or when Woo core moves ahead of it), smoke-test full-bleed sections and the overridden blocks against the loaded version.

## Reference model: vanilla WordPress, not MJML

When deciding what "correct" output is for a block under the WC engine, **compare against vanilla WordPress block output — not the legacy MJML rendering.** Many MJML choices were workarounds for MJML's own constraints, not deliberate design. Treat MJML divergences as suspect, and only add an override (below) when the package output genuinely diverges from WP.

The audit and per-block tracking live in Linear: **NEWS-1901** (audit), **NEWS-1904** (per-block).

## Architecture & data flow

The flag selects the engine. The **editor refresh** renders through it and saves the result into the `newspack_email_html` meta — that saved HTML is what gets sent.

```
                  Feature_Flag::is_enabled()
                            │
      editor refresh (src/editor/mjml) branches on the flag
              ┌─────────────┴─────────────┐
           flag ON                      flag OFF
              │                            │
   post-html → render_wc        post-mjml → client MJML compile
              │                            │
              └──────► newspack_email_html ◄┘   (saved by the editor)
                            │
              ESP send reads it (retrieve_email_html)
```

- **`active_engine()`** reads the flag and returns `'wc'` or `'mjml'`. The editor refresh (`refreshEmailHtml`) branches on it: WC → the `post-html` REST endpoint → `Renderer_Controller::render_wc()`; MJML → the `post-mjml` endpoint + a client-side compile. The resulting HTML is saved to the `newspack_email_html` meta.
- **`render_wc()`** is the WC render entry, called by the `post-html` round-trip. It renders the **saved** post (the WC engine re-fetches by ID, so unsaved content is ignored).
- **At send**, the ESP provider **reads** the saved `newspack_email_html` (`Newspack_Newsletters_Renderer::retrieve_email_html`) — it doesn't re-render. `send_newsletter()` additionally **stamps** the producing engine on the post (it does not write the HTML). A sent newsletter never re-renders, so the stamp survives a later flag flip.
- The boundary is narrow: everything downstream (ESPs, tracking, layouts) just reads `newspack_email_html` and doesn't care which engine produced it.

## Components

### `Feature_Flag` — `class-feature-flag.php`
Whether the WC renderer is on. **Off by default.** Precedence (low → high):

1. Option `newspack_newsletters_use_woo_renderer`
2. Constant `NEWSPACK_NEWSLETTERS_WOO_RENDERER`
3. Filter `newspack_newsletters_use_woo_renderer`

```php
add_filter( 'newspack_newsletters_use_woo_renderer', '__return_true' ); // force on
```

### `Renderer_Controller` — `class-renderer-controller.php`
Engine resolution, the WC render entry, and the producing-engine stamp.

- **`active_engine(): string`** — `'wc'` or `'mjml'` from the flag.
- **`render_wc( ?WP_Post ): string`** — renders via the package; returns `''` (never fatals) on bad input / missing package / thrown error.
- **`get_rendering_post(): ?WP_Post`** — the post currently rendering. The theme filter needs it because the package applies theme.json with no post argument and doesn't set the global `$post`.
- **`stamp_renderer()` / `get_post_renderer()`** — write/read the `newspack_newsletter_renderer` meta. Lossy toward MJML: only an exact `'wc'` stamp resolves to `'wc'`; absent/anything else → `'mjml'` (so pre-feature newsletters resolve correctly).

Constants: `ENGINE_WC`, `ENGINE_MJML`, `RENDERER_META`.

### `Editor_Bootstrap` — `class-editor-bootstrap.php`
Boots the package and wires it to the newsletters CPT. `init()` is idempotent and bails when the package is absent. It:

1. Boots the package container (unconditionally — see below), first replacing the package's logger with `Editor_Logger` (`class-editor-logger.php`). The default logger writes every level to `debug.log` whenever `WP_DEBUG_LOG` is on, including routine info lines on every request; `Editor_Logger` keeps warnings and errors and drops notice, info and debug. When WooCommerce's block email editor is enabled, WooCommerce installs its own logger on `woocommerce_init`, so its threshold (`woocommerce_email_editor_logging_threshold`, warning by default) and log destination apply instead.
2. Opts the CPT into the editor **only when `Feature_Flag::is_enabled()`** (via `add_post_type()`), and — again only when the flag is on — re-asserts Newspack's canonical CPT args at `init:11` (`reassert_cpt_when_enabled()`), since the package re-registers opted-in post types with email defaults at `init:10`. With the flag off the package registers nothing at `init:10`, so the re-assertion is skipped rather than run as duplicate work every request.
3. Registers the wrapping block template (`templates/newspack-newsletter.html`).
4. Runs the public-status gate on `template_redirect` at priority 0, ahead of the package's front-end takeover (`enforce_public_status_gate()`; see the flag-on behavior below).
5. Wires per-newsletter theme.json via `woocommerce_email_editor_theme_json` → `Theme_Json_Builder::build()`.
6. Wires the override registry (`Block_Renderer_Registry::init()`).

**Why the boot is unconditional but the CPT opt-in is flag-gated.** The boot itself runs for both flag states (one boot path; it must run before `init` so the package's own `init` callbacks register in time, and the WC-engine tests call `init()` directly regardless of flag). What is gated is the **CPT opt-in** in `add_post_type()`, because the package's `Email_Editor::initialize()` registers a `single_template` filter (`load_email_preview_template`) that only takes over post types present in `woocommerce_email_editor_post_types`. Left ungated, a *public* newsletter (one set for both email and web) rendered on the **front end** through the package's bare email-preview template — no theme header, footer or sidebar — instead of the theme's standard single template. (Email-only blocks stayed hidden even then: `Newspack_Newsletters::remove_visibility_hidden_block()` is a `render_block` filter that still runs under the package's template, so the regression was the theme wrapper only.) Gating the opt-in keeps a flag-off site on the legacy (MJML) behavior. The editor takeover in `Newspack_Newsletters_Editor` is separately flag-gated; the opt-in gate closes the front-end path it never covered.

The flag is read lazily inside `add_post_type()`, so the option and constant (always set in time) and any `newspack_newsletters_use_woo_renderer` filter registered before `init:10` are honored; a filter added after `init:10` half-engages, because `register_email_post_types()` and `Templates::initialize()` read the list once at that priority and cache it. With the flag off the boot still registers site-wide machinery, but it is either additive or post-type-gated: a `sent` post status, the email-editor preview REST routes, an `email-contents` block-pattern category, a `post_types` field on the `wp_template` REST response, and a `safe_style_css` KSES allow-list widening (`display` + `mso-*`). None of it engages the front-end template path.

**Flag-on front-end behavior.** The opt-in gate above covers the flag-*off* default. With the flag *on* the CPT is opted in, nothing removes the package's `single_template` filter, and a public newsletter renders through the bare email-preview template. That template runs no loop, so Newspack's `the_post`-hooked content gate (`Newspack_Newsletters::fix_public_status()`) never fires under it, and a web-restricted newsletter at `publish` served its full text to anonymous readers. `enforce_public_status_gate()` closes that on the template path: it runs the same gate on `template_redirect` at priority 0, ahead of the takeover, so the post is corrected to `private` and the refreshed request 404s for anonymous readers, matching the flag-off path. It gates two routes, because `Email_Editor::get_current_post()` reads `$_GET['post']` before the global post and `single_template` is filtered on every singular request: the newsletter's own permalink, and any other single post's URL with `?post=<newsletter-id>` appended, which the main query cannot see. The second route is corrected without the refresh, since the post the reader asked for has to keep rendering.

**Scope of that claim.** The gate covers requests that go through the template hierarchy. It does not cover an anonymous core REST read of the CPT (`show_in_rest => true` with no capability gate on `publish`), which reaches neither `the_post` nor `template_redirect`; that route serves the web-visible subset of a `publish` newsletter with the flag on or off, so it predates the WC engine and needs its own fix (NPPD-2753). The other thing the canvas skips is the loop. It does apply `the_content` (the package renders `core/post-content` through its own callback, which applies the filter), but `the_post` never fires, and that is the hook Newspack's content gate records a restricted post on (`Content_Gate::restrict_post()`; its `the_content` filter returns only what that hook recorded). So a *public* newsletter matched by a content gate was served whole with no gate once the flag went on, while the flag-off page cut it to the gate's visible-paragraph count (NPPD-2754). `stage_content_gate()` closes that. It stages the gate for the newsletter the canvas will render, on both routes, through `Content_Gate::restrict_rendered_post()`, which does without a loop what `restrict_post()` does inside one; the canvas's own `the_content` pass then substitutes the teaser and appends the gate through the gate's existing filters. The staging hangs off `single_template`, the core filter the package's takeover answers to, because it claims the gate's once-per-request render lock: a lock claimed on a request the canvas leaves alone disarms the gate for the post the theme goes on to render, and `is_singular()` on `template_redirect` admits a page, which core sends to `get_page_template()`. Confirmed on a configured site: the body stops at the visible-paragraph count with the flag on and with it off, and the email render is untouched. What staging cannot restore is what the gate prints outside the content, because the canvas calls no header or footer (`wp_head`, `wp_footer`, `get_header` and `get_footer` appear nowhere in the package): the gate's styles and scripts are enqueued for `wp_head`, so an inline layout renders without them, and on a classic theme an overlay layout leaves the trimmed body with no call to action. A block theme differs in one way worth knowing. There the gate's overlay injection hangs off `render_block`, firing after `core/post-content`, and the canvas does render that block, so the overlay markup reaches the output stripped of its styles and its dismissal script. That one is traced in the code; the measurements above were taken on the classic theme. Anything else Newspack hangs on `the_post` is skipped under the canvas for the same reason, and so is the rest of the footer-printed output: the reader-activation modals, metering, and the analytics and pixel snippets. Right for an email. The gate's missing chrome is part of the same open question. Block visibility holds up: `remove_visibility_hidden_block()` drops `email`-only blocks on the newsletter's own URL and on the `?post=` route with the flag on, confirmed locally on both. What a public newsletter should render under the WC engine is tracked in [NPPD-2150](https://linear.app/a8c/issue/NPPD-2150/render-newsletter-post-in-theme-template).

### `Theme_Json_Builder` — `class-theme-json-builder.php`
Translates a newsletter's configured theme into a theme.json array. **Read-only.** `build( WP_Post ): array` maps:

| Output | From |
| --- | --- |
| `styles.color.*` | `background_color` / `text_color` meta |
| Fonts (body + heading) | `font_header` / `font_body` meta (validated; default Arial / Georgia) |
| `fontSizes` presets | Newspack font-size scale; **fluid typography off** (fixed px in email) |
| `spacingSizes` presets | Newspack spacing scale (`var:preset|spacing|*` resolves) |
| `color.palette` | `NEWSPACK_NEWSLETTERS_PALETTE_META` option — **omitted when empty** (an empty palette would wipe the editor's default presets on merge) |
| `spacing.blockGap` | Fixed `12px` (`Theme_Json_Builder::BLOCK_GAP`): the newsletter editor pads each block 6px top and bottom, so siblings sit 12px apart. The package default is 16px. `Block_Normalizer` adjusts it per pair of blocks. |
| `elements.button.spacing.padding` | The merged theme.json's button padding, resolved to px. `resolve_length_to_px()` flattens `calc( <n>em + <m>px )`, the shape core writes, because clients without `calc()` support drop the whole declaration and render the button flush (NPPD-2740). A theme that sets its own padding wins over core's; a padding the author set on the block wins over both. |
| `elements.link` | Fixed: underlined, `color: inherit` — links follow the surrounding text, as in the editor canvas. A block's own link color still wins. `render_wc()` then removes the underline from links that wrap an image. |

### `Block_Normalizer` — `class-block-normalizer.php`
Render-scoped hooks (`add_hooks()` / `remove_hooks()`, called by `render_wc()`) that rewrite parsed blocks before the package preprocesses them, on `woocommerce_email_blocks_renderer_parsed_blocks` at priority 5:

- **Render-time block supports.** The engine renders from saved markup and attributes, so anything WordPress only works out in `render_block` is lost. A survey of the allowed blocks (NPPD-2188) found one that matters in email: a WordPress 7.1 button's `style.dimensions.width`, mapped onto the `width` attribute the engine sizes buttons from. (Per-block link colors already survive; row/flex group layouts are not supported by the engine at all.)
- **Columns gap.** Columns without a horizontal gap get core's default (`2em`, 32px), as in the editor. Any columns gap is turned into start padding on each column after the first, because the engine counts a column's own padding in its width but adds a `blockGap.left` on top of it (which overflows the row). The padded cell is tagged `newspack-columns-gap`, and a phone media rule removes the padding once the columns stack. When a later column has its own start padding, a background or a border, or the gap isn't in px or a spacing preset, a gap the author set is left to the engine's own handling and the default gap is skipped, so the row never runs wider than the email. The gap side follows the email's language, as the engine's does.
- **Top-level full-width groups.** Zero side padding is dropped, so the engine hands the email gutter to the children as it does when no padding is set; a group that draws nothing (no background or border) also loses its full alignment. This keeps the content in the content column, as in the editor.

A second pass at priority 20, after the package's preprocessing, spaces blocks the way the editor does. The editor stacks blocks flush and pads each by 6px top and bottom, so the gap between two blocks is the sum of their paddings: 12px between most, 6px next to a spacer (whose padding counts toward its height) or the Posts Inserter. Full-width blocks are unpadded too, and blocks inside a column or a quote get no padding, so they sit flush (an author byline's name and role). Nested markup (`Nested_Blocks`) is skipped, since it sets its own spacing. List items get the same gap through the `core/list-item` override, since the package renders them flush.

It also makes core's block-hooks pass on `the_content` (priority 8) use core's plain parser. That pass parses and re-serializes the content; through the engine's parser the widths it computes would be written into block attributes and override the correct ones in the real render.

### `Nested_Blocks` — `class-nested-blocks.php`
`render( $markup, $width )` renders markup a block pulls in from elsewhere — posts inserted by the Posts Inserter, an ad's content. During a render the package's parser preprocesses every `parse_blocks()` call as top-level email content, giving each block the email gutter and a full-email width again; this strips the distributed padding and recomputes widths against the host block's width.

### `Block_Renderer_Registry` + `blocks/`
The block override system. The package sets each block's `render_email_callback` during the `block_type_metadata_settings` filter (priority 10); this registry hooks the same filter later and re-points that callback for the blocks Newspack overrides. See [below](#adding-an-override).

### Send-time stamp
In `class-newspack-newsletters-service-provider.php`, `send_newsletter()` stamps the engine after a successful send. **Send time is the source of truth** — the stamp records the engine resolved at dispatch.

## Adding an override

Overrides **self-register** — drop a file in `blocks/` and it's picked up; there's no central map to edit. `Block_Renderer_Registry::init()` loads every `blocks/class-*.php` so each registers itself, and instances are created lazily.

**1. Create `blocks/class-<block>.php`** in the `…\Email_Renderers\Blocks` namespace.

**2. Extend the right base:**

- **Overriding a core block** → extend the package's renderer (inherit its behavior, change only what you need):
  ```php
  class Column extends Package_Column { /* … */ }
  ```
- **New Newspack block** → extend `Abstract_Block_Renderer`.

**3. Implement `render_content()`:**
```php
protected function render_content( string $block_content, array $parsed_block, Rendering_Context $rendering_context ): string {
	// Return email-safe HTML for this block.
}
```

**4. Self-register at the bottom of the file:**
```php
\Newspack\Newsletters\Email_Renderers\Block_Renderer_Registry::add( 'core/column', Column::class );
```

> **Note:** `blocks/` files are classmapped like everything in `includes/`, but the registry also loads them **eagerly** via `glob()` so their bottom-of-file `add()` runs without anything referencing the class — a manual `require_once` is therefore redundant. The flip side: a file that doesn't match `class-*.php`, or one that omits the `add()` call, is silently skipped rather than failing loudly. If an override "isn't taking", check the filename and that the `add()` line is present.

### Worked example: `core/column` percentage widths

The canonical override (`blocks/class-column.php`). The package strips column width units (`Styles_Helper::parse_value( '70%' )` → `width="70"` = 70px), collapsing multi-column layouts. Vanilla WP keeps the percentage, so we override:

```php
class Column extends Package_Column {
	protected function render_content( string $block_content, array $parsed_block, Rendering_Context $rendering_context ): string {
		return self::preserve_percentage_width(
			parent::render_content( $block_content, $parsed_block, $rendering_context ),
			(string) ( $parsed_block['attrs']['width'] ?? '' )
		);
	}
	// preserve_percentage_width(): pure string helper, unit-tested in isolation.
}
```

The pattern — **delegate to `parent::render_content()`, then post-process to match vanilla WP** — fits most core-block overrides. Extending the package class also inherits important behavior (e.g. `Column`'s no-op `add_spacer()`, which keeps columns side by side). Keep the transform a pure helper so it's testable without booting the package.

## Testing

Tests mirror the source under `tests/email-renderers/`:

| Test | Covers |
| --- | --- |
| `test-feature-flag.php` | Flag precedence |
| `test-renderer-controller.php` | Engine resolution + stamp resolver |
| `test-editor-bootstrap.php` | Template registration + CPT targeting |
| `test-bootstrap-flag-gate.php` | Flag gating of the CPT opt-in + the public-status gate |
| `test-theme-json-builder.php` | Color/font/preset mapping + palette omission |
| `test-block-renderer-overrides.php` | Width helper + override wiring |
| `test-rest-post-html.php` | `post-html` endpoint |
| `test-stamp-on-send.php` | Send-time stamping |

```bash
n test-php                                   # all newsletters PHP tests
n test-php --filter Test_Renderer_Controller # one class
```

When adding an override, add a sibling test asserting the package output is transformed as intended.
