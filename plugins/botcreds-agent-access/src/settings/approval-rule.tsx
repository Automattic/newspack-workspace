/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { Notice, ToggleControl } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Stack } from '@wordpress/ui';

type Rules = { require_approval: boolean };

const PATH = '/agent-access/v1/settings/rules';

/**
 * Whether new connections wait for an administrator, saved as soon as it's switched.
 *
 * @param props          Component props.
 * @param props.onNotice Shows a snackbar.
 */
const ApprovalRule = ( { onNotice }: { onNotice: ( message: string ) => void } ) => {
	const [ isRequired, setIsRequired ] = useState< boolean | null >( null );
	const [ error, setError ] = useState( '' );
	// One save at a time, so the last one to land is the one shown. The toggle stays enabled, or it would lose focus.
	const isSaving = useRef( false );

	useEffect( () => {
		apiFetch< Rules >( { path: PATH } ).then(
			rules => setIsRequired( rules.require_approval ),
			( err: { message?: string } ) =>
				setError( err.message || __( 'The approval setting couldn’t load. Reload the page to try again.', 'botcreds-agent-access' ) )
		);
	}, [] );

	const save = ( next: boolean ) => {
		if ( isSaving.current ) {
			return;
		}
		isSaving.current = true;
		setError( '' );
		setIsRequired( next );
		apiFetch( { path: PATH, method: 'POST', data: { require_approval: next } } )
			.then(
				() =>
					onNotice(
						next
							? __( 'New connections now need approval.', 'botcreds-agent-access' )
							: __( 'Approval is off for new connections.', 'botcreds-agent-access' )
					),
				( err: { message?: string } ) => {
					setIsRequired( ! next );
					setError( err.message || __( 'The approval setting wasn’t saved. Try again.', 'botcreds-agent-access' ) );
				}
			)
			.finally( () => {
				isSaving.current = false;
			} );
	};

	return (
		<Stack direction="column" gap="lg">
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ null !== isRequired && (
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __( 'Require approval for new connections', 'botcreds-agent-access' ) }
					help={ __(
						'Until you approve one, it can only read your site. Editors and authors always need approval for revenue and search titles.',
						'botcreds-agent-access'
					) }
					checked={ isRequired }
					onChange={ save }
				/>
			) }
		</Stack>
	);
};

export default ApprovalRule;
