/**
 * Prompt display settings.
 */

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { Fragment } from '@wordpress/element';
import { RadioControl, RangeControl, SelectControl, ToggleControl, CheckboxControl } from '@wordpress/components';

/**
 * External dependencies
 */
import { without } from 'lodash';

/**
 * Internal dependencies
 */
import { getPlacementHelpMessage } from './utils';
import type { PromptEditorProps } from './utils';
import PositionPlacementControl from './PositionPlacementControl';

type SidebarProps = Pick<
	PromptEditorProps,
	| 'onMetaFieldChange'
	| 'placement'
	| 'overlay_size'
	| 'manual_only'
	| 'show_on_gated_views'
	| 'trigger_type'
	| 'trigger_delay'
	| 'trigger_scroll_progress'
	| 'trigger_blocks_count'
	| 'archive_insertion_posts_count'
	| 'archive_insertion_is_repeating'
	| 'isOverlay'
	| 'archive_page_types'
	| 'newspack_popups_ab_test_id'
>;

const Sidebar = ( props: SidebarProps ) => {
	const {
		onMetaFieldChange,
		placement,
		overlay_size,
		manual_only,
		show_on_gated_views,
		trigger_type,
		trigger_delay,
		trigger_scroll_progress,
		trigger_blocks_count,
		archive_insertion_posts_count,
		archive_insertion_is_repeating,
		isOverlay,
		archive_page_types = [],
	} = props;
	const updatePlacement = ( value: string ) => {
		onMetaFieldChange( { placement: value } );
	};
	// Switching type keeps a prompt manual-only or automatic as it was, so a hand-placed prompt never starts appearing site-wide.
	const updatePromptType = ( value: string ) => {
		if ( 'center' === value ) {
			onMetaFieldChange( { placement: value, manual_only: 'manual' === placement } );
		} else if ( 'inline' === value && isOverlay && manual_only ) {
			onMetaFieldChange( { placement: 'manual' } );
		} else {
			updatePlacement( value );
		}
	};
	const updatePlacementWhenPopupIsFullWidth = () => {
		switch ( placement ) {
			case 'top_left':
			case 'top_right':
				onMetaFieldChange( { placement: 'top' } );
				break;
			case 'center_left':
			case 'center_right':
				onMetaFieldChange( { placement: 'center' } );
				break;
			case 'bottom_left':
			case 'bottom_right':
				onMetaFieldChange( { placement: 'bottom' } );
				break;
		}
	};
	const updateSize = ( size: string ) => {
		onMetaFieldChange( { overlay_size: size } );
		if ( 'full-width' === size ) {
			updatePlacementWhenPopupIsFullWidth();
		}
	};
	const customPlacements = window.newspack_popups_data?.custom_placements || {};
	const isBlockTheme = !! window.newspack_popups_data?.is_block_theme;
	const popupSizeOptions = ( window.newspack_popups_data?.popup_size_options || [] )
		.filter( size => ! size.block_theme_only || isBlockTheme || size.value === overlay_size )
		.map( ( { value, label } ) => ( { value, label } ) );
	const availableArchivePageTypes = window.newspack_popups_data?.available_archive_page_types || [];

	const helpMessage = getPlacementHelpMessage( props );

	// While the prompt is in an A/B test, leave out the placements a test can't
	// use. A current one stays listed, disabled, so the select still shows it.
	const abTesting = window.newspack_popups_data?.ab_testing || {};
	const inTest = !! abTesting.enabled && !! props.newspack_popups_ab_test_id;
	const ineligiblePlacements = abTesting.ineligible_placements || [];
	const inlinePlacementOptions = (
		[
			{ value: 'inline', label: __( 'In article content', 'newspack-popups' ) },
			{ value: 'archives', label: __( 'In archive pages' ) },
			{ value: 'above_header', label: __( 'Above site header', 'newspack-popups' ) },
			{ value: 'manual', label: __( 'Manual only', 'newspack-popups' ) },
		] as { value: string; label: string }[]
	 )
		.concat(
			Object.keys( customPlacements ).map( key => ( {
				value: key,
				label: customPlacements[ key ],
			} ) )
		)
		.filter( option => ! inTest || ! ineligiblePlacements.includes( option.value ) || option.value === placement )
		.map( option => ( inTest && ineligiblePlacements.includes( option.value ) ? { ...option, disabled: true } : option ) );
	const inlinePlacementHelp = inTest
		? [ helpMessage, __( 'Manual and custom placements aren’t available while this prompt is in an A/B test.', 'newspack-popups' ) ]
				.filter( Boolean )
				.join( ' ' )
		: helpMessage;

	// A gate replaces the article or the archive list, so a prompt placed inside one has nowhere to show.
	const isInGatedContent = [ 'inline', 'archives' ].includes( placement );
	const isPlacedByHand = ! isOverlay && 'above_header' !== placement;
	let gatedContentHelp: string = __(
		'Also show this prompt to readers who are blocked by a content gate. When off, the prompt is hidden wherever a gate appears.',
		'newspack-popups'
	);
	if ( isInGatedContent ) {
		gatedContentHelp = __(
			'Not available for this placement. A content gate hides the content where this prompt would appear.',
			'newspack-popups'
		);
	} else if ( isPlacedByHand ) {
		gatedContentHelp += ' ' + __( 'A prompt inserted in the gated article itself will not appear.', 'newspack-popups' );
	}

	return (
		<>
			<RadioControl
				className="newspack-popups__prompt-type-control"
				label={ __( 'Prompt type', 'newspack-popups' ) }
				selected={ isOverlay ? 'center' : 'inline' }
				options={ [
					{ label: __( 'Inline', 'newspack-popups' ), value: 'inline' },
					{ label: __( 'Overlay', 'newspack-popups' ), value: 'center' },
				] }
				onChange={ updatePromptType }
			/>
			{ isOverlay ? (
				<>
					<SelectControl
						label={ __( 'Size', 'newspack-popups' ) }
						value={ overlay_size }
						onChange={ updateSize }
						options={ popupSizeOptions }
					/>
					<PositionPlacementControl
						layout={ placement }
						label={ __( 'Position', 'newspack-popups' ) }
						help={ helpMessage }
						value={ placement }
						onChange={ updatePlacement }
						size={ overlay_size }
					/>
					<ToggleControl
						label={ __( 'Manual only', 'newspack-popups' ) }
						help={
							inTest
								? __(
										'The prompt will appear only where inserted using the Single Prompt block or a shortcode. Manual only isn’t available while this prompt is in an A/B test.',
										'newspack-popups'
								  )
								: __( 'The prompt will appear only where inserted using the Single Prompt block or a shortcode.', 'newspack-popups' )
						}
						checked={ !! manual_only }
						onChange={ value => onMetaFieldChange( { manual_only: value } ) }
						// Still on for a prompt that already has it, so it can be turned off.
						disabled={ inTest && ! manual_only }
					/>
				</>
			) : (
				<SelectControl
					label={ __( 'Placement' ) }
					help={ inlinePlacementHelp }
					value={ placement }
					onChange={ updatePlacement }
					options={ inlinePlacementOptions }
				/>
			) }

			{ isOverlay && (
				<>
					<SelectControl< string >
						label={ __( 'Trigger', 'newspack-popups' ) }
						help={ __( 'The event to trigger the prompt.', 'newspack-popups' ) }
						value={ trigger_type }
						options={ [
							{ label: __( 'Timer', 'newspack-popups' ), value: 'time' },
							{ label: __( 'Scroll Progress', 'newspack-popups' ), value: 'scroll' },
						] }
						onChange={ value => onMetaFieldChange( { trigger_type: value } ) }
					/>
					{ 'scroll' === trigger_type ? (
						<RangeControl
							label={ __( 'Scroll Progress (percent)', 'newspack-popups' ) }
							value={ trigger_scroll_progress }
							onChange={ value => onMetaFieldChange( { trigger_scroll_progress: value } ) }
							min={ 1 }
							max={ 100 }
						/>
					) : (
						<RangeControl
							label={ __( 'Delay (seconds)', 'newspack-popups' ) }
							value={ trigger_delay }
							onChange={ value => onMetaFieldChange( { trigger_delay: value } ) }
							min={ 0 }
							max={ 60 }
						/>
					) }
				</>
			) }
			{ placement === 'inline' && (
				<>
					<SelectControl< string >
						label={ __( 'Insertion position', 'newspack-popups' ) }
						help={ __( 'The position at which to insert the prompt.', 'newspack-popups' ) }
						value={ trigger_type }
						options={ [
							{ label: __( 'Percentage', 'newspack-popups' ), value: 'scroll' },
							{ label: __( 'Blocks Count', 'newspack-popups' ), value: 'blocks_count' },
						] }
						onChange={ value => onMetaFieldChange( { trigger_type: value } ) }
					/>
					{ 'blocks_count' === trigger_type ? (
						<RangeControl
							label={ __( 'Number of blocks before the prompt', 'newspack-popups' ) }
							value={ trigger_blocks_count }
							onChange={ value => onMetaFieldChange( { trigger_blocks_count: value } ) }
							min={ 0 }
						/>
					) : (
						<RangeControl
							label={ __( 'Approximate Position (in percent)', 'newspack-popups' ) }
							value={ trigger_scroll_progress }
							onChange={ value => onMetaFieldChange( { trigger_scroll_progress: value } ) }
							min={ 0 }
							max={ 100 }
						/>
					) }
				</>
			) }
			{ placement === 'archives' && (
				<Fragment>
					<RangeControl
						label={ __( 'Number of articles before prompt', 'newspack-popups' ) }
						value={ archive_insertion_posts_count }
						onChange={ value => onMetaFieldChange( { archive_insertion_posts_count: value } ) }
						min={ 1 }
						max={ 20 }
					/>

					<div className="newspack-popups__prompt-type-control">
						<legend className="components-base-control__legend">{ __( 'Archive Page Types', 'newspack-popups' ) }</legend>
						{ availableArchivePageTypes.map( ( { name, label } ) => (
							<CheckboxControl
								key={ name }
								label={ label }
								checked={ archive_page_types.indexOf( name ) > -1 }
								onChange={ isIncluded => {
									onMetaFieldChange( {
										archive_page_types: isIncluded ? [ ...archive_page_types, name ] : without( archive_page_types, name ),
									} );
								} }
							/>
						) ) }
					</div>

					<ToggleControl
						label={ __( 'Repeat prompt', 'newspack-popups' ) }
						checked={ archive_insertion_is_repeating }
						onChange={ value => onMetaFieldChange( { archive_insertion_is_repeating: value } ) }
					/>
				</Fragment>
			) }
			<ToggleControl
				label={ __( 'Show on gated content', 'newspack-popups' ) }
				help={ gatedContentHelp }
				checked={ ! isInGatedContent && !! show_on_gated_views }
				onChange={ value => onMetaFieldChange( { show_on_gated_views: value } ) }
				disabled={ isInGatedContent }
			/>
		</>
	);
};

export default Sidebar;
