# Light and Dark Switch block

A switch (`newspack/color-scheme-switch`) that lets readers choose the light or dark version of the site. It can go anywhere in a block theme: the header, the footer, a pattern or a template part.

The theme must support dark mode with `add_theme_support( 'newspack-dark-mode' )`. On other themes the block isn't registered.

## Settings
The block has two styles: **Default** (icon and label) and **Icon only**. With **Icon only**, screen readers still get the labels.

To align the switch, put it in a Row block and use the Row's justification.

## Editor behavior
- The switch is a still preview. It shows the scheme of the canvas as selected.
- When dark mode is off, a notice takes its place, with a link to the setting in Newspack > Settings > Theme and Brand.

## Front-end behavior
- The selected option is the scheme on screen. That is the device's setting until the reader chooses.
- The choice belongs to the browser. Every switch on the page, the one in the admin bar and other open tabs follow it.
- The block renders nothing when dark mode is off, and on the pages of a brand that has no dark version.

## Notes
- Pages are cached once for every reader, so the HTML doesn't say which option is selected. The stylesheet selects it, with the same two conditions that turn the page dark, and the script then checks the matching radio button for screen readers.
- The script uses the theme's `window.newspackDarkMode` and its `newspack-dark-mode-change` event. It stores nothing itself.
- The look follows Newspack UI's segmented control and reads its tokens. The block has its own small stylesheet, with fallbacks, so it doesn't load Newspack UI.
