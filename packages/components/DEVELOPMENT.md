# Newspack Components - Development Guide

Comprehensive developer guidelines for working with the Newspack Components package. If you're building or changing a wizard or settings screen, start with [When to Use](#when-to-use) and [Design & layout at a glance](#design--layout-at-a-glance), then [Usage](#usage) and [Available Components](#available-components).

## Contents

- [Purpose](#purpose)
- [When to Use](#when-to-use)
- [Component Selection Hierarchy](#component-selection-hierarchy)
- [Design & layout at a glance](#design--layout-at-a-glance)
- [Available Components](#available-components)
- [Usage](#usage)
- [Import Patterns](#import-patterns)
- [Common WordPress Components](#common-wordpress-components-used-alongside-newspack-components)
- [Styling](#styling)
- [Component Patterns](#component-patterns) *(for contributors)*
- [Component Development Guidelines](#component-development-guidelines)
- [Related Packages](#related-packages)

## Purpose

This package provides custom React components designed specifically for Newspack backend/admin interfaces (wizards, settings pages, etc.). These components are built on top of WordPress components and provide Newspack-specific functionality, styling, and patterns.

**In short:** For backend/admin screens use `@wordpress/ui` for primitives (`Stack`, `Card`, `Badge`, `Text`), Newspack components for Newspack patterns (SectionHeader, ActionCard, etc.), and `@wordpress/components` for what neither covers. Follow the spacing scale and hierarchy patterns so UIs stay consistent. For block editor UI use WordPress components (and `AutocompleteTokenField` only when you need autocomplete). For reader-facing UI use Newspack UI or theme components, not this package.

**Design-wise:** Backend UIs should feel consistent with the WordPress admin, with clear visual hierarchy (section → card → controls) and predictable spacing. Use the same components and spacing scale across wizards so design and code stay aligned; when introducing a new pattern or layout, align with design (and designer review) before implementing.

## When to Use

### Decision Tree

**Backend/Admin UI (Wizards, Settings Pages):**
- ✅ **Use `@wordpress/ui` for primitives** - Layout, surfaces, badges and text come from the WordPress design system: `Stack`, `Card`, `Badge`, `Text`, `Link`, `Popover`, `VisuallyHidden`
- ✅ **Use Newspack components for Newspack patterns** - Check if a Newspack component exists for your use case; most new ones are built on `@wordpress/ui`
- ⚠️ **Fallback to WordPress components** - If neither covers it, use `@wordpress/components` (form controls, core `Notice`, `DropdownMenu`)
- Examples: Dashboard, Settings, Audience Management, Setup Wizard

**Gutenberg Blocks:**
- ✅ **Use WordPress components** - Block editor UI should use `@wordpress/components` for consistency with the block editor
- ⚠️ **Exception:** `AutocompleteTokenField` - Can be used in blocks when autocomplete functionality is needed
- Examples: All blocks in `src/blocks/` use WordPress components

**Frontend (Reader-facing UI, including block render output):**
- ❌ **Don't use Newspack components** - Use Newspack UI (`src/newspack-ui/`) or theme components instead
- Examples: My Account, Reader Activation modals, Auth screens

## Component Selection Hierarchy

Follow this step-by-step process when selecting a component:

1. **Check Newspack components first**
   - Review the [Available Components](#available-components) list below, skipping entries marked legacy or deprecated
   - Check `packages/components/src/` directory for component implementations
   - Newspack components are optimized for backend/admin workflows

2. **For primitives, use `@wordpress/ui`**
   - `Stack`, `Card`, `Badge`, `Text`, `Link`, `Popover`, `Collapsible`, `Tabs`, `VisuallyHidden`
   - Import them directly from `@wordpress/ui`; see [From @wordpress/ui](#from-wordpressui)

3. **If not available, use WordPress components**
   - Visit [@wordpress/components Storybook](https://wordpress.github.io/gutenberg/?path=/docs/docs-introduction--page)
   - Check [@wordpress/components npm package](https://www.npmjs.com/package/@wordpress/components)
   - Cross-reference Storybook documentation and NPM package code with the version of `@wordpress/components` installed via `package.json` to confirm that the installed package contains the expected component(s)
   - WordPress components provide standard admin UI patterns

4. **If still not available, flag for designer review**
   - Use a placeholder component and request a new component design from the design team
   - Don't create new components without designer review
   - Once approved, follow existing Newspack component patterns (see [Component Patterns](#component-patterns))
   - Ensure it's reusable and follows WordPress design system principles
   - Consider if it should be a Newspack component or a wizard-specific component

## Design & layout at a glance

When building a screen, use the **spacing scale** (8px unit: 16, 24, 32, 48) with **48px** between sections, and use **`Stack`** from `@wordpress/ui` for rows and columns of items; use **Grid** for real multi-column layouts. Structure content as **SectionHeader → Card → ActionCard → controls**, with **Divider** between sections. Settings and edit screens lay each section out as a [two-column section](#layout-when-to-use-stack-or-grid) (title on the left, fields on the right). Settings tabs put Save in the page header; setup flows and wizard steps keep primary actions in **`.newspack-buttons-card`**. Use the same **breakpoints** (e.g. 744px, 1054px) as existing components. Full detail: [Spacing scale](#spacing-scale-design-system), [Layout (Stack / Grid)](#layout-when-to-use-stack-or-grid), [Responsive breakpoints](#responsive-breakpoints), [Visual hierarchy patterns](#visual-hierarchy-patterns), [Component states](#component-states). For code examples by context and wizard patterns, see [Usage](#usage).

## Available Components

### From `@wordpress/ui`

These come from the WordPress design system rather than this package. Import them from `@wordpress/ui` directly; they are not re-exported from `newspack-components`, and should not be.

- **`Stack`** – Flex row or column. Replaces `__experimentalHStack` / `__experimentalVStack`. `gap` takes a token (`xs`, `sm` 8px, `md` 12px, `lg` 16px, `xl` 24px, `2xl` 32px, `3xl`), not a number, so `VStack spacing={ 6 }` becomes `gap="xl"`. It lays out as a row unless you pass `direction="column"`, and it sets nothing you don't pass: a bare `HStack` or `Flex` gives an 8px gap, centered items and `space-between`, and a bare `VStack` an 8px gap, so carry those over (`gap="sm" align="center" justify="space-between"`, or `gap="sm"`). Children of an `HStack` or a row `Flex` also lose `min-width: 0`, so a child that truncates text may need it back.
- **`Card`** – Surface with `Card.Root`, `Card.Header`, `Card.Title`, `Card.Content` and `Card.FullBleed`. Use it for new cards rather than the Newspack `Card`.
- **`Badge`** – Single attention marker or chip. Text is `children`; `intent` is `high`, `medium`, `low`, `stable`, `informational`, `draft` or `none`, chosen by the state behind the label rather than the label itself.
- **`EmptyState`** – Use when a list has nothing in it yet, or an onboarding view stands in for a feature that is not set up. `EmptyState.Root` wraps `Icon`, `Title`, `Description` and `Actions`. Render it only when the *unfiltered* collection is empty, so a search matching nothing keeps the DataViews "no results" treatment.
- **`Text`**, **`Link`**, **`Popover`**, **`Collapsible`**, **`Tabs`**, **`VisuallyHidden`** – Use these where a Newspack component does not already wrap them. `Popover`, `Collapsible` and `Tabs` are sets of parts rather than single components (`Popover.Root`, `.Trigger`, `.Popup`, `.Title`; `Portal` and `Positioner` go in the popup's `portal` and `positioner` props rather than wrapping it), and every popup needs a non-empty `Popover.Title`, visually hidden if need be; development builds throw without one. `InfoButton` is the worked example.

Their class names are hashed CSS modules, so never target them from our stylesheets. Where a wrapper needs to style one, give it one of our own classes.

### Layout Components

- **`Page`** – Admin page shell: header with breadcrumbs, badges, actions and an optional tab bar. `Wizard` and `withWizardScreen` render it for you unless `hideHeader` is set, but neither passes `badges`, so a header with badges uses `Page` directly. The last breadcrumb is the page's only `h1`. A plugin running without the main Newspack plugin passes `showIcon={ false }` and adds the `newspack-page-unbranded` class to `<body>`, which keeps the WordPress colors instead of Newspack blue.
- **`Breadcrumbs`** – The trail `Page` renders; the last item is the current page and is not a link.
- **`Card`** – Legacy container for a logical block of content (class component). Prefer `Card` from `@wordpress/ui` in new code. Default vertical margin is 32px so cards stack with consistent rhythm. Use `noBorder` when cards sit inside another card (e.g. ActionCard children).
- **`Divider`** – Use between logical sections (e.g. between ActionCards) to separate content without another card. Margins are 32px (48px at larger breakpoints) so spacing stays consistent with the rest of the layout.
- **`Grid`** – Use for laying out several items in columns (e.g. multiple controls or cards). Default gap is 32px; use `columns` and `gutter` modifiers (8, 16, 24, 32, 48) when you need tighter or looser spacing. For a single row or a simple vertical stack, use **`Stack`** from `@wordpress/ui` in new code; Grid is still used that way in many places and is fine to leave as-is until we refactor.
- **`SectionHeader`** – Use to start a new section; pair with a short description so the section’s goal is clear. Pass `noMargin`. The space above it comes from the parent `Stack` gap or the `Divider` before it, or from the page content padding when it is the first item; the space below or beside it comes from the parent `Stack` or `Grid` gap. Its default 48px top and 32px bottom margins predate this rule; new and reworked sections pass `noMargin`.
- **`Drawer`** – Panel that slides in from the right edge for editing one item without leaving the list. Compound: `Drawer.Root`, `Header`, `Title`, `CloseIcon`, `Content`, `Divider`, `Footer`, `Action`. `isDirty` on the root makes every way of closing it ask before discarding edits. See [src/drawer/README.md](src/drawer/README.md).
- **`StatCard`** – Use for a single headline figure with a label above it and a description below. Compound: `StatCard.Root` wraps `Label`, `Body` (holding `Value` and an optional `Secondary`) and `Footer`, with `Delta` riding in the `Value`'s `suffix` for a change beside the figure. Format the figure yourself and pass a string; a `null`, `undefined` or blank `value` gets the shared null glyph rather than a misleading zero. The figure is sized by a container query, so give the cards a definite width (a Grid track, a `flex: 1` item) and equal widths across a row to keep one type scale. See [src/stat-card/README.md](src/stat-card/README.md).

### Form Components

- **`AutocompleteTokenField`** - Autocomplete token field (can be used in block editor)
- **`AutocompleteWithLatestPosts`** - Autocomplete with latest posts
- **`AutocompleteWithSuggestions`** - Autocomplete with custom suggestions
- **`Button`** - Enhanced button component (wraps WordPress Button with routing support)
- **`CategoryAutocomplete`** - Category-specific autocomplete
- **`ColorPicker`** - Color selection component
- **`CustomSelectControl`** - Custom select dropdown component
- **`FormTokenField`** - Token input field for tags/categories; prefer the Newspack component over the core `FormTokenField` because it also supports a `description` prop for help text like other controls.
- **`ImageUpload`** - Image upload and selection component
- **`PageControl`** - Picks one page through an autocomplete search
- **`RadioControl`** - Radio button group control
- **`ReorderModal`** - Modal for putting a short list of items in order, by dragging or with move buttons; applies on Save
- **`SelectControl`** - Deprecated; use core `SelectControl`, or `__experimentalToggleGroupControl` for grouped or button-style choices
- **`TextControl`** - Text input with Newspack styling and required field support

### Content Components

- **`CardFeature`** – A feature to enable or configure, with a state-driven button and an optional badge and "More" menu. At most two per row. See [src/card-feature/README.md](src/card-feature/README.md).
- **`CardForm`**, **`CardSettingsGroup`**, **`CardSortableList`** – Cards that reveal a form, collapse a group of settings, or reorder a list. Each has a README in its folder.
- **`ActionCard`** – Use when one concept (e.g. a feature or setting) can be toggled on/off and may have extra content below. Internal padding (24px default; 16px/8px for isMedium/isSmall) and 24px between regions keep hierarchy clear; expandable content uses 24px top padding and 24px between siblings.
- **`CellList`** – Several named things in one table cell (plans, gates, rules), one per line: the first two, then "Show N more". Every reveal-in-place toggle in the admin reads "Show N more" / "Show less". Plain text or links, never badges. See [src/cell-list/README.md](src/cell-list/README.md).
- **`CollapsibleGroup`** / **`CollapsibleGroup.Item`** – A stack of independently collapsible items, separated by dividers and flush with the surrounding column. Not a W3C accordion: the items do not coordinate.
- **`Notice`** – Being retired in favour of core’s `Notice` from `@wordpress/components`, which announces itself to assistive technology. Reach for core’s in new work; ours stays for the screens still on it. Where ours is used, vertical margin is 32px so notices don’t collide with cards, and one primary message per area reads best.
- **`DataViews`** – `@wordpress/dataviews` with Newspack styling, for list screens.
- **`ProgressBar`** – Progress indicator.
- **`StatusIndicator`** – Glyph plus label for a Status column in a list, with a shared vocabulary (`active`, `scheduled`, `draft`, `error`, and so on). Use it instead of a badge in every row. See [src/status-indicator/README.md](src/status-indicator/README.md).
- **`StepsList`** / **`StepsListItem`** – Step-by-step list components.
- **`StyleCard`** – Style preview card.
- **`TableCard`** – A table or DataViews inside a `@wordpress/ui` `Card`, edge to edge, with a heading and an actions slot. See [src/table-card/README.md](src/table-card/README.md).
- **`Waiting`** – Loading state indicator.

### Wizard Components

- **`Footer`** - Wizard footer component
- **`Handoff`** - Handoff message component for external integrations
- **`HandoffMessage`** - Handoff message display component
- **`TabbedNavigation`** - Tab navigation component
- **`withWizard`** - Higher-order component for wizard screens (legacy pattern, class-based)
  - Provides plugin management, error handling, loading states
  - Used in older wizards like Setup Wizard
  - Passes props: `wizardApiFetch`, `setError`, `isLoading`, `pluginRequirements`, etc.
  - Do not use for new view components; use `Wizard` and/or `withWizardScreen` instead
- **`withWizardScreen`** - Higher-order component for wizard screens (modern pattern, function-based)
  - Provides header, tabbed navigation, button actions, handoff messages
  - Used in newer wizards like Audience Management
  - Passes props: `renderPrimaryButton`, plus all original component props
- **`Wizard`** - Main wizard container with tabbed navigation and data fetching
- **`WizardBanner`** - Fill whose children render above the wizard's sections, for a screen-wide message

### Plugin Management Components

- **`PluginInstaller`** - Plugin installation and activation component
- **`PluginSettings`** - Plugin settings configuration component
- **`PluginToggle`** - Plugin enable/disable toggle

### Utility Components

- **`ConfirmDialog`** - Confirmation modal, with a destructive variant; can also block router navigation. See [src/confirm-dialog/README.md](src/confirm-dialog/README.md)
- **`DebugBadge`** - Floating indicator that Newspack debug mode is on. Takes no props and renders nothing unless the site defines `WP_NEWSPACK_DEBUG`
- **`GlobalNotices`** - Global notice system component
- **`InfoButton`** - Reveals supplementary context from a `description` prop, on `@wordpress/ui` `Popover` so it also opens on touch. Use it rather than a `Tooltip` for descriptions. Anything a reader needs in order to use a control belongs in visible help text instead
- **`Modal`** - Modal dialog component
- **`IntegrationIcon`** - Logo for a third-party integration, picked by `provider`. It is `aria-hidden` and renders nothing for an unknown provider, so keep the provider's name in visible text beside it
- **`NewspackIcon`** - Newspack icon wrapper component
- **`Popover`** - Legacy popover wrapper (class component); use `Popover` from `@wordpress/ui` in new code (see [From @wordpress/ui](#from-wordpressui) for its parts)
- **`TooltipBadge`** - A `@wordpress/ui` `Badge` with a tooltip that explains it, for a marker whose meaning isn't obvious from its label (e.g. a gate priority warning). Takes `label`, `tooltip` and `intent`. It is focusable, and screen readers get the tooltip as its description. The tooltip never opens on touch, so it can only add context, never carry something the reader needs
- **`WebPreview`** - Web preview iframe component

### Settings Components

- **`Settings`** - Settings container component
- **`SortableNewsletterListControl`** - Sortable newsletter list selector. Not exported from the barrel; import it from its own folder

### Utilities & Hooks

- **`hooks`** - Custom React hooks (e.g., `useObjectState`, `usePrompt`, `useOnClickOutside`)
- **`useConfirmDialog`** - Hook form of `ConfirmDialog`: returns `{ confirmDialog, requestConfirm, cancelConfirm }`
- **`useUnsavedChangesDialog`** - Asks before the user leaves a screen with unsaved changes, by link or by closing the tab. Render the `confirmDialog` it returns, or links do nothing while it is active; one active instance per screen
- **`Router`** - Proxied React Router import (use instead of direct `react-router-dom` import)
  - Note: This package currently uses [React Router v5](https://v5.reactrouter.com/). Please refer to v5 documentation for API details.
- **`utils`** - Utility functions (e.g., `confirmAction`, color utilities)

## Import Patterns

### Standard Import Pattern

Follow this import order (each group separated by a blank line with a JSDoc comment):

```jsx
/**
 * External dependencies
 */
import classnames from 'classnames';

/**
 * WordPress dependencies
 */
import { CheckboxControl, ExternalLink } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import {
	ActionCard,
	Button,
	Card,
	SectionHeader,
	TextControl,
} from '../../../../../packages/components/src';
```

### Importing from packages/components

**Within this monorepo:** Use relative paths (no webpack alias is configured):

```jsx
// ✅ CORRECT - Within newspack-plugin monorepo
import { Button, Card, SectionHeader } from '../../../../../packages/components/src';
```

**As an npm package:** If `newspack-components` is installed as a dependency in another plugin, import from the package name:

```jsx
// ✅ CORRECT - When installed as npm package
import { Button, Card, SectionHeader } from 'newspack-components';
```

**Import individual components** – Import only what you need; do not import the whole namespace. List named imports **alphabetically** (e.g. from `@wordpress/components` or `newspack-components`):

```jsx
// ✅ CORRECT – alphabetical
import { Button, Card, SectionHeader } from '../../../../../packages/components/src';

// ❌ WRONG – Don't import all
import * as Components from '../../../../../packages/components/src';
```

**Reach past the barrel from inside the package.** `src/index.js` imports
`src/style.scss`, which redefines `--wp-admin-theme-color` and its variants on
`:root`. Any module that pulls in the barrel carries those global overrides into
whatever bundle it lands in, which is wrong for an editor or front-end bundle.
Import each component from its own directory instead:

```jsx
// ✅ CORRECT – within packages/components
import Grid from '../grid';
import InfoButton from '../info-button';

// ❌ WRONG – drags the package's :root overrides along
import { Grid, InfoButton } from '../';
```

Most of the package still reaches the barrel. Treat this as the bar for new and
edited modules rather than a description of how things stand.

### Router Import Pattern

**Always use the proxied router** - Never import `react-router-dom` directly in source code:

```jsx
// ✅ CORRECT
import Router from '../../../../../packages/components/src/proxied-imports/router';
const { HashRouter, Route, Switch } = Router;

// ❌ WRONG - Don't import directly
import { HashRouter } from 'react-router-dom';
```

**Exception:** Tests may import `react-router-dom` directly.

## Usage

This section shows how to use components **by context** (backend, blocks, frontend) and **common patterns** (Wizard, withWizardScreen, withWizard, hooks, AutocompleteTokenField in blocks). Use it together with [Available Components](#available-components) and [Import Patterns](#import-patterns).

### Backend/Admin UI

**Rule:** Use `@wordpress/ui` primitives and Newspack components, falling back to WordPress components when needed. The examples below show existing screens, several on the legacy Newspack `Card`; new code uses `Card` from `@wordpress/ui`, imported as `Card as UICard` in a file that still needs ours.

**Common import pattern:**
```jsx
/**
 * WordPress dependencies
 */
import { CheckboxControl, ExternalLink, Notice, RangeControl } from '@wordpress/components';

/**
 * Internal dependencies
 */
import {
	ActionCard,
	Button,
	Card,
	Divider,
	Grid,
	SectionHeader,
	TextControl,
	Waiting,
} from '../../../../../packages/components/src';
```

**Example – Audience Setup Wizard (real reference):**
```jsx
import { CheckboxControl, ExternalLink, Notice, RangeControl } from '@wordpress/components';
import {
	ActionCard,
	Button,
	Card,
	Divider,
	Grid,
	PluginInstaller,
	SectionHeader,
	TextControl,
	Waiting,
	withWizardScreen,
} from '../../../../../packages/components/src';

export default withWizardScreen( ( { config, updateConfig } ) => {
	return (
		<>
			<Notice status="success" isDismissible={ false }>
				{ __( 'Audience Management is enabled.', 'newspack-plugin' ) }
			</Notice>
			<Card noBorder>
				<ActionCard
					title={ __( 'Present newsletter signup after checkout', 'newspack-plugin' ) }
					toggleChecked={ config.use_custom_lists }
					toggleOnChange={ value => updateConfig( 'use_custom_lists', value ) }
				>
					<Grid columns={ 4 }>
						<RangeControl
							label={ __( 'Initial list size', 'newspack-plugin' ) }
							value={ config.newsletter_list_initial_size }
							onChange={ value => updateConfig( 'newsletter_list_initial_size', parseInt( value ) ) }
						/>
					</Grid>
				</ActionCard>
			</Card>
			<div className="newspack-buttons-card">
				<Button variant="primary" onClick={ saveConfig }>
					{ __( 'Save Settings', 'newspack-plugin' ) }
				</Button>
			</div>
		</>
	);
} );
```

**Reference:** `src/wizards/audience/views/setup/setup.js`

For wizard shells and hooks see [Common patterns](#common-patterns) below.

### Gutenberg Blocks

**Rule:** Use WordPress components for blocks. Only use `AutocompleteTokenField` from Newspack when autocomplete is needed.

**Example – Collections block:**
```jsx
import { PanelBody, TextControl } from '@wordpress/components';
import { AutocompleteTokenField } from '../../../../packages/components/src';

function InspectorPanel( { attributes, setAttributes } ) {
	return (
		<PanelBody title={ __( 'Settings', 'newspack-plugin' ) }>
			<TextControl
				label={ __( 'Title', 'newspack-plugin' ) }
				value={ attributes.title }
				onChange={ value => setAttributes( { title: value } ) }
			/>
			<AutocompleteTokenField
				label={ __( 'Categories', 'newspack-plugin' ) }
				value={ attributes.categories }
				onChange={ value => setAttributes( { categories: value } ) }
			/>
		</PanelBody>
	);
}
```

**Reference:** `src/blocks/collections/components/InspectorPanel.jsx`

**Why:** Blocks should match the block editor; WordPress components keep that consistency.

### Frontend (Reader-facing UI)

**Rule:** Don’t use Newspack components. Use Newspack UI (`src/newspack-ui/`) or theme components instead.

**Why:** This package is for backend/admin only; reader-facing UI uses other systems.

### Common patterns

#### Wizard (modern)

Use the `Wizard` component for tabbed wizard UIs with data fetching and tabbed navigation:

```jsx
/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { Fragment } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { GlobalNotices, Wizard } from '../../../../../packages/components/src';
import sections from './sections';

function Dashboard() {
	return (
		<Fragment>
			<GlobalNotices />
			<Wizard
				headerText={ __( 'Newspack / Dashboard', 'newspack-plugin' ) }
				sections={ sections }
				renderAboveSections={ () => (
					<>
						<SiteStatuses />
					</>
				) }
			/>
		</Fragment>
	);
}
```

### Using withWizardScreen HOC (Modern Pattern)

Use `withWizardScreen` for modern wizard screens that need header, navigation, and button actions:

```jsx
/**
 * Internal dependencies
 */
import { withWizardScreen, ActionCard, Button, Card } from '../../../../../packages/components/src';

export default withWizardScreen( ( { config, updateConfig, saveConfig, renderPrimaryButton } ) => {
	return (
		<Card noBorder>
			<ActionCard
				title={ __( 'Feature', 'newspack-plugin' ) }
				toggleChecked={ config.enabled }
				toggleOnChange={ value => updateConfig( 'enabled', value ) }
			/>
		</Card>
	);
} );
```

**When to use:** Modern wizard screens (Audience Management, Settings sections, etc.). Use when you need more precise control over the layout and routing structure in a wizard view than the `Wizard` component can provide.

### Using withWizard HOC (Legacy Pattern)

Use `withWizard` for legacy wizard screens that need plugin management and error handling:

```jsx
/**
 * Internal dependencies
 */
import { withWizard, Card, PluginInstaller } from '../../../../../packages/components/src';

function MyWizardScreen( { wizardApiFetch, setError, isLoading, pluginRequirements } ) {
	return (
		<>
			{ pluginRequirements }
			<Card>
				{/* Wizard content */}
			</Card>
		</>
	);
}

export default withWizard( MyWizardScreen, [ 'required-plugin-slug' ] );
```

**When to use:** Legacy wizards (Setup Wizard, older wizard implementations). Do not use for new wizards.

### Using Hooks and Utilities

```jsx
/**
 * Internal dependencies
 */
import { hooks, utils } from '../../../../../packages/components/src';

function MyComponent() {
	// useObjectState hook for managing object state
	const [ data, setData ] = hooks.useObjectState( {
		field1: '',
		field2: false,
	} );

	// Update nested field
	setData( { field1: 'new value' } );

	// Confirm action utility
	const handleDelete = () => {
		if ( utils.confirmAction( __( 'Are you sure?', 'newspack-plugin' ) ) ) {
			// Proceed with deletion
		}
	};
}
```

### Using AutocompleteTokenField in the Block Editor

```jsx
/**
 * WordPress dependencies
 */
import { PanelBody } from '@wordpress/components';

/**
 * Internal dependencies
 */
import { AutocompleteTokenField } from '../../../../packages/components/src';

function InspectorPanel( { attributes, setAttributes } ) {
	return (
		<PanelBody>
			<AutocompleteTokenField
				label={ __( 'Categories', 'newspack-plugin' ) }
				value={ attributes.categories }
				onChange={ value => setAttributes( { categories: value } ) }
				suggestions={ [ 'News', 'Opinion', 'Sports' ] }
			/>
		</PanelBody>
	);
}
```

## Common WordPress Components Used Alongside Newspack Components

When Newspack components don't provide what you need, use these WordPress components. The list below reflects actual usage across the codebase (wizards, blocks, packages/components, other scripts).

### Form controls

- **`CheckboxControl`** – Checkbox input (very common in wizards and blocks)
- **`ToggleControl`** – Toggle switch (common in settings and content gates)
- **`RangeControl`** – Numeric range slider
- **`TextControl`** – Single-line text input
- **`TextareaControl`** – Multi-line text input
- **`SelectControl`** – Select dropdown
- **`FormTokenField`** – Core token/tag input (e.g. categories, tags); for wizards and settings UIs prefer the Newspack `FormTokenField` wrapper, which adds a `description` prop for help text like other controls.
- **`__experimentalNumberControl as NumberControl`** – Number input (use with `@wordpress/no-unsafe-wp-apis` eslint comment if needed)
- **`__experimentalToggleGroupControl`** / **`__experimentalToggleGroupControlOption`** – Toggle group (e.g. content gifting, countdown banner, contribution meter; use with eslint comment for unsafe APIs)

### Layout

- Use **`Stack`** from `@wordpress/ui` (see [From @wordpress/ui](#from-wordpressui)). `__experimentalHStack`, `__experimentalVStack` and `Flex` / `FlexItem` are still in older screens; replace them when you rework that layout, and don't add new ones.

### Panels and structure (blocks and admin)

- **`Panel`** / **`PanelBody`** / **`PanelHeader`** / **`PanelRow`** – Block editor panels and rows
- **`BaseControl`** – Base wrapper for form controls (label + help text)
- **`useBaseControlProps`** – Hook for base control props (e.g. collection meta CTAs)
- **`CardHeader`** / **`CardBody`** – Card layout (e.g. Nextdoor settings)
- **`__experimentalHeading as Heading`** – Heading component (use with eslint comment for unsafe APIs when needed)

### Buttons, links, menus

- **`Button`** – Button (blocks and some admin; prefer Newspack `Button` in wizards)
- **`ExternalLink`** – Link that opens in a new tab (very common for docs/help)
- **`MenuItem`** – Item inside dropdown/menu
- **`DropdownMenu`** – Dropdown menu (e.g. content gates, webhooks, ad units)

### Feedback and overlays

- **`Spinner`** – Loading spinner
- **`Notice`** – Inline notice (success/error/warning); prefer this over the Newspack `Notice`, which is being retired, and over `@wordpress/ui`'s `Notice`, which we have not adopted
- **`Placeholder`** – Empty state in blocks
- **`Modal`** – Modal dialog
- **`Popover`** – Popover (e.g. webhooks endpoint actions, corrections modal); prefer `Popover` from `@wordpress/ui` in new code, which is a set of parts rather than a drop-in
- **`Tooltip`** – Tooltip for a short label on hover (e.g. site statuses). It opens on hover and keyboard focus but never on touch, so use `InfoButton` for descriptions

### Block editor UI

- **`ToolbarButton`** / **`ToolbarGroup`** – Block toolbar buttons and groups
- **`Icon`** – Icon wrapper (from `@wordpress/icons`; pass an icon from `@wordpress/icons` or newspack-icons)

### Other

- **`Draggable`** – Drag-and-drop reorder (e.g. ActionCard, collection meta CTAs)
- **`DatePicker`** / **`DateTimePicker`** – Date/time picker (e.g. contribution meter, corrections modal)
- **`ClipboardButton`** – Copy-to-clipboard button (e.g. Salesforce)
- **`SVG`** / **`Path`** – Inline SVG (e.g. NewspackIcon, Nextdoor)

**Icons:** Do not use Dashicons. Use **`@wordpress/icons`** first, then **newspack-icons** ([packages/icons](../icons/DEVELOPMENT.md)). Use the `Icon` component from `@wordpress/icons` with an icon from either library. See the [Icons Development Guide](../icons/DEVELOPMENT.md) for the full selection hierarchy.

### Importing experimental components

Experimental components (e.g. `NumberControl`, `ToggleGroupControl`, `Heading`) live under `@wordpress/components` and may be prefixed with `__experimental`. Use the same import style as the rest of the codebase and add an eslint disable for unsafe APIs when required:

```jsx
import {
	__experimentalNumberControl as NumberControl, // eslint-disable-line @wordpress/no-unsafe-wp-apis
	ExternalLink,
} from '@wordpress/components';
```

**Example – form controls and layout:**
```jsx
import { CheckboxControl, RangeControl } from '@wordpress/components';
import { Stack } from '@wordpress/ui';
import { ActionCard } from '../../../../../packages/components/src';

<ActionCard title="Settings">
	<Stack gap="lg">
		<RangeControl
			label={ __( 'Value', 'newspack-plugin' ) }
			value={ config.value }
			onChange={ value => updateConfig( 'value', value ) }
		/>
		<CheckboxControl
			label={ __( 'Enable', 'newspack-plugin' ) }
			checked={ config.enabled }
			onChange={ value => updateConfig( 'enabled', value ) }
		/>
	</Stack>
</ActionCard>
```

## Styling

Newspack components use SCSS with BEM-ish naming conventions and a consistent spacing scale so layouts stay visually consistent.

### Naming and structure

- **Prefix:** `newspack-` (e.g. `.newspack-card`, `.newspack-button`)
- **Modifiers:** Use `--` for modifiers (e.g. `.newspack-card--no-border`)
- **Elements**: Use `__` for elements that are part of a larger block-level component (e.g. `.newspack-card__header-content`)
- **WordPress colors:** Use WordPress design system colors (see [Colors Development Guide](../colors/DEVELOPMENT.md))
- **Custom styles:** Component-specific styles live in `packages/components/src/{component}/style.scss`
- **Shared values:** Reach for a `@wordpress/base-styles` variable first. Where the scale has no counterpart, the value goes in `packages/components/src/_variables.scss` and is used by name, rather than written as a literal in one component's stylesheet

### Spacing scale (design system)

Spacing is based on an **8px unit**. Use these values so new styles match existing components:

| Value | Use in components | Typical use |
|-------|-------------------|-------------|
| **8px** | Tight gaps, badge padding, small padding (e.g. ActionCard is-small) | Inline or dense UI |
| **16px** | Gaps between related controls, buttons card gap, margins inside ActionCard region-children for Card/Grid/TextControl | Related items, form rows |
| **24px** | Default ActionCard region padding, toggle/region gaps, expandable content padding and sibling spacing | Default internal padding and gaps within a card |
| **32px** | Card vertical margin, Grid default gap and margin, Newspack Notice margin, Divider margin | Section rhythm, between blocks |
| **48px** | Buttons card top margin, Divider margins (large breakpoint), Card horizontal padding (small screens) | Major section separation |
| **64px** | Card horizontal padding (large screens) | Large-screen card padding |

**In code:** Card uses `margin: 32px 0` and `padding: 16px 48px` (32px 64px at 744px+). ActionCard uses 24px for region padding and 24px between regions; region-children use `padding: 0 24px 24px` (0 32px 32px for is-medium). Grid uses `grid-gap: 32px` and `margin: 32px 0` by default, with optional gutter classes (`__gutter-8`, `__gutter-16`, etc.). When adding new components or overrides, prefer these values (or 8px multiples) instead of ad-hoc spacing.

### Layout: when to use Stack or Grid

- **`Stack`** from `@wordpress/ui` – A few related items in a row (e.g. label + control), or a single column of items, lists of settings, or stacked sections. Use `gap` for the spacing instead of margins on the children. A column needs `direction="column"`; without it, `Stack` lays out as a row.
- **Grid (Newspack)** – A set of items in columns (e.g. multiple cards or form groups). Default 32px gap; use `columns` and gutter modifiers. Use when the layout is genuinely a grid of items (multiple columns). There are many existing examples where Grid is used as a single row. That is fine to leave, but new code uses `Stack` for it.

**Two-column sections** are the standard layout for a section of a settings or edit screen: what the section is on the left, its fields on the right. Settings tabs use it, and so do the Access Control editors (gates, metering, content gifting, institutions), the integration and experimental tool configure views, and the pricing rule and product forms. Use it for any new screen made of named groups of settings:

```jsx
<>
	<Grid columns={ 2 } gutter={ 32 } noMargin>
		<SectionHeader heading={ 2 } noMargin title={ … } description={ … } />
		<Stack direction="column" gap="xl">
			{ /* fields */ }
		</Stack>
	</Grid>
	<Divider alignment="full-width" variant="tertiary" />
</>
```

The `Grid` collapses to one column below 744px, so the header sits above its fields on narrow screens. Fields drop their own bottom margin so the `Stack` gap is the only spacing: Newspack `TextControl` takes `withMargin={ false }` plus `__nextHasNoMarginBottom` and `__next40pxDefaultSize`; core `ToggleControl` and `CheckboxControl` take `__nextHasNoMarginBottom`. Content that needs the full width (logs, card pickers, tables) stacks its `SectionHeader` above it instead, unless it is the whole screen (see the page header subtitle below). Some existing editors predate this: their right column is a `VStack` (`spacing={ 4 }` or `{ 6 }`) and their `SectionHeader` has no `noMargin`. New and reworked sections follow the example. A grid of cards that each open their own screen is a different pattern and has no `SectionHeader` column.

**Settings tabs** are built from two-column sections. Save sits in the page header, published with `setHeaderData( { actions } )` from the wizard store and disabled until something changes. The header keeps whichever callback it was handed, so read the latest handler from a ref; passing the save function directly saves stale state. Pair it with `useUnsavedChangesDialog`. See `plugins/newspack-plugin/src/wizards/newspack/views/settings/seo/index.tsx`.

**A screen's description goes in the page header subtitle**, under the title. That holds for settings tabs, list screens and item editors alike. It replaces an intro `SectionHeader` or card that describes the screen, and a `Wizard` section `description` or `sectionDescription`, which draw one; a `sectionTitle` on its own stays, as the item title on an editor route. When one full-width block is the whole screen, its description is the subtitle too. The subtitle is hidden visually below 782px, so it describes the screen and never carries something needed to use it. Set it with `subHeaderText` (on a `Wizard` section, or as a `withWizardScreen` prop), or under `Wizard` with `setHeaderData( { subTitle } )`, which wins over `subHeaderText`. A section that already publishes header actions sets its subtitle in the same call. Copy that depends on the section's own state has to use `setHeaderData`: the Metering tab describes the current meter. A `Wizard` with more than one section resets header data on every route change, so there is nothing to clear, but a section that stays mounted while its route params change must publish again. See `plugins/newspack-plugin/src/wizards/audience/views/content-gates/`.

A route that edits one item under a tabbed `Wizard` sets `isHidden` (to keep it out of the tabs) and `hideTabbedNavigation` (to hide the tab bar) on its section, and gives its `breadcrumbs` a parent crumb with a `url` so the trail leads back.

Prefer these patterns (and the spacing scale above) over one-off margins so layout stays consistent with Card, ActionCard, and Divider.

### Responsive breakpoints

Components use consistent breakpoints so layouts behave predictably across viewports. Use these when adding or changing responsive styles:

| Breakpoint | Typical use |
|------------|-------------|
| **600px** | Narrow viewport overrides (e.g. wizard layout) |
| **744px** | Card padding, ActionCard region layout (title + toggle side-by-side), Grid columns (2–3), modal, withWizardScreen layout |
| **782px** | Divider full margin (`wp-mixins.break-medium`) |
| **783px** | Wizard content width |
| **960px** | Modal width, wizard layout |
| **961px** | Wizard layout |
| **1054px** | Grid 3–4 columns |
| **1224px** | Large wizard layout |

Prefer these values over new breakpoints so behaviour stays consistent with Card, Grid, and wizard shells.

### Visual hierarchy patterns

Common composition patterns keep screens predictable. Use these as a reference when building new wizards or settings:

**Setup screen (Wizard-based):**
```
Wizard
  GlobalNotices
  SectionHeader          ← noMargin; spaced by the Divider or Stack gap before it
  Card                   ← 32px margin
    ActionCard            ← 24px padding, optional toggle
      Grid or Stack       ← 32px gap (Grid default; Stack gap="2xl")
        TextControl / SelectControl / etc.
    Divider              ← 32px / 48px margin
    ActionCard
  .newspack-buttons-card  ← 48px top / 32px bottom margin, 16px gap
    Button (primary)
```

**Wizard step (withWizardScreen):**
```
withWizardScreen
  Notice (optional)
  Card noBorder
    ActionCard (toggle + description)
      [Expandable content when enabled]
    Divider
    ActionCard
  .newspack-buttons-card
    Button
```

**Form group:** Use `Grid columns={4}` (or `Stack`) with TextControl, SelectControl, CheckboxControl, etc. inside a Card or ActionCard; spacing between controls follows the [spacing scale](#spacing-scale-design-system) (e.g. 16px for related rows).

### Component states

Components rely on WordPress design system states where applicable; a few Newspack-specific behaviours:

- **ActionCard (clickable)** – Hover: `box-shadow: 0 4px 8px rgba(black, 0.08)`; transition 125ms ease-in-out. Use for cards that navigate or open.
- **Button** – Primary, secondary, disabled, and link variants follow `@wordpress/components` Button; focus and hover come from WordPress base styles.
- **Toggle (inside ActionCard)** – Checked/unchecked and focus states from WordPress ToggleControl; label is visually hidden but available for accessibility.
- **Notice** – Core's `Notice` carries the status in a tinted, bordered box (info, success, warning, error) and announces itself. The Newspack one, still in place on the screens that have not moved, tints the background and adds an icon. Either way, use notices for feedback only, and one primary message per area when possible.

When adding new interactive components, preserve focus visibility and use the same state patterns (hover shadow, transition) so the UI feels consistent.

### Example

```scss
.newspack-card {
	border-radius: 2px;
	border: 1px solid wp-colors.$gray-300;
	margin: 32px 0;
	padding: 16px 48px;

	@media screen and (min-width: 744px) {
		padding: 32px 64px;
	}

	&--no-border {
		border: 0;
		padding: 0;
	}
}
```

## Related Packages

- **[newspack-colors](../colors/)** – Color palette used by components (via WordPress design system)
- **[newspack-icons](../icons/)** – Custom icons used in components
- **[@wordpress/ui](https://www.npmjs.com/package/@wordpress/ui)** – WordPress design system components (`Stack`, `Card`, `Badge`, `Text` and more); first choice for primitives
- **[@wordpress/components](https://www.npmjs.com/package/@wordpress/components)** – WordPress component library (fallback when Newspack components don’t exist)
- **[@wordpress/base-styles](https://www.npmjs.com/package/@wordpress/base-styles)** – WordPress Design System styles and colors

**Design resources:** For layout, components, and spacing, refer to the [WordPress Figma Library](https://www.figma.com/community/file/1149596986784498103/wordpress-design-library) and the [Block Editor Handbook](https://developer.wordpress.org/block-editor/reference-guides/components/). The [Newspack Design System site](https://npds.space.fast/) is the live reference for how Newspack components look and behave; use it to confirm spacing and hierarchy when building new screens.

## Component Patterns

*For contributors adding or changing components.*

### Wrapping WordPress Components

Many Newspack components wrap WordPress components to add Newspack-specific functionality:

**Example - Button Component:**
```tsx
import { Button as BaseComponent } from '@wordpress/components';
import Router from '../proxied-imports/router';

const Button = ( { href, onClick, ...otherProps } ) => {
	const history = useHistory();
	// Newspack-specific logic: handle both href and onClick
	if ( href && onClick ) {
		// Await onClick then redirect
	}
	return <BaseComponent { ...otherProps } />;
};
```

**Example - TextControl Component:**
```tsx
import { TextControl as BaseComponent } from '@wordpress/components';

const TextControl = ( { required, isWide, ...otherProps } ) => {
	// Newspack-specific styling and required field handling
	return (
		<div className="newspack-text-control--required">
			<BaseComponent className={ classes } required={ required } { ...otherProps } />
		</div>
	);
};
```

### Standalone Components

Some components are built from scratch for Newspack-specific use cases:

**Example - ActionCard Component:**
```jsx
// Custom component with toggle, actions, expandable content, etc.
const ActionCard = ( {
	title,
	description,
	toggleChecked,
	toggleOnChange,
	children,
	// ... many other props
} ) => {
	// Custom implementation
};
```

### Functional vs Class Components

Modern React APIs prefer functional components over class components, even though both are currently still supported. Some older Newspack components are still class-based, while newer components are functional. When creating new Newspack components, use functional components instead of class components.

**Example - Functional component (correct):**
```jsx
// ✅ CORRECT - example from the Divider component
/**
 * Divider
 */

/**
 * Internal dependencies
 */
import './style.scss';

/**
 * External dependencies
 */
import classNames from 'classnames';

const Divider = ( { alignment = 'none', className = undefined, marginBottom = 48, marginTop = 48, variant = 'default', ...otherProps } ) => {
	const classes = classNames(
		'newspack-divider',
		className,
		alignment && `newspack-divider--alignment-${ alignment }`,
		variant && `newspack-divider--variant-${ variant }`
	);

	const style = {
		'--divider-margin-bottom': typeof marginBottom === 'number' ? `${ marginBottom }px` : marginBottom,
		'--divider-margin-top': typeof marginTop === 'number' ? `${ marginTop }px` : marginTop,
	};

	return <hr className={ classes } style={ style } { ...otherProps } />;
};

export default Divider;
```

**Example - Class component (avoid in new code):**
```jsx
// ❌ WRONG – Example from the older `Popover` component
/**
 * WordPress dependencies
 */
import { Popover as BaseComponent } from '@wordpress/components';
import { Component } from '@wordpress/element';

/**
 * Internal dependencies
 */
import './style.scss';

/**
 * External dependencies
 */
import classnames from 'classnames';

/**
 * Popover
 */
class Popover extends Component {
	/**
	 * Render
	 */
	render() {
		const { className, padding, ...otherProps } = this.props;
		const classes = classnames( 'newspack-popover', padding && 'newspack-popover__padding-' + padding, className );
		return <BaseComponent className={ classes } { ...otherProps } />;
	}
}

Popover.defaultProps = {
	padding: false,
};

export default Popover;
```

## Component Development Guidelines

When creating new components:

1. **Check if WordPress component exists** – Consider wrapping/extending WordPress components first.
2. **Align with design** – For new patterns or layouts (e.g. a new card style or wizard step), get designer review before implementing so spacing, hierarchy, and component choice match the design system.
3. **Follow import patterns** – Use the standard import order with JSDoc comments.
4. **Translate static strings** – Always wrap user-facing text in translation functions (`__()`, `_e()`, `_n()`, etc.) from `@wordpress/i18n` with the `'newspack-plugin'` text domain. This includes labels, button text, error messages, help text, and any other strings displayed to users. A plugin with its own text domain never loads those translations, so this text reads in English there. A component such a plugin uses should take its text as props, for the caller to pass in its own domain: see `labels` on `StatCard.Root`, `triggerLabel` on `InfoButton`, `showMoreLabel` and `showLessLabel` on `CellList`, and `partialCountLabel` on `DataViews`.
5. **Prefer functional components** – Use functional components instead of class components for new components. See [Functional vs Class Components](#functional-vs-class-components) for examples.
6. **Use TypeScript** – Prefer `.tsx` for new components (codebase is migrating to TypeScript).
7. **Add PropTypes or TypeScript types** – Document component props.
8. **Include styles** – Add component-specific styles in `style.scss`; use the [spacing scale](#spacing-scale-design-system) (8px multiples: 16, 24, 32, 48, 64) so new components match Card, ActionCard, and Grid.
9. **Follow naming conventions** – Use BEM-ish naming with `newspack-` prefix.
10. **Use WordPress design system** – Leverage WordPress colors and the same spacing values as existing components.
11. **Export from index.js** – Add component to `packages/components/src/index.js`.
12. **Document usage** – Add JSDoc comments and update this guide.
13. **Design system site** – If the site's rules call for one, add or update the component's page on the [Newspack Design System site](https://npds.space.fast/). See `packages/ui-shadcn/AGENTS.md`.
