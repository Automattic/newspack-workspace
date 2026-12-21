/**
 * WordPress dependencies.
 */
import apiFetch from '@wordpress/api-fetch';
import { __, _n, sprintf } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';
import { applyFilters, addFilter } from '@wordpress/hooks';
import { useEffect, useState, Fragment } from '@wordpress/element';
import { decodeEntities } from '@wordpress/html-entities';

/**
 * External dependencies.
 */
import memoize from 'lodash/memoize';
import compact from 'lodash/compact';

/** A badge's semantic intent, as the Badge component accepts it. */
type BadgeIntent = 'high' | 'medium' | 'low' | 'stable' | 'informational' | 'draft' | 'none';

/** A prompt-like value, for the placement helpers that read only its options. */
type PlacementLike = { options: { placement: string } };

const allCriteria = window.newspackAudienceCampaigns?.criteria || [];

/**
 * Check whether the given popup is an overlay.
 *
 * @param {Object} popup Popup object to check.
 * @return {boolean} True if the popup is an overlay, otherwise false.
 */
export const isOverlay = ( popup: PlacementLike ): boolean => {
	const overlayPlacements = window.newspackAudienceCampaigns?.overlay_placements || [];
	return -1 < overlayPlacements.indexOf( popup.options.placement );
};

/**
 * Check whether the given popup is above-header.
 *
 * @param {Object} popup Popup object to check.
 * @return {boolean} True if the popup is a above-header, otherwise false.
 */
export const isAboveHeader = ( popup: PlacementLike ): boolean => 'above_header' === popup.options.placement;

export const isCustomPlacement = ( popup: PlacementLike ): boolean => {
	const customPlacements = window.newspackAudienceCampaigns?.custom_placements || {};

	return -1 < Object.keys( customPlacements ).indexOf( popup.options.placement );
};

/**
 * Check whether the given prompt is inline.
 *
 * @param {Object} prompt Prompt object to check.
 * @return {boolean} True if the prompt is inline, otherwise false.
 */
export const isInline = ( prompt: PlacementLike ): boolean => ! isOverlay( prompt );

const placementMap: Record< string, string > = {
	top: __( 'Top Overlay', 'newspack-plugin' ),
	top_left: __( 'Top Left Overlay', 'newspack-plugin' ),
	top_right: __( 'Top Right Overlay', 'newspack-plugin' ),
	center: __( 'Center Overlay', 'newspack-plugin' ),
	center_left: __( 'Center Left Overlay', 'newspack-plugin' ),
	center_right: __( 'Center Right Overlay', 'newspack-plugin' ),
	bottom: __( 'Bottom Overlay', 'newspack-plugin' ),
	bottom_left: __( 'Bottom Left Overlay', 'newspack-plugin' ),
	bottom_right: __( 'Bottom Right Overlay', 'newspack-plugin' ),
	inline: __( 'Inline', 'newspack-plugin' ),
	archives: __( 'In archive pages', 'newspack-plugin' ),
	above_header: __( 'Above Header', 'newspack-plugin' ),
	manual: __( 'Manual Only', 'newspack-plugin' ),
};

export const placementForPopup = ( {
	options: { frequency, placement, manual_only },
}: {
	options: { frequency?: string; placement: string; manual_only?: boolean };
} ): string => {
	const customPlacements = window.newspackAudienceCampaigns?.custom_placements || {};
	if ( 'manual' === frequency || customPlacements.hasOwnProperty( placement ) ) {
		return __( 'Custom Placement', 'newspack-plugin' );
	}
	if ( manual_only && isOverlay( { options: { placement } } ) ) {
		return sprintf(
			// translators: %s: overlay placement, e.g. "Center Overlay".
			__( '%s (Manual Only)', 'newspack-plugin' ),
			placementMap[ placement ]
		);
	}
	return placementMap[ placement ];
};

export const placementsForPopups = ( prompt: PlacementLike ): Array< { label: string; value: string } > => {
	const customPlacements = window.newspackAudienceCampaigns?.custom_placements;
	const overlayPlacements = window.newspackAudienceCampaigns?.overlay_placements;
	const options = Object.keys( placementMap )
		.filter( key => ( isOverlay( prompt ) ? -1 < overlayPlacements.indexOf( key ) : -1 === overlayPlacements.indexOf( key ) ) )
		.map( key => ( { label: placementMap[ key ], value: key } ) );

	if ( ! isOverlay( prompt ) && customPlacements ) {
		return options.concat(
			Object.keys( customPlacements ).map( key => ( {
				label: customPlacements[ key ],
				value: key,
			} ) )
		);
	}

	return options;
};

const frequencyMap: Record< string, string > = {
	once: __( 'Once a month', 'newspack-plugin' ),
	weekly: __( 'Once a week', 'newspack-plugin' ),
	daily: __( 'Once a day', 'newspack-plugin' ),
	always: __( 'Every pageview', 'newspack-plugin' ),
	custom: __( 'Custom', 'newspack-plugin' ),
};

export const frequenciesForPopup = (): Array< { label: string; value: string } > => {
	return Object.keys( frequencyMap ).map( key => ( { label: frequencyMap[ key ], value: key } ) );
};

export const overlaySizesForPopups = ( currentSize?: string ) => {
	const { overlay_sizes: sizes = [], is_block_theme: isBlockTheme } = window.newspackAudienceCampaigns || {};
	return sizes
		.filter( size => ! size.block_theme_only || isBlockTheme || size.value === currentSize )
		.map( ( { value, label } ) => ( { value, label } ) );
};

const ensureTermArray = ( terms: CampaignsTermRef[] | null | undefined ): CampaignsTermRef[] =>
	Array.isArray( terms ) ? terms.filter( Boolean ) : [];

export const promptStatus = ( { status }: { status: string }, segmentDisabled = false ): { label: string; intent: BadgeIntent } => {
	if ( 'publish' === status ) {
		return segmentDisabled
			? { label: __( 'Segment Disabled', 'newspack-plugin' ), intent: 'low' }
			: { label: __( 'Active', 'newspack-plugin' ), intent: 'stable' };
	}
	if ( 'pending' === status ) {
		return { label: __( 'Pending Review', 'newspack-plugin' ), intent: 'draft' };
	}
	if ( 'future' === status ) {
		return { label: __( 'Scheduled', 'newspack-plugin' ), intent: 'informational' };
	}
	if ( 'trash' === status ) {
		return { label: __( 'Trash', 'newspack-plugin' ), intent: 'draft' };
	}
	return { label: __( 'Inactive', 'newspack-plugin' ), intent: 'draft' };
};

/**
 * The badge that marks a prompt as one version of a running A/B test.
 *
 * The payload carries `ab_test_id` only while the test has a published A and
 * at least one other published version, so the test's own state needs no check
 * here. Draft, scheduled and private versions still carry it but take no part
 * in the test, so the prompt itself must be published. A disabled segment is
 * left to the status badge, matching the A/B Tests tab, which doesn't look at
 * segments either.
 *
 * @param {Object} prompt The prompt.
 * @return {?Object} `{ label, intent }`, or null when the prompt gets no badge.
 */
export const abTestBadge = ( prompt: CampaignsPrompt ): { label: string; intent: BadgeIntent } | null => {
	if ( ! prompt.ab_test_id || ! prompt.ab_variant || 'publish' !== prompt.status ) {
		return null;
	}
	return {
		label: sprintf(
			// Translators: %s is the letter of the prompt's version in its A/B test, such as A or B.
			__( 'A/B test · %s', 'newspack-plugin' ),
			String( prompt.ab_variant ).toUpperCase()
		),
		intent: 'informational',
	};
};

export const promptDetails = ( prompt: CampaignsPrompt ): Array< { label: string; value: React.ReactNode } > => {
	const { categories, tags, campaign_groups: campaigns } = prompt;
	const validCampaigns = ensureTermArray( campaigns );
	const validCategories = ensureTermArray( categories );
	const validTags = ensureTermArray( tags );
	const names = ( terms: CampaignsTermRef[] ): string => terms.map( ( { name } ) => name ).join( ', ' );
	const details: Array< { label: string; value: React.ReactNode } > = [
		{ label: __( 'Placement:', 'newspack-plugin' ), value: placementForPopup( prompt ) },
		{ label: __( 'Frequency:', 'newspack-plugin' ), value: frequencyForPopup( prompt ) },
	];
	if ( validCampaigns.length > 0 ) {
		details.push( {
			label: _n( 'Campaign:', 'Campaigns:', validCampaigns.length, 'newspack-plugin' ),
			value: names( validCampaigns ),
		} );
	}
	if ( validCategories.length > 0 ) {
		details.push( { label: __( 'Categories:', 'newspack-plugin' ), value: names( validCategories ) } );
	}
	if ( validTags.length > 0 ) {
		details.push( { label: __( 'Tags:', 'newspack-plugin' ), value: names( validTags ) } );
	}
	return details;
};

/**
 * Render one end of a date-range criterion for the segment summary.
 *
 * @param {*} bound `{ type: 'absolute', date }` or `{ type: 'relative', days }`.
 * @return {?string} A human-readable bound, or null when it isn't one.
 */
const dateBoundLabel = ( bound: CampaignsSegmentDateBound | null | undefined ): string | null => {
	if ( ! bound || 'object' !== typeof bound ) {
		return null;
	}
	if ( 'absolute' === bound.type ) {
		return bound.date || null;
	}
	if ( 'relative' === bound.type && Number.isInteger( bound.days ) ) {
		// Number.isInteger just confirmed days is a number.
		const days = bound.days as number;
		if ( 0 === days ) {
			return __( 'today', 'newspack-plugin' );
		}
		const magnitude = Math.abs( days );
		return days < 0
			? /* translators: %d: number of days before today. */
			  sprintf( _n( '%d day ago', '%d days ago', magnitude, 'newspack-plugin' ), magnitude )
			: /* translators: %d: number of days after today. */
			  sprintf( _n( '%d day from now', '%d days from now', magnitude, 'newspack-plugin' ), magnitude );
	}
	return null;
};

/**
 * Render a date-range criterion value.
 *
 * Each bound is itself an object, so the generic `key: value` pass in
 * segmentDescriptionItems() would stringify it as "[object Object]".
 *
 * @param {*} value The criterion value.
 * @return {?string} A human-readable range, or null when the value isn't one.
 */
const dateRangeLabel = ( value: CampaignsSegmentRangeValue ): string | null => {
	const isBound = ( bound: CampaignsSegmentDateBound | undefined ) =>
		bound && 'object' === typeof bound && ( 'absolute' === bound.type || 'relative' === bound.type );
	if ( ! isBound( value.start ) && ! isBound( value.end ) ) {
		return null;
	}
	const from = dateBoundLabel( value.start );
	const to = dateBoundLabel( value.end );
	if ( from && to ) {
		/* translators: 1: start of a date range, 2: end of a date range. */
		return sprintf( __( '%1$s to %2$s', 'newspack-plugin' ), from, to );
	}
	if ( from ) {
		/* translators: %s: start of an open-ended date range. */
		return sprintf( __( 'from %s', 'newspack-plugin' ), from );
	}
	if ( to ) {
		/* translators: %s: end of an open-ended date range. */
		return sprintf( __( 'until %s', 'newspack-plugin' ), to );
	}
	return null;
};

export const segmentDescriptionItems = ( segment: {
	configuration: CampaignsSegmentConfig;
	criteria?: CampaignsSegmentCriteria[];
} ): React.ReactNode[] => {
	const descriptionMessages: React.ReactNode[] = [];

	// If the segment is disabled.
	if ( segment.configuration.is_disabled ) {
		descriptionMessages.push( __( 'Segment disabled', 'newspack-plugin' ) );
	}

	if ( segment.criteria ) {
		for ( const config of allCriteria ) {
			const item = segment.criteria.find( ( { criteria_id } ) => criteria_id === config.id );
			if ( item?.value ) {
				let value = item.value;
				if ( config.options ) {
					const option = config.options.find( ( { value: optionValue } ) => optionValue === item.value );
					if ( option ) {
						value = option.label;
					}
				}
				if ( Array.isArray( value ) ) {
					value = value.join( ', ' );
				} else if ( typeof value === 'object' ) {
					const dateRange = dateRangeLabel( value );
					if ( null !== dateRange ) {
						value = dateRange;
					} else {
						const values = [];
						const entries = value as Record< string, unknown >;
						for ( const key in entries ) {
							if ( entries[ key ] ) {
								values.push( `${ key }: ${ String( entries[ key ] ) }` );
							}
						}
						value = values.join( ', ' );
					}
				}
				const message = applyFilters(
					'newspack.wizards.campaigns.segmentDescription.criteriaMessage',
					sprintf( '%1$s: %2$s', config.name, String( value ) ),
					value,
					config,
					item
				);
				if ( message ) {
					descriptionMessages.push( message as React.ReactNode );
				}
			}
		}
	}

	return descriptionMessages;
};

/**
 * Split a plain criteria message at its label, so the label can be styled apart.
 *
 * @param {*} message A criteria message: a "Label: value" string, or a React element that handles its own label.
 * @return {Object} The `label`, when there is one, and the `value`.
 */
export const splitCriteriaMessage = ( message: React.ReactNode ): { label?: React.ReactNode; value: React.ReactNode } => {
	const separator = 'string' === typeof message ? message.indexOf( ': ' ) : -1;
	// A non-string message carries no separator, so the first test holds for it.
	if ( 'string' !== typeof message || separator < 1 ) {
		return { value: message };
	}
	return { label: message.slice( 0, separator + 1 ), value: message.slice( separator + 2 ) };
};

export const segmentDescription = ( segment: {
	configuration: CampaignsSegmentConfig;
	criteria?: CampaignsSegmentCriteria[];
} ): React.ReactElement | null => {
	const descriptionMessages = segmentDescriptionItems( segment );

	if ( ! descriptionMessages.length ) {
		return null;
	}

	// Criteria messages can be React elements (some `criteriaMessage` filters resolve
	// their labels asynchronously). Interleave the separators as nodes instead of
	// `.join( ' | ' )`, which would coerce those elements to the string "[object Object]".
	return (
		<Fragment>
			{ descriptionMessages.map( ( message, index ) => (
				<Fragment key={ index }>
					{ index > 0 && ' | ' }
					{ message }
				</Fragment>
			) ) }
		</Fragment>
	);
};

const getFavoriteCategoryNamesFn = async ( favoriteCategories: number[] ): Promise< string[] > => {
	const favoriteCategoryNames = await Promise.all(
		favoriteCategories.map( async categoryId => {
			try {
				const category = await apiFetch< { name?: string } >( {
					path: addQueryArgs( '/wp/v2/categories/' + categoryId, {
						_fields: 'name',
					} ),
				} );
				return category.name;
			} catch ( e ) {
				return '';
			}
		} )
	);
	return compact( favoriteCategoryNames );
};
const getFavoriteCategoryNames = memoize( getFavoriteCategoryNamesFn );

const FavoriteCategoriesNames = ( { ids }: { ids: number[] } ) => {
	const [ favoriteCategoryNames, setFavoriteCategoryNames ] = useState< string[] >( [] );
	useEffect( () => {
		getFavoriteCategoryNames( ids ).then( setFavoriteCategoryNames );
	}, [ ids ] );
	if ( ! favoriteCategoryNames.length ) {
		return null;
	}
	return (
		<span>
			<span className="newspack-campaigns__details-key">{ __( 'Favorite Categories:', 'newspack-plugin' ) }</span>{ ' ' }
			{ favoriteCategoryNames.length ? favoriteCategoryNames.join( ', ' ) : '' }
		</span>
	);
};

addFilter( 'newspack.wizards.campaigns.segmentDescription.criteriaMessage', 'newspack.favoriteCategories', ( message, value, config, item ) => {
	if ( 'favorite_categories' === config.id ) {
		if ( ! item.value?.length ) {
			return null;
		}
		return <FavoriteCategoriesNames ids={ item.value } />;
	}
	return message;
} );

type SavedItemEntry = { id: number | string; title?: string; name?: string };
type NamedItem = { id: number | string; label: string };

const getItems = memoize( async ( path: string ): Promise< NamedItem[] | null > => {
	try {
		const items = await apiFetch< SavedItemEntry[] | Record< string, SavedItemEntry > >( {
			path,
		} );
		const values = Array.isArray( items ) ? items : Object.values( items );
		return values.map( item => ( {
			id: isNaN( parseInt( String( item.id ) ) ) ? String( item.id ) : parseInt( String( item.id ) ),
			label: item.title || item.name || '',
		} ) );
	} catch ( e ) {
		return null;
	}
} );

const ItemNames = ( {
	label,
	ids,
	path,
	deletedItemLabel,
}: {
	label?: React.ReactNode;
	ids: Array< string | number >;
	path: string;
	deletedItemLabel?: string;
} ) => {
	// `null` until the lookup resolves, and after a failed one. An empty list is a real
	// answer: none of the saved items exist any more, so each reads as deleted.
	const [ items, setItems ] = useState< NamedItem[] | null >( null );
	useEffect( () => {
		getItems( path ).then( setItems );
	}, [ ids ] );
	if ( ! items ) {
		return null;
	}
	const labels = ids.map( id => {
		const item = items.find( it => it.id === id );
		return item ? item.label : deletedItemLabel;
	} );
	return (
		<span>
			<span className="newspack-campaigns__details-key">{ label }</span> { labels.length ? labels.join( ', ' ) : '' }
		</span>
	);
};

addFilter(
	'newspack.wizards.campaigns.segmentDescription.criteriaMessage',
	'newspack.newsletterSubscribedLists',
	( message, value, config, item ) => {
		if ( [ 'subscribed_lists', 'not_subscribed_lists' ].includes( config.id ) ) {
			if ( ! item.value?.length ) {
				return null;
			}
			return (
				<ItemNames
					label={
						config.id === 'subscribed_lists' ? __( 'Subscribed to:', 'newspack-plugin' ) : __( 'Not subscribed to:', 'newspack-plugin' )
					}
					ids={ item.value }
					// `context=edit`: see the list picker in the segment editor.
					path="/newspack-newsletters/v1/lists_config?context=edit"
					deletedItemLabel={ __( 'Deleted list', 'newspack-plugin' ) }
				/>
			);
		}
		return message;
	}
);

addFilter( 'newspack.wizards.campaigns.segmentDescription.criteriaMessage', 'newspack.activeSubscriptions', ( message, value, config, item ) => {
	if ( [ 'active_subscriptions', 'not_active_subscriptions' ].includes( config.id ) ) {
		if ( ! item.value?.length ) {
			return null;
		}
		return (
			<ItemNames
				label={
					config.id === 'active_subscriptions'
						? __( 'Has active subscription(s):', 'newspack-plugin' )
						: __( 'Does not have active subscription(s):', 'newspack-plugin' )
				}
				ids={ item.value }
				path={ addQueryArgs( `${ window.newspackAudienceCampaigns.api }/subscription-products`, { include: item.value } ) }
				deletedItemLabel={ __( 'Deleted subscription', 'newspack-plugin' ) }
			/>
		);
	}
	return message;
} );

addFilter( 'newspack.wizards.campaigns.segmentDescription.criteriaMessage', 'newspack.activeMemberships', ( message, value, config, item ) => {
	if ( [ 'active_memberships', 'not_active_memberships' ].includes( config.id ) ) {
		if ( ! item.value?.length ) {
			return null;
		}
		return (
			<ItemNames
				label={
					config.id === 'active_memberships'
						? __( 'Has active membership(s):', 'newspack-plugin' )
						: __( 'Does not have active membership(s):', 'newspack-plugin' )
				}
				ids={ item.value }
				path="/wc/v3/memberships/plans?per_page=100"
				deletedItemLabel={ __( 'Deleted membership', 'newspack-plugin' ) }
			/>
		);
	}
	return message;
} );

addFilter( 'newspack.wizards.campaigns.segmentDescription.criteriaMessage', 'newspack.gateAccess', ( message, value, config, item ) => {
	if ( [ 'can_access_gates', 'cannot_access_gates' ].includes( config.id ) ) {
		if ( ! Array.isArray( item.value ) || ! item.value.length ) {
			return null;
		}
		const labels = item.value.map(
			( id: string | number ) =>
				config.options?.find( ( option: { value: string | number; label: string } ) => option.value === String( id ) )?.label ||
				__( 'Unavailable gate', 'newspack-plugin' )
		);
		/* translators: 1: criterion name, 2: comma-separated content gate names. */
		return sprintf( __( '%1$s: %2$s', 'newspack-plugin' ), config.name, labels.join( ', ' ) );
	}
	return message;
} );

export const isSameType = ( campaignA: PlacementLike, campaignB: PlacementLike ): boolean => {
	return campaignA.options.placement === campaignB.options.placement;
};

const sharesSegments = ( segmentsA: CampaignsTermRef[], segmentsB: CampaignsTermRef[] ): boolean => {
	const segmentsArrayA = segmentsA.map( segment => segment.term_id );
	const segmentsArrayB = segmentsB.map( segment => segment.term_id );
	return ( ! segmentsArrayA.length && ! segmentsArrayB.length ) || segmentsArrayA.some( segment => -1 < segmentsArrayB.indexOf( segment ) );
};

export const buildWarning = ( prompt: PlacementLike ): string => {
	if ( isOverlay( prompt ) || isAboveHeader( prompt ) ) {
		return sprintf(
			// Translators: %s is prompt type (above-header or overlay).
			__( 'If multiple %s are rendered on the same pageview, only the most recent one will be displayed.', 'newspack-plugin' ),
			isAboveHeader( prompt ) ? __( 'above-header prompts', 'newspack-plugin' ) : __( 'overlays', 'newspack-plugin' )
		);
	}

	if ( isCustomPlacement( prompt ) ) {
		return __( 'If multiple prompts are rendered in the same custom placement, only the most recent one will be displayed.', 'newspack-plugin' );
	}

	return '';
};

export const warningForPopup = ( prompts: CampaignsPrompt[], prompt: CampaignsPrompt ): React.ReactNode => {
	const warningMessages: string[] = [];

	if ( 'publish' === prompt.status && ( isAboveHeader( prompt ) || isOverlay( prompt ) || isCustomPlacement( prompt ) ) ) {
		const promptCategories = ensureTermArray( prompt.categories );
		const conflictingPrompts = prompts.filter( conflict => {
			const conflictCategories = ensureTermArray( conflict.categories );

			// There's a conflict if both campaigns have zero categories, or if they share at least one category.
			const hasConflictingCategory =
				( 0 === promptCategories.length && 0 === conflictCategories.length ) ||
				promptCategories.some( category => conflictCategories.some( conflictCategory => category.term_id === conflictCategory.term_id ) );

			// Different arms of one A/B test overlap on purpose: each reader sees one of
			// them. Two prompts on the same arm reach the same readers, so they still conflict.
			const isOtherArmOfSameAbTest =
				Boolean( prompt.ab_test_id ) && conflict.ab_test_id === prompt.ab_test_id && conflict.ab_variant !== prompt.ab_variant;

			return (
				'publish' === conflict.status &&
				conflict.id !== prompt.id &&
				! isOtherArmOfSameAbTest &&
				isSameType( prompt, conflict ) &&
				sharesSegments( prompt.segments, conflict.segments ) &&
				hasConflictingCategory
			);
		} );

		const filteredConflictingPrompts = applyFilters(
			'newspack.wizards.campaigns.conflictingPrompts',
			conflictingPrompts,
			prompt,
			prompts
		) as CampaignsPrompt[];

		if ( 0 < filteredConflictingPrompts.length ) {
			return (
				<>
					<strong>
						{ sprintf(
							// Translators: %s: 'Conflicts' or 'Conflict' depending on number of conflicts.
							__( '%s detected:', 'newspack-plugin' ),
							1 < filteredConflictingPrompts.length ? __( 'Conflicts', 'newspack-plugin' ) : __( 'Conflict', 'newspack-plugin' )
						) }
					</strong>
					<ul>
						{ filteredConflictingPrompts.map( conflictingPrompt => (
							<li key={ conflictingPrompt.id }>
								<p data-testid={ `conflict-warning-${ prompt.id }` }>
									<strong>
										{ sprintf(
											// Translators: %s: title of the conflicting prompt.
											__( '%s:', 'newspack-plugin' ),
											decodeEntities( conflictingPrompt.title )
										) }{ ' ' }
									</strong>
									<span>{ buildWarning( prompt ) }</span>
								</p>
							</li>
						) ) }
					</ul>
				</>
			);
		}

		return null;
	}

	return warningMessages.length ? warningMessages.join( ' ' ) : null;
};

export const frequencyForPopup = ( { options: { frequency } }: { options: { frequency: string } } ): string => frequencyMap[ frequency ];

export const dataForCampaignId = ( id: string | undefined, campaigns: CampaignGroup[] ): CampaignGroup | null =>
	campaigns.reduce< CampaignGroup | null >( ( acc, group ) => ( +id! > 0 && +id! === +group.term_id ? group : acc ), null );
