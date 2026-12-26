/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import { CheckboxControl, Notice, SelectControl, ToggleControl } from '@wordpress/components';
import { useDispatch } from '@wordpress/data';
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { Badge, Stack } from '@wordpress/ui';

/**
 * Internal dependencies
 */
import { CollapsibleGroup, Divider, SplitSection, useUnsavedChangesDialog } from '../../../../../packages/components/src';
import { WIZARD_STORE_NAMESPACE } from '../../../../../packages/components/src/wizard/store';
import WizardsTab from '../../../wizards-tab';
import { SettingsField, settingsFieldRenders, toBool } from './settings-field';
import { WebhookEndpoints } from './webhook-endpoints';
import type {
	IntegrationsSettings,
	IntegrationPendingChanges,
	IntegrationSettingsField,
	IntegrationFieldValue,
	IntegrationIncomingFieldOption,
	IntegrationGroupedOptions,
} from './constants';

import './configure-view.scss';

type OperatorOption = { label: string; value: string };

type OperatorMap = Record< string, string >;

type ConfigureViewProps = {
	integrations: IntegrationsSettings;
	loading: boolean;
	inFlightChanges?: IntegrationPendingChanges;
	saving: Record< string, boolean >;
	onSave: ( integrationId: string, changes: Record< string, IntegrationFieldValue > ) => Promise< unknown >;
	onDiscardChanges?: ( integrationId: string ) => void;
	match?: { params?: { integrationId?: string } };
};

/**
 * Build the operator dropdown options for an incoming metadata field.
 *
 * Options are primarily driven by the field's `value_type`, which the
 * integration declares (e.g. a date field offers a date range and exact
 * text, but not the "Number" range operator).
 * The built-in ESP integration maps its provider field types onto these
 * value_types (number/date/datetime/select/multiselect), so those fields
 * hit the typed cases above. A field left as a plain `string` (or an
 * unrecognized value_type) falls back to the has-options heuristic:
 * enumerated fields (those the ESP returns with a fixed option set) can be
 * matched against a single value or any of several; free-form fields are
 * matched as text or as a numeric range.
 *
 * @param field              The incoming field option object.
 * @param [field.value_type] The field's declared value type.
 * @param field.has_options  Whether the field is enumerated.
 * @return Operator options for a SelectControl.
 */
export const operatorOptionsForField = ( field?: IntegrationIncomingFieldOption ): OperatorOption[] => {
	switch ( field?.value_type ) {
		case 'number':
			return [ { label: __( 'Number', 'newspack-plugin' ), value: 'range' } ];
		case 'date':
		case 'datetime':
			return [
				{ label: __( 'Date range', 'newspack-plugin' ), value: 'date_range' },
				{ label: __( 'Text', 'newspack-plugin' ), value: 'default' },
			];
		case 'multiselect':
			return [ { label: __( 'Multiple values', 'newspack-plugin' ), value: 'list__in' } ];
		case 'select':
			return [
				{ label: __( 'Single value', 'newspack-plugin' ), value: 'default' },
				{ label: __( 'Multiple values', 'newspack-plugin' ), value: 'list__in' },
			];
		case 'boolean':
			// A boolean can't be range- or list-matched, so exact match is the only
			// operator offered. The Yes/No segment criterion Promoted_Fields builds
			// for a boolean uses its own matcher, where Campaigns has one, rather
			// than this operator.
			return [ { label: __( 'Text', 'newspack-plugin' ), value: 'default' } ];
		default:
			// 'string' / unknown: fall back to the options-presence heuristic.
			return field?.has_options
				? [
						{ label: __( 'Single value', 'newspack-plugin' ), value: 'default' },
						{ label: __( 'Multiple values', 'newspack-plugin' ), value: 'list__in' },
				  ]
				: [
						{ label: __( 'Text', 'newspack-plugin' ), value: 'default' },
						{ label: __( 'Number', 'newspack-plugin' ), value: 'range' },
				  ];
	}
};

/**
 * The operator to fall back to when a stored one isn't offered for the field's
 * current value_type. Exact matching wins whenever it is on offer: the first
 * option can be an operator with side effects (date_range makes the pull
 * rewrite stored reader values), and neither a repair folded into an unrelated
 * save nor a rendered control may opt the publisher into one. Shared by the
 * save-time repair and the rendered select so the row always shows what the
 * next save will store.
 *
 * @param options The operator options on offer.
 * @return The fallback operator value.
 */
export const fallbackOperator = ( options: OperatorOption[] ): string | undefined =>
	options.some( o => 'default' === o.value ) ? 'default' : options[ 0 ]?.value;

/**
 * Toggle an incoming field in or out of the enabled operator map.
 *
 * Enabling a field seeds it with the field's own default matching function
 * (falling back to `default`); disabling removes the key entirely.
 *
 * @param currentMap                 The current { key => operator } map.
 * @param option                     The field option object.
 * @param option.value               The field key.
 * @param [option.matching_function] The field's default operator.
 * @param checked                    Whether the field is now enabled.
 * @return The next { key => operator } map.
 */
export const toggleField = ( currentMap: OperatorMap | undefined, option: IntegrationIncomingFieldOption, checked: boolean ): OperatorMap => {
	const next = { ...( currentMap || {} ) };
	if ( checked ) {
		next[ option.value ] = option.matching_function || 'default';
	} else {
		delete next[ option.value ];
	}
	return next;
};

/**
 * Reconcile stored operators against each field's declared `value_type`.
 *
 * A field enabled before its integration declared a `value_type` keeps whatever
 * operator was stored then (typically `default`), which may no longer be offered
 * for that type. The row already *displays* the first valid option, but when
 * that's the only option the SelectControl can never fire `onChange` to persist
 * it — leaving the label ('Number') disagreeing with the effective operator
 * ('default'/exact match). Folding the repair into the next save keeps the two
 * in step without arming the unsaved-changes guard on mere page load.
 *
 * Only enabled fields (keys present in the map) are touched.
 *
 * @param currentMap The stored { key => operator } map.
 * @param options    The inbound field's option objects.
 * @return The reconciled map, or `currentMap` itself when nothing changed.
 */
export const reconcileOperators = ( currentMap: OperatorMap | undefined, options?: IntegrationIncomingFieldOption[] ): OperatorMap => {
	const map = currentMap || {};
	const next = { ...map };
	let changed = false;
	( options || [] ).forEach( option => {
		const key = option?.value;
		if ( ! key || ! Object.prototype.hasOwnProperty.call( map, key ) ) {
			return;
		}
		const valid = operatorOptionsForField( option );
		if ( valid.some( o => o.value === map[ key ] ) ) {
			return;
		}
		// See fallbackOperator() for why exact matching wins — mirroring how the
		// stored-schema overlay pins a legacy entry to exact matching.
		const fallback = fallbackOperator( valid );
		if ( undefined !== fallback && fallback !== map[ key ] ) {
			next[ key ] = fallback;
			changed = true;
		}
	} );
	return changed ? next : map;
};

// Push-pipeline settings that render inside the Outbound section: the metadata
// prefix is only read on push paths (prepare_contact()) and account-deletion
// sync travels the push pipeline (see get_account_deletion_fields() /
// get_metadata_fields() in class-integration.php), so they belong with — and
// pause with — outbound sync.
const OUTBOUND_SETTINGS_KEYS = [ 'metadata_prefix', 'sync_account_deletion', 'account_deletion_handling' ];

// What happens to a reader a webhook creates (see get_webhook_fields() in
// class-integration.php). These render inside the Webhooks section, below the
// endpoints whose requests they apply to.
const WEBHOOK_SETTINGS_KEYS = [ 'webhook_reader_email_enabled', 'webhook_reader_email_template' ];

// True for a plain `{ key => value }` map (the shape `incoming_metadata_fields`
// uses), excluding arrays and null so those keep their own comparison branches.
const isMap = ( value: unknown ): value is Record< string, unknown > => null !== value && 'object' === typeof value && ! Array.isArray( value );

// Compare two field values for equivalence. Field values are scalars
// (string/boolean), arrays of strings (metadata/checkbox lists), or a
// `{ key => operator }` map (incoming metadata fields). The backend can
// round-trip these unfaithfully — metadata arrays come back in canonical order
// (`array_intersect`), and booleans as `'1'`/`''` — so arrays are compared as
// sets, booleans are coerced, and maps are compared key-by-key, else a saved
// field would stay stuck "dirty". Maps need their own branch because reference
// equality would report a net-zero edit (toggle a field on then off, or change
// an operator and change it back) as pending, keeping the Save action and the
// unsaved-changes guard armed for semantically-unchanged settings.
const valuesMatch = ( a: unknown, b: unknown ): boolean => {
	if ( Array.isArray( a ) && Array.isArray( b ) ) {
		return a.length === b.length && a.every( value => b.includes( value ) );
	}
	if ( typeof a === 'boolean' || typeof b === 'boolean' ) {
		return toBool( a ) === toBool( b );
	}
	if ( isMap( a ) && isMap( b ) ) {
		const keys = Object.keys( a );
		return (
			keys.length === Object.keys( b ).length && keys.every( key => Object.prototype.hasOwnProperty.call( b, key ) && a[ key ] === b[ key ] )
		);
	}
	return a === b;
};

// Remount the inner view when the integration id changes so the local draft is
// per-integration. Switching integrations (same Route, new params) and leaving
// the view both reset the draft structurally — no unmount cleanup effect needed.
export const ConfigureView = ( props: ConfigureViewProps ) => <ConfigureViewInner key={ props.match?.params?.integrationId } { ...props } />;

const ConfigureViewInner = ( { integrations, loading, inFlightChanges, saving, onSave, onDiscardChanges, match }: ConfigureViewProps ) => {
	const { setHeaderData } = useDispatch( WIZARD_STORE_NAMESPACE );

	const integrationId = match?.params?.integrationId as string;
	const integration = integrations[ integrationId ];

	// The live draft is local to the view. Seeded from the request layer's retry
	// buffer so returning to an integration whose last save failed re-shows the
	// unsaved edit. Dies at unmount — that is the discard.
	const [ draft, setDraft ] = useState< Record< string, IntegrationFieldValue > >( () => inFlightChanges?.[ integrationId ] || {} );

	// Header Save action is registered once per hasPending/saving transition, so
	// its closure reads the latest draft through a ref rather than a stale copy.
	const draftRef = useRef( draft );
	draftRef.current = draft;

	// Diff against saved values, not key presence, so a revert disarms the guard.
	const hasPending = useMemo( () => {
		const keys = Object.keys( draft );
		if ( keys.length === 0 ) {
			return false;
		}
		const settings = integration?.settings;
		if ( ! settings ) {
			return true;
		}
		return keys.some( key => {
			const field = settings.find( f => f.key === key );
			return ! field || ! valuesMatch( field.value, draft[ key ] );
		} );
	}, [ draft, integration?.settings ] );
	const integrationSaving = saving[ integrationId ];

	const { confirmDialog: navBlockDialog } = useUnsavedChangesDialog( {
		when: hasPending && ! integrationSaving && !! integration,
	} );

	const handleFieldChange = ( fieldKey: string, value: IntegrationFieldValue ) => {
		setDraft( prev => ( { ...prev, [ fieldKey ]: value } ) );
	};

	// Split settings into groups. The per-direction enable toggles are pulled
	// out of the generic Settings group so they render inside their section, and
	// the push-pipeline settings (metadata prefix, account-deletion sync) render
	// inside the Outbound section they act on.
	const { settingsFields, outboundSettingsFields, inboundField, outboundField, inboundToggleField, outboundToggleField } = useMemo< {
		settingsFields: IntegrationSettingsField[];
		outboundSettingsFields: IntegrationSettingsField[];
		inboundField: IntegrationSettingsField | null;
		outboundField: IntegrationSettingsField | null;
		inboundToggleField: IntegrationSettingsField | null;
		outboundToggleField: IntegrationSettingsField | null;
	} >( () => {
		const empty = {
			settingsFields: [] as IntegrationSettingsField[],
			outboundSettingsFields: [] as IntegrationSettingsField[],
			inboundField: null as IntegrationSettingsField | null,
			outboundField: null as IntegrationSettingsField | null,
			inboundToggleField: null as IntegrationSettingsField | null,
			outboundToggleField: null as IntegrationSettingsField | null,
		};
		if ( ! integration?.settings ) {
			return empty;
		}
		const groups = { ...empty, settingsFields: [] as IntegrationSettingsField[], outboundSettingsFields: [] as IntegrationSettingsField[] };
		// Without endpoints there is no Webhooks section for its settings to sit in.
		const hasWebhooksSection = ( integration.webhooks?.length ?? 0 ) > 0;
		for ( const field of integration.settings ) {
			if ( field.key === 'incoming_metadata_fields' ) {
				groups.inboundField = field;
			} else if ( field.key === 'outgoing_metadata_fields' ) {
				groups.outboundField = field;
			} else if ( field.key === 'incoming_sync_enabled' ) {
				groups.inboundToggleField = field;
			} else if ( field.key === 'outgoing_sync_enabled' ) {
				groups.outboundToggleField = field;
			} else if ( OUTBOUND_SETTINGS_KEYS.includes( field.key ) ) {
				groups.outboundSettingsFields.push( field );
			} else if ( hasWebhooksSection && WEBHOOK_SETTINGS_KEYS.includes( field.key ) ) {
				// Rendered in the Webhooks section; see visibleWebhookSettingsFields.
				continue;
			} else {
				groups.settingsFields.push( field );
			}
		}
		// A toggle renders only inside its direction section; when the section
		// has no other content there is no section at all, so fall the toggle
		// through to the generic Settings group instead of shipping a field the
		// view can neither display nor edit.
		if ( groups.inboundToggleField && ! groups.inboundField ) {
			groups.settingsFields.push( groups.inboundToggleField );
			groups.inboundToggleField = null;
		}
		if ( groups.outboundToggleField && ! groups.outboundField && ! groups.outboundSettingsFields.length ) {
			groups.settingsFields.push( groups.outboundToggleField );
			groups.outboundToggleField = null;
		}
		return groups;
	}, [ integration?.settings, integration?.webhooks ] );

	// Save submits the draft plus, when it needs repair, a reconciled inbound
	// operator map (see reconcileOperators). Read through a ref for the same reason
	// the draft is: the Save action closure is only re-registered on a
	// hasPending/saving transition. Piggybacking on a save the user already asked
	// for avoids both a write-on-load and a guard armed by settings nobody touched.
	const buildSavePayloadRef = useRef< ( () => Record< string, IntegrationFieldValue > ) | null >( null );
	buildSavePayloadRef.current = () => {
		const payload = { ...draftRef.current };
		if ( ! inboundField ) {
			return payload;
		}
		const currentMap = ( inboundField.key in payload ? payload[ inboundField.key ] : inboundField.value ) || {};
		if ( ! isMap( currentMap ) ) {
			return payload;
		}
		const reconciled = reconcileOperators( currentMap as OperatorMap, inboundField.options as IntegrationIncomingFieldOption[] | undefined );
		if ( reconciled !== currentMap ) {
			payload[ inboundField.key ] = reconciled;
		}
		return payload;
	};

	// The parent clears the retry buffer on save success; drop submitted keys not
	// re-edited since. Matching the submitted value (not the server's) survives
	// backend normalization (`'' → 'NP_'`, `'5' → 5`) that equality would misread.
	const lastInFlightRef = useRef( inFlightChanges?.[ integrationId ] );
	useEffect( () => {
		const submitted = lastInFlightRef.current;
		const current = inFlightChanges?.[ integrationId ];
		lastInFlightRef.current = current;
		if ( ! submitted || current ) {
			return;
		}
		setDraft( prev => {
			const keys = Object.keys( prev );
			let changed = false;
			const next: Record< string, IntegrationFieldValue > = {};
			for ( const key of keys ) {
				if ( key in submitted && valuesMatch( submitted[ key ], prev[ key ] ) ) {
					changed = true;
					continue;
				}
				next[ key ] = prev[ key ];
			}
			return changed ? next : prev;
		} );
	}, [ inFlightChanges, integrationId ] );

	// Clear the retry buffer once a reverted draft is clean, else it re-seeds the
	// stale failed edit on the next visit.
	useEffect( () => {
		if ( ! hasPending && ! integrationSaving && inFlightChanges?.[ integrationId ] ) {
			onDiscardChanges?.( integrationId );
		}
	}, [ hasPending, integrationSaving, inFlightChanges, integrationId, onDiscardChanges ] );

	// Set the static header data (name/title/description) only when the
	// integration identity changes. Avoids per-keystroke churn from
	// hasPending/saving updates feeding through SET_HEADER_DATA.
	useEffect( () => {
		if ( ! integration ) {
			return;
		}
		setHeaderData( {
			sectionName: integration.name,
			sectionTitle: integration.name,
			sectionDescription: integration.description,
		} );
	}, [ integration?.id, integration?.name, integration?.description, setHeaderData ] );

	// Update only the header actions when save state changes. The action reads
	// the draft ref so it always submits the latest edit.
	useEffect( () => {
		if ( ! integration ) {
			return;
		}
		setHeaderData( {
			actions: [
				{
					type: 'primary',
					label: __( 'Save', 'newspack-plugin' ),
					action: () => {
						// The draft clears via the reconcile effect once the parent
						// reflects the saved values; on failure the draft is retained.
						onSave( integrationId, ( buildSavePayloadRef.current as () => Record< string, IntegrationFieldValue > )() ).catch( () => {} );
					},
					disabled: ! hasPending || integrationSaving,
				},
			],
		} );
	}, [ integration?.id, hasPending, integrationSaving, integrationId, onSave, setHeaderData ] );

	// Reset header data when navigating to a missing integration so the
	// previous integration's name/actions don't linger in the breadcrumb.
	const wasIntegrationMissing = useRef( false );
	useEffect( () => {
		const isMissing = ! loading && ! integration;
		if ( isMissing && ! wasIntegrationMissing.current ) {
			setHeaderData( {
				sectionName: '',
				sectionTitle: '',
				sectionDescription: '',
				actions: [],
			} );
		}
		wasIntegrationMissing.current = isMissing;
	}, [ loading, integration, setHeaderData ] );

	if ( ! loading && ! integration ) {
		return (
			<WizardsTab title={ __( 'Integration not found', 'newspack-plugin' ) }>
				<p>{ __( 'The requested integration could not be found.', 'newspack-plugin' ) }</p>
			</WizardsTab>
		);
	}

	if ( ! integration ) {
		return <WizardsTab isFetching={ loading }>{ null }</WizardsTab>;
	}

	const getFieldValue = ( field: IntegrationSettingsField ): IntegrationFieldValue | undefined => {
		if ( field.key in draft ) {
			return draft[ field.key ];
		}
		return field.value;
	};

	const handleCheckboxListChange = ( fieldKey: string, currentValue: IntegrationFieldValue | undefined, optionName: string, checked: boolean ) => {
		const selected = Array.isArray( currentValue ) ? currentValue : [];
		const newValue = checked ? [ ...selected, optionName ] : selected.filter( f => f !== optionName );
		handleFieldChange( fieldKey, newValue );
	};

	const fieldIsVisible = ( field: IntegrationSettingsField ): boolean => {
		if ( ! field.condition || typeof field.condition !== 'object' ) {
			return true;
		}
		// Condition refs may point at a field in any group (e.g. the deletion
		// handling's ref lives in the Outbound group), so search the full payload.
		const ref = ( integration?.settings || [] ).find( f => f.key === field.condition?.field );
		if ( ! ref ) {
			return true;
		}
		const refValue = getFieldValue( ref );
		// For boolean conditions, coerce both sides so a string-typed option value
		// (`'1'`/`'0'`/`''`) still matches — strict equality would otherwise hide
		// dependent fields until the parent is re-saved.
		if ( typeof field.condition.equals === 'boolean' ) {
			return toBool( refValue ) === field.condition.equals;
		}
		return refValue === field.condition.equals;
	};

	// A direction is considered enabled when its toggle field is absent (an
	// integration payload predating the toggles) or its live value is truthy.
	// Disabling hides the field pickers but leaves the stored selections
	// untouched, so re-enabling restores them.
	const inboundEnabled = ! inboundToggleField || toBool( getFieldValue( inboundToggleField ) );
	const outboundEnabled = ! outboundToggleField || toBool( getFieldValue( outboundToggleField ) );

	// Counting declarations would print a section heading above a column whose
	// every field turned out to render nothing.
	const fieldIsRendered = ( field: IntegrationSettingsField ) => fieldIsVisible( field ) && settingsFieldRenders( field );

	const visibleSettingsFields = settingsFields.filter( fieldIsRendered );
	const visibleOutboundSettingsFields = outboundSettingsFields.filter( fieldIsRendered );
	const inboundOptions = ( inboundField?.options || [] ) as IntegrationIncomingFieldOption[];
	const outboundGroups: IntegrationGroupedOptions[] = outboundField?.grouped_options || [];
	const webhooks = integration.webhooks || [];
	const visibleWebhookSettingsFields = webhooks.length
		? ( integration.settings || [] ).filter( field => WEBHOOK_SETTINGS_KEYS.includes( field.key ) && fieldIsRendered( field ) )
		: [];
	const showsInbound = !! inboundField && ( inboundOptions.length > 0 || !! inboundToggleField );
	const showsOutbound = outboundGroups.length > 0 || visibleOutboundSettingsFields.length > 0 || !! outboundToggleField;
	// Webhooks can be the only section, and then nothing is there to divide it from.
	const hasSectionAbove = visibleSettingsFields.length > 0 || showsInbound || showsOutbound;

	// The divider separates the toggle from the section content below it, so it
	// only renders when there is content to divide: the caller passes false for a
	// paused direction or an empty section.
	const renderSectionToggle = ( toggleSetting: IntegrationSettingsField | null, showDivider: boolean ) =>
		toggleSetting && (
			<>
				<ToggleControl
					label={ toggleSetting.label }
					help={ toggleSetting.description }
					checked={ toBool( getFieldValue( toggleSetting ) ) }
					onChange={ checked => handleFieldChange( toggleSetting.key, checked ) }
					__nextHasNoMarginBottom
				/>
				{ showDivider && <Divider variant="tertiary" marginTop={ 0 } marginBottom={ 0 } /> }
			</>
		);

	return (
		<>
			{ navBlockDialog }
			<div className="newspack-configure-view">
				{ /* Section 1: Settings */ }
				{ visibleSettingsFields.length > 0 && (
					<SplitSection.Root>
						<SplitSection.Header title={ __( 'Settings', 'newspack-plugin' ) } />
						<SplitSection.Content>
							{ visibleSettingsFields.map( field => (
								<SettingsField
									key={ field.key }
									field={ field }
									value={ getFieldValue( field ) }
									onChange={ val => handleFieldChange( field.key, val ) }
								/>
							) ) }
						</SplitSection.Content>
					</SplitSection.Root>
				) }

				{ /* Section 2: Inbound */ }
				{ inboundField && showsInbound && (
					<>
						<Divider alignment="full-width" variant="tertiary" />
						<SplitSection.Root>
							<SplitSection.Header title={ __( 'Inbound', 'newspack-plugin' ) } />
							<SplitSection.Content>
								{ renderSectionToggle( inboundToggleField, inboundEnabled && inboundOptions.length > 0 ) }
								{ inboundEnabled && inboundOptions.length > 0 && (
									<Stack direction="column" gap="sm">
										{ inboundOptions.map( option => {
											// Options are always { value, label, matching_function, has_options } objects
											// for this field (see class-integration.php:get_settings_config()).
											const optionValue = option.value;
											const optionLabel = option.label || option.value;
											// The stored value for this field is a { key => operator } map, not an array:
											// a key present means enabled, and its value is the chosen matching operator.
											const currentMap = ( getFieldValue( inboundField ) || {} ) as OperatorMap;
											const checked = Object.prototype.hasOwnProperty.call( currentMap, optionValue );
											const operatorOptions = operatorOptionsForField( option );
											// If the stored operator isn't among the options offered for this field's
											// current value_type (e.g. a field enabled before it declared a type),
											// show the same fallback the save-time repair will store — displaying one
											// operator while the next save writes another would contradict the
											// publisher, and would make the shown option unselectable (choosing what
											// is already displayed fires no onChange).
											const selectedOperator = operatorOptions.some( o => o.value === currentMap[ optionValue ] )
												? currentMap[ optionValue ]
												: fallbackOperator( operatorOptions );
											return (
												<div className="newspack-configure-view__inbound-field" key={ optionValue }>
													<CheckboxControl
														className="newspack-checkbox-control"
														label={ optionLabel }
														checked={ checked }
														onChange={ isChecked =>
															handleFieldChange( inboundField.key, toggleField( currentMap, option, isChecked ) )
														}
														__nextHasNoMarginBottom
													/>
													{ checked && (
														<SelectControl
															className="newspack-configure-view__inbound-operator"
															label={ sprintf(
																/* translators: %s: name of the metadata field being segmented on. */
																__( 'Segment %s as', 'newspack-plugin' ),
																optionLabel
															) }
															hideLabelFromVision
															value={ selectedOperator }
															options={ operatorOptions }
															onChange={ operator =>
																handleFieldChange( inboundField.key, {
																	...currentMap,
																	[ optionValue ]: operator,
																} )
															}
															__next40pxDefaultSize
															__nextHasNoMarginBottom
														/>
													) }
													{ checked && option.is_access_rule && (
														<Notice status="warning" isDismissible={ false } spokenMessage="">
															{ __(
																'Content gates can use this field. If readers can edit it in the email provider’s subscription preferences, it shouldn’t decide who sees content.',
																'newspack-plugin'
															) }
														</Notice>
													) }
												</div>
											);
										} ) }
									</Stack>
								) }
							</SplitSection.Content>
						</SplitSection.Root>
					</>
				) }

				{ /* Section 3: Outbound */ }
				{ showsOutbound && (
					<>
						<Divider alignment="full-width" variant="tertiary" />
						<SplitSection.Root>
							<SplitSection.Header title={ __( 'Outbound', 'newspack-plugin' ) } />
							<SplitSection.Content>
								{ renderSectionToggle(
									outboundToggleField,
									outboundEnabled && ( visibleOutboundSettingsFields.length > 0 || outboundGroups.length > 0 )
								) }
								{ outboundEnabled &&
									visibleOutboundSettingsFields.map( field => (
										<SettingsField
											key={ field.key }
											field={ field }
											value={ getFieldValue( field ) }
											onChange={ val => handleFieldChange( field.key, val ) }
										/>
									) ) }
								{ outboundEnabled && outboundGroups.length > 0 && visibleOutboundSettingsFields.length > 0 && (
									<Divider data-testid="group-divider" variant="tertiary" marginTop={ 0 } marginBottom={ 0 } />
								) }
								{ outboundEnabled && outboundGroups.length > 0 && (
									<CollapsibleGroup hideSingleTitle titleLevel={ 3 }>
										{ outboundGroups.map( ( group, index ) => {
											const currentValue = getFieldValue( outboundField as IntegrationSettingsField );
											const selected = Array.isArray( currentValue ) ? currentValue : [];
											return (
												<CollapsibleGroup.Item
													key={ `${ index }-${ group.section }` }
													title={ group.section }
													defaultOpen={ index === 0 }
												>
													<Stack direction="column" gap="sm">
														{ group.fields.map( fieldName => {
															const details = group.field_details?.[ fieldName ];
															const isNew = 'new' === details?.status || 'updated' === details?.status;
															return (
																<div className="newspack-outbound-field-row" key={ fieldName }>
																	<CheckboxControl
																		className="newspack-outbound-field-row__checkbox"
																		label={ fieldName }
																		help={ details?.description || undefined }
																		checked={ selected.includes( fieldName ) }
																		onChange={ checked =>
																			handleCheckboxListChange(
																				( outboundField as IntegrationSettingsField ).key,
																				currentValue,
																				fieldName,
																				checked
																			)
																		}
																		__nextHasNoMarginBottom
																	/>
																	{ isNew && (
																		<span className="newspack-outbound-field-row__badges">
																			<Badge intent="stable">{ __( 'New', 'newspack-plugin' ) }</Badge>
																		</span>
																	) }
																</div>
															);
														} ) }
													</Stack>
												</CollapsibleGroup.Item>
											);
										} ) }
									</CollapsibleGroup>
								) }
							</SplitSection.Content>
						</SplitSection.Root>
					</>
				) }

				{ /* Section 4: Webhooks */ }
				{ webhooks.length > 0 && (
					<>
						{ hasSectionAbove && <Divider alignment="full-width" variant="tertiary" /> }
						<SplitSection.Root>
							<SplitSection.Header
								title={ __( 'Webhooks', 'newspack-plugin' ) }
								description={ __(
									'Add these URLs to the platform’s webhook settings so it can tell this site when a contact changes.',
									'newspack-plugin'
								) }
							/>
							<SplitSection.Content>
								<WebhookEndpoints integrationId={ integrationId } endpoints={ webhooks } />
								{ visibleWebhookSettingsFields.length > 0 && (
									<>
										<Divider data-testid="webhook-settings-divider" variant="tertiary" marginTop={ 0 } marginBottom={ 0 } />
										{ visibleWebhookSettingsFields.map( field => (
											<SettingsField
												key={ field.key }
												field={ field }
												value={ getFieldValue( field ) }
												onChange={ val => handleFieldChange( field.key, val ) }
											/>
										) ) }
									</>
								) }
							</SplitSection.Content>
						</SplitSection.Root>
					</>
				) }
			</div>
		</>
	);
};
