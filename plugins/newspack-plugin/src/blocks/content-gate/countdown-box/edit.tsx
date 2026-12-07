/* globals newspack_blocks */

/**
 * WordPress dependencies
 */
import { useBlockProps, useInnerBlocksProps } from '@wordpress/block-editor';
import { Placeholder } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { caution } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import { getLegacyTemplateProps } from '../../legacy-template-props';

/**
 * Edit function for the Content Gate Countdown Box block.
 *
 * @param props      Block props.
 * @param props.name Block name.
 *
 * @return The Content Gate Countdown Box block.
 */
export default function Edit( { name }: { name: string } ) {
	const { loggedin_metered_views: loggedinViews, anonymous_metered_views: anonymousViews } = newspack_blocks.content_gate_data || {};
	const blockProps = useBlockProps( {
		className: 'newspack-content-gate-countdown-box__wrapper',
	} );
	const { children, ...innerBlockProps } = useInnerBlocksProps(
		{ className: 'newspack-content-gate-countdown-box__content' },
		getLegacyTemplateProps( name )
	);

	if ( ! loggedinViews && ! anonymousViews ) {
		return (
			<div { ...blockProps }>
				<Placeholder
					icon={ caution }
					label={ __( 'Content Gate Countdown', 'newspack-plugin' ) }
					className="newspack-content-gate-countdown-box__placeholder"
				>
					{ __( 'The content gate countdown block will only display in restricted content when metering is enabled.', 'newspack-plugin' ) }
				</Placeholder>
			</div>
		);
	}

	return (
		<div { ...blockProps }>
			<div { ...innerBlockProps }>{ children }</div>
		</div>
	);
}
