/**
 * Read a JSON array of labels, indexed by how many lists are selected.
 *
 * @param value The attribute value.
 * @return The labels, or null when the attribute is missing or malformed.
 */
function parseLabels( value: string | null | undefined ): string[] | null {
	if ( ! value ) {
		return null;
	}
	try {
		const labels: unknown = JSON.parse( value );
		return Array.isArray( labels ) ? labels.map( String ) : null;
	} catch ( e ) {
		return null;
	}
}

/**
 * Wire up the list picker: the "Select all" button, the selected-lists status
 * line and the count in the submit button. Each one is optional and only
 * present when the block turns it on.
 *
 * @param container The block's container.
 */
export function initListPicker( container: HTMLElement ): void {
	const lists = container.querySelector< HTMLElement >( '.newspack-newsletters-lists' );
	if ( ! lists ) {
		return;
	}
	const checkboxes = Array.from( lists.querySelectorAll< HTMLInputElement >( 'input[type="checkbox"][name="lists[]"]:not(:disabled)' ) );
	const status = lists.querySelector< HTMLElement >( '.newspack-newsletters-lists__status' );
	const selectAll = lists.querySelector< HTMLButtonElement >( '.newspack-newsletters-lists__select-all' );
	const submit = container.querySelector< HTMLButtonElement >( 'button[type="submit"]' );
	const submitLabels = parseLabels( submit?.getAttribute( 'data-labels' ) );

	if ( ! checkboxes.length || ( ! status && ! selectAll && ! submitLabels ) ) {
		return;
	}

	const submitLabel = submit?.querySelector< HTMLElement >( '.submit' );
	const statusLabels = parseLabels( status?.getAttribute( 'data-labels' ) );
	const update = () => {
		const count = checkboxes.filter( checkbox => checkbox.checked ).length;
		if ( submitLabel && submitLabels && undefined !== submitLabels[ count ] ) {
			submitLabel.textContent = submitLabels[ count ];
		}
		if ( status && statusLabels && undefined !== statusLabels[ count ] && status.textContent !== statusLabels[ count ] ) {
			status.textContent = statusLabels[ count ];
		}
		if ( selectAll ) {
			const label = selectAll.getAttribute( count === checkboxes.length ? 'data-clear-label' : 'data-select-label' );
			if ( label ) {
				selectAll.textContent = label;
			}
		}
	};

	checkboxes.forEach( checkbox => checkbox.addEventListener( 'change', update ) );
	selectAll?.classList.remove( 'newspack-newsletters-lists__select-all--pending' );
	selectAll?.addEventListener( 'click', () => {
		const check = checkboxes.some( checkbox => ! checkbox.checked );
		checkboxes.forEach( checkbox => {
			checkbox.checked = check;
		} );
		update();
	} );
	update();
}
