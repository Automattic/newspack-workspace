# Light and Dark Switch block

A switch (`newspack/color-scheme-switch`) that lets readers choose the light or dark version of the site. It can go anywhere in a block theme: the header, the footer, a pattern or a template part.

The theme must support dark mode with `add_theme_support( 'newspack-dark-mode' )`. On other themes the block isn't registered.

## Settings
The block has three styles:

- **Simple** (the default): one icon button. It shows the icon of the scheme a click switches to, a sun when the dark version is on screen and a moon when the light one is, and its label and tooltip say "Switch to light mode" or "Switch to dark mode".
- **Toggle**: a checkbox with the switch role, labeled "Dark mode", on when the dark version is on screen. Off, the track is outlined with a solid knob and a ring mark; on, the track fills with the text color, the knob is cut out of it and a bar mark shows.
- **Day and night**: a switch with no visible label; screen readers hear "Dark mode". Off, the knob is solid with a sun cut out of it; on, the track fills and a moon sits where the knob was. Both icons are drawn as masks of the same size.

Unknown styles render as Simple.

To align the switch, put it in a Row block and use the Row's justification.

## Editor behavior
- The switch is a still preview of the chosen style, in the state that matches the scheme of the canvas.
- When dark mode is off, a notice takes its place, with a link to the setting in Newspack > Settings > Theme and Brand.

## Front-end behavior
- The switch's state follows the scheme on screen. That is the device's setting until the reader chooses.
- The choice belongs to the browser. Every switch on the page, the one in the admin bar and other open tabs follow it.
- The block renders nothing when dark mode is off, and on the pages of a brand that has no dark version.

## Notes
- Pages are cached once for every reader, so the HTML doesn't say which scheme is on screen. It holds both states (both icons and labels in Simple, both knob positions in Toggle and Day and night), and the stylesheet shows the right one with the same two conditions that turn the page dark. The script then sets the matching state for screen readers: the Simple button's `aria-label` and `title`, and the checked state of the Toggle and Day and night inputs.
- The script uses the theme's `window.newspackDarkMode` and its `newspack-dark-mode-change` event. It stores nothing itself.
- Toggle and Day and night are each a `<label>` holding a native `<input type="checkbox" role="switch">` and a drawn track that screen readers skip. The input is invisible and covers the label, so it takes the pointer and the keyboard, and its focus ring shows on the track. It has `autocomplete="off"`, so the browser doesn't restore an old state.
- Toggle and Day and night are the Newspack UI switch (`Newspack_UI::print_switch()`, styled in `src/newspack-ui/scss/elements/forms/_switch.scss`), with `newspack-ui__switch--inherit-color` so they take the color of the text around them. Day and night passes it the `shadow` and `moon` icons. The block's stylesheet only sets their text size and line height, and shows them as on when the dark version is on screen.
- The switch's styles come from Newspack UI's stylesheet, which loads on every front-end page and in the editor canvas.
- The Simple button has its own small styles that read Newspack UI's tokens, with fallbacks.
