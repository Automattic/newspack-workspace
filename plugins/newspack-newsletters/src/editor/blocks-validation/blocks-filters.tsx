/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { addFilter } from '@wordpress/hooks';
import { createHigherOrderComponent } from '@wordpress/compose';
import { useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { getWarnings, type BlockAttributes } from './warnings';

/**
 * Reactive check for `core/block` (synced pattern) references whose target
 * `wp_block` post is not published. The server-side MJML renderer omits these
 * from the preview and sent email, so surface a warning in the editor to match.
 */
const useUnpublishedReusableBlockWarning = ( name: string, attributes: BlockAttributes ) => {
	return useSelect(
		selectData => {
			if ( 'core/block' !== name || ! attributes?.ref ) {
				return null;
			}
			const post = (
				selectData( 'core' ) as {
					getEntityRecord: ( kind: string, name: string, id: number ) => { status?: string } | null;
				}
			 ).getEntityRecord( 'postType', 'wp_block', attributes.ref );
			if ( post && 'publish' !== post.status ) {
				return __( 'Unpublished synced pattern', 'newspack-newsletters' );
			}
			return null;
		},
		[ name, attributes?.ref ]
	);
};

const withUnsupportedFeaturesNotices = createHigherOrderComponent( BlockListBlock => {
	return props => {
		const warnings = getWarnings( props );
		const unpublishedRefWarning = useUnpublishedReusableBlockWarning( props.name, props.attributes );
		if ( unpublishedRefWarning ) {
			warnings.push( unpublishedRefWarning );
		}
		return warnings.length ? (
			<div className="newspack-newsletters__editor-block">
				<div className="newspack-newsletters__editor-block__warning components-notice is-error">
					{ __( 'These features will not be displayed correctly in an email, please remove them:', 'newspack-newsletters' ) }
					{ warnings.map( ( warning, i ) => (
						<strong key={ i }>
							<br />
							{ warning }
						</strong>
					) ) }
				</div>
				<BlockListBlock { ...props } />
			</div>
		) : (
			<BlockListBlock { ...props } />
		);
	};
}, 'withUnsupportedFeaturesNotices' );

export const addBlocksValidationFilter = () => {
	addFilter( 'editor.BlockListBlock', 'newspack-newsletters/unsupported-features-notices', withUnsupportedFeaturesNotices );
};
