# Site Logo Block

Shows one of the site's logos. When the site has dark mode, the block switches to the other version of the logo on a dark page.

## The logos

A site has a logo and a reversed version of it for dark backgrounds. It can also have an alt logo, such as an icon, with a reversed version of its own.

| Slot | Name | Stored in | Shown when empty |
|------|------|-----------|------------------|
| `logo` | Logo | Core's site logo | `logo-reversed` |
| `logo-reversed` | Logo, reversed | `newspack_logo_reversed` | `logo` |
| `alt` | Alt logo | `newspack_logo_alt` | `logo` |
| `alt-reversed` | Alt logo, reversed | `newspack_logo_alt_reversed` | `logo-reversed`, `alt`, `logo` |

`Newspack\Site_Logos` reads the logos and prints them. `src/site-logos` holds the same rules for the editor, and the thumbnails used by the block and by Settings > Theme and Brand. Change the rules in both places.

The `newspack_site_logos` filter replaces the whole set, for example on the pages of a brand:

```php
add_filter(
	'newspack_site_logos',
	function ( $ids ) {
		return is_category( 'food' ) ? [ 'logo' => 12, 'logo-reversed' => 13 ] : $ids;
	}
);
```

## Block attributes

| Attribute | Type | Default | Description |
|-----------|------|---------|-------------|
| `logo` | string | `"logo"` | Slot of the logo to show. |
| `inDarkMode` | string | `"switch"` | `"switch"` shows the other version on a dark page. `"keep"` shows the same one, which suits a logo on a photo. |
| `width` | number | none (120) | Width in pixels. |
| `isLink` | boolean | `true` | Link to the home page. |
| `linkTarget` | string | `"_self"` | `"_blank"` opens the link in a new tab. |
| `fallbackUrl`, `fallbackAlt`, `fallbackHref` | string | none | Read from the saved markup. See below. |

**Block supports:** `anchor`, `align`, `spacing`.

## Front end

A logo that switches is printed as two images, and the stylesheet shows one. The page is cached for every reader, so the server cannot know which one that is. Themes often set `display` on the images in their header, so the rules that show and hide the two images use `!important`. They only apply on screen: paper is light, so a printed page keeps the light logo. Both load lazily, and browsers do not download a lazy image that is hidden. Both have the same alt text, so the link keeps one name. Both have a width and a height, so the page does not move as they load.

Inside `.newspack-keep-light` the block shows the version for a light page.

The block prints one image when dark mode is off, when the logo is kept, when no other version is set, in feeds and in emails.

Core's Site Logo block switches to the reversed logo in the same way.

## Without a logo

On a block theme, a site with no logo gets its title in the logo's place, so the header is not left empty. The block prints the markup of core's Site Title block (`<p class="wp-block-site-title">`, linked home as the logo would be), so the theme's styles for the site title apply, and sets the font of the theme's top-level headings (`h1`, else all headings) on its wrapper. A font set on the Site Title block in Global Styles still wins. The text follows the theme's colors and line height, so it changes with dark mode, and the image settings (width, "In dark mode") are hidden while it shows. The editor shows the same, with the font of the style variation being edited, and an "Add Logo" button in the toolbar. Classic themes print the site title themselves. Emails print nothing, and so does a newsletter's web view, in its content, and a site without a title.

## Saved markup

The block is rendered on the server. The saved markup holds a plain image with a link, which WordPress prints when the plugin is off. Its file is read back from the markup, so the block stays valid after the logo changes. The saved image is updated when a setting of the block changes. A block in a theme file can leave it out:

```html
<!-- wp:newspack/site-logo {"width":240} /-->
```

## Editor

- Logos belong to the site. A change is saved under Site in the Save panel, and every block shows it.
- Users who cannot change site settings can place the block and pick a logo, and cannot change the logos.
- The editor does not follow the device's dark mode, so the preview images have classes of their own (`newspack-logo-light-preview`, `newspack-logo-dark-preview`).
- Core's Site Logo block prints its own image, so in the editor's dark preview its file is swapped in place with CSS `content`.
- On a block theme, core's Site Logo block leaves the inserter. Blocks already on the site keep working and can be transformed to this one. "Use the WordPress Site Logo block" in the block's options menu goes the other way.

## Emails

Newsletters accept the block on any theme. Both email renderers print it as core's Site Logo block, with one image of the picked logo. Logos do not switch in email, so "In dark mode" is hidden there.
