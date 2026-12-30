/**
 * CellList
 */

/**
 * WordPress dependencies.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { Children, useId, useState } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { Stack } from '@wordpress/ui';

/**
 * Internal dependencies.
 */
import { worthCollapsing } from './collapse';

type CellListProps = {
	/** The items, one per line. Each needs a key. */
	children: React.ReactNode;
	/** How many items show before "Show N more". */
	limit?: number;
	/** Whether the list starts open. */
	defaultExpanded?: boolean;
	/** Called with the new state when the list opens or closes. */
	onToggle?: ( isExpanded: boolean ) => void;
	/** The closed toggle's text, given the number of items it reveals. Replaces "Show N more". */
	showMoreLabel?: ( hidden: number ) => string;
	/** The open toggle's text. Replaces "Show less". */
	showLessLabel?: string;
};

/**
 * The toggle's text: the caller's label when it passes one, the package's own
 * otherwise.
 *
 * @param isExpanded    Whether the list is open.
 * @param hidden        The number of items the toggle reveals.
 * @param showMoreLabel The caller's text for the closed toggle.
 * @param showLessLabel The caller's text for the open toggle.
 * @return The toggle's text.
 */
function toggleText( isExpanded: boolean, hidden: number, showMoreLabel?: CellListProps[ 'showMoreLabel' ], showLessLabel?: string ): string {
	if ( isExpanded ) {
		return showLessLabel || __( 'Show less', 'newspack-plugin' );
	}
	return (
		showMoreLabel?.( hidden ) ||
		sprintf(
			// translators: %d: the number of items the toggle reveals.
			_n( 'Show %d more', 'Show %d more', hidden, 'newspack-plugin' ),
			hidden
		)
	);
}

/**
 * A list of items inside a table cell, one per line: the first few, then a
 * "Show N more" toggle for the rest. A single leftover item shows inline, since
 * a toggle that reveals one item saves nothing.
 *
 * The toggle stops its click, so a clickable row doesn't open as well. DataViews
 * remounts cells when its fields are rebuilt, which resets this component; a list
 * that has to stay open across that keeps its state outside, through
 * `defaultExpanded` and `onToggle`.
 *
 * The toggle's own text is in newspack-plugin's text domain, which a plugin
 * outside the monorepo doesn't load. Such a plugin passes `showMoreLabel` and
 * `showLessLabel` in its own text domain.
 */
const CellList = ( { children, limit = 2, defaultExpanded = false, onToggle, showMoreLabel, showLessLabel }: CellListProps ) => {
	const items = Children.toArray( children );
	const [ isExpanded, setIsExpanded ] = useState( defaultExpanded );
	const listId = useId();
	const hidden = items.length - limit;
	const canCollapse = worthCollapsing( hidden );
	const shown = canCollapse && ! isExpanded ? items.slice( 0, limit ) : items;
	return (
		<Stack direction="column" gap="sm" align="flex-start" className="newspack-cell-list">
			<Stack direction="column" gap="sm" align="flex-start" id={ listId }>
				{ shown }
			</Stack>
			{ canCollapse && (
				<Button
					variant="link"
					aria-expanded={ isExpanded }
					aria-controls={ listId }
					onClick={ ( event: React.MouseEvent ) => {
						event.stopPropagation();
						setIsExpanded( ! isExpanded );
						onToggle?.( ! isExpanded );
					} }
				>
					{ toggleText( isExpanded, hidden, showMoreLabel, showLessLabel ) }
				</Button>
			) }
		</Stack>
	);
};

export default CellList;
