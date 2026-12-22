# Newspack Block Theme: Agent Instructions

This file covers what is specific to `newspack-block-theme`. Shared conventions (Docker commands, `n` script, coding standards, git rules, etc.) are in the root `newspack-workspace/AGENTS.md`.

## Overview

`newspack-block-theme` is a WordPress block theme. Templates, template parts, and patterns are HTML files in `templates/`, `parts/`, and `patterns/` respectively. Global styles, layout, typography, and color are controlled via `theme.json`. Five style variations exist in `styles/`, `01-arc.json` to `05-nocturne.json`, beside the default style in `theme.json`. They share the content and wide widths set in `theme.json`, so a variation sets a layout only to depart from them.

## Global styles conventions

Write CSS variable references in `theme.json` and `styles/*.json` as `var(--x)`, with no spaces inside the parentheses. When a value wraps `var()` in another function, leave a space before that function's closing parenthesis, for example `color-mix( in oklab, var(--wp--preset--color--accent) 85%, var(--wp--preset--color--base) )`.

WordPress core resolves global styles with `WP_Theme_JSON::convert_variables_to_value()`, which `wp_get_global_styles()` uses for the `resolve-variables` transform. Its pattern only matches the no-space form, and it otherwise swallows the closing parenthesis of a wrapping function. The `newspack-ui` "Theme" style reads these resolved values to take the site's colors, fonts and radii, so a spaced `var( --x )` would silently break that. `tests/test-global-styles.php` fails if the spaced form comes back.

## Dark mode

Readers get a dark version of the site that follows their device or their stored choice. `Dark_Mode` (`includes/class-dark-mode.php`) holds the setting, the styles, the script and the REST route. `Dark_Palette` makes the dark colors from the light palette, `Block_Dark_Colors` handles single blocks, and `Dark_Mode_Admin_Bar` adds the switch. A palette with a dark base has no dark mode.

- **Use palette colors in SCSS.** The palette's variables change in dark mode. `--wp--custom--color--neutral-*`, hex values and `black` do not. When a fill mixes toward black, mix toward `var(--newspack--shade, black)`.
- **Dark rules are printed from PHP.** `style.css` also loads in the editor canvas, where the preview decides the scheme and the device does not. Add a dark fix to `Dark_Mode::get_fixes()`, or use `Dark_Mode::scope_css()`, which writes the rule for both the device and the stored choice.
- **`.newspack-keep-light` restores the light palette.** The theme adds it to blocks whose own background has no dark version. If you add a token made from a palette color, add it to `Dark_Mode::get_tokens()` or `get_color_aliases()` so it changes back inside those blocks. A block with the `is-footer` class on a palette color that is dark in the light palette is pinned too, so the footer stays dark on the dark page. It also gets `.newspack-dark-surface`, which draws a top edge in dark mode unless the block has a border of its own.

## Blocks

Do not add new blocks to this repo. New blocks should be added to `newspack-plugin` (most cases) or `newspack-content-blocks`. The existing `includes/blocks/subtitle-block/` is the only block that belongs here as it is tightly coupled to theme-level post metadata.

The exception is stand-ins. `includes/blocks/block-fallbacks/` registers a block under the same name as each plugin block the theme's own templates, parts and patterns use, only when the plugin hasn't registered it, and keeps it out of the inserter. A stand-in renders the closest core equivalent, or nothing, so the editor shows no unsupported blocks and the real block takes over when the plugin is activated. Its `block.json` copies the real block's attributes and supports, which `tests/test-block-fallbacks.php` compares. When theme markup starts using another plugin block, add a stand-in for it: an entry in `Block_Fallbacks::get_fallbacks()`, its `blocks/<name>/block.json`, and its line in the test's `REAL_METADATA`. Patterns always write the plugin's block, never a check for whether it is registered.

Post lists use the Content Loop (`newspack-blocks/content-loop`). Its stand-in still lists the posts: `Content_Loop_Fallback` shows the block's first version where a plugin provides it, or else core's Post Template around the saved item blocks. It renders nothing in feeds, when there are no posts to list, when the loop has no item block, or on page 2 and later when `hideOnPaged` is set. In a template that lists the page's main query, give the loop `contextualMode` and the `newspack-archive-loop` class. `Archive_Loop` (`includes/class-archive-loop.php`) then lists the main query's posts and gives the pagination and no-results blocks their query, so they need no Query Loop around them. The loop follows the Reading setting in the theme's own copy of a template. A template saved in the Site Editor keeps the number of posts it was saved with, and pages by that number. In the templates that show images, the loop, the title and the pagination are wide, so their edges line up. Each post splits its row into 8 columns of text and 4 of image on the 12-column grid, and a post without an image keeps its text at the content width. The item's Borders style puts a line between posts, and the stand-in passes that style on.

## Gotchas

- **`npm run lint` skips PHP.** Lint PHP from the workspace root (see the root guide).
- **`style.css` and `style-rtl.css` are generated.** They are copied from `dist/` after the webpack build. Edit the SCSS source in `src/scss/`, not the root CSS files.
- **New pattern files and header changes can take up to 30 minutes to appear.** Files in `/patterns/` and its subdirectories need no registration code, but WordPress caches each theme's pattern headers. The cache clears when that theme's `Version` changes and is skipped when `WP_DEVELOPMENT_MODE` is `theme` or `all`, so bumping the parent's version doesn't refresh a child theme's patterns. Plugin-specific patterns live in `patterns/plugins/`; for example, `patterns/plugins/jetpack/` holds the Jetpack sharing button patterns.
- **Webpack entry points for blocks are auto-discovered.** Any `.js`, `.jsx`, `.ts`, or `.tsx` file in `includes/blocks/*/` becomes an entry point automatically. No changes to `webpack.config.js` are needed.
- **External patterns are intentionally blocked.** The theme prevents Jetpack, WooCommerce, and Automattic remote patterns from loading. This is by design — do not remove these filters.
- **After adding a new PHP class file, run `composer dump-autoload`.** The `includes/` directory uses classmap autoloading, not PSR-4.
- **The Article Subtitle has two separate parts.** The block (`editor.tsx`) is registered in every block editor and only displays the subtitle. In templates, template parts and patterns it can go anywhere; in other content the inserter offers it only inside a loop (`utils/can-insert.ts`). The field that edits the subtitle (`post-editor.tsx`) is not a block: on posts, while the template is hidden, it injects a `contenteditable` div under the title directly into the DOM and updates post meta via `editPost()`.
- **Style variations require a unique `className` in their JSON.** The theme reads `wp_get_global_settings()['custom']['className']` and adds it as a `theme-variation-{className}` body class used for CSS scoping. A new style variation in `styles/` must define this value or scoped styles will not apply.
