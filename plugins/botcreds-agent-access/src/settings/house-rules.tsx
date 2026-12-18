/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { CheckboxControl, Notice, Spinner } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * External dependencies
 */
import { Page, SplitSection, useUnsavedChangesDialog } from 'newspack-components';

type Rules = { require_approval: boolean };

const PATH = '/agent-access/v1/settings/rules';

/**
 * The rules every connection follows, whatever its own job is.
 *
 * @param props          Component props.
 * @param props.tabs     The tab bar.
 * @param props.onNotice Shows a snackbar.
 */
const HouseRules = ( { tabs, onNotice }: { tabs: React.ReactNode; onNotice: ( message: string ) => void } ) => {
	const [ saved, setSaved ] = useState< Rules | null >( null );
	const [ draft, setDraft ] = useState< Rules | null >( null );
	const [ isSaving, setIsSaving ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ done, setDone ] = useState( false );
	const isDirty = !! saved && !! draft && saved.require_approval !== draft.require_approval;
	const unsaved = useUnsavedChangesDialog( { when: isDirty } );

	useEffect( () => {
		apiFetch< Rules >( { path: PATH } )
			.then( rules => {
				setSaved( rules );
				setDraft( rules );
			} )
			.catch( ( err: { message?: string } ) => setError( err.message || __( 'House rules couldn’t load.', 'botcreds-agent-access' ) ) );
	}, [] );

	const save = () => {
		if ( ! draft ) {
			return;
		}
		setIsSaving( true );
		setError( '' );
		setDone( false );
		apiFetch< Rules >( { path: PATH, method: 'POST', data: draft } )
			.then( rules => {
				setSaved( rules );
				setDraft( rules );
				setDone( true );
				onNotice( __( 'Settings saved.', 'botcreds-agent-access' ) );
			} )
			.catch( ( err: { message?: string } ) => setError( err.message || __( 'That didn’t save. Try again.', 'botcreds-agent-access' ) ) )
			.finally( () => setIsSaving( false ) );
	};

	return (
		<Page
			breadcrumbItems={ [ { label: __( 'Newspack AI', 'botcreds-agent-access' ) }, { label: __( 'House Rules', 'botcreds-agent-access' ) } ] }
			subTitle={ __( 'Every connection follows these, whatever its own job is.', 'botcreds-agent-access' ) }
			actions={ [
				{
					type: 'primary',
					label: __( 'Save', 'botcreds-agent-access' ),
					onClick: save,
					disabled: ! isDirty || isSaving,
					isBusy: isSaving,
				},
			] }
			tabbedNavigation={ tabs }
		>
			<div className="newspack-ai__content">
				{ error && (
					<Notice status="error" isDismissible={ false } politeness="polite">
						{ error }
					</Notice>
				) }
				{ done && ! isDirty && (
					<Notice status="success" isDismissible={ false } politeness="polite">
						{ __( 'Saved. New connections follow these rules from now on.', 'botcreds-agent-access' ) }
					</Notice>
				) }
				{ ! draft && ! error && <Spinner /> }
				{ draft && (
					<SplitSection.Root>
						<SplitSection.Header
							title={ __( 'Rules', 'botcreds-agent-access' ) }
							description={ __( 'What each connection needs a person to approve.', 'botcreds-agent-access' ) }
						/>
						<SplitSection.Content>
							<CheckboxControl
								__nextHasNoMarginBottom
								label={ __( 'An administrator approves each new connection', 'botcreds-agent-access' ) }
								help={ __(
									'Until then, a new connection can read but can’t change anything. Connections you already have keep working.',
									'botcreds-agent-access'
								) }
								checked={ draft.require_approval }
								disabled={ isSaving }
								onChange={ value => setDraft( { require_approval: value } ) }
							/>
						</SplitSection.Content>
					</SplitSection.Root>
				) }
			</div>
			{ unsaved.confirmDialog }
		</Page>
	);
};

export default HouseRules;
