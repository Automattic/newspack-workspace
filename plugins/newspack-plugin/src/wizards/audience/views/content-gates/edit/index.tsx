/**
 * Content Gates edit component.
 */

/**
 * WordPress dependencies.
 */
import { __, sprintf } from '@wordpress/i18n';
import { CardDivider } from '@wordpress/components';
import { useDispatch } from '@wordpress/data';
import { createInterpolateElement, useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { bell, commentAuthorAvatar, currencyDollar, envelope, pencil, postList, settings } from '@wordpress/icons';
import apiFetch from '@wordpress/api-fetch';
import { Stack } from '@wordpress/ui';

/**
 * Internal dependencies
 */
import { AUDIENCE_CONTENT_GATES_WIZARD_SLUG } from '../consts';
import {
	CardSettingsGroup,
	Divider,
	Router,
	SplitSection,
	TextControl,
	useConfirmDialog,
	useUnsavedChangesDialog,
} from '../../../../../../packages/components/src';
import { WIZARD_STORE_NAMESPACE } from '../../../../../../packages/components/src/wizard/store';
import { useWizardData } from '../../../../../../packages/components/src/wizard/store/utils';
import { useWizardApiFetch } from '../../../../hooks/use-wizard-api-fetch';
import ArchivePagesField from './archive-pages-field';
import ContentRules from './content-rules';
import MatchLogicToggle from './match-logic-toggle';
import Registration from './registration';
import CustomAccess from './custom-access';
import {
	getArchivePageOptions,
	getEditGateLayoutUrl,
	getGatesSubTitle,
	getGateStatus,
	getGateStatusBadgeIntent,
	POST_TYPE_ARCHIVES_RULE,
} from '../utils';
import { getGateSummarySections } from '../gate-summary';
import { useAccessRuleOptions } from '../use-access-rule-options';
import SavePanel from './save-panel';
import PreferencesModal from './preferences-modal';
import NewsletterSettings from './newsletter-settings';
import { PUBLISHED_AGE_RULE, isUsableAgeDuration, normalizeAgeDuration } from '../../../../../content-gate/utils/published-age';

const { useHistory } = Router;

type ContentGateEditProps = {
	history: { push: ( path: string ) => void };
	match: { params: { id: string; type: string } };
	updateGatesData: ( gates: Gate[] ) => void;
	slug?: string;
	isNewsletter?: boolean;
};

const getContentTypeFromRules = ( rules: GateContentRule[], archiveRules: GateArchiveRule[] = [] ): 'all' | 'custom' | undefined => {
	// Archive pages are offered only under "Choose specific content". A choice the site no
	// longer offers doesn't count, so it can't open the gate on a row with nothing to show.
	if ( getArchivePageOptions( [], archiveRules ).length > 0 ) {
		return 'custom';
	}
	if ( rules.length === 0 ) {
		return undefined;
	}
	if ( rules.length !== 1 ) {
		return 'custom';
	}
	const [ rule ] = rules;
	if ( rule.slug === 'newsletters' ) {
		if ( Array.isArray( rule.value ) && rule.value.length === 0 ) {
			return 'all';
		}
		return 'custom';
	}
	// Only an Include rule restricts all posts; an Exclude rule restricts everything but them.
	if ( rule.slug !== 'post_types' || rule.exclusion || ! Array.isArray( rule.value ) ) {
		return 'custom';
	}
	if ( rule.value.length !== 1 || rule.value[ 0 ] !== 'post' ) {
		return 'custom';
	}
	return 'all';
};

/**
 * Title Case heading for the gate editor's breadcrumb and section title.
 *
 * @param kind         Which heading.
 * @param isNewsletter Whether the gate is a premium newsletter.
 */
const getGateHeading = ( kind: 'add' | 'edit' | 'untitled', isNewsletter: boolean ) =>
	( isNewsletter
		? {
				add: __( 'Add Premium Newsletter', 'newspack-plugin' ),
				edit: __( 'Edit Premium Newsletter', 'newspack-plugin' ),
				untitled: __( 'Untitled Premium Newsletter', 'newspack-plugin' ),
		  }
		: {
				add: __( 'Add Content Gate', 'newspack-plugin' ),
				edit: __( 'Edit Content Gate', 'newspack-plugin' ),
				untitled: __( 'Untitled Content Gate', 'newspack-plugin' ),
		  } )[ kind ];

const Edit = ( { match, updateGatesData, slug = AUDIENCE_CONTENT_GATES_WIZARD_SLUG, isNewsletter = false }: ContentGateEditProps ) => {
	const [ defaultGateStatus, setDefaultGateStatus ] = useState< GateStatus >( window.newspackAudienceContentGates?.default_gate_status || 'draft' );
	const DEFAULT_GATE: Gate = {
		id: 0,
		title: '',
		priority: 0,
		status: defaultGateStatus,
		content_rules: isNewsletter ? [ { slug: 'newsletters', value: [] } ] : [ { slug: 'post_types', value: [ 'post' ] } ],
		content_rules_match: 'all',
		archive_rules: [],
		// Only premium newsletter gates carry these settings.
		...( isNewsletter ? { auto_signup: 'default' as const, hide_lists: false } : {} ),
		registration: {
			active: false,
			metering: { enabled: false, count: 1, period: 'month' },
			require_verification: false,
			gate_layout_id: 0,
			access_rules: [],
		},
		custom_access: {
			active: false,
			metering: { enabled: false, count: 1, period: 'month' },
			gate_layout_id: 0,
			access_rules: [],
			payment_recovery_grace: true,
		},
	};

	const history = useHistory();
	const { id: _id, type } = match.params;
	const id = _id ? parseInt( _id ) : 0;
	// Undefined until the wizard store resolves the gates request.
	const { gates, config } = useWizardData( slug ) as ContentGatesWizardData;
	const siteMeter = config?.site_meter;
	const siteAutoSignup = config?.auto_signup;
	const { wizardApiFetch, isFetching, errorMessage, resetError } = useWizardApiFetch( slug );
	const { addNotice, resetNotices, setHeaderData } = useDispatch( WIZARD_STORE_NAMESPACE );
	const [ gate, setGate ] = useState< Gate >( ( gates && gates.find( g => g.id === id ) ) || DEFAULT_GATE ); // eslint-disable-line @typescript-eslint/no-unused-vars
	const [ title, setTitle ] = useState< string >( gate.title );
	const [ isRenaming, setIsRenaming ] = useState< boolean >( false );
	const [ isDeleting, setIsDeleting ] = useState< boolean >( false );
	const [ contentRules, setContentRules ] = useState< GateContentRule[] >( gate.content_rules );
	const [ archiveRules, setArchiveRules ] = useState< GateArchiveRule[] >( gate.archive_rules ?? [] );
	const [ contentRulesMatch, setContentRulesMatch ] = useState< 'all' | 'any' >( gate.content_rules_match || 'all' );
	const [ autoSignup, setAutoSignup ] = useState< AutoSignupMode >( gate.auto_signup ?? 'default' );
	const [ hideLists, setHideLists ] = useState< boolean >( gate.hide_lists ?? false );
	const [ registration, setRegistration ] = useState< Registration >( gate.registration );
	const [ customAccess, setCustomAccess ] = useState< CustomAccess >( gate.custom_access );
	// Named from the rules as edited, so the save panel names what is about to be saved.
	const accessRuleOptions = useAccessRuleOptions( [ { ...gate, registration, custom_access: customAccess } ] );
	const [ contentType, setContentType ] = useState< 'all' | 'custom' | undefined >( type as 'all' | 'custom' | undefined );
	const [ status, setStatus ] = useState< GateStatus >( gate.status );
	const [ showSavePanel, setShowSavePanel ] = useState< boolean >( false );
	const [ showPreferences, setShowPreferences ] = useState< boolean >( false );
	const [ presaveChecksEnabled, setPresaveChecksEnabled ] = useState< boolean >(
		// wp_localize_script stringifies booleans ('1'/''), so coerce to a real boolean.
		Boolean( window.newspackAudienceContentGates?.presave_checks_enabled ?? true )
	);
	const isNew = _id === 'new' || ! id;
	const isSaving = useRef( false );
	const gatesRef = useRef< Gate[] >( gates ?? [] );
	const savedCustomRules = useRef< GateContentRule[] >( gate.content_rules );
	const savedArchiveRules = useRef< GateArchiveRule[] >( gate.archive_rules ?? [] );
	// The stored gate as last copied into the form, serialized for comparison.
	const syncedGate = useRef< string | null >( null );

	useEffect( () => {
		if ( Array.isArray( gates ) ) {
			gatesRef.current = gates;
		}
	}, [ gates ] );

	const isDirty =
		isNew ||
		title !== gate.title ||
		JSON.stringify( contentRules ) !== JSON.stringify( gate.content_rules ) ||
		JSON.stringify( archiveRules ) !== JSON.stringify( gate.archive_rules ?? [] ) ||
		contentRulesMatch !== ( gate.content_rules_match || 'all' ) ||
		autoSignup !== ( gate.auto_signup ?? 'default' ) ||
		hideLists !== ( gate.hide_lists ?? false ) ||
		JSON.stringify( registration ) !== JSON.stringify( gate.registration ) ||
		JSON.stringify( customAccess ) !== JSON.stringify( gate.custom_access );

	const { confirmDialog: navBlockDialog } = useUnsavedChangesDialog( {
		when: isDirty && ! isSaving.current,
	} );
	const { confirmDialog: deleteDialog, requestConfirm: requestDelete } = useConfirmDialog( {
		title: __( 'Are you sure?', 'newspack-plugin' ),
		confirmButtonText: __( 'Delete', 'newspack-plugin' ),
		isDestructive: true,
		message: createInterpolateElement(
			sprintf(
				// translators: %s is the gate title.
				__( 'This will <strong>permanently delete</strong> "%s" and cannot be undone.', 'newspack-plugin' ),
				gate.title
			),
			{ strong: <strong /> }
		),
	} );

	const handleCreate = useCallback(
		( redirectToLayout: '' | 'registration' | 'custom_access' = '', statusOverride?: GateStatus ) => {
			// Guard via the ref, not isFetching: the memoized closure would hold a stale isFetching.
			if ( isSaving.current ) {
				return;
			}
			isSaving.current = true;
			resetNotices();
			resetError();
			const _gate = {
				...gate,
				title,
				content_rules: contentRules,
				content_rules_match: contentRulesMatch,
				archive_rules: archiveRules,
				...( isNewsletter ? { auto_signup: autoSignup, hide_lists: hideLists } : {} ),
				registration,
				custom_access: customAccess,
				status: statusOverride ?? status,
			};
			wizardApiFetch< Gate >(
				{
					path: `/newspack/v1/wizard/${ slug }`,
					method: 'POST',
					data: { gate: _gate },
				},
				{
					onSuccess( data ) {
						updateGatesData( [ ...gatesRef.current, { ...data } ] );
						if ( redirectToLayout !== '' ) {
							window.location.assign( getEditGateLayoutUrl( data.id, redirectToLayout ) );
						} else {
							history.push( '/content-gates' );
						}
						addNotice( {
							// translators: %s is the gate title.
							message: sprintf( __( '"%s" gate created.', 'newspack-plugin' ), title ),
							type: 'success',
							id: 'content-gate-created',
							actions: [ { label: __( 'Edit', 'newspack-plugin' ), url: `#/edit/${ data.id }` } ],
						} );
					},
					onFinally: () => {
						isSaving.current = false;
					},
				}
			);
		},
		[ gate, contentRules, archiveRules, contentRulesMatch, autoSignup, hideLists, registration, customAccess, status, title ]
	);

	const handleSave = useCallback(
		( statusOverride?: GateStatus ) => {
			// Guard via the ref, not isFetching: the memoized closure would hold a stale isFetching.
			if ( isSaving.current ) {
				return;
			}
			isSaving.current = true;
			resetError();
			resetNotices();
			const gateTitle = title || gate.title;
			const _gate = {
				...gate,
				title,
				content_rules: contentRules,
				content_rules_match: contentRulesMatch,
				archive_rules: archiveRules,
				...( isNewsletter ? { auto_signup: autoSignup, hide_lists: hideLists } : {} ),
				registration,
				custom_access: customAccess,
				status: statusOverride ?? status,
			};
			wizardApiFetch< Gate >(
				{
					path: `/newspack/v1/wizard/${ slug }/${ gate.id }`,
					method: 'POST',
					data: { gate: _gate },
				},
				{
					onSuccess( data: Gate ) {
						updateGatesData( gatesRef.current.map( g => ( g.id === data.id ? data : g ) ) );
						history.push( '/content-gates' );
						addNotice( {
							message: sprintf(
								// translators: %s is the gate title.
								__( '%s gate updated.', 'newspack-plugin' ),
								gateTitle ? `"${ gateTitle }"` : __( 'Content', 'newspack-plugin' )
							),
							type: 'success',
							id: 'content-gate-updated',
						} );
					},
					onFinally: () => {
						isSaving.current = false;
					},
				}
			);
		},
		[ gate, contentRules, archiveRules, contentRulesMatch, autoSignup, hideLists, registration, customAccess, status, title ]
	);

	const handleSaveButtonClick = useCallback( () => {
		if ( isFetching ) {
			return;
		}
		if ( ! presaveChecksEnabled ) {
			if ( isNew ) {
				handleCreate();
			} else {
				handleSave();
			}
			return;
		}
		setShowSavePanel( true );
	}, [ isFetching, presaveChecksEnabled, isNew, handleCreate, handleSave ] );

	const handleSaveConfirm = ( {
		status: chosenStatus,
		presaveChecksEnabled: keepChecks,
	}: {
		status: GateStatus;
		presaveChecksEnabled: boolean;
	} ) => {
		setShowSavePanel( false );
		if ( keepChecks !== presaveChecksEnabled ) {
			setPresaveChecksEnabled( keepChecks );
			window.newspackAudienceContentGates.presave_checks_enabled = keepChecks;
			apiFetch( {
				path: `/newspack/v1/wizard/${ slug }/preferences`,
				method: 'POST',
				data: { presave_checks_enabled: keepChecks },
			} ).catch( () => {
				// Roll back the optimistic update so the UI reflects the persisted value.
				setPresaveChecksEnabled( presaveChecksEnabled );
				window.newspackAudienceContentGates.presave_checks_enabled = presaveChecksEnabled;
				addNotice( {
					message: __( 'The pre-save checks preference could not be saved.', 'newspack-plugin' ),
					type: 'error',
					id: 'content-gate-preferences-error',
				} );
			} );
		}
		if ( isNew ) {
			handleCreate( '', chosenStatus );
		} else {
			handleSave( chosenStatus );
		}
	};

	const updateStatus = useRef< ( _status: GateStatus ) => void >( undefined );
	const handleStatusChange = ( _status: GateStatus ) => {
		if ( isFetching ) {
			return;
		}
		isSaving.current = true;
		resetError();
		resetNotices();
		const prevStatus = gate.status;
		const gateTitle = gate.title;
		const _gate = {
			...gate,
			status: _status,
		};
		wizardApiFetch< Gate >(
			{
				path: `/newspack/v1/wizard/${ slug }/${ gate.id }`,
				method: 'POST',
				data: { gate: _gate },
			},
			{
				onSuccess( data: Gate ) {
					updateGatesData( gatesRef.current.map( g => ( g.id === data.id ? data : g ) ) );
					addNotice( {
						message: sprintf(
							// translators: 1: the gate title, or "Content" if we can't determine the gate title. 2: the gate status.
							__( '%1$s gate %2$s.', 'newspack-plugin' ),
							gateTitle ? `"${ gateTitle }"` : __( 'Content', 'newspack-plugin' ),
							prevStatus === 'publish' ? __( 'disabled', 'newspack-plugin' ) : __( 'enabled', 'newspack-plugin' )
						),
						type: 'success',
						id: 'content-gate-status-changed',
						actions: [ { label: __( 'Undo', 'newspack-plugin' ), onClick: () => updateStatus.current?.( prevStatus ) } ],
					} );
				},
				onFinally: () => {
					isSaving.current = false;
				},
			}
		);
	};
	updateStatus.current = handleStatusChange;

	const handleDelete = useCallback( () => {
		if ( isFetching ) {
			return;
		}
		resetError();
		resetNotices();
		setIsDeleting( true );
		wizardApiFetch(
			{
				path: `/newspack/v1/wizard/${ slug }/${ id }`,
				method: 'DELETE',
			},
			{
				onSuccess() {
					const deletedGate = gatesRef.current.find( g => g.id === id );
					const gateTitle = deletedGate?.title || title;
					const newGates = gatesRef.current.filter( g => g.id !== id );
					updateGatesData( newGates );
					history.push( `/content-gates` );
					addNotice( {
						// translators: %s is the gate title.
						message: sprintf( __( '“%s” gate deleted.', 'newspack-plugin' ), gateTitle ),
						type: 'success',
						id: 'content-gate-deleted',
					} );
				},
				onFinally() {
					setIsDeleting( false );
				},
			}
		);
	}, [ id, title, isFetching ] );

	// Load gate data.
	useEffect( () => {
		if ( isSaving.current || isFetching || isDeleting ) {
			return;
		}
		setHeaderData( {
			backNav: '#/content-gates',
			sectionName: getGateHeading( isNew ? 'add' : 'edit', isNewsletter ),
			subTitle: getGatesSubTitle( isNewsletter ),
		} );
		if ( isNew ) {
			syncedGate.current = null;
			return;
		}
		const matchedGate = gates ? gates.find( g => g.id === id ) : null;
		if ( matchedGate === null || isDeleting || isFetching ) {
			return;
		}
		if ( matchedGate === undefined ) {
			addNotice( {
				// translators: %d is the content gate ID.
				message: sprintf( __( 'Content gate %d not found. Create a new gate?', 'newspack-plugin' ), id ),
				type: 'error',
				id: 'content-gate-not-found',
			} );
			setGate( DEFAULT_GATE );
			setTitle( '' );
			setContentRules( DEFAULT_GATE.content_rules );
			setContentRulesMatch( 'all' );
			setArchiveRules( [] );
			// The editor can stay mounted across this reset, so drop the rules set aside for the
			// previous gate, or choosing specific content would bring them back.
			savedCustomRules.current = DEFAULT_GATE.content_rules;
			savedArchiveRules.current = [];
			setAutoSignup( 'default' );
			setHideLists( false );
			setRegistration( DEFAULT_GATE.registration );
			setCustomAccess( DEFAULT_GATE.custom_access );
			setStatus( defaultGateStatus );
			setContentType( 'all' );
			history.push( `/edit/new/all` );
			return;
		}
		// Copy the stored gate only when it changed. A refused save, a failed status change or
		// delete, and writes to other wizard data in the store all re-run this with the gate as
		// it was, and copying it then would discard the operator's edits.
		const serializedGate = JSON.stringify( matchedGate );
		if ( serializedGate === syncedGate.current ) {
			return;
		}
		syncedGate.current = serializedGate;
		setGate( matchedGate );
		setTitle( matchedGate.title );
		setContentRules( matchedGate.content_rules );
		setContentRulesMatch( matchedGate.content_rules_match || 'all' );
		setArchiveRules( matchedGate.archive_rules ?? [] );
		setAutoSignup( matchedGate.auto_signup ?? 'default' );
		setHideLists( matchedGate.hide_lists ?? false );
		savedCustomRules.current = matchedGate.content_rules;
		savedArchiveRules.current = matchedGate.archive_rules ?? [];
		setRegistration( matchedGate.registration );
		setCustomAccess( matchedGate.custom_access );
		setStatus( matchedGate.status );
		setContentType( getContentTypeFromRules( matchedGate.content_rules, matchedGate.archive_rules ) );
		resetError();
	}, [ gates, id, isDeleting, isFetching, isSaving, isNew ] );

	const archiveOptions = window.newspackAudienceContentGates?.available_archive_rules?.[ POST_TYPE_ARCHIVES_RULE ]?.options ?? [];
	const getIncludedPostTypes = ( rules: GateContentRule[] ): string[] => {
		const rule = rules.find( r => r.slug === 'post_types' );
		return rule && ! rule.exclusion && Array.isArray( rule.value ) ? rule.value : [];
	};
	const includedPostTypes = getIncludedPostTypes( contentRules );
	const showArchivePages = ! isNewsletter && getArchivePageOptions( includedPostTypes, archiveRules ).length > 0;

	// Unticking a post type, or switching the Post types rule to Exclude, drops its archive page
	// too. Switching the rule off drops every archive page the site offers, including one stored
	// without its post type. Values the site doesn't offer right now stay, so they return with their module.
	const handleContentRulesChange = ( rules: GateContentRule[] ) => {
		setContentRules( rules );
		const nextIncluded = getIncludedPostTypes( rules );
		const hadPostTypesRule = contentRules.some( rule => rule.slug === 'post_types' );
		const hasPostTypesRule = rules.some( rule => rule.slug === 'post_types' );
		const dropped = archiveOptions
			.map( option => option.value )
			.filter(
				value => ( ( hadPostTypesRule && ! hasPostTypesRule ) || includedPostTypes.includes( value ) ) && ! nextIncluded.includes( value )
			);
		if ( ! dropped.length ) {
			return;
		}
		const pruned = archiveRules
			.map( rule => ( { ...rule, value: rule.value.filter( v => ! dropped.includes( v ) ) } ) )
			.filter( rule => rule.value.length > 0 );
		if ( JSON.stringify( pruned ) !== JSON.stringify( archiveRules ) ) {
			setArchiveRules( pruned );
		}
	};

	const hasUnusableAgeRule = contentRules.some(
		rule => PUBLISHED_AGE_RULE === rule.slug && ! isUsableAgeDuration( normalizeAgeDuration( rule.value ) )
	);
	// A lists rule with no lists restricts all of them, so it can't be saved from "Choose specific lists".
	const isMissingLists =
		isNewsletter &&
		contentType === 'custom' &&
		! contentRules.some( rule => rule.slug === 'newsletters' && Array.isArray( rule.value ) && rule.value.length > 0 );

	// Set header actions.
	useEffect( () => {
		const actions: HeaderAction[] = [
			{
				type: 'primary',
				label: __( 'Save', 'newspack-plugin' ),
				action: handleSaveButtonClick,
				disabled:
					isFetching ||
					! isDirty ||
					! title ||
					( ! contentRules.length && ! archiveRules.length ) ||
					hasUnusableAgeRule ||
					isMissingLists ||
					( ! registration.active && ! customAccess.active ) ||
					( ! registration.active &&
						! customAccess.access_rules.some( ruleGroup =>
							ruleGroup.some(
								rule =>
									( Array.isArray( rule.value ) && rule.value?.length > 0 ) ||
									( ! Array.isArray( rule.value ) && rule.hasOwnProperty( 'value' ) )
							)
						) ),
			},
		];
		if ( ! isNew ) {
			actions.push( {
				type: 'more',
				label: __( 'Rename', 'newspack-plugin' ),
				action: () => setIsRenaming( true ),
				disabled: isFetching || isRenaming,
			} );
			actions.push( {
				type: 'more',
				label: gate.status === 'publish' ? __( 'Set to Inactive', 'newspack-plugin' ) : __( 'Set to Active', 'newspack-plugin' ),
				action: () => updateStatus.current?.( gate.status === 'publish' ? 'draft' : 'publish' ),
				disabled: isFetching,
			} );
			actions.push( {
				type: 'more',
				label: __( 'Delete', 'newspack-plugin' ),
				action: () => requestDelete( handleDelete ),
				disabled: isFetching,
				destructive: true,
			} );
		}
		actions.push( {
			type: 'more',
			label: __( 'Preferences', 'newspack-plugin' ),
			action: () => setShowPreferences( true ),
			disabled: isFetching,
			separator: ! isNew,
		} );
		setHeaderData( {
			actions,
			badges: isNew ? [] : [ { label: getGateStatus( gate.status ), intent: getGateStatusBadgeIntent( gate.status ) } ],
			sectionTitle: isNew ? getGateHeading( 'add', isNewsletter ) : title || getGateHeading( 'untitled', isNewsletter ),
		} );
	}, [
		contentRules.length,
		customAccess.active,
		gate.id,
		gate.status,
		handleCreate,
		handleSave,
		handleSaveButtonClick,
		hasUnusableAgeRule,
		isDirty,
		isFetching,
		isMissingLists,
		isNew,
		isRenaming,
		presaveChecksEnabled,
		registration.active,
		title,
	] );

	// Update content rules.
	useEffect( () => {
		if ( contentType === 'all' ) {
			savedCustomRules.current = contentRules;
			setContentRules( DEFAULT_GATE.content_rules );
		} else if ( contentType === 'custom' ) {
			setContentRules( savedCustomRules.current );
		}
	}, [ contentType ] );

	// "Restrict all posts" never gates archive pages, so choosing it sets every archive choice
	// aside, including any the site doesn't offer right now, and choosing specific content again
	// restores them. Only a click does this: opening a saved gate leaves its choices as stored.
	const chooseContentType = ( next: 'all' | 'custom' ) => {
		if ( next === contentType ) {
			return;
		}
		if ( next === 'all' ) {
			savedArchiveRules.current = archiveRules;
			setArchiveRules( [] );
		} else {
			setArchiveRules( savedArchiveRules.current );
		}
		setContentType( next );
	};

	// Display API errors as notices.
	useEffect( () => {
		if ( errorMessage ) {
			addNotice( {
				message: errorMessage,
				type: 'error',
				id: 'content-gate-error',
			} );
		}
	}, [ errorMessage ] );

	return (
		<div className="newspack-content-gate__edit">
			{ navBlockDialog }
			{ deleteDialog }
			{ showSavePanel && (
				<SavePanel
					initialStatus={ status }
					presaveChecksEnabled={ presaveChecksEnabled }
					isSaving={ isFetching }
					summary={ getGateSummarySections(
						{
							...gate,
							content_rules: contentRules,
							archive_rules: archiveRules,
							auto_signup: autoSignup,
							hide_lists: hideLists,
							registration,
							custom_access: customAccess,
						},
						isNewsletter,
						siteMeter,
						accessRuleOptions,
						siteAutoSignup
					) }
					onCancel={ () => setShowSavePanel( false ) }
					onConfirm={ handleSaveConfirm }
				/>
			) }
			{ showPreferences && (
				<PreferencesModal
					slug={ slug }
					presaveChecksEnabled={ presaveChecksEnabled }
					defaultGateStatus={ defaultGateStatus }
					onClose={ () => setShowPreferences( false ) }
					onSaved={ ( { presaveChecksEnabled: nextChecks, defaultGateStatus: nextStatus } ) => {
						setPresaveChecksEnabled( nextChecks );
						setDefaultGateStatus( nextStatus );
						window.newspackAudienceContentGates.presave_checks_enabled = nextChecks;
						window.newspackAudienceContentGates.default_gate_status = nextStatus;
						addNotice( {
							message: __( 'Preferences saved.', 'newspack-plugin' ),
							type: 'success',
							id: 'content-gate-preferences-saved',
						} );
					} }
				/>
			) }
			{ ( isNew || isRenaming ) && (
				<>
					<SplitSection.Root>
						<SplitSection.Header
							title={ sprintf(
								// translators: %s is the type of content to restrict.
								__( 'What should we call this %s?', 'newspack-plugin' ),
								isNewsletter ? __( 'premium newsletter', 'newspack-plugin' ) : __( 'gate', 'newspack-plugin' )
							) }
							description={ sprintf(
								// translators: %s is the type of content to restrict.
								__( 'Choose a name to help you find this %s later. It won’t be shown to readers.', 'newspack-plugin' ),
								isNewsletter ? __( 'premium newsletter', 'newspack-plugin' ) : __( 'gate', 'newspack-plugin' )
							) }
						/>
						<SplitSection.Content>
							<TextControl
								label={ sprintf(
									// translators: %s is the type of content to restrict.
									__( '%s name', 'newspack-plugin' ),
									isNewsletter ? __( 'premium newsletter', 'newspack-plugin' ) : __( 'gate', 'newspack-plugin' )
								) }
								placeholder={ sprintf(
									// translators: %s is the type of content to restrict.
									__( 'e.g. %s', 'newspack-plugin' ),
									isNewsletter ? __( 'Premium Lists', 'newspack-plugin' ) : __( 'Premium Articles', 'newspack-plugin' )
								) }
								value={ title }
								onChange={ setTitle }
								hideLabelFromVision
								withMargin={ false }
								__nextHasNoMarginBottom
								__next40pxDefaultSize
							/>
						</SplitSection.Content>
					</SplitSection.Root>
					<Divider alignment="full-width" variant="tertiary" />
				</>
			) }
			<SplitSection.Root>
				<SplitSection.Header
					title={ __( 'What would you like to restrict?', 'newspack-plugin' ) }
					description={ sprintf(
						// translators: 1: the type of content to restrict, 2: content or "lists".
						__( 'Choose whether to restrict all %1$s or select specific %2$s.', 'newspack-plugin' ),
						isNewsletter ? __( 'lists', 'newspack-plugin' ) : __( 'posts', 'newspack-plugin' ),
						isNewsletter ? __( 'lists', 'newspack-plugin' ) : __( 'content', 'newspack-plugin' )
					) }
				/>
				<SplitSection.Content>
					<Stack direction="column" gap="lg">
						<CardSettingsGroup
							title={ sprintf(
								// translators: %s is the type of content to restrict.
								__( 'Restrict all %s', 'newspack-plugin' ),
								isNewsletter ? __( 'lists', 'newspack-plugin' ) : __( 'posts', 'newspack-plugin' )
							) }
							description={ sprintf(
								// translators: %s is the type of content to restrict.
								__( 'All %s on your site will require access.', 'newspack-plugin' ),
								isNewsletter ? __( 'lists', 'newspack-plugin' ) : __( 'posts', 'newspack-plugin' )
							) }
							icon={ isNewsletter ? envelope : postList }
							isActive={ contentType === 'all' }
							onEnable={ () => chooseContentType( 'all' ) }
							onHeaderClick={ () => chooseContentType( 'all' ) }
						/>
						<CardSettingsGroup
							title={ sprintf(
								// translators: %s is the type of content to restrict.
								__( 'Choose specific %s', 'newspack-plugin' ),
								isNewsletter ? __( 'lists', 'newspack-plugin' ) : __( 'content', 'newspack-plugin' )
							) }
							description={ sprintf(
								// translators: %s is the type of content to restrict.
								__( 'Select which %s to restrict using custom rules.', 'newspack-plugin' ),
								isNewsletter ? __( 'lists', 'newspack-plugin' ) : __( 'content', 'newspack-plugin' )
							) }
							icon={ settings }
							isActive={ contentType === 'custom' }
							onEnable={ () => chooseContentType( 'custom' ) }
							onHeaderClick={ () => chooseContentType( 'custom' ) }
						>
							<ContentRules
								rules={ contentRules }
								savedRules={ gate.content_rules }
								onChange={ handleContentRulesChange }
								isNewsletter={ isNewsletter }
								isMissingLists={ isMissingLists }
								postTypesExtra={
									showArchivePages && (
										<ArchivePagesField
											rules={ archiveRules }
											onChange={ setArchiveRules }
											selectedPostTypes={ includedPostTypes }
										/>
									)
								}
							/>
							<CardDivider />
							<MatchLogicToggle
								value={ contentRulesMatch }
								ruleCount={ contentRules.filter( r => r.slug !== 'specific_posts' ).length }
								onChange={ setContentRulesMatch }
							/>
						</CardSettingsGroup>
					</Stack>
				</SplitSection.Content>
			</SplitSection.Root>
			<Divider alignment="full-width" variant="tertiary" />
			<SplitSection.Root>
				<SplitSection.Header
					title={ sprintf(
						// translators: %s is the type of content to restrict.
						__( 'What’s required to access this %s?', 'newspack-plugin' ),
						isNewsletter ? __( 'list', 'newspack-plugin' ) : __( 'content', 'newspack-plugin' )
					) }
					description={ sprintf(
						// translators: 1: the type of content to restrict, 2: the metering description.
						__( 'Choose how readers can unlock this %1$s. Enable registered access, paid access, or both. %2$s', 'newspack-plugin' ),
						isNewsletter ? __( 'list', 'newspack-plugin' ) : __( 'content', 'newspack-plugin' ),
						isNewsletter
							? ''
							: __(
									'Each option can include metering to give readers limited free access before the restriction applies.',
									'newspack-plugin'
							  )
					) }
				/>
				<SplitSection.Content>
					<Stack direction="column" gap="lg">
						{ ! isNewsletter && (
							<CardSettingsGroup
								actionType="toggle"
								title={ __( 'Registered Access', 'newspack-plugin' ) }
								description={ sprintf(
									// translators: %s is the type of content to restrict.
									__( 'Readers must log in to view %s.', 'newspack-plugin' ),
									isNewsletter ? __( 'these lists', 'newspack-plugin' ) : __( 'this content', 'newspack-plugin' )
								) }
								headerAction={
									registration?.active
										? {
												label: __( 'Edit layout', 'newspack-plugin' ),
												href: ! isNew ? getEditGateLayoutUrl( gate.id, 'registration' ) : undefined,
												onClick: isNew ? () => handleCreate( 'registration' ) : undefined,
												// On a new gate this saves first, so it waits for a usable age rule like Save does.
												disabled: isNew && hasUnusableAgeRule,
												icon: pencil,
										  }
										: undefined
								}
								icon={ commentAuthorAvatar }
								isActive={ registration?.active }
								onEnable={ () => setRegistration( { ...registration, active: ! registration.active } ) }
							>
								<Registration
									registration={ registration }
									onChange={ setRegistration }
									isNewsletter={ isNewsletter }
									siteMeter={ siteMeter }
								/>
							</CardSettingsGroup>
						) }
						<CardSettingsGroup
							actionType="toggle"
							title={ __( 'Paid Access', 'newspack-plugin' ) }
							description={ __( 'Readers must meet at least one condition to gain access.', 'newspack-plugin' ) }
							headerAction={
								customAccess?.active && ! isNewsletter
									? {
											label: __( 'Edit layout', 'newspack-plugin' ),
											href: ! isNew ? getEditGateLayoutUrl( gate.id, 'custom_access' ) : undefined,
											onClick: isNew ? () => handleCreate( 'custom_access' ) : undefined,
											// On a new gate this saves first, so it waits for a usable age rule like Save does.
											disabled: isNew && hasUnusableAgeRule,
											icon: pencil,
									  }
									: undefined
							}
							icon={ currencyDollar }
							isActive={ customAccess?.active }
							onEnable={ () => setCustomAccess( { ...customAccess, active: ! customAccess.active } ) }
						>
							<CustomAccess
								customAccess={ customAccess }
								onChange={ setCustomAccess }
								isNewsletter={ isNewsletter }
								siteMeter={ siteMeter }
								governsSignedOut={ ! registration.active }
							/>
						</CardSettingsGroup>
					</Stack>
				</SplitSection.Content>
			</SplitSection.Root>
			{ isNewsletter && customAccess?.active && (
				<>
					<Divider alignment="full-width" variant="tertiary" />
					<SplitSection.Root>
						<SplitSection.Header
							title={ __( 'How should readers join these lists?', 'newspack-plugin' ) }
							description={ __(
								'Choose whether readers are added automatically when they gain access, and whether they can see these lists.',
								'newspack-plugin'
							) }
						/>
						<SplitSection.Content>
							<CardSettingsGroup
								title={ __( 'Sign-up and visibility', 'newspack-plugin' ) }
								description={ __( 'How readers are added to these lists, and where the lists appear.', 'newspack-plugin' ) }
								icon={ bell }
								isActive
							>
								<NewsletterSettings
									autoSignup={ autoSignup }
									hideLists={ hideLists }
									siteAutoSignup={ siteAutoSignup }
									onChange={ ( { auto_signup, hide_lists } ) => {
										if ( auto_signup !== undefined ) {
											setAutoSignup( auto_signup );
										}
										if ( hide_lists !== undefined ) {
											setHideLists( hide_lists );
										}
									} }
								/>
							</CardSettingsGroup>
						</SplitSection.Content>
					</SplitSection.Root>
				</>
			) }
		</div>
	);
};
export default Edit;
