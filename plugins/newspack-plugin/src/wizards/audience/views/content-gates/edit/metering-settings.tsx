/**
 * Metering settings page: the shared free-view allowances, and the banners that
 * count them down, one of each for signed-out and signed-in readers.
 */

/**
 * WordPress dependencies.
 */
import { __ } from '@wordpress/i18n';
import { EmptyState, Stack } from '@wordpress/ui';
import { useDispatch } from '@wordpress/data';
import { Fragment, useEffect, useMemo, useRef, useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { Button, Divider, useConfirmDialog } from '../../../../../../packages/components/src';
import { countdown as countdownIcon } from '../../../../../../packages/icons';
import { useWizardData } from '../../../../../../packages/components/src/wizard/store/utils';
import { WIZARD_STORE_NAMESPACE } from '../../../../../../packages/components/src/wizard/store';
import { useWizardApiFetch } from '../../../../hooks/use-wizard-api-fetch';
import { AUDIENCE_CONTENT_GATES_WIZARD_SLUG } from '../consts';
import { getMeteringDescription, switchesMeteringOn } from '../utils';
import AudienceMeter from './audience-meter';

const AUDIENCES: MeterAudience[] = [ 'anonymous', 'registered' ];

const DEFAULT_SITE_METER: SiteMeterConfig = {
	anonymous_count: 1,
	registered_count: 1,
	anonymous_period: 'month',
	registered_period: 'month',
};

const DEFAULT_COUNTDOWN: Record< MeterAudience, MeteringCountdownConfig > = { anonymous: {}, registered: {} };

const MeteringSettings = () => {
	const wizardData = useWizardData( AUDIENCE_CONTENT_GATES_WIZARD_SLUG ) as ContentGatesWizardData;
	const { addNotice, resetNotices, setHeaderData, updateWizardSettings } = useDispatch( WIZARD_STORE_NAMESPACE );
	const { wizardApiFetch, errorMessage, resetError } = useWizardApiFetch( AUDIENCE_CONTENT_GATES_WIZARD_SLUG );

	const savedSiteMeter = wizardData?.config?.site_meter;
	const savedCountdown = wizardData?.config?.countdown_banner;
	const [ siteMeter, setSiteMeter ] = useState< SiteMeterConfig >( savedSiteMeter || DEFAULT_SITE_METER );
	const [ countdown, setCountdown ] = useState( savedCountdown || DEFAULT_COUNTDOWN );

	const siteMeterDirty = useMemo(
		() => Boolean( savedSiteMeter ) && JSON.stringify( siteMeter ) !== JSON.stringify( savedSiteMeter ),
		[ siteMeter, savedSiteMeter ]
	);
	const countdownDirty = useMemo(
		() => Boolean( savedCountdown ) && JSON.stringify( countdown ) !== JSON.stringify( savedCountdown ),
		[ countdown, savedCountdown ]
	);
	const isDirty = siteMeterDirty || countdownDirty;

	const isSaving = useRef( false );
	const { confirmDialog } = useConfirmDialog( {
		when: !! ( isDirty && ! isSaving.current ),
		message: __( 'You have unsaved changes that will be lost. Discard changes?', 'newspack-plugin' ),
		confirmButtonText: __( 'Discard Changes', 'newspack-plugin' ),
		isDestructive: true,
		hideTitle: true,
	} );

	const gates = wizardData?.gates || [];
	// Draft gates count too: a draft needs the allowance it will use once published.
	const hasMetering = gates.some( switchesMeteringOn );

	const handleSave = async () => {
		isSaving.current = true;
		resetError();
		resetNotices();

		// Only the dirty half is written, so saving one cannot clobber the other.
		const nextConfig: GateSettings = { ...wizardData?.config };
		let anyWritten = false;
		try {
			if ( siteMeterDirty ) {
				nextConfig.site_meter = await wizardApiFetch( {
					path: '/newspack/v1/wizard/newspack-audience-access-control/site-meter',
					method: 'POST',
					quiet: true,
					data: siteMeter,
				} );
				anyWritten = true;
			}
			if ( countdownDirty ) {
				nextConfig.countdown_banner = await wizardApiFetch( {
					path: '/newspack/v1/wizard/newspack-audience-access-control/countdown-banner',
					method: 'POST',
					data: countdown,
					quiet: true,
				} );
				anyWritten = true;
			}
		} catch {
			// Separate requests, so one can land before the other fails. Leaving out what
			// did land would show it as unsaved and let a discard imply it never changed.
			if ( anyWritten ) {
				updateWizardSettings( {
					slug: AUDIENCE_CONTENT_GATES_WIZARD_SLUG,
					path: [ 'config' ],
					value: nextConfig,
				} );
			}
			// The error notice comes from the errorMessage effect.
			isSaving.current = false;
			return;
		}

		// The server can normalize an edit back to the stored value, which leaves the saved
		// settings unchanged and so never reaches the effects below.
		setSiteMeter( nextConfig.site_meter || siteMeter );
		setCountdown( nextConfig.countdown_banner || countdown );
		updateWizardSettings( {
			slug: AUDIENCE_CONTENT_GATES_WIZARD_SLUG,
			path: [ 'config' ],
			value: nextConfig,
		} );
		addNotice( {
			message: __( 'Metering settings updated.', 'newspack-plugin' ),
			type: 'success',
			id: 'metering-config-updated',
		} );
		isSaving.current = false;
	};

	useEffect( () => {
		if ( ! hasMetering ) {
			setHeaderData( {
				actions: [],
				subTitle: __( 'Give readers a set number of free views before a gate applies.', 'newspack-plugin' ),
			} );
			return;
		}
		setHeaderData( {
			actions: [
				{
					label: __( 'Save', 'newspack-plugin' ),
					action: handleSave,
					disabled: ! isDirty,
					type: 'primary',
				},
			],
			subTitle: getMeteringDescription( savedSiteMeter ),
		} );
	}, [ siteMeter, countdown, isDirty, setHeaderData, hasMetering, savedSiteMeter ] );

	// Compared by value: saving deep-clones the whole config, so the half that did not
	// change still arrives as a fresh object, and reacting to that identity would
	// overwrite the edits a failed save left on screen.
	const appliedSiteMeter = useRef< string | null >( null );
	useEffect( () => {
		if ( ! savedSiteMeter ) {
			return;
		}
		const applied = JSON.stringify( savedSiteMeter );
		if ( appliedSiteMeter.current === applied ) {
			return;
		}
		appliedSiteMeter.current = applied;
		setSiteMeter( savedSiteMeter );
	}, [ savedSiteMeter ] );

	const appliedCountdown = useRef< string | null >( null );
	useEffect( () => {
		if ( ! savedCountdown ) {
			return;
		}
		const applied = JSON.stringify( savedCountdown );
		if ( appliedCountdown.current === applied ) {
			return;
		}
		appliedCountdown.current = applied;
		setCountdown( savedCountdown );
	}, [ savedCountdown ] );

	useEffect( () => {
		if ( errorMessage ) {
			addNotice( {
				message: errorMessage,
				type: 'error',
				id: 'metering-settings-error',
			} );
		}
	}, [ errorMessage ] );

	if ( ! hasMetering ) {
		return (
			<Stack direction="column" align="center">
				<EmptyState.Root>
					<EmptyState.Icon icon={ countdownIcon } />
					<EmptyState.Title>{ __( 'No gate uses metering yet', 'newspack-plugin' ) }</EmptyState.Title>
					<EmptyState.Description>
						{ __( "Metering starts when an active gate turns it on. Set it in a gate's access settings.", 'newspack-plugin' ) }
					</EmptyState.Description>
					<EmptyState.Actions>
						<Button variant="primary" href="#/edit/new/all">
							{ __( 'Add Content Gate', 'newspack-plugin' ) }
						</Button>
						<Button variant="secondary" href="#/content-gates">
							{ __( 'View Content Gates', 'newspack-plugin' ) }
						</Button>
					</EmptyState.Actions>
				</EmptyState.Root>
			</Stack>
		);
	}

	return (
		<div className="newspack-content-gate__edit">
			{ confirmDialog }
			{ AUDIENCES.map( ( audience, index ) => (
				<Fragment key={ audience }>
					{ index > 0 && <Divider alignment="full-width" variant="tertiary" /> }
					<AudienceMeter
						audience={ audience }
						gates={ gates }
						siteMeter={ siteMeter }
						savedSiteMeter={ savedSiteMeter }
						onSiteMeterChange={ value => setSiteMeter( { ...siteMeter, ...value } ) }
						countdown={ countdown[ audience ] }
						onCountdownChange={ value => setCountdown( { ...countdown, [ audience ]: { ...countdown[ audience ], ...value } } ) }
					/>
				</Fragment>
			) ) }
		</div>
	);
};

export default MeteringSettings;
