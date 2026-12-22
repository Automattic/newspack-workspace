/**
 * `newspack-components` (`packages/components`) builds to `dist/esm` with no
 * `.d.ts`, so the components these screens use take their types from the
 * package's own source.
 */
declare module 'newspack-components' {
	export { default as Button } from 'newspack-components/src/button';
	export { default as CardFeature } from 'newspack-components/src/card-feature';
	export { default as CardSettingsGroup } from 'newspack-components/src/card-settings-group';
	export { default as DataViews } from 'newspack-components/src/dataviews';
	export { formatSiteDateTime } from 'newspack-components/src/dataviews/format-date';
	export { default as Drawer } from 'newspack-components/src/drawer';
	export { default as Grid } from 'newspack-components/src/grid';
	export { default as Modal } from 'newspack-components/src/modal';
	export { default as Notice } from 'newspack-components/src/notice';
	export { default as Page } from 'newspack-components/src/page';
	export { default as Router } from 'newspack-components/src/proxied-imports/router';
	export { default as StatusBadge, statusBadgeIntent } from 'newspack-components/src/status-badge';
	export { default as StatusIndicator } from 'newspack-components/src/status-indicator';
	export { default as TabbedNavigation } from 'newspack-components/src/tabbed-navigation';
	export { default as useConfirmDialog } from 'newspack-components/src/hooks/use-confirm-dialog';
}
