/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { withSelect, withDispatch } from '@wordpress/data';
import { compose } from '@wordpress/compose';
import { PluginDocumentSettingPanel } from '@wordpress/edit-post';
import { registerPlugin } from '@wordpress/plugins';
import { ToggleControl } from '@wordpress/components';

/**
 * External dependencies
 */
import type { ComponentType } from 'react';

/**
 * Internal dependencies
 */
import ContextualPromptPanel from './contextual-prompt-panel';

interface PopupsSettingsPanelProps {
	hasDisabledPopups?: boolean;
	onChange: ( hasDisabledPopups: boolean ) => void;
}

const PopupsSettingsPanel = ( { hasDisabledPopups, onChange }: PopupsSettingsPanelProps ) => (
	<PluginDocumentSettingPanel name="newsletters-popups-settings-panel" title={ __( 'Newspack Campaigns Settings', 'newspack-popups' ) }>
		<ToggleControl
			checked={ hasDisabledPopups }
			onChange={ () => onChange( ! hasDisabledPopups ) }
			label={ __( 'Disable prompts on this post or page', 'newspack-popups' ) }
		/>
	</PluginDocumentSettingPanel>
);

// Passed as separate arguments (rather than the original single-array form) to match
// compose()'s declared variadic signature -- its real implementation `.flat()`s its
// arguments either way, so this is not a behavior change.
const PopupsSettingsPanelWithSelect = compose(
	withSelect( select => {
		const { getEditedPostAttribute } = select( 'core/editor' ) as { getEditedPostAttribute: ( attribute: string ) => unknown };
		const meta = getEditedPostAttribute( 'meta' ) as { newspack_popups_has_disabled_popups?: boolean } | undefined;
		return { hasDisabledPopups: meta && meta.newspack_popups_has_disabled_popups };
	} ),
	withDispatch( ( ( dispatch: ( store: string ) => Record< string, ( ...args: unknown[] ) => unknown > ) => {
		const { editPost } = dispatch( 'core/editor' ) as { editPost: ( edits: { meta: Record< string, unknown > } ) => void };
		return {
			onChange: ( hasDisabledPopups: boolean ) => {
				editPost( { meta: { newspack_popups_has_disabled_popups: hasDisabledPopups } } );
			},
		};
		// withDispatch widens the mapper to an unknown-arg index; the specific action props are cast to that here.
	} ) as Parameters< typeof withDispatch >[ 0 ] )
)( PopupsSettingsPanel ) as ComponentType;

registerPlugin( 'newspack-popups-post-status-info', {
	render: PopupsSettingsPanelWithSelect,
	icon: undefined, // `false` (falsy) satisfies `icon?: IconType` as `undefined`; same falsy override at runtime.
} );

registerPlugin( 'newspack-contextual-prompt', {
	render: ContextualPromptPanel,
	icon: undefined, // `false` (falsy) satisfies `icon?: IconType` as `undefined`; same falsy override at runtime.
} );
