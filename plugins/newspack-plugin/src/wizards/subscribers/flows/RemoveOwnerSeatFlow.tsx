/**
 * Flow — remove the owner's seat in a group they only manage.
 *
 * The owner loses the access the group gives them and keeps managing it. Any other
 * subscription they hold is unaffected.
 */

/**
 * WordPress dependencies.
 */
import { createInterpolateElement } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies.
 */
import ConfirmFlow from './ConfirmFlow';
import { GROUP_LABEL } from '../labels';
import type { GroupActions, GroupMember, OnDone } from '../types';

export default function RemoveOwnerSeatFlow( {
	owner,
	actions,
	onClose,
	onDone,
}: {
	owner?: GroupMember;
	actions: GroupActions;
	onClose: () => void;
	onDone: OnDone;
} ) {
	const remove = async () => {
		await actions.setOwnerSeat( false );
		onDone( __( 'The owner no longer has a seat.', 'newspack-plugin' ) );
	};

	return (
		<ConfirmFlow
			title={ __( "Remove owner's seat", 'newspack-plugin' ) }
			confirmLabel={ __( 'Remove seat', 'newspack-plugin' ) }
			isDestructive
			onCancel={ onClose }
			onConfirm={ remove }
		>
			{ createInterpolateElement(
				sprintf(
					/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
					__( '<name/> loses the access this %s gives them. They stay the owner and can still manage it.', 'newspack-plugin' ),
					GROUP_LABEL.toLowerCase()
				),
				// A React token, never part of the format string: a "<" in a display name would be parsed as markup.
				{ name: <strong>{ owner?.name || __( 'The owner', 'newspack-plugin' ) }</strong> }
			) }
		</ConfirmFlow>
	);
}
