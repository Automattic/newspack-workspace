/**
 * WordPress dependencies
 */
import { Icon, chevronUp, chevronDown, trash } from '@wordpress/icons';
import { CheckboxControl, Notice } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import ActionCard from '../action-card';
import Button from '../button';
import './style.scss';

export interface NewsletterList {
	/** The list's ID. */
	id: string | number;
	/** The list's name. */
	name: string;
	/** Whether the list is available for selection. */
	active?: boolean;
}

export interface SelectedNewsletterList {
	/** The selected list's ID. */
	id: string | number;
	/** Whether the list is checked by default. */
	checked?: boolean;
}

type SortableNewsletterListControlProps = {
	/** The available lists, or an error map keyed by error code. */
	lists: NewsletterList[] | { errors: Record< string, string > };
	/** The selected lists, in order. */
	selected?: SelectedNewsletterList[];
	/** Called with the new selection on any change. */
	onChange?: ( selected: SelectedNewsletterList[] ) => void;
};

export default function SortableNewsletterListControl( { lists, selected = [], onChange = () => {} }: SortableNewsletterListControlProps ) {
	if ( ! Array.isArray( lists ) && lists.errors ) {
		return (
			<Notice status="error" isDismissible={ false }>
				{ Object.values( lists.errors ).join( ', ' ) }
			</Notice>
		);
	}
	// Past the error guard the lists are the available-lists array.
	const availableLists = lists as NewsletterList[];
	const getList = ( id: string | number ) => availableLists.find( list => list.id === id );
	const getAvailableLists = () => {
		return availableLists.filter( list => list.active && ! selected.find( ( { id } ) => id === list.id ) );
	};
	return (
		<div className="newspack__newsletter-list-control">
			<div className="newspack__newsletter-list-control__selected">
				{ selected.map( selectedList => {
					const list = getList( selectedList.id );
					if ( ! list ) {
						return null;
					}
					return (
						<ActionCard
							key={ `selected-${ selectedList.id }` }
							title={ list.name }
							description={ () => (
								<>
									<CheckboxControl
										label={ __( 'Checked by default', 'newspack-plugin' ) }
										checked={ selectedList.checked }
										onChange={ () => {
											const index = selected.findIndex( ( { id } ) => id === selectedList.id );
											const newSelected = [ ...selected ];
											newSelected[ index ].checked = ! newSelected[ index ].checked;
											onChange( newSelected );
										} }
									/>
								</>
							) }
							isSmall
							hasWhiteHeader
							actionText={
								<>
									<Button
										onClick={ () => onChange( selected.filter( ( { id } ) => id !== selectedList.id ) ) }
										label={ __( 'Remove', 'newspack-plugin' ) }
										icon={ trash }
										isDestructive
									/>
								</>
							}
						>
							{ selected.length > 1 && (
								<span className="newspack__newsletter-list-control__sort-handle">
									<button
										aria-label={ sprintf(
											// translators: %s: newsletter list name.
											__( 'Move %s up', 'newspack-plugin' ),
											list.name
										) }
										onClick={ () => {
											const index = selected.findIndex( ( { id } ) => id === selectedList.id );
											if ( index === 0 ) {
												return;
											}
											const newSelected = [ ...selected ];
											newSelected.splice( index, 1 );
											newSelected.splice( index - 1, 0, selectedList );
											onChange( newSelected );
										} }
										aria-disabled={ selected.findIndex( ( { id } ) => id === selectedList.id ) === 0 }
										className={ selected.findIndex( ( { id } ) => id === selectedList.id ) === 0 ? 'disabled' : '' }
									>
										<Icon icon={ chevronUp } />
									</button>
									<button
										aria-label={ sprintf(
											// translators: %s: newsletter list name.
											__( 'Move %s down', 'newspack-plugin' ),
											list.name
										) }
										onClick={ () => {
											const index = selected.findIndex( ( { id } ) => id === selectedList.id );
											if ( index === selected.length - 1 ) {
												return;
											}
											const newSelected = [ ...selected ];
											newSelected.splice( index, 1 );
											newSelected.splice( index + 1, 0, selectedList );
											onChange( newSelected );
										} }
										aria-disabled={ selected.findIndex( ( { id } ) => id === selectedList.id ) === selected.length - 1 }
										className={
											selected.findIndex( ( { id } ) => id === selectedList.id ) === selected.length - 1 ? 'disabled' : ''
										}
									>
										<Icon icon={ chevronDown } />
									</button>
								</span>
							) }
						</ActionCard>
					);
				} ) }
			</div>
			{ getAvailableLists().length > 0 && (
				<p className="newspack__newsletter-list-control__lists">
					{ selected.length > 0 ? (
						<strong>{ __( 'Add more lists:', 'newspack-plugin' ) }</strong>
					) : (
						<strong>{ __( 'Select lists:', 'newspack-plugin' ) }</strong>
					) }{ ' ' }
					{ getAvailableLists().map( list => {
						return (
							<Button key={ list.id } variant="secondary" onClick={ () => onChange( [ ...selected, { id: list.id, checked: true } ] ) }>
								{ list.name }
							</Button>
						);
					} ) }
				</p>
			) }
		</div>
	);
}
