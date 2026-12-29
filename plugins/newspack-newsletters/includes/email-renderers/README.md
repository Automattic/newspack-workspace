# Email Renderers

The **WooCommerce (WC) rendering engine** for Newspack newsletters — a second renderer that turns a newsletter's Gutenberg blocks into email-safe HTML, running alongside the legacy MJML renderer and selected per-site by a feature flag.

It's built on the [WooCommerce Email Editor package](https://github.com/woocommerce/woocommerce/tree/trunk/packages/php/email-editor), so newsletters render through real WordPress block output instead of a bespoke MJML template. The legacy `Newspack_Newsletters_Renderer` stays in place; the flag decides which engine a site uses at runtime, so the WC engine can roll out gradually and roll back instantly.

Everything here is in the `Newspack\Newsletters\Email_Renderers` namespace, autoloaded via the Composer classmap on `includes/`. The `blocks/` override files are classmapped too, but the registry also loads them eagerly so they self-register without anything referencing them by name — see [Adding an override](#adding-an-override).

### Package version

This code targets `woocommerce/email-editor` **`3.2.0`** (pinned in `composer.json`). It depends on the exact rendered markup and renderer APIs of that release. `Full_Bleed_Sections` and the `blocks/` overrides parse the package's canvas output; `Image_Sizing` reads the percentage widths and padding the package writes onto the cells it lays a row out with, and the per-block width the engine stores under `email_attrs`. On a WooCommerce site the same package is also shipped by Woo core through its own jetpack-autoloader, which loads the single highest version site-wide, so the classes that load may be **newer** than the pin.

What drift costs depends on where it lands:

- **During a render, the path degrades.** A structure mismatch leaves the full-bleed band a no-op, an override that throws fails closed, and a cell `Image_Sizing` cannot read leaves its images as the package sized them. The email still renders and still sends.
- **A markup reshape is quiet.** It can switch off full-bleed banding, an override or image sizing with nothing logged and no visible error, which is the failure mode to watch for after a bump.
- **Loading is not guarded.** Every file in `blocks/` names a package renderer class in its `extends` clause, so a release that renames or removes one is a PHP `Error` at load time, on every request, outside any `try`/`catch` and whichever way the feature flag is set.

When bumping the pin (or when Woo core moves ahead of it), smoke-test full-bleed sections, the overridden blocks, and gallery and media-text image widths against the version that loads.

## Reference model: vanilla WordPress, not MJML

When deciding what "correct" output is for a block under the WC engine, **compare against vanilla WordPress block output — not the legacy MJML rendering.** Many MJML choices were workarounds for MJML's own constraints, not deliberate design. Treat MJML divergences as suspect, and only add an override (below) when the package output genuinely diverges from WP.

The audit and per-block tracking live in Linear: **NEWS-1901** (audit), **NEWS-1904** (per-block).

Where an override deviates from WP on purpose, the reason belongs in its class docblock, so the next person comparing the two finds it where they are already looking. `blocks/class-media-text.php` is the worked example.

## Architecture & data flow

The flag selects the engine for everything edited as an email: newsletters, layouts, ads and transactional emails. With it on, MJML is never used. The **editor refresh** renders through it and saves the result into the `newspack_email_html` meta — that saved HTML is what gets sent.

```
                  Feature_Flag::is_enabled()
                            │
      editor refresh (src/editor/mjml) branches on it
              ┌─────────────┴─────────────┐
              on                          off
              │                            │
   post-html → render_wc        post-mjml → client MJML compile
              │                            │
              └──────► newspack_email_html ◄┘   (saved by the editor)
                            │
              ESP send reads it (retrieve_email_html)
```

- **`active_engine()`** reads the flag alone and returns `'wc'` or `'mjml'`.
- The editor refresh (`refreshEmailHtml`) branches on the flag, passed to the editor as `use_woo_renderer`: on → the `post-html` REST endpoint → `Renderer_Controller::render_wc()`; off → the `post-mjml` endpoint + a client-side compile. The resulting HTML is saved to the `newspack_email_html` meta. With the flag on, `post-mjml` returns a 409 that asks the user to reload, for an editor opened before the flag was turned on.
- An ad's saved HTML is never sent. Click tracking checks it to confirm that a clicked link belongs to the ad. A newsletter renders the ad again from its blocks (`blocks/class-ad.php`).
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
- **`get_post_types(): string[]`** — the post types the WC engine renders: newsletters, layouts, ads, and any added through the `newspack_newsletters_email_editor_cpts` filter, such as newspack-plugin's transactional emails.
- **`is_active_for( string $post_type ): bool`** — the flag is on and the post type is on that list. newspack-plugin uses it before it renders a transactional email.
- **`render_wc( ?WP_Post ): string`** — renders via the package; returns `''` (never fatals) on bad input / missing package / thrown error.
- **`render_wc()` post-processing.** After the package returns, the finished document is normalized, in this order: merge tags and transactional email placeholders in link addresses put back as written, so they can be replaced at send (before link tracking, which then skips them), link tracking and UTMs, the underline removed from links that wrap an image, the masthead logo plate (`Logo_Plate::apply()`), px and fractional `width`/`height` attributes rewritten to bare integers, then the custom CSS and the open pixel. The order matters for anyone asking whether later-injected markup passes through the dimension normalizer. It does not, which is safe, because the open pixel is emitted with bare integers already.
- **`integer_dimension_attributes( string ): string`** — public, pure dimension pass. Rewrites px and fractional `width`/`height` attributes on sized elements (not SVG) to floored bare integers, because Outlook's Word engine discards `width="660px"` (NPPD-1975) and auto columns arrive as decimals. Runs over the document and again inside each `[if mso]` conditional. Delete once the package writes bare integers and the `composer.json` pin is past that release.
  - **Rollout boundary.** Sends reuse the saved `newspack_email_html` without re-rendering, so a newsletter saved before this ships keeps its px values until it is reopened and saved.
- **`get_rendering_post(): ?WP_Post`** — the post currently rendering. The theme filter needs it because the package applies theme.json with no post argument and doesn't set the global `$post`.
- **`stamp_renderer()` / `get_post_renderer()`** — write/read the `newspack_newsletter_renderer` meta. Lossy toward MJML: only an exact `'wc'` stamp resolves to `'wc'`; absent/anything else → `'mjml'` (so pre-feature newsletters resolve correctly).

Constants: `ENGINE_WC`, `ENGINE_MJML`, `RENDERER_META`.

### `Editor_Bootstrap` — `class-editor-bootstrap.php`
Boots the package and wires it to the newsletters CPT. `init()` is idempotent and bails when the package is absent. It:

1. Boots the package container (unconditionally — see below), first replacing the package's logger with `Editor_Logger` (`class-editor-logger.php`). The default logger writes every level to `debug.log` whenever `WP_DEBUG_LOG` is on, including routine info lines on every request; `Editor_Logger` keeps warnings and errors and drops notice, info and debug. When WooCommerce's block email editor is enabled, WooCommerce installs its own logger on `woocommerce_init`, so its threshold (`woocommerce_email_editor_logging_threshold`, warning by default) and log destination apply instead.
2. Opts the CPT into the editor **only when `Feature_Flag::is_enabled()`** (via `add_post_type()`), and — again only when the flag is on — re-asserts Newspack's canonical CPT args at `init:11` (`reassert_cpt_when_enabled()`), since the package re-registers opted-in post types with email defaults at `init:10`. With the flag off the package registers nothing at `init:10`, so the re-assertion is skipped rather than run as duplicate work every request.
3. Registers the wrapping block template (`templates/newspack-newsletter.html`).
4. Runs the public-status gate on `template_redirect` at priority 0, ahead of the package's front-end takeover (`enforce_public_status_gate()`; see the flag-on behavior below).
   It also stages the content gate for the canvas, last on `template_include` (`stage_content_gate()`; same section).
   And it applies the public template setting: `maybe_use_theme_template()` on `template_redirect`, after the status gate, and `restore_preview_nonce()` on `preview_post_link` (see "Which template a newsletter's web page uses" below).
5. Wires per-newsletter theme.json via `woocommerce_email_editor_theme_json` → `Theme_Json_Builder::build()`.
6. Wires the override registry (`Block_Renderer_Registry::init()`).

**Why the boot is unconditional but the CPT opt-in is flag-gated.** The boot itself runs for both flag states (one boot path; it must run before `init` so the package's own `init` callbacks register in time, and the WC-engine tests call `init()` directly regardless of flag). What is gated is the **CPT opt-in** in `add_post_type()`, because the package's `Email_Editor::initialize()` registers a `single_template` filter (`load_email_preview_template`) that only takes over post types present in `woocommerce_email_editor_post_types`. Left ungated, a *public* newsletter (one set for both email and web) rendered on the **front end** through the package's bare email-preview template — no theme header, footer or sidebar — instead of the theme's standard single template. (Email-only blocks stayed hidden even then: `Newspack_Newsletters::remove_visibility_hidden_block()` is a `render_block` filter that still runs under the package's template, so the regression was the theme wrapper only.) Gating the opt-in keeps a flag-off site on the legacy (MJML) behavior. The editor takeover in `Newspack_Newsletters_Editor` is separately flag-gated; the opt-in gate closes the front-end path it never covered.

The flag is read lazily inside `add_post_type()`, so the option and constant (always set in time) and any `newspack_newsletters_use_woo_renderer` filter registered before `init:10` are honored; a filter added after `init:10` half-engages, because `register_email_post_types()` and `Templates::initialize()` read the list once at that priority and cache it. With the flag off the boot still registers site-wide machinery, but it is either additive or post-type-gated: a `sent` post status, the email-editor preview REST routes, an `email-contents` block-pattern category, a `post_types` field on the `wp_template` REST response, and a `safe_style_css` KSES allow-list widening (`display` + `mso-*`). None of it engages the front-end template path.

**Which template a newsletter's web page uses (flag on).** The `newspack_newsletters_public_template` option decides, for every viewer and post status, drafts and previews included. `theme` (the default, and the fallback for an unknown value) renders the theme's single template: `maybe_use_theme_template()` removes the package's `single_template` callback on `template_redirect`, only when the request would render a newsletter, because WooCommerce can share the package instance and uses that callback for its own emails. `skip_email_templates()` also ignores the package's email templates if one is assigned in the editor's Template control, since on a block theme it would replace the theme's template. `restore_preview_nonce()` puts back the `preview_nonce` the package strips from preview links, which core needs to show unsaved changes to a published post. `minimal` keeps the package's canvas, except for a newsletter still waiting for its password: the canvas never checks it, so that page uses the theme template and its password form. The setting is listed only when the flag is on. The sent email is the same either way.

**Flag-on canvas behavior (`minimal`).** The canvas is a supported choice, with the limits described here. The opt-in gate above covers the flag-*off* default. With the flag *on* and the template set to `minimal`, a public newsletter renders through the bare email-preview template. That template runs no loop, so Newspack's `the_post`-hooked content gate (`Newspack_Newsletters::fix_public_status()`) never fires under it, and a web-restricted newsletter at `publish` served its full text to anonymous readers. `enforce_public_status_gate()` closes that on the template path: it runs the same gate on `template_redirect` at priority 0, ahead of the takeover, so the post is corrected to `private` and the refreshed request 404s for anonymous readers, matching the flag-off path. It gates two routes, because `Email_Editor::get_current_post()` reads `$_GET['post']` before the global post and `single_template` is filtered on every singular request: the newsletter's own permalink, and any other single post's URL with `?post=<newsletter-id>` appended, which the main query cannot see. The second route is corrected without the refresh, since the post the reader asked for has to keep rendering.

**Scope of that claim.** The gate covers requests that go through the template hierarchy. It does not cover an anonymous core REST read of the CPT (`show_in_rest => true` with no capability gate on `publish`), which reaches neither `the_post` nor `template_redirect`; that route serves the web-visible subset of a `publish` newsletter with the flag on or off, so it predates the WC engine and needs its own fix (NPPD-2753). The other thing the canvas skips is the loop. It does apply `the_content` (the package renders `core/post-content` through its own callback, which applies the filter), but `the_post` never fires, and that is the hook Newspack's content gate records a restricted post on (`Content_Gate::restrict_post()`; its `the_content` filter returns only what that hook recorded). So a *public* newsletter matched by a content gate was served whole with no gate once the flag went on, while the flag-off page cut it to the gate's visible-paragraph count (NPPD-2754). `stage_content_gate()` closes that. It stages the gate for the newsletter the canvas will render, on both routes (a `post` argument the package resolves to 0, such as `?post=0` or `?post=abc`, falls back to the queried newsletter there as it does in the package), through `Content_Gate::restrict_rendered_post()`, which does without a loop what `restrict_post()` does inside one; the canvas's own `the_content` pass then substitutes the teaser and appends the gate through the gate's existing filters. The staging runs last on `template_include` and only when the template about to be included is the package's canvas (`single-email-post-template.php`, matched by file name so a copy of the package inside WooCommerce core counts too), because it claims the gate's once-per-request render lock: a lock claimed on a request the canvas leaves alone disarms the gate for the post the theme goes on to render. Reading the final template at `template_include` keeps that true when a later callback swaps the template, which a prediction made at `single_template` would miss. Confirmed on a configured site: the body stops at the visible-paragraph count with the flag on and with it off, and the email render is untouched. What the canvas does not print by itself is what the gate puts outside the content, because it calls no header or footer (`wp_head`, `wp_footer`, `get_header` and `get_footer` appear nowhere in the package): the gate's styles and its scripts are enqueued for those hooks, and so are the reader-activation modals its form opens. `add_gate_assets()` splices all three into the finished document on the canvas's own filter, along with the site's global style variables the gate's buttons read their colors through, so the layout arrives styled and its form works. The scripts matter on a site with a captcha configured, where the token the registration block verifies is written into the form by one of them. Every layout renders inline on this path, an overlay one included, so the reader always gets a call to action on both theme kinds; `stage_content_gate()` stands the block-theme injection down (`newspack_can_render_overlay_gate`) so a block theme does not carry the layout twice. Anything else Newspack hangs on `the_post` is skipped under the canvas for the same reason, and so is the rest of the footer-printed output: metering, the analytics and pixel snippets, and, when no gate renders, the reader-activation modals. The setting's help text says so. One gap stays open under the canvas, so the visible-paragraph claim above doesn't cover it. A metered gate lets the reader through: on the newsletter's own URL, `should_restrict_post()` returns false for an anonymous reader under a meter, so `restrict_rendered_post()` declines, and the meter that would count the read prints on `wp_footer`, which the canvas never calls (confirmed locally: with an allowance of one, the third visit still showed the whole newsletter). Tracked in NPPD-2847. Block visibility holds up: `remove_visibility_hidden_block()` drops `email`-only blocks on the newsletter's own URL and on the `?post=` route with the flag on, confirmed locally on both.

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
- **Media-text stacking.** A `core/media-text` block renders as a table whose two cells carry inline percentage widths, so without a rule it stays side by side at every width. The `core/media-text` override tags the wrapper table `newspack-stack-on-mobile`, and a phone media rule collapses a marked table into one column, dropping the cells' side padding so the two halves line up. The rule uses child combinators, so it leaves tables nested inside the cells laid out as tables. Only an explicit `isStackedOnMobile: false` opts out, as in WordPress. The media goes on top whichever side it takes when the halves sit together, as in WordPress: the package emits the text cell first when `mediaPosition` resolves to `right`, which it does on every block that leaves the position alone once the email reads right to left, so those tables are tagged `newspack-stack-reverse` too and a third rule lays their row out bottom to top. See the override's docblock for the one deliberate deviation from vanilla WP, the text half going flush where core keeps an 8% inset.
- **Top-level full-width groups.** Zero side padding is dropped, so the engine hands the email gutter to the children as it does when no padding is set; a group that draws nothing (no background or border) also loses its full alignment. This keeps the content in the content column, as in the editor.

A second pass at priority 20, after the package's preprocessing, spaces blocks the way the editor does. The editor stacks blocks flush and pads each by 6px top and bottom, so the gap between two blocks is the sum of their paddings: 12px between most, 6px next to a spacer (whose padding counts toward its height) or the Posts Inserter. Full-width blocks are unpadded too, and blocks inside a column or a quote get no padding, so they sit flush (an author byline's name and role). Nested markup (`Nested_Blocks`) is skipped, since it sets its own spacing. List items get the same gap through the `core/list-item` override, since the package renders them flush.

It also makes core's block-hooks pass on `the_content` (priority 8) use core's plain parser. That pass parses and re-serializes the content; through the engine's parser the widths it computes would be written into block attributes and override the correct ones in the real render.

### `Nested_Blocks` — `class-nested-blocks.php`
`render( $markup, $width )` renders markup a block pulls in from elsewhere — posts inserted by the Posts Inserter, an ad's content. During a render the package's parser preprocesses every `parse_blocks()` call as top-level email content, giving each block the email gutter and a full-email width again; this strips the distributed padding and recomputes widths against the host block's width.

### `Image_Sizing` — `class-image-sizing.php`
Pixel `width` and `height` attributes for the images in a rendered email. The package sizes gallery images with `max-width: 100%` and no `width` attribute. Outlook's Word engine does not apply `max-width`, so an image with no usable width attribute renders at its source size and stretches the table around it (NPPD-1975). A media-text image arrives with a width fitted to its cell, but no height when the block saved no dimensions; this pass adds one from the file name.

- **`size_cells( string $html, int $layout_width ): string`** — walks the rendered HTML with `WP_HTML_Tag_Processor`, keeping the open `<td>`/`<th>` as a stack, and sizes each image to the cell holding it. A cell sizes its own images when it declares a **percentage** width, in its `style` or in its `width` attribute; a cell declaring pixels, or nothing at all, hands a width down without sizing, which leaves the single-block cells the package wraps every other block in alone. A table's own horizontal padding comes off the width its cells share. Every image takes its cell's full width, whatever its file's size, matching core's CSS on the site and in the editor, where media-text and gallery images (cropped or not) fill their slots. Its height is scaled to the proportions its attributes or its file name give.
- **`block_width( array $parsed_block, int $fallback, array $variables = [] ): int`** — the px width a block's own contents are laid out in: the engine's `email_attrs['width']`, with the block's own horizontal padding and border taken off. Returns 0 where that spacing takes the whole width, which stands `size_cells()` down at its own guard.

Pure string and array work, so it is testable on fixture strings; the email theme's variable values, which `var:preset|spacing|*` resolves against, are passed in by the callers. Both methods read the package's own output, so they belong in the smoke test after a package bump (see [Package version](#package-version)).

### `Image_Renditions` — `class-image-renditions.php`
Which image file the email fetches for each image `Image_Sizing` has sized. `Image_Sizing` settles how wide an image is drawn; this settles which file is fetched to draw it. The editor answers that second question for some blocks only: a `core/image` block records a size slug, so its markup carries the rendition's own URL, while a `core/media-text` block records no slug, so core renders it `size-full` and the markup carries the original upload however narrow the cell it lands in. Measured on a newsletter the NPPD-1975 client review sent, a media image drawn at 286px fetched 208,568 bytes where the `large` rendition of the same photo is 142,952 (NPPD-2789).

- **`downsize( string $html ): string`** — walks the rendered HTML and points each image at the narrowest rendition of its attachment that still covers the width it is drawn at. An image qualifies when it carries a pixel `width`, which `size_cells()` writes for the images it sizes, and a `wp-image-<id>` class naming an attachment on this site. Four things keep a candidate out: a size the registry marks hard-cropped, which is a different picture; a size the registry has forgotten whose proportions drift further from the full file's than WordPress's rounding accounts for; a size in another file format than the markup carries, since clients differ on what they render and a send is never re-rendered; and any size wider than the file the markup already carries, so the pass only ever narrows. Where nothing is left to swap to, or the pick turns out not to be on disk, the image is left as it stands, which keeps `Image_Sizing`'s reading of the image's own `height` wherever no file changed.

The rendition covers twice the drawn width, for high-density screens; `newspack_newsletters_email_image_density` moves that, with 1 as the floor.

Runs after `size_cells()` in the `core/media-text` override. It reaches every image in that block, the media image and also a `core/image` block an author placed in the text half, which the package renders into the same table; an image block records a size slug, so it arrives already on a rendition, and the no-widening rule is what keeps the pass from spending bytes there. The package's gallery renderer drops the `wp-image-<id>` class, so a gallery image carries nothing to resolve; `Test_WC_Renderer_Image_Renditions` pins that dropped class, so a package bump that starts carrying it fails there and says the gallery path has opened up.

Run from the block override. A pass over the finished document would also meet the masthead logo that `Logo_Plate` repoints at a generated plate, and the two would write the same `src` over each other.

**For the next package bump.** Core adds `srcset` and `sizes` to these images *after* this pass runs, since `wp_filter_content_tags()` is hooked to `the_content` behind `do_blocks`, and they enumerate every rendition including the full file. What removes them again is the package's own `Post_Content::remove_web_only_image_attributes()`, too late in the pipeline for this pass to do it itself. A client that honors them, Apple Mail among them, would otherwise pick its own file and the saving would be gone, so `test_rendered_email_carries_no_srcset_or_sizes` asserts the rendered email carries neither.

### `Logo_Plate` — `class-logo-plate.php`
A `finalize_html()` pass that composites a transparent masthead logo onto an opaque plate in the band's own background color, and points the logo `<img>` at that derivative.

Gmail (Android and iOS), Outlook 2024 for Windows and Outlook.com force a dark palette by repainting element backgrounds to near-black while leaving image pixels alone. They honor neither `color-scheme` nor a `bgcolor` attribute, both of which were measured against this masthead and found to be no-ops, so a dark wordmark on a transparent background is lost against the repainted band. The image is the only surface those clients leave alone, which is why the background has to go inside the file.

It plates a logo only when every one of these holds, so the clients that render the masthead correctly today see no change:

- The site logo (`custom_logo` theme mod) is a PNG whose alpha channel is used (over 2% of sampled pixels fully transparent).
- Its opaque pixels average below `INK_LUMINANCE_MAX` (110 of 255). A white wordmark is the inverse case: it survives the dark repaint, and a light plate would hide it in light mode.
- The band it sits on is a flat color. A section carrying a background image, a Cover block included, leaves the logo unplated: no flat plate can match a photograph, and one painted over the picture would be worse in every client than the wordmark on the picture.
- GD is loaded, the file is readable and the uploads directory is writable.

The pass runs where the rest of `finalize_html()` runs: on the `post-html` request the editor makes after every save, which is well before dispatch. Since the ESP reads the stored `newspack_email_html` and never re-renders (see **At send** above), a plate generated during an editor refresh is what a reader receives, and a scheduled newsletter sends the markup baked at its last save.

Plates are written to `uploads/newspack-email-logos/`, named for the attachment, the rendered size and a hash of the band color and the source file's mtime, so later renders reuse one. Each is written to a temp file in that directory and renamed into place, and a path is reused only when the file there terminates in a PNG `IEND` chunk; `imagepng()` reports success even when its writes fail, so a plate cut short must never become the cached answer. The ink analysis is cached in the `_newspack_email_logo_ink` attachment meta against the same mtime. A logo's plates are deleted when the logo attachment is deleted, and a temp file older than an hour is swept on the next draw; plates for a logo that was merely replaced are kept, since a newsletter sent earlier holds their URLs in the HTML its ESP already has. The band color is read from the nearest ancestor of the logo that declares a background, since which element carries the masthead background varies by layout; it falls back to the newsletter's own `background_color`. The walk stops at that first declared background and reports a background image or gradient as one, which is what keeps a logo on a Cover unplated: a Cover declares a flat fallback color on the same element as its picture, and reading the color alone plated the logo in that fallback and covered the photograph. That same walk measures the room the logo has, narrowing the content width by each ancestor's declared width, percentage and horizontal padding, and the plate is capped at the result, so a logo a publisher places in a column stays inside its column. `apply()` catches every `Throwable` and returns the markup untouched, because a cosmetic masthead must never cost a newsletter its HTML.

Constants: `HORIZONTAL_PADDING`, `VERTICAL_PADDING`, `INK_LUMINANCE_MAX`, `ALPHA_MIN_FRACTION`, `SAMPLE_EDGE`, `RASTER_SCALE`, `SUBDIR`, `INK_META_KEY`.

Filter: `newspack_newsletters_logo_plate_enabled` (`$enabled`, `$post`, `$attachment_id`). The luminance test is a heuristic and will judge some real wordmarks wrongly, so returning false turns the pass off for a site without waiting on a release.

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

### Worked example: `core/column` vertical alignment

The canonical override (`blocks/class-column.php`). The package writes a centered column's `verticalAlignment` straight into CSS as `vertical-align: center`, which isn't a valid value, so Firefox and some email clients align the cell on its baseline. The override maps the value first, in essence:

```php
class Column extends Package_Column {
	protected function render_content( string $block_content, array $parsed_block, Rendering_Context $rendering_context ): string {
		$valign = self::VERTICAL_ALIGN[ $parsed_block['attrs']['verticalAlignment'] ?? '' ] ?? null;
		if ( null !== $valign ) {
			$parsed_block['attrs']['verticalAlignment'] = $valign;
		}
		$html = parent::render_content( $block_content, $parsed_block, $rendering_context );
		return null === $valign ? $html : self::add_valign( $html, $valign );
	}
	// add_valign(): string helper that sets the `valign` attribute on the cell.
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
| `test-block-renderer-overrides.php` | Override wiring |
| `test-wc-renderer-image-sizing.php` | Image width/height sizing for gallery and media-text |
| `test-rest-post-html.php` | `post-html` endpoint |
| `test-stamp-on-send.php` | Send-time stamping |

```bash
n test-php                                   # all newsletters PHP tests
n test-php --filter Test_Renderer_Controller # one class
```

When adding an override, add a sibling test asserting the package output is transformed as intended.
