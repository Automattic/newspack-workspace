# Light and Dark Switch block

A switch (`newspack/color-scheme-switch`) that lets readers choose the light or dark version of the site. It can go anywhere in a block theme: the header, the footer, a pattern or a template part.

The theme must support dark mode with `add_theme_support( 'newspack-dark-mode' )`. On other themes the block isn't registered.

## Settings
The block has three styles:

- **Simple** (the default): one icon button. It shows the icon of the scheme a click switches to, a sun when the dark version is on screen and a moon when the light one is, and its label and tooltip say "Switch to light mode" or "Switch to dark mode".
- **Toggle**: a switch labeled "Dark mode", on when the dark version is on screen.
- **Segmented**: Newspack UI's segmented control, with a Light and a Dark option.

To align the switch, put it in a Row block and use the Row's justification.

## Editor behavior
- The switch is a still preview of the chosen style, in the state that matches the scheme of the canvas.
- When dark mode is off, a notice takes its place, with a link to the setting in Newspack > Settings > Theme and Brand.

## Front-end behavior
- The switch's state follows the scheme on screen. That is the device's setting until the reader chooses.
- The choice belongs to the browser. Every switch on the page, the one in the admin bar and other open tabs follow it.
- The block renders nothing when dark mode is off, and on the pages of a brand that has no dark version.

## Notes
- Pages are cached once for every reader, so the HTML doesn't say which scheme is on screen. It holds both states (both icons and labels in Simple, both thumb positions in Toggle, both segments in Segmented), and the stylesheet shows the right one with the same two conditions that turn the page dark. The script then sets the matching state for screen readers: the Simple button's `aria-label` and `title`, the Toggle's `aria-checked`, and the checked radio button and `selected` class in Segmented.
- The script uses the theme's `window.newspackDarkMode` and its `newspack-dark-mode-change` event. It stores nothing itself.
- Segmented uses Newspack UI's segmented control markup and classes, so it gets Newspack UI's styles and its sliding thumb. Newspack UI loads on every front-end page and in the editor. It leaves out the outer `.newspack-ui__segmented-control` class, which would wire up tabs and panels.
- Simple and Toggle have their own small styles that read Newspack UI's tokens, with fallbacks, and take the color of the text around them.
