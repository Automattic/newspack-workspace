# Newspack Icons - Development Guide

Comprehensive developer guidelines for working with the Newspack Icons package.

## Purpose

This package provides custom SVG icons designed specifically for Newspack projects, serving as a supplement to the WordPress icon library when standard icons aren't available.

## When to Use

✅ **Use newspack-icons for:**
- Icons not available in `@wordpress/icons`
- Newspack-specific functionality (e.g., `newspack`, `emailAd`, `collections`)
- Custom icons designed for Newspack workflows

❌ **Don't use newspack-icons for:**
- Icons that already exist in `@wordpress/icons` (always check WordPress first)
- Generic/common icons that WordPress provides (e.g., `check`, `close`, `arrowRight`)
- Creating new icons without designer review (use placeholder instead)

## Icon Selection Hierarchy

Follow this step-by-step process when selecting an icon:

1. **Check `@wordpress/icons` first**
   Visit [@wordpress/icons on npm](https://www.npmjs.com/package/@wordpress/icons) and search for the icon you need.

2. **If not available, use `newspack-icons`**
   Check the [Available Icons](#available-icons) list below to see if a custom icon exists.

3. **If still not available, flag for designer review**
   Use a 24×24 ellipsis placeholder icon and request a new icon design from the design team.

## Icon Standards

All icons in this package are designed on a **24×24 grid/viewbox**. This ensures consistency and scalability:

- **Design grid:** All icons use `viewBox="0 0 24 24"`
- **Stroke:** Icons are stroke-based, matching `@wordpress/icons`. The root `<SVG>` sets `style={ { fill: 'none' } } stroke="currentColor" strokeWidth="1.5"`, and each line is drawn on its centerline. Solid parts of a drawing (dots, letterforms, sparkles, a lock body) are child paths with `fill="currentColor" stroke="none"`. A filled state of an outline icon, such as `bookmarkFilled`, keeps the stroke under its fill, so it matches the outline version's size. The `newspack` brand mark stays filled.
- **Color:** Icons follow the CSS `color` of their context. Recolor them with `color`, never `fill`: a `fill` rule on the `svg` loses to the inline `fill: none`, while one with `!important`, or one aimed at the children (`svg path`, `svg *`), fills the outlines solid.
- **Display flexibility:** Icons can be displayed at different sizes (e.g., 48×48, 40×40) depending on context
- **Scalability:** SVG format allows crisp rendering at any size
- **Consistency:** Uniform grid system ensures visual harmony across the icon set

## Available Icons

This package includes 45 custom icons:

- `accessibility` - Accessibility icon
- `activity` - Activity icon
- `ad` - Advertisement icon
- `ai` - AI icon
- `aiText` - AI text icon
- `appearance` - Appearance (light and dark) icon
- `aspectPortrait` - Portrait aspect ratio icon
- `aspectSquare` - Square aspect ratio icon
- `ballotBox` - Ballot box icon
- `bookmark` - Bookmark (save) icon, pairs with `bookmarkFilled`
- `bookmarkFilled` - Filled bookmark (saved) icon
- `broadcast` - Broadcast icon
- `browser` - Browser icon
- `chartReport` - Chart report icon
- `collections` - Collections icon
- `contentCarousel` - Content carousel icon
- `contentLocked` - Content locked icon
- `corrections` - Corrections icon
- `countdown` - Countdown icon
- `emailAd` - Email advertisement icon
- `emailCheck` - Email check icon
- `emailError` - Email error icon
- `emailPremium` - Email premium icon
- `feather` - Feather icon
- `hand` - Hand icon
- `iframe` - Iframe icon
- `liveStreaming` - Live streaming icon
- `logout` - Logout icon
- `marquee` - Marquee (scrolling text) icon
- `mergeTags` - Merge tags icon
- `moon` - Moon (dark mode) icon, pairs with `shadow` (the sun) from `@wordpress/icons`
- `newspack` - Newspack logo icon
- `newspaper` - Newspaper icon
- `overlayBottom` - Overlay bottom icon
- `overlayCenter` - Overlay center icon
- `overlayInline` - Overlay inline icon
- `overlayTop` - Overlay top icon
- `phone` - Phone icon
- `playlist` - Playlist icon
- `postAvatar` - Post avatar icon
- `print` - Print icon
- `priority` - Priority icon
- `readerRegistration` - Reader registration icon
- `searchEmpty` - Empty search icon
- `target` - Target icon

## Usage Examples

### Backend/Admin Usage

Import icons directly from `newspack-icons` in your React/TypeScript components:

```jsx
/**
 * WordPress dependencies
 */
import { Icon, chartBar, settings } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import { ad, emailAd, newspaper } from '../../../../packages/icons';

function MyComponent() {
	return (
		<div>
			{/* WordPress icon */}
			<Icon icon={ chartBar } />
			<Icon icon={ settings } />

			{/* Newspack icon */}
			<Icon icon={ ad } />
			<Icon icon={ emailAd } />
			<Icon icon={ newspaper } />
		</div>
	);
}
```

### Frontend Usage

For frontend PHP templates, icons must be added to the `Newspack_UI_Icons` class and then used via PHP methods.

#### Step 1: Add Icon to `Newspack_UI_Icons` Class

Edit `includes/class-newspack-ui-icons.php` and add your icon to the `$ui_icons` array:

```php
public static $ui_icons = array(
	// ... existing icons ...
	'myNewIcon' =>
		'<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" style="fill:none" stroke="currentColor" stroke-width="1.5" aria-hidden="true" focusable="false" class="newspack-ui__svg-icon--my-new-icon">
			<path d="..." />
		</svg>',
);
```

**Important:** `Newspack_UI_Icons` icons are stroked, like the React icons in `packages/icons/src/` and `@wordpress/icons`. Draw each line on its centerline on the 24×24 grid, and give the root `<svg>` `style="fill:none" stroke="currentColor" stroke-width="1.5"`, `aria-hidden="true"`, `focusable="false"` and a CSS class. The `fill:none` goes in `style` rather than a `fill` attribute because frontend `svg { fill: currentcolor }` rules outrank an attribute but not an inline style. Solid parts of a drawing are child elements with `fill="currentColor" stroke="none"`; a filled state of an outline icon (`bookmarkFilled`, `edit`) keeps the stroke so it matches the outline's size. Recolor icons with `color`; a `fill` rule aimed at the children (`svg path`, `svg *`) fills the outlines solid. `sanitize_svgs()` lists the elements and attributes `wp_kses()` keeps, so add any new one there.

The icons registered as admin menu icons through `base64_encode( get_svg() )` (`ad`, `chartReport` (Newspack Manager's Insights menu), `collections`, `curatedList`, `email`, `globe`, `newspack` and `people`) stay filled, along with the multicolor `google` logo. WordPress repaints menu icons by rewriting every `fill` and `style` attribute in the SVG, which would fill a stroked outline solid. Where WordPress has the same icon, the menu version is its drawing with the strokes outlined into filled shapes.

#### Step 2: Use Icon in PHP Templates

Use the `print_svg()` method to output the icon:

```php
<?php
use Newspack\Newspack_UI_Icons;
?>

<button class="newspack-ui__button">
	<?php Newspack_UI_Icons::print_svg( 'myNewIcon' ); ?>
	Button Text
</button>
```

Or use `get_svg()` to retrieve the SVG markup:

```php
<?php
$icon_svg = Newspack_UI_Icons::get_svg( 'myNewIcon' );
if ( $icon_svg ) {
	echo wp_kses( $icon_svg, Newspack_UI_Icons::sanitize_svgs() );
}
?>
```

#### Example: Using Icons in UI Components

```php
<div class="newspack-ui__box newspack-ui__box--success">
	<span class="newspack-ui__icon newspack-ui__icon--success">
		<?php Newspack_UI_Icons::print_svg( 'check' ); ?>
	</span>
	<p>Success message with icon</p>
</div>

<button class="newspack-ui__button newspack-ui__button--primary">
	<?php Newspack_UI_Icons::print_svg( 'account' ); ?>
	Account Settings
</button>
```

## Related Packages

- **[@wordpress/icons](https://www.npmjs.com/package/@wordpress/icons)** - WordPress core icon library and `Icon` component (always check this first)
