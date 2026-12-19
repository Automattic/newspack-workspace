import { Button, Modal, Notice } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { Stack } from '@wordpress/ui';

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
			onRequestClose={ isBusy ? () => {} : onCancel }
			isDismissible={ false }
			shouldCloseOnEsc={ ! isBusy }
			shouldCloseOnClickOutside={ false }
			size="small"
			className="newspack-newsletters-section-delete-modal"
		>
			<Stack direction="column" gap="lg">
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
				<Stack direction="row" gap="sm" justify="flex-end">
					<Button variant="tertiary" onClick={ onCancel } disabled={ isBusy } __next40pxDefaultSize>
						{ __( 'Cancel', 'newspack-newsletters' ) }
					</Button>
					<Button variant="primary" isDestructive onClick={ onConfirm } isBusy={ isBusy } disabled={ isBusy } __next40pxDefaultSize>
						{ __( 'Delete Section', 'newspack-newsletters' ) }
					</Button>
				</Stack>
			</Stack>
		</Modal>
	);
}
