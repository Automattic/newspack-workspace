/**
 * DataViews
 *
 * Wrapper around @wordpress/dataviews with Newspack styling.
 */

/**
 * WordPress dependencies
 */
import { createContext, useContext, useMemo, useRef } from '@wordpress/element';
import { DataViews as BaseDataViews } from '@wordpress/dataviews';
import { Stack } from '@wordpress/ui';

/**
 * External dependencies
 */
import classnames from 'classnames';

/**
 * Internal dependencies
 */
import { columnShareWidth, evenColumns, fitColumnsToMeasure, fixedColumns, fixedLayout, titleColumnWidth, withoutColumnStyles } from './even-columns';
import { useColumnWidths } from './measure-columns';
import CountFooter, { type CountLabel } from './count-footer';
import { TableCardContext } from '../table-card/context';
import './style.scss';

const FooterContext = createContext< React.ReactNode >( undefined );

/**
 * The list's footer, for a list that passes its own `children` layout: the
 * named count from `countLabel` when the list has one, otherwise core's footer.
 */
function Footer() {
	const footer = useContext( FooterContext );
	return <>{ footer ?? <BaseDataViews.Footer /> }</>;
}

type DataViewsProps< Item > = React.ComponentProps< typeof BaseDataViews< Item > > & {
	className?: string;
	/**
	 * Show each field that declares `filterBy` as a filter chip beside the
	 * search, with no filter toggle. A field left filterable by DataViews'
	 * defaults (elements but no `filterBy`) stays behind "Add filter".
	 */
	inlineFilters?: boolean;
	/**
	 * Offer the view options (layout, columns, density, page size). Turn off
	 * for a short, fixed list whose columns are not worth changing.
	 */
	viewOptions?: boolean;
	/**
	 * Names the footer count with the list's own noun instead of core's "N
	 * items". Receives the count and the count formatted for the locale:
	 * `( count, formatted ) => sprintf( _n( '%s member', '%s members', count, 'newspack-plugin' ), formatted )`.
	 */
	countLabel?: CountLabel;
	/**
	 * Field ids whose table columns shrink to their content, such as a status
	 * badge or a count, instead of taking an even share of the width. The column
	 * is as wide as its widest cell or its header label, whichever is wider.
	 */
	fitColumns?: string[];
	/**
	 * The title's share of the width as a percentage, for a list where 30% is too
	 * much. The other columns split the rest evenly, and long text wraps.
	 */
	titleShare?: number;
};

function ToolbarLayout( {
	header,
	search,
	searchLabel,
	inlineFilters,
	viewOptions,
	footer,
}: {
	header?: React.ReactNode;
	search: boolean;
	searchLabel?: string;
	inlineFilters: boolean;
	viewOptions: boolean;
	footer?: React.ReactNode;
} ) {
	return (
		<>
			<Stack direction="row" justify="space-between" align="flex-start" gap="xs" className="dataviews__view-actions">
				<Stack direction="row" align="center" gap="sm" wrap="wrap" className="dataviews__search">
					{ search && <BaseDataViews.Search label={ searchLabel } /> }
					{ inlineFilters ? <BaseDataViews.Filters /> : <BaseDataViews.FiltersToggle /> }
				</Stack>
				<Stack direction="row" align="center" gap="xs" className="newspack-dataviews__view-config">
					{ viewOptions && (
						<>
							<BaseDataViews.LayoutSwitcher />
							<BaseDataViews.ViewConfig />
						</>
					) }
					{ header }
				</Stack>
			</Stack>
			{ ! inlineFilters && <BaseDataViews.FiltersToggled className="dataviews-filters__container" /> }
			<BaseDataViews.Layout />
			{ footer ?? <BaseDataViews.Footer /> }
		</>
	);
}

function DataViews( {
	className,
	inlineFilters = false,
	viewOptions = true,
	fields,
	children,
	view,
	onChangeView,
	countLabel,
	fitColumns,
	titleShare: ownShare,
	...props
}: DataViewsProps< unknown > ) {
	// A row without its title can't be told apart from the next, so the title is
	// never offered as a field to hide, and a stored view that hid it shows it again.
	// A primary filter is always on show, so the toggle has nothing left to hide.
	const shownFields = useMemo(
		() =>
			fields.map( field => {
				const shown = field.id === view.titleField ? { ...field, enableHiding: false } : field;
				return inlineFilters && shown.filterBy ? { ...shown, filterBy: { ...shown.filterBy, isPrimary: true } } : shown;
			} ),
		[ fields, inlineFilters, view.titleField ]
	);
	const isInCard = useContext( TableCardContext );
	const titledView = useMemo( () => ( view.titleField && view.showTitle === false ? { ...view, showTitle: true } : view ), [ view ] );
	// DataViews shows no column for an id without a field, so a fixed layout leaves
	// it no room. The automatic layout counts every id, so a list that isn't measured
	// yet gets the widths of one that never is.
	const knownView = useMemo(
		() => ( { ...titledView, fields: titledView.fields?.filter( id => fields.some( field => field.id === id ) ) } ),
		[ titledView, fields ]
	);
	const listRef = useRef< HTMLDivElement >( null );
	const measured = useColumnWidths( listRef, fitColumnsToMeasure( knownView, fitColumns ), Boolean( ownShare ) && knownView.type === 'table' );
	// Until the actions column is measured it has no width, and a fixed layout would overflow for a moment. DataViews
	// checks for overflow only then and on a resize, so its sticky actions column would keep the divider.
	const readyShare = ! props.actions?.length || measured.controls > 0 ? ownShare : undefined;
	const fixed = useMemo( () => fixedLayout( knownView, fitColumns, measured.fitted, readyShare ), [ knownView, fitColumns, measured, readyShare ] );
	const evenView = useMemo(
		() => ( fixed ? fixedColumns( titledView, fixed.fitted, measured.fitted ) : evenColumns( titledView, fitColumns ) ),
		[ titledView, fitColumns, fixed, measured ]
	);
	const columnWidths = useMemo( () => {
		const widths: Record< string, string > = {};
		const titleWidth = titleColumnWidth( titledView, fitColumns );
		const columnWidth = columnShareWidth( titledView );
		if ( titleWidth ) {
			widths[ '--newspack-dataviews-title-width' ] = titleWidth;
		}
		if ( columnWidth ) {
			widths[ '--newspack-dataviews-column-width' ] = columnWidth;
		}
		if ( fixed ) {
			const { columns, fitted, titleShare } = fixed;
			const fixedWidth = fitted.reduce( ( total, id ) => total + measured.fitted[ id ], measured.controls );
			widths[ '--newspack-dataviews-checkbox-width' ] = `${ measured.checkbox }px`;
			widths[ '--newspack-dataviews-actions-width' ] = `${ measured.actions }px`;
			widths[ '--newspack-dataviews-fixed-width' ] = `${ fixedWidth }px`;
			widths[ '--newspack-dataviews-columns' ] = `${ columns }`;
			if ( titleShare ) {
				widths[ '--newspack-dataviews-title-share' ] = `${ titleShare / 100 }`;
			}
		}
		return Object.keys( widths ).length ? ( widths as React.CSSProperties ) : undefined;
	}, [ titledView, fitColumns, fixed, measured ] );
	const footer =
		countLabel && ! evenView.infiniteScrollEnabled ? (
			<CountFooter
				countLabel={ countLabel }
				view={ evenView }
				data={ props.data }
				actions={ props.actions }
				paginationInfo={ props.paginationInfo }
				isLoading={ props.isLoading }
			/>
		) : undefined;
	const layout =
		children ??
		( inlineFilters || ! viewOptions || footer ? (
			<ToolbarLayout
				header={ props.header }
				search={ props.search ?? true }
				searchLabel={ props.searchLabel }
				inlineFilters={ inlineFilters }
				viewOptions={ viewOptions }
				footer={ footer }
			/>
		) : undefined );

	return (
		<div
			ref={ listRef }
			className={ classnames(
				'newspack-dataviews',
				{
					'newspack-dataviews--in-card': isInCard,
					'newspack-dataviews--fixed': Boolean( fixed ),
					'newspack-dataviews--own-share': Boolean( ownShare ),
				},
				className
			) }
			style={ columnWidths }
		>
			<BaseDataViews
				{ ...props }
				view={ evenView }
				onChangeView={ nextView => onChangeView( withoutColumnStyles( nextView ) ) }
				fields={ shownFields }
			>
				{ children ? <FooterContext.Provider value={ footer }>{ children }</FooterContext.Provider> : layout }
			</BaseDataViews>
		</div>
	);
}

// The implementation is typed against the `unknown` instantiation because
// BaseDataViews' conditionally-optional `getItemId` prop cannot be related
// to a JSX spread while `Item` is an unresolved type parameter. The export
// re-types it with the generic signature so call sites get item-aware
// typing for `data`, `fields`, `actions`, `getItemId`, etc. The assertion
// is verified by the compiler: the generic signature is assignable to the
// implementation's concrete one.
export default Object.assign( DataViews, { Footer } ) as ( < Item >( props: DataViewsProps< Item > ) => React.JSX.Element ) & {
	Footer: typeof Footer;
};

export { columnShareWidth, evenColumns, titleColumnWidth, withoutColumnStyles } from './even-columns';
export type { Action, Field, View } from '@wordpress/dataviews';
