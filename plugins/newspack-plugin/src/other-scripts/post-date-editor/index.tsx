/**
 * WordPress dependencies.
 */
import {
	Button,
	Dropdown,
	Flex,
	FlexBlock,
	RadioControl,
	__experimentalHeading as Heading, // eslint-disable-line @wordpress/no-unsafe-wp-apis
} from '@wordpress/components';
import { __experimentalUseDialog as useDialog, useInstanceId } from '@wordpress/compose'; // eslint-disable-line @wordpress/no-unsafe-wp-apis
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
			'Readers see the updated date if the post was edited at least %d hour after it was published.',
			'Readers see the updated date if the post was edited at least %d hours after it was published.',
			threshold,
			'newspack-plugin'
		),
		threshold
	);
};

const PostDateSettingsPanel = () => {
	const [ popoverAnchor, setPopoverAnchor ] = useState< HTMLElement | null >( null );
	const [ dialogRef, dialogProps ] = useDialog( { focusOnMount: 'firstInputElement' } );
	const instanceId = useInstanceId( PostDateSettingsPanel, 'newspack-updated-date' );
	const valueId = `${ instanceId }-value`;
	const titleId = `${ instanceId }-title`;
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

	const { mode, postTypes } = config;

	if ( ! postTypes.includes( postType ) ) {
		return null;
	}

	const threshold = Number( config.threshold );

	const isHideMode = mode === 'hide';
	const metaKey = isHideMode ? 'newspack_hide_updated_date' : 'newspack_show_updated_date';
	const isShown = isHideMode ? ! meta[ metaKey ] : !! meta[ metaKey ];
	const title = __( 'Updated', 'newspack-plugin' );
	const value = isShown ? __( 'Shown', 'newspack-plugin' ) : __( 'Hidden', 'newspack-plugin' );

	// With the sitewide setting on, "Hidden" is final; the override filter only outranks it in show mode.
	const hiddenDescription =
		! isHideMode && config.hasOverride ? __( 'Another plugin can still show the updated date on this post.', 'newspack-plugin' ) : undefined;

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
					focusOnMount={ false }
					renderToggle={ ( { isOpen, onToggle } ) => (
						<div className="dataforms-layouts-panel__field-trigger dataforms-layouts-panel__field-trigger--label-side">
							<span className="dataforms-layouts-panel__field-label dataforms-layouts-panel__field-label--label-position-side">
								{ title }
							</span>
							<span id={ valueId } className="dataforms-layouts-panel__field-control">
								{ value }
							</span>
							<Button
								className="dataforms-layouts-panel__field-trigger-icon"
								label={ __( 'Edit updated date', 'newspack-plugin' ) }
								icon={ pencil }
								size="small"
								aria-expanded={ isOpen }
								aria-haspopup="dialog"
								aria-describedby={ valueId }
								onClick={ onToggle }
							/>
						</div>
					) }
					renderContent={ ( { onClose } ) => (
						<div ref={ dialogRef } { ...dialogProps } role="dialog" aria-labelledby={ titleId }>
							<div className="dataforms-layouts-panel__dropdown-header">
								<Flex gap={ 2 }>
									<FlexBlock>
										<Heading id={ titleId } level={ 2 } size={ 13 }>
											{ title }
										</Heading>
									</FlexBlock>
									<Button label={ __( 'Close', 'newspack-plugin' ) } icon={ closeSmall } size="small" onClick={ onClose } />
								</Flex>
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
									{ label: __( 'Hidden', 'newspack-plugin' ), value: 'hidden', description: hiddenDescription },
								] }
								onChange={ onChange }
							/>
						</div>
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
