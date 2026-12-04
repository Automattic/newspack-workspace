# Newspack Icons

A collection of custom SVG icons for Newspack projects.

## Installation

```bash
npm install newspack-icons
```

## Usage

```js
import { Icon } from '@wordpress/icons';
import { ad, emailAd, newspaper } from 'newspack-icons';

// Use with WordPress Icon component
<Icon icon={ ad } />
```

## Available Icons

- `ad` - Advertisement icon
- `emailAd` - Email advertisement icon
- `newspaper` - Newspaper icon
- And more...

## Development

Icons are stored as TSX files in the `src` directory, each exporting an SVG element. Each icon is exported through the main `index.ts` file.

To add a new icon:
1. Create a TSX file in the `src` directory that exports the SVG element
2. Export it in `index.ts`
3. Follow the existing naming conventions

## Building

Type declarations are generated from `index.ts` when the package is published. To generate them locally:

```bash
npm run build-types
```

## License

GPL-2.0-or-later
