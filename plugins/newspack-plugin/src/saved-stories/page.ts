/**
 * The Saved stories page in My Account: removing stories, and loading more of them.
 *
 * It works on any markup for a story that keeps `data-story-id` and `data-saved-at` on the
 * row, `data-story-link` on the headline and `data-remove-story` on the Remove button.
 */

/**
 * Internal dependencies
 */
import { domReady, isButtonLoading, setButtonLoading } from '../utils';
import { getErrorMessage, getStories, removeStory, saveStory } from './api';
import { forgetIntent } from './intent';
import { showError, showMessage } from './snackbar';

/**
 * Set up the page.
 *
 * @param root The page's element.
 */
function init( root: HTMLElement ): void {
	const labels = window.newspack_saved_stories!.labels;
	const list = root.querySelector< HTMLElement >( '[data-saved-stories-list]' )!;
	const rows = root.querySelector< HTMLElement >( '[data-saved-stories-rows]' )!;
	const sort = document.querySelector< HTMLElement >( '[data-saved-stories-sort]' );
	const more = root.querySelector< HTMLElement >( '[data-saved-stories-more]' );
	const empty = root.querySelector< HTMLElement >( '[data-saved-stories-empty]' )!;
	const order = root.dataset.order || 'newest';
	const perPage = Number( root.dataset.perPage );
	let total = Number( root.dataset.total );
	let changes: Promise< unknown > = Promise.resolve();

	/**
	 * Keep track of a removal or an Undo until it is through. Its failure is handled where it is sent.
	 */
	const track = ( change: Promise< unknown > ) => {
		changes = Promise.all( [ changes, change.catch( () => {} ) ] );
	};

	const whenSettled = async () => {
		let settled;
		do {
			settled = changes;
			await settled;
		} while ( settled !== changes );
	};

	const update = () => {
		list.hidden = ! total;
		empty.hidden = !! total;
		if ( sort ) {
			sort.hidden = total < 2;
		}
		if ( more ) {
			more.hidden = rows.children.length >= total;
		}
	};

	const getHeadline = ( row?: Element | null ) => row?.querySelector< HTMLElement >( '[data-story-link]' );

	/**
	 * Whether a row comes after another in the list's order.
	 */
	const isAfter = ( row: HTMLElement, other: HTMLElement ) => {
		if ( 'title' === order ) {
			return ( getHeadline( row )?.textContent || '' ).localeCompare( getHeadline( other )?.textContent || '' ) > 0;
		}
		const difference = Number( row.dataset.savedAt ) - Number( other.dataset.savedAt );
		return 'oldest' === order ? difference > 0 : difference < 0;
	};

	/**
	 * Put a row back where it was, or else where the list's order places it.
	 */
	const restoreRow = ( row: HTMLElement, next: Element | null ) => {
		const after = next?.isConnected ? next : ( [ ...rows.children ] as HTMLElement[] ).find( other => isAfter( other, row ) );
		rows.insertBefore( row, after || null );
		total++;
		update();
		getHeadline( row )?.focus();
	};

	const loadMore = async () => {
		if ( ! more || isButtonLoading( more ) ) {
			return;
		}
		setButtonLoading( more, true );
		try {
			// The server skips the stories shown here, so it has to know which were removed first.
			await whenSettled();
			const result = await getStories( order, rows.children.length, perPage );
			const template = document.createElement( 'template' );
			template.innerHTML = result.stories.map( story => story.html ).join( '' );
			const shown = new Set( ( [ ...rows.children ] as HTMLElement[] ).map( row => row.dataset.storyId ) );
			const added = ( [ ...template.content.children ] as HTMLElement[] ).filter( row => ! shown.has( row.dataset.storyId ) );
			rows.append( ...added );
			total = added.length ? result.total : rows.children.length;
			setButtonLoading( more, false );
			update();
			getHeadline( added[ 0 ] )?.focus();
		} catch ( error ) {
			setButtonLoading( more, false );
			showError( getErrorMessage( error, labels.load_failed ) );
		}
	};

	const remove = async ( row: HTMLElement ) => {
		const id = Number( row.dataset.storyId );
		const next = row.nextElementSibling;
		const neighbor = next || row.previousElementSibling;
		row.remove();
		total--;
		update();
		if ( neighbor ) {
			getHeadline( neighbor )?.focus();
		} else if ( total ) {
			more?.focus();
		} else {
			empty.focus();
		}
		// Without this, the story's page could still finish a save made while signing in.
		forgetIntent( id );
		const change = removeStory( id );
		track( change );
		try {
			const { saved_at: savedAt } = await change;
			showMessage( labels.removed, async () => {
				restoreRow( row, next );
				const undo = saveStory( id, savedAt );
				track( undo );
				try {
					await undo;
				} catch ( error ) {
					row.remove();
					total--;
					update();
					showError( getErrorMessage( error, labels.save_failed ) );
				}
			} );
		} catch ( error ) {
			restoreRow( row, next );
			showError( getErrorMessage( error, labels.remove_failed ) );
			return;
		}
		if ( total && ! rows.children.length ) {
			loadMore();
		}
	};

	rows.addEventListener( 'click', event => {
		const row = ( event.target as Element ).closest( '[data-remove-story]' )?.closest< HTMLElement >( '[data-story-id]' );
		if ( row ) {
			remove( row );
		}
	} );
	more?.addEventListener( 'click', event => {
		event.preventDefault();
		loadMore();
	} );
}

domReady( () => {
	const root = document.querySelector< HTMLElement >( '[data-saved-stories]' );
	if ( root && window.newspack_saved_stories ) {
		init( root );
	}
} );
