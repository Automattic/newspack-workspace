/**
 * WordPress dependencies
 */
import { useSelect } from '@wordpress/data';
import { useEffect, useState } from '@wordpress/element';
import { registerPlugin } from '@wordpress/plugins';

/**
 * Internal dependencies
 */
import { selectEditor, useIsFreshPost, useStartPatternModalOpens, useTemplateOptions, useWelcomeGuideIsOpen } from './hooks';
import TemplatePickerModal from './modal';

type Status = 'pending' | 'open' | 'closed';

function TemplatePicker() {
	const [ status, setStatus ] = useState< Status >( 'pending' );
	const { postType, isNew } = useSelect( select => {
		const editor = selectEditor( select );
		return { postType: editor.getCurrentPostType(), isNew: editor.isEditedPostNew() };
	}, [] );
	const options = useTemplateOptions( postType );
	const startPatternModalOpens = useStartPatternModalOpens( postType );
	const welcomeGuideIsOpen = useWelcomeGuideIsOpen();
	const isFresh = useIsFreshPost();

	useEffect( () => {
		if ( status !== 'pending' || welcomeGuideIsOpen || options === null || startPatternModalOpens === undefined ) {
			return;
		}
		// Core's starter pattern modal opens on its own; showing both would stack them.
		setStatus( isNew && isFresh && ! startPatternModalOpens && options.length > 1 ? 'open' : 'closed' );
	}, [ status, welcomeGuideIsOpen, options, startPatternModalOpens, isNew, isFresh ] );

	const data = window.newspackBlockThemeTemplatePicker;
	if ( status !== 'open' || ! options || ! data ) {
		return null;
	}

	const storedDefault = options.some( option => option.id === data.defaultTemplate ) ? data.defaultTemplate : '';

	return (
		<TemplatePickerModal
			options={ options }
			postType={ postType }
			defaultTemplate={ storedDefault }
			canSetDefault={ data.canSetDefault }
			onClose={ () => setStatus( 'closed' ) }
		/>
	);
}

registerPlugin( 'newspack-block-theme-template-picker', { render: TemplatePicker } );
