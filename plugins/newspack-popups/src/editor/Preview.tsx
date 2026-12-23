/**
 * WordPress dependencies
 */
import { Button } from '@wordpress/components';
import { withSelect, withDispatch } from '@wordpress/data';
import { compose } from '@wordpress/compose';
import { __ } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';

/**
 * External dependencies
 */
import { WebPreview } from 'newspack-components';
import type { ComponentType } from 'react';

/**
 * Internal dependencies
 */
import type { PromptMeta } from './utils';

/** Props injected by the `withSelect`/`withDispatch` HOCs below. */
interface PreviewSettingProps {
	autosavePost: () => Promise< void >;
	isSavingPost: boolean;
	postId?: number;
	metaFields?: PromptMeta;
}

const PreviewSetting = ( { autosavePost, isSavingPost, postId, metaFields }: PreviewSettingProps ) => {
	if ( ! postId || ! metaFields ) {
		return null;
	}

	const previewQueryKeys = window.newspack_popups_data?.preview_query_keys || {};
	const abbreviatedKeys: Record< string, unknown > = {};
	Object.keys( metaFields ).forEach( key => {
		if ( previewQueryKeys.hasOwnProperty( key ) ) {
			abbreviatedKeys[ previewQueryKeys[ key ] ] = metaFields[ key ];
		}
	} );

	const query = {
		pid: postId,
		// Autosave does not handle meta fields, so these will be passed in the URL
		...abbreviatedKeys,
	};

	const isArchivePagesPrompt = metaFields.placement === 'archives';
	// `newspack_popups_data` is only unset off the prompt editor screen, where this component never renders.
	const previewURL = window.newspack_popups_data![ isArchivePagesPrompt ? 'preview_archive' : 'preview_post' ] || '/';

	// Links inside the preview keep their preview params, but the previewed
	// document does that for itself — see propagatePreviewParams() in
	// src/view/preview-links.js. The editor used to reach into the preview
	// iframe and rewrite the links from out here, which WordPress 7.1 no longer
	// permits: it serves the block editor with `Document-Isolation-Policy`,
	// putting the editor in its own agent cluster and severing synchronous
	// access to the frame even though it is same-origin.
	return (
		<WebPreview
			url={ addQueryArgs( previewURL, query ) }
			renderButton={ ( { showPreview } ) => (
				<Button
					isPrimary
					isBusy={ isSavingPost }
					disabled={ isSavingPost }
					accessibleWhenDisabled
					onClick={ () => autosavePost().then( showPreview ) }
				>
					{ __( 'Preview', 'newspack-popups' ) }
				</Button>
			) }
		/>
	);
};

// Passed as separate arguments (rather than the original single-array form) to match
// compose()'s declared variadic signature -- its real implementation `.flat()`s its
// arguments either way, so this is not a behavior change.
const connectPreviewSetting = compose(
	withSelect( select => {
		const { isSavingPost, getCurrentPostId, getEditedPostAttribute } = select( 'core/editor' ) as {
			isSavingPost: () => boolean;
			getCurrentPostId: () => number;
			getEditedPostAttribute: ( attribute: string ) => unknown;
		};
		return {
			postId: getCurrentPostId(),
			metaFields: getEditedPostAttribute( 'meta' ) as PromptMeta | undefined,
			isSavingPost: isSavingPost(),
		};
	} ),
	withDispatch( dispatch => {
		return {
			autosavePost: () => ( dispatch( 'core/editor' ) as { autosave: () => Promise< void > } ).autosave(),
		};
	} )
);

export default connectPreviewSetting( PreviewSetting ) as ComponentType;
