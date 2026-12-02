import {
	__experimentalHStack as HStack, // eslint-disable-line @wordpress/no-unsafe-wp-apis
	__experimentalVStack as VStack, // eslint-disable-line @wordpress/no-unsafe-wp-apis
	Button,
	Modal,
	Notice,
	TextControl,
	TextareaControl,
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import { errorMessage } from '../../utils/errors';
import { saveSection } from './sections-api';

import type { FormEvent, ReactElement } from 'react';
import type { ListSection } from './types';

interface SectionModalProps {
	section?: ListSection | null;
	onClose: () => void;
	onSaved: ( section: ListSection, mode: 'add' | 'edit' ) => void;
}

export default function SectionModal( { section = null, onClose, onSaved }: SectionModalProps ): ReactElement {
	const isEdit = Boolean( section?.id );
	const [ name, setName ] = useState( section?.name || '' );
	const [ description, setDescription ] = useState( section?.description || '' );
	const [ isBusy, setIsBusy ] = useState( false );
	const [ error, setError ] = useState( '' );

	const isDirty = name !== ( section?.name || '' ) || description !== ( section?.description || '' );

	const submit = async ( event: FormEvent ) => {
		event.preventDefault();
		if ( ! name.trim() ) {
			setError( __( 'Enter a section name.', 'newspack-newsletters' ) );
			return;
		}
		setIsBusy( true );
		setError( '' );
		try {
			const saved = await saveSection( section?.id || null, { name: name.trim(), description: description.trim() } );
			onSaved( saved, isEdit ? 'edit' : 'add' );
			onClose();
		} catch ( err ) {
			setError( errorMessage( err ) || __( 'Couldn’t save the section. Try again.', 'newspack-newsletters' ) );
			setIsBusy( false );
		}
	};

	return (
		<Modal
			title={ isEdit ? __( 'Edit Section', 'newspack-newsletters' ) : __( 'Add Section', 'newspack-newsletters' ) }
			onRequestClose={ onClose }
			isDismissible={ false }
			shouldCloseOnEsc={ ! isBusy && ! isDirty }
			shouldCloseOnClickOutside={ false }
			size="medium"
			className="newspack-newsletters-section-modal"
		>
			<form onSubmit={ submit }>
				<VStack spacing={ 4 }>
					{ error && (
						<Notice status="error" isDismissible={ false }>
							{ error }
						</Notice>
					) }
					<TextControl
						label={ __( 'Name', 'newspack-newsletters' ) }
						value={ name }
						onChange={ setName }
						required
						disabled={ isBusy }
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
					<TextareaControl
						label={ __( 'Description', 'newspack-newsletters' ) }
						help={ __( 'Tells readers what the newsletters in this section have in common. Optional.', 'newspack-newsletters' ) }
						value={ description }
						onChange={ setDescription }
						disabled={ isBusy }
						__nextHasNoMarginBottom
					/>
					<HStack justify="flex-end" spacing={ 2 }>
						<Button variant="tertiary" onClick={ onClose } disabled={ isBusy } __next40pxDefaultSize>
							{ __( 'Cancel', 'newspack-newsletters' ) }
						</Button>
						<Button variant="primary" type="submit" isBusy={ isBusy } disabled={ isBusy } __next40pxDefaultSize>
							{ isEdit ? __( 'Save', 'newspack-newsletters' ) : __( 'Add Section', 'newspack-newsletters' ) }
						</Button>
					</HStack>
				</VStack>
			</form>
		</Modal>
	);
}
