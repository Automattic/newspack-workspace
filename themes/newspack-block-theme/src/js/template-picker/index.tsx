/**
 * WordPress dependencies
 */
import { dispatch, useSelect } from '@wordpress/data';
import { PluginMoreMenuItem } from '@wordpress/editor';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { registerPlugin } from '@wordpress/plugins';
import { store as preferencesStore } from '@wordpress/preferences';

/**
 * Internal dependencies
 */
import {
	PREFERENCE_SCOPE,
	SHOW_ON_NEW_POSTS,
	selectEditor,
	useIsFreshPost,
	useShowOnNewPosts,
	useStartPatternModalOpens,
	useTemplateOptions,
	useWelcomeGuideIsOpen,
} from './hooks';
import TemplatePickerModal from './modal';

type Status = 'pending' | 'open' | 'closed';

dispatch( preferencesStore ).setDefaults( PREFERENCE_SCOPE, { [ SHOW_ON_NEW_POSTS ]: true } );

function TemplatePicker() {
	const [ status, setStatus ] = useState< Status >( 'pending' );
	const { postType, isNew } = useSelect( select => {
		const editor = selectEditor( select );
		return { postType: editor.getCurrentPostType(), isNew: editor.isEditedPostNew() };
	}, [] );
	const options = useTemplateOptions( postType, isNew || status === 'open' );
	const startPatternModalOpens = useStartPatternModalOpens( postType );
	const welcomeGuideIsOpen = useWelcomeGuideIsOpen();
	const isFresh = useIsFreshPost();
	const showOnNewPosts = useShowOnNewPosts();

	useEffect( () => {
		if ( status !== 'pending' || welcomeGuideIsOpen || options === null || startPatternModalOpens === undefined ) {
			return;
		}
		// Core's starter pattern modal opens on its own; showing both would stack them.
		setStatus( showOnNewPosts && isNew && isFresh && ! startPatternModalOpens && options.length > 1 ? 'open' : 'closed' );
	}, [ status, welcomeGuideIsOpen, options, startPatternModalOpens, isNew, isFresh, showOnNewPosts ] );

	const data = window.newspackBlockThemeTemplatePicker;
	const storedDefault = options?.some( option => option.id === data?.defaultTemplate ) ? data?.defaultTemplate || '' : '';

	return (
		<>
			<PluginMoreMenuItem onClick={ () => setStatus( 'open' ) }>{ __( 'Choose Template', 'newspack-block-theme' ) }</PluginMoreMenuItem>
			{ status === 'open' && options && data && (
				<TemplatePickerModal
					options={ options }
					postType={ postType }
					defaultTemplate={ storedDefault }
					canSetDefault={ data.canSetDefault }
					onClose={ () => setStatus( 'closed' ) }
				/>
			) }
		</>
	);
}

registerPlugin( 'newspack-block-theme-template-picker', { render: TemplatePicker } );
