import {
	__experimentalHStack as HStack, // eslint-disable-line @wordpress/no-unsafe-wp-apis
	__experimentalVStack as VStack, // eslint-disable-line @wordpress/no-unsafe-wp-apis
	Button,
	Modal,
	Notice,
} from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

import type { ReactElement } from 'react';
import type { ListSection } from './types';

interface SectionDeleteModalProps {
	section: ListSection | null;
	onConfirm: () => void;
	onCancel: () => void;
	isBusy: boolean;
	error?: string;
}

export default function SectionDeleteModal( { section, onConfirm, onCancel, isBusy, error = '' }: SectionDeleteModalProps ): ReactElement | null {
	if ( ! section ) {
		return null;
	}
	return (
		<Modal
			title={ __( 'Delete Section?', 'newspack-newsletters' ) }
			onRequestClose={ onCancel }
			isDismissible={ false }
			shouldCloseOnEsc={ false }
			shouldCloseOnClickOutside={ false }
			size="small"
			className="newspack-newsletters-section-delete-modal"
		>
			<VStack spacing={ 4 }>
				{ error && (
					<Notice status="error" isDismissible={ false }>
						{ error }
					</Notice>
				) }
				<p>
					{ sprintf(
						// translators: %s is the name of the section being deleted.
						__( 'Delete “%s”? Its lists stay on the Newsletters page, without a section. You can’t undo this.', 'newspack-newsletters' ),
						section.name
					) }
				</p>
				<HStack justify="flex-end" spacing={ 2 }>
					<Button variant="tertiary" onClick={ onCancel } disabled={ isBusy } __next40pxDefaultSize>
						{ __( 'Cancel', 'newspack-newsletters' ) }
					</Button>
					<Button variant="primary" isDestructive onClick={ onConfirm } isBusy={ isBusy } disabled={ isBusy } __next40pxDefaultSize>
						{ __( 'Delete Section', 'newspack-newsletters' ) }
					</Button>
				</HStack>
			</VStack>
		</Modal>
	);
}
