/**
 * WordPress dependencies.
 */
import {
	Button,
	Dropdown,
	RadioControl,
	__experimentalHeading as Heading, // eslint-disable-line @wordpress/no-unsafe-wp-apis
	__experimentalHStack as HStack, // eslint-disable-line @wordpress/no-unsafe-wp-apis
	__experimentalSpacer as Spacer, // eslint-disable-line @wordpress/no-unsafe-wp-apis
} from '@wordpress/components';
import { useSelect, useDispatch } from '@wordpress/data';
import { PluginPostStatusInfo } from '@wordpress/editor';
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { closeSmall, pencil } from '@wordpress/icons';
import { registerPlugin } from '@wordpress/plugins';

const getShownDescription = ( mode: string, threshold: number ) => {
	// Only the sitewide setting applies the minimum age; the per-post "show" flag skips it.
	if ( mode !== 'hide' || threshold < 1 ) {
		return __( 'Readers see the date the post was last updated.', 'newspack-plugin' );
	}
	return sprintf(
		/* translators: %d: Minimum number of hours between publishing and the last edit. */
		_n(
			'Readers see it if the post was edited at least %d hour after it was published.',
			'Readers see it if the post was edited at least %d hours after it was published.',
			threshold,
			'newspack-plugin'
		),
		threshold
	);
};

const PostDateSettingsPanel = () => {
	const [ popoverAnchor, setPopoverAnchor ] = useState< HTMLElement | null >( null );
	const { postType, meta } = useSelect( ( select ): { postType: string; meta: Record< string, unknown > } => {
		// The editor selectors are untyped for string-keyed stores; assert at the store boundary.
		const editor = select( 'core/editor' ) as {
			getCurrentPostType: () => string;
			getEditedPostAttribute: ( attribute: string ) => Record< string, unknown > | undefined;
		};
		return {
			postType: editor.getCurrentPostType(),
			meta: editor.getEditedPostAttribute( 'meta' ) || {},
		};
	}, [] );

	const { editPost } = useDispatch( 'core/editor' );

	const config = window.newspackPostDate;
	if ( ! config ) {
		return null;
	}

	const { mode, postTypes, threshold } = config;

	if ( ! postTypes.includes( postType ) ) {
		return null;
	}

	const isHideMode = mode === 'hide';
	const metaKey = isHideMode ? 'newspack_hide_updated_date' : 'newspack_show_updated_date';
	const isShown = isHideMode ? ! meta[ metaKey ] : !! meta[ metaKey ];
	const title = __( 'Updated', 'newspack-plugin' );
	const value = isShown ? __( 'Shown', 'newspack-plugin' ) : __( 'Hidden', 'newspack-plugin' );

	const onChange = ( selected: string ) => {
		editPost( { meta: { [ metaKey ]: ( selected === 'shown' ) !== isHideMode } } );
	};

	// Core does not export its sidebar row, so borrow its class names to get the same styles.
	return (
		<PluginPostStatusInfo>
			<div className="dataforms-layouts-panel__field-dropdown-anchor" ref={ setPopoverAnchor }>
				<Dropdown
					contentClassName="dataforms-layouts-panel__field-dropdown"
					popoverProps={ { anchor: popoverAnchor, placement: 'left-start', offset: 36, shift: true } }
					focusOnMount
					renderToggle={ ( { isOpen, onToggle } ) => (
						<div className="dataforms-layouts-panel__field-trigger dataforms-layouts-panel__field-trigger--label-side">
							<span className="dataforms-layouts-panel__field-label dataforms-layouts-panel__field-label--label-position-side">
								{ title }
							</span>
							<span className="dataforms-layouts-panel__field-control">{ value }</span>
							<Button
								className="dataforms-layouts-panel__field-trigger-icon"
								// translators: %s: "Shown" or "Hidden".
								label={ sprintf( __( 'Edit updated date: %s', 'newspack-plugin' ), value ) }
								icon={ pencil }
								size="small"
								aria-expanded={ isOpen }
								aria-haspopup="dialog"
								onClick={ onToggle }
							/>
						</div>
					) }
					renderContent={ ( { onClose } ) => (
						<>
							<div className="dataforms-layouts-panel__dropdown-header">
								<HStack spacing={ 2 }>
									<Heading level={ 2 } size={ 13 }>
										{ title }
									</Heading>
									<Spacer />
									<Button label={ __( 'Close', 'newspack-plugin' ) } icon={ closeSmall } size="small" onClick={ onClose } />
								</HStack>
							</div>
							<RadioControl
								label={ __( 'Updated date', 'newspack-plugin' ) }
								hideLabelFromVision
								selected={ isShown ? 'shown' : 'hidden' }
								options={ [
									{
										label: __( 'Shown', 'newspack-plugin' ),
										value: 'shown',
										description: getShownDescription( mode, threshold ),
									},
									{ label: __( 'Hidden', 'newspack-plugin' ), value: 'hidden' },
								] }
								onChange={ onChange }
							/>
						</>
					) }
				/>
			</div>
		</PluginPostStatusInfo>
	);
};

registerPlugin( 'newspack-post-date', {
	render: PostDateSettingsPanel,
	// An explicit falsy icon overrides registerPlugin's default plugins icon via object spread.
	icon: undefined,
} );
