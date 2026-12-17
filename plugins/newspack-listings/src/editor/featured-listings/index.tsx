/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { BaseControl, Button, DatePicker, PanelRow, RangeControl, ToggleControl } from '@wordpress/components';
import { compose } from '@wordpress/compose';
import { withDispatch, withSelect } from '@wordpress/data';
import { dateI18n, getDate } from '@wordpress/date';
import { PluginDocumentSettingPanel } from '@wordpress/editor';
import { useEffect, useState } from '@wordpress/element';
import { addQueryArgs } from '@wordpress/url';

import type { ComponentType } from 'react';

/**
 * Post meta read/written by this panel.
 */
interface FeaturedListingsMeta {
	newspack_listings_featured?: boolean;
	newspack_listings_featured_expires?: string;
	[ key: string ]: unknown;
}

interface FeaturedListingsComponentProps {
	createNotice: ( status: string, message: string, options?: Record< string, unknown > ) => void;
	isSavingPost: boolean;
	meta: FeaturedListingsMeta;
	postId: number;
	setIsDirty: () => void;
	updateMetaValue: ( key: string, value: unknown ) => void;
}

// Priority can be an integer between 0 and 9.
const validateResponse = ( response = 0 ): number | false => {
	if ( isNaN( response ) || 0 > response || 9 < response ) {
		return false;
	}

	return parseInt( String( response ) );
};

const FeaturedListingsComponent = ( { createNotice, isSavingPost, meta, postId, setIsDirty, updateMetaValue }: FeaturedListingsComponentProps ) => {
	const [ error, setError ] = useState< string | null >( null );
	const [ priority, setPriority ] = useState< number | null | undefined >( null );
	const { newspack_listings_featured, newspack_listings_featured_expires } = meta;

	// Show error messages thrown by API requests.
	useEffect( () => {
		if ( error ) {
			createNotice( 'error', error, {
				id: 'newspack-listings__featured-error',
				isDismissible: true,
			} );
		}
	}, [ error ] );

	// On post save, also update the listing's priority level.
	useEffect( () => {
		if ( isSavingPost ) {
			const priorityToSet = newspack_listings_featured ? priority : 0;
			apiFetch< unknown >( {
				path: addQueryArgs( '/newspack-listings/v1/priority', {
					post_id: postId,
					priority: priorityToSet,
				} ),
				method: 'POST',
			} )
				.then( response => {
					if ( false === response ) {
						throw new Error(
							__( 'There was an error updating the feature priority for this post. Please try saving again.', 'newspack-listings' )
						);
					}
				} )
				.catch( ( e: { message?: string } ) => {
					setError(
						e?.message ||
							__( 'There was an error updating the feature priority for this post. Please try saving again.', 'newspack-listings' )
					);
				} );
		}
	}, [ isSavingPost ] );

	// If the item is featured, get priority level.
	useEffect( () => {
		setError( null );

		if ( newspack_listings_featured && ! priority ) {
			apiFetch< number >( {
				path: addQueryArgs( '/newspack-listings/v1/priority', {
					post_id: postId,
				} ),
			} )
				.then( response => {
					const validatedResponse = validateResponse( response );
					if ( false !== validatedResponse ) {
						setPriority( response );
					}
				} )
				.catch( ( e: { message?: string } ) => {
					setError(
						e?.message || __( 'There was an error fetching the priority for this post. Please refresh the editor.', 'newspack-listings' )
					);
				} );
		}
	}, [ newspack_listings_featured ] );

	return (
		<PluginDocumentSettingPanel
			className="newspack-listings__editor-sidebar-featured"
			name="newspack-listings-featured"
			title={ __( 'Featured Listing Settings', 'newspack-listings' ) }
		>
			<PanelRow>
				<ToggleControl
					className={ 'newspack-listings__toggle-control' }
					label={ __( 'Featured Listing', 'newspack-listings' ) }
					help={ sprintf(
						// translators: %s: feature status.
						__( 'This listing is %sfeatured.', 'newspack-listings' ),
						newspack_listings_featured ? __( '', 'newspack-listings' ) : __( 'not', 'newspack-listings' )
					) }
					checked={ newspack_listings_featured }
					onChange={ value => updateMetaValue( 'newspack_listings_featured', value ) }
				/>
			</PanelRow>
			{ newspack_listings_featured && (
				<>
					<PanelRow>
						<RangeControl
							disabled={ null === priority && null === error }
							label={ __( 'Priority Level', 'newspack-listings' ) }
							help={ __( 'Relative importance of the featured item. Higher numbers mean higher priority.', 'newspack-listings' ) }
							value={ priority || 5 }
							onChange={ value => {
								setIsDirty();
								setPriority( value );
							} }
							min={ 1 }
							max={ 9 }
							required
						/>
					</PanelRow>
					<PanelRow>
						<BaseControl id="newspack-listings__featured-listing-expiration" label={ __( 'Expiration Date', 'newspack-listings' ) }>
							<DatePicker
								currentDate={ newspack_listings_featured_expires || null }
								onMonthPreviewed={ () => {} }
								onChange={ value => {
									// Pin midnight in the site timezone, not the browser's. The stored
									// value is a naive, offset-less datetime, and
									// Featured::unset_featured_status parses it as site-local when deciding
									// whether the listing has expired, so attaching an offset here (via
									// toISOString or similar) would change its meaning rather than clarify
									// it. Taking the calendar date from the browser lands on the wrong day
									// for a distant editor, expiring the listing a day early or late.
									updateMetaValue(
										'newspack_listings_featured_expires',
										value ? `${ dateI18n( 'Y-m-d', getDate( value ) ) }T00:00:00` : ''
									);
								} }
							/>
							{ newspack_listings_featured_expires && (
								<Button isLink onClick={ () => updateMetaValue( 'newspack_listings_featured_expires', '' ) }>
									{ __( 'Reset', 'newspack-listings' ) }
								</Button>
							) }
						</BaseControl>
					</PanelRow>
				</>
			) }
		</PluginDocumentSettingPanel>
	);
};

const mapStateToProps = ( select: ( store: string ) => unknown ) => {
	const { getCurrentPostId, getEditedPostAttribute, isAutosavingPost, isSavingPost } = select( 'core/editor' ) as {
		getCurrentPostId: () => number;
		getEditedPostAttribute: ( attribute: string ) => unknown;
		isAutosavingPost: () => boolean;
		isSavingPost: () => boolean;
	};

	return {
		isSavingPost: isSavingPost() && ! isAutosavingPost(),
		meta: getEditedPostAttribute( 'meta' ) as FeaturedListingsMeta,
		postId: getCurrentPostId(),
	};
};

const mapDispatchToProps = ( dispatch: ( store: string ) => unknown ) => {
	const { editPost } = dispatch( 'core/editor' ) as { editPost: ( edits: Record< string, unknown > ) => void };
	const { createNotice } = dispatch( 'core/notices' ) as {
		createNotice: ( status: string, message: string, options?: Record< string, unknown > ) => void;
	};

	return {
		updateMetaValue: ( key: string, value: unknown ) => editPost( { meta: { [ key ]: value } } ),
		setIsDirty: () => editPost( { editorShouldAllowSave: true } ),
		createNotice,
	} as Record< string, ( ...args: unknown[] ) => unknown >;
};

export const FeaturedListings = compose(
	withSelect( mapStateToProps ),
	withDispatch( mapDispatchToProps )
)( FeaturedListingsComponent ) as ComponentType;
