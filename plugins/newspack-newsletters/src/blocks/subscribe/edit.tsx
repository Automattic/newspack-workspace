/* globals newspack_newsletters_blocks */
/* eslint-disable jsx-a11y/label-has-for, jsx-a11y/label-has-associated-control */
/**
 * External dependencies.
 */
import classnames from 'classnames';
import type { CSSProperties } from 'react';
// Imported by path, not from the package root: the root pulls the whole
// component library and its global `:root` styles into every editor screen.
import ReorderModal from 'newspack-components/dist/esm/reorder-modal';

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Fragment, useState, useEffect, useMemo, useCallback } from '@wordpress/element';
import {
	BaseControl,
	TextControl,
	ToggleControl,
	CheckboxControl,
	PanelBody,
	Notice,
	Spinner,
	Button,
	SelectControl,
	__experimentalToggleGroupControl as ToggleGroupControl, // eslint-disable-line @wordpress/no-unsafe-wp-apis
	__experimentalToggleGroupControlOption as ToggleGroupControlOption, // eslint-disable-line @wordpress/no-unsafe-wp-apis
	__experimentalVStack as VStack, // eslint-disable-line @wordpress/no-unsafe-wp-apis
} from '@wordpress/components';
import { useBlockProps, InspectorControls, RichText, PanelColorSettings, getColorObjectByColorValue } from '@wordpress/block-editor';
import { select } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { getListColumns, hasGatedLists, isListGated, listsToKeep, syncListOrder, usesSiteButtonStyle } from './utils';
import './editor.scss';

/**
 * The Subscribe block's attributes. The text and toggle members carry block.json
 * defaults, so they are always present; `backgroundColor`/`textColor` are nullable
 * (no default) and the label/URL members default to empty and are read with `|| ''`.
 */
interface SubscribeAttributes {
	displayInputLabels: boolean;
	placeholder: string;
	emailLabel: string;
	displayNameField: boolean;
	displayLastNameField: boolean;
	namePlaceholder: string;
	nameLabel: string;
	lastNamePlaceholder: string;
	lastNameLabel: string;
	label: string;
	successMessage: string;
	afterSuccessBehavior: string;
	afterSuccessButtonLabel?: string;
	afterSuccessURL?: string;
	lists: string[];
	listsPosition: string;
	listColumns: number;
	listsCheckboxes: Record< string, boolean >;
	displayDescription: boolean;
	displayListDetails: boolean;
	showSelectAll: boolean;
	showSelectedCount: boolean;
	showPremium: boolean;
	showPremiumLabel: string;
	className?: string;
	mailchimpDoubleOptIn: boolean;
	textColor?: string;
	backgroundColor?: string;
	backgroundColorName?: string;
	textColorName?: string;
}

interface SubscribeEditProps {
	setAttributes: ( attributes: Partial< SubscribeAttributes > ) => void;
	attributes: SubscribeAttributes;
}

/** A single list's config, as returned by the lists_config REST endpoint. */
interface ListConfigEntry {
	title?: string;
	description?: string;
	category?: string;
	frequency?: string;
	[ key: string ]: unknown;
}
type ListConfig = Record< string, ListConfigEntry >;

const getListCheckboxId = ( listId: string ) => {
	return 'newspack-newsletters-list-checkbox-' + listId;
};

const settingsUrl = newspack_newsletters_blocks.settings_url;

// Access gates per list, keyed by list ID. Empty unless something restricts lists.
const listGates = newspack_newsletters_blocks.list_gates || {};

/**
 * A list's description, with its line breaks kept.
 */
const ListDescription = ( { description }: { description?: string } ) => (
	<span className="list-description">
		{ ( description || '' ).split( '\n' ).map( ( line, index, arr ) => (
			<Fragment key={ index }>
				{ line }
				{ index < arr.length - 1 && <br /> }
			</Fragment>
		) ) }
	</span>
);

const editedStateOptions = [
	{ label: __( 'Initial', 'newspack-newsletters' ), value: 'initial' },
	{ label: __( 'Success', 'newspack-newsletters' ), value: 'success' },
];

function getColorName( colorvalue?: string ) {
	let colorName = '';
	if ( colorvalue ) {
		const settings = select( 'core/editor' ).getEditorSettings();
		const colorObject = getColorObjectByColorValue( settings.colors, colorvalue );
		if ( colorObject ) {
			colorName = colorObject.slug;
		}
	}
	return colorName;
}

export default function SubscribeEdit( {
	setAttributes,
	attributes: {
		displayInputLabels,
		placeholder,
		emailLabel,
		displayNameField,
		displayLastNameField,
		namePlaceholder,
		nameLabel,
		lastNamePlaceholder,
		lastNameLabel,
		label,
		successMessage,
		afterSuccessBehavior,
		afterSuccessButtonLabel,
		afterSuccessURL,
		lists,
		listsPosition,
		listColumns,
		listsCheckboxes,
		displayDescription,
		displayListDetails,
		showSelectAll,
		showSelectedCount,
		showPremium,
		showPremiumLabel,
		className,
		mailchimpDoubleOptIn,
		textColor,
		backgroundColor,
	},
}: SubscribeEditProps ) {
	const columns = getListColumns( className, listColumns );
	const blockProps = useBlockProps( {
		className: classnames( { 'has-list-columns': columns > 0 } ),
		style: columns > 0 ? ( { '--newspack-newsletters-grid-columns': columns } as CSSProperties ) : undefined,
	} );
	const useSiteStyle = usesSiteButtonStyle( backgroundColor, textColor );
	const isBlockTheme = !! window.newspackIsBlockTheme;
	const buttonStyle = useSiteStyle ? undefined : { backgroundColor: backgroundColor ?? '#dd3333', color: textColor ?? '#ffffff' };
	const [ editedState, setEditedState ] = useState( editedStateOptions[ 0 ].value );
	const [ inFlight, setInFlight ] = useState( false );
	const [ listConfig, setListConfig ] = useState< ListConfig >( {} );
	const [ hasFetchedLists, setHasFetchedLists ] = useState( false );
	const [ hasMissingLists, setHasMissingLists ] = useState( false );

	const fetchLists = () => {
		setInFlight( true );
		apiFetch< ListConfig >( {
			// The edit context returns every list, including ones the person editing
			// could not join as a reader; without it, saving would drop them from the block.
			path: '/newspack-newsletters/v1/lists_config?context=edit',
		} )
			.then( setListConfig )
			.finally( () => {
				setHasFetchedLists( true );
				setInFlight( false );
			} );
	};
	useEffect( fetchLists, [] );

	// Whether any of the selected lists are missing from the list config.
	const isConfigMissingList = () => {
		return lists.some( listId => ! listConfig.hasOwnProperty( listId ) );
	};

	useEffect( () => {
		if ( ! hasFetchedLists ) {
			return;
		}
		if ( lists.length ) {
			if ( ! hasMissingLists && isConfigMissingList() ) {
				setHasMissingLists( true );
				// Remove the missing lists from the selected lists, unless none would be left.
				const keptLists = listsToKeep( lists, listConfig );
				if ( keptLists.length !== lists.length ) {
					setAttributes( { lists: keptLists } );
				}
			}
		} else {
			setAttributes( { lists: [ Object.keys( listConfig )[ 0 ] ] } );
		}
	}, [ hasFetchedLists ] );

	useEffect( () => {
		if ( lists.length && hasMissingLists && ! isConfigMissingList() ) {
			setHasMissingLists( false );
		}
	}, [ lists ] );

	const onChangeBackgroundColor = ( newBackgroundColor?: string ) => {
		setAttributes( { backgroundColorName: getColorName( newBackgroundColor ) } );
		setAttributes( { backgroundColor: newBackgroundColor } );
	};

	const onChangeTextColor = ( newTextColor?: string ) => {
		setAttributes( { textColorName: getColorName( newTextColor ) } );
		setAttributes( { textColor: newTextColor } );
	};

	const isListSelected = ( listId: string ) => {
		return ! listsCheckboxes.hasOwnProperty( listId ) || listsCheckboxes[ listId ];
	};
	const toggleListCheckbox = ( listId: string ) => () => {
		const newListsCheckboxes = { ...listsCheckboxes };
		newListsCheckboxes[ listId ] = ! isListSelected( listId );
		setAttributes( { listsCheckboxes: newListsCheckboxes } );
	};

	// Every list, in the order the Edit Lists modal shows them. The block only
	// stores the lists that are on, so where a list that is off sits is kept here,
	// for this editing session.
	const [ storedListOrder, setStoredListOrder ] = useState< string[] >( [] );
	const allListIds = useMemo( () => Object.keys( listConfig ), [ listConfig ] );
	const listOrder = useMemo( () => syncListOrder( storedListOrder, lists, allListIds ), [ storedListOrder, lists, allListIds ] );

	const premiumLabel = showPremiumLabel?.trim();
	const isLegacyStyle = /(^|\s)is-style-legacy(\s|$)/.test( className || '' );

	const [ isEditingLists, setIsEditingLists ] = useState( false );
	const editListsLabel = __( 'Edit Lists', 'newspack-newsletters' );
	const badgeLabel = premiumLabel || __( 'Premium', 'newspack-newsletters' );
	const fetchListItems = useCallback(
		( ids: string[] ) =>
			Promise.resolve(
				ids.map( id => ( {
					value: id,
					label: listConfig[ id ]?.title,
					badge: isListGated( listGates, id )
						? {
								label: badgeLabel,
								tooltip: sprintf(
									// translators: %s: names of the access gates restricting a list, separated by commas.
									__( 'Gated by %s', 'newspack-newsletters' ),
									listGates[ id ].map( gate => gate.title ).join( ', ' )
								),
						  }
						: undefined,
				} ) )
			),
		[ listConfig, badgeLabel ]
	);

	// The front end lists the block's lists when there is more than one, or when
	// a reader without access would be shown a premium one.
	const showsPremiumRow = ( listId: string ) => showPremium && isListGated( listGates, listId );
	const showListUi = lists.length > 1 || lists.some( showsPremiumRow );
	// A lone list never sits beside the email field: a reader who can join it gets
	// a hidden input, and one who can't gets no form. So where the lists go only
	// matters with two or more.
	const showListPosition = lists.length > 1;
	const isGridStyle = /(^|\s)is-style-modern--grid(\s|$)/.test( className || '' );

	const showDetails = displayListDetails && ! isLegacyStyle;
	const selectableLists = lists.filter( listId => ! showsPremiumRow( listId ) );
	const selectedCount = selectableLists.filter( isListSelected ).length;
	const previewSelectAll = showSelectAll && selectableLists.length > 1;
	const previewCount = showSelectedCount && showListUi && selectableLists.length > 0;
	const selectedStatus =
		selectedCount < 1
			? __( 'No newsletters selected', 'newspack-newsletters' )
			: sprintf(
					/* translators: %s: how many newsletters the reader has selected. */
					_n( '%s newsletter selected', '%s newsletters selected', selectedCount, 'newspack-newsletters' ),
					selectedCount.toLocaleString()
			  );
	// Splits the translated string around the label, so the label stays editable wherever translators put it.
	const labelPlaceholder = '\u0000';
	const [ labelBefore, labelAfter ] =
		previewCount && selectedCount > 0
			? sprintf(
					/* translators: 1: the form's button label, such as "Sign up". 2: how many newsletters the reader has selected. Reads as "Sign up to 3". */
					_n( '%1$s to %2$s', '%1$s to %2$s', selectedCount, 'newspack-newsletters' ),
					labelPlaceholder,
					selectedCount.toLocaleString()
			  ).split( labelPlaceholder )
			: [ '', '' ];

	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Form', 'newspack-newsletters' ) }>
					{ ( inFlight || ! Object.keys( listConfig ).length || lists.length < 1 ) && (
						<BaseControl __nextHasNoMarginBottom>
							<VStack spacing={ 4 }>
								{ inFlight && <Spinner /> }
								{ ! inFlight && ! Object.keys( listConfig ).length && (
									<Notice isDismissible={ false } status="error">
										{ __( 'You must enable lists for subscription.', 'newspack-newsletters' ) }
									</Notice>
								) }
								{ lists.length < 1 && (
									<Notice isDismissible={ false } status="error">
										{ __( 'You must select at least one list.', 'newspack-newsletters' ) }
									</Notice>
								) }
							</VStack>
						</BaseControl>
					) }
					{ showListPosition && (
						<ToggleGroupControl
							__next40pxDefaultSize
							__nextHasNoMarginBottom
							isBlock
							label={ __( 'List position', 'newspack-newsletters' ) }
							help={ __( 'Show lists before or after the email input field.', 'newspack-newsletters' ) }
							value={ listsPosition }
							onChange={ value => setAttributes( { listsPosition: value as string } ) }
						>
							<ToggleGroupControlOption value="before" label={ __( 'Before', 'newspack-newsletters' ) } />
							<ToggleGroupControlOption value="after" label={ __( 'After', 'newspack-newsletters' ) } />
						</ToggleGroupControl>
					) }
					{ isGridStyle && showListUi && (
						<ToggleGroupControl
							__next40pxDefaultSize
							__nextHasNoMarginBottom
							isBlock
							label={ __( 'Columns', 'newspack-newsletters' ) }
							help={ __( 'Narrower screens show fewer columns.', 'newspack-newsletters' ) }
							value={ String( columns ) }
							onChange={ value => setAttributes( { listColumns: Number( value ) } ) }
						>
							<ToggleGroupControlOption value="0" label={ __( 'Auto', 'newspack-newsletters' ) } />
							{ [ 2, 3, 4, 5 ].map( count => (
								<ToggleGroupControlOption key={ count } value={ String( count ) } label={ count.toLocaleString() } />
							) ) }
						</ToggleGroupControl>
					) }
					<ToggleControl
						label={ __( 'Display input labels', 'newspack-newsletters' ) }
						checked={ displayInputLabels }
						onChange={ value => setAttributes( { displayInputLabels: value } ) }
					/>
					<TextControl
						label={ __( 'Email placeholder', 'newspack-newsletters' ) }
						value={ placeholder }
						placeholder={ __( 'Your email address', 'newspack-newsletters' ) }
						onChange={ value => setAttributes( { placeholder: value } ) }
					/>
					<ToggleControl
						label={ __( 'Display name field', 'newspack-newsletters' ) }
						checked={ displayNameField }
						onChange={ value => setAttributes( { displayNameField: value } ) }
					/>
					{ displayNameField && (
						<>
							<TextControl
								label={ __( 'Name placeholder', 'newspack-newsletters' ) }
								value={ namePlaceholder }
								placeholder={ __( 'Your name', 'newspack-newsletters' ) }
								onChange={ value => setAttributes( { namePlaceholder: value } ) }
							/>
							<ToggleControl
								label={ __( 'Display "Last name" field', 'newspack-newsletters' ) }
								checked={ displayLastNameField }
								onChange={ value => setAttributes( { displayLastNameField: value } ) }
							/>
							{ displayLastNameField && (
								<TextControl
									label={ __( '"Last name" placeholder', 'newspack-newsletters' ) }
									value={ lastNamePlaceholder }
									placeholder={ __( 'Your last name', 'newspack-newsletters' ) }
									onChange={ value => setAttributes( { lastNamePlaceholder: value } ) }
								/>
							) }
						</>
					) }
					{ showListUi && (
						<ToggleControl
							label={ __( 'Display list description', 'newspack-newsletters' ) }
							checked={ displayDescription }
							onChange={ () => setAttributes( { displayDescription: ! displayDescription } ) }
						/>
					) }
					{ showListUi && (
						<>
							<ToggleControl
								label={ __( 'Display list category and frequency', 'newspack-newsletters' ) }
								help={
									isLegacyStyle
										? __( 'Not shown in the Legacy style.', 'newspack-newsletters' )
										: __( 'Set for each list in your subscription lists.', 'newspack-newsletters' )
								}
								checked={ displayListDetails }
								onChange={ value => setAttributes( { displayListDetails: value } ) }
							/>
							{ lists.length > 1 && (
								<ToggleControl
									label={ __( 'Display "Select all"', 'newspack-newsletters' ) }
									help={ __( 'Lets readers select or clear every list at once.', 'newspack-newsletters' ) }
									checked={ showSelectAll }
									onChange={ value => setAttributes( { showSelectAll: value } ) }
								/>
							) }
							<ToggleControl
								label={ __( 'Display selected count', 'newspack-newsletters' ) }
								help={ __( 'Shows how many lists are selected, above the lists and in the button.', 'newspack-newsletters' ) }
								checked={ showSelectedCount }
								onChange={ value => setAttributes( { showSelectedCount: value } ) }
							/>
						</>
					) }
					{ hasGatedLists( listGates ) && (
						<>
							<ToggleControl
								label={ __( 'Always show premium lists', 'newspack-newsletters' ) }
								help={ __( 'Readers without access see premium lists, but can’t sign up for them.', 'newspack-newsletters' ) }
								checked={ showPremium }
								onChange={ value => setAttributes( { showPremium: value } ) }
							/>
							<TextControl
								label={ __( 'Premium list label', 'newspack-newsletters' ) }
								value={ showPremiumLabel }
								onChange={ value => setAttributes( { showPremiumLabel: value } ) }
							/>
						</>
					) }
					<BaseControl __nextHasNoMarginBottom>
						<VStack spacing={ 4 }>
							{ listOrder.length > 0 && (
								<Button
									className="newspack-newsletters-subscribe__edit-lists"
									variant="secondary"
									__next40pxDefaultSize
									onClick={ () => setIsEditingLists( true ) }
								>
									{ editListsLabel }
								</Button>
							) }
							<a href={ settingsUrl }>{ __( 'Manage your subscription lists', 'newspack-newsletters' ) }</a>
						</VStack>
					</BaseControl>
					{ isEditingLists && (
						<ReorderModal
							title={ editListsLabel }
							ids={ listOrder }
							enabledIds={ lists }
							description={ __(
								'Turn on the lists readers can sign up for in this form, and put them in the order they appear.',
								'newspack-newsletters'
							) }
							noneOnHelp={ __( 'Turn on at least one list to save.', 'newspack-newsletters' ) }
							fetchItems={ fetchListItems }
							onSave={ ( order, enabled ) => {
								setStoredListOrder( order );
								setAttributes( { lists: enabled } );
								setIsEditingLists( false );
							} }
							onClose={ () => setIsEditingLists( false ) }
						/>
					) }
				</PanelBody>
				<PanelBody title={ __( 'After subscribe', 'newspack-newsletters' ) } initialOpen={ false }>
					<SelectControl
						label={ __( 'Post-signup button', 'newspack-newsletters' ) }
						help={ __( 'After a successful signup, present a button that sends the reader to another page.', 'newspack-newsletters' ) }
						value={ afterSuccessBehavior as '' | 'custom' | 'referrer' }
						options={ [
							{ label: __( 'Show the success message', 'newspack-newsletters' ), value: '' },
							{ label: __( 'Go to a custom URL', 'newspack-newsletters' ), value: 'custom' },
							{ label: __( 'Go to the previous page', 'newspack-newsletters' ), value: 'referrer' },
						] }
						onChange={ value => setAttributes( { afterSuccessBehavior: value } ) }
					/>
					{ '' !== afterSuccessBehavior && (
						<TextControl
							label={ __( 'Button label', 'newspack-newsletters' ) }
							value={ afterSuccessButtonLabel || '' }
							onChange={ value => setAttributes( { afterSuccessButtonLabel: value } ) }
						/>
					) }
					{ 'custom' === afterSuccessBehavior && (
						<TextControl
							label={ __( 'Custom URL', 'newspack-newsletters' ) }
							placeholder={ __( 'https://example.com', 'newspack-newsletters' ) }
							value={ afterSuccessURL || '' }
							onChange={ value => setAttributes( { afterSuccessURL: value } ) }
						/>
					) }
				</PanelBody>
				<PanelBody title={ __( 'Styles', 'newspack-newsletters' ) } className="styles-container">
					<p>
						{ __(
							"Make sure to pick a color that will contrast against the rest of your site's color scheme, to help this block stand out!",
							'newspack-newsletters'
						) }
					</p>
					<PanelColorSettings
						initialOpen={ true }
						colorSettings={ [
							{
								value: textColor,
								onChange: onChangeTextColor,
								label: __( 'Text', 'newspack-newsletters' ),
							},
							{
								value: backgroundColor,
								onChange: onChangeBackgroundColor,
								label: __( 'Background', 'newspack-newsletters' ),
							},
						] }
					/>
				</PanelBody>
				{ newspack_newsletters_blocks.provider === 'mailchimp' && (
					<PanelBody title={ __( 'Mailchimp Settings', 'newspack-newsletters' ) }>
						<CheckboxControl
							label={ __( 'Enable double opt-in', 'newspack-newsletters' ) }
							help={ __(
								'Whether the new contact will have its status as "pending" until email confirmation',
								'newspack-newsletters'
							) }
							checked={ mailchimpDoubleOptIn }
							onChange={ value => setAttributes( { mailchimpDoubleOptIn: value } ) }
						/>
					</PanelBody>
				) }
				{ newspack_newsletters_blocks.supports_recaptcha && (
					<PanelBody title={ __( 'Spam protection', 'newspack-newsletters' ) }>
						<p>
							{ sprintf(
								// translators: %s is either 'enabled' or 'disabled'.
								__( 'reCAPTCHA is currently %s.', 'newspack-newsletters' ),
								newspack_newsletters_blocks.has_recaptcha
									? __( 'enabled', 'newspack-newsletters' )
									: __( 'disabled', 'newspack-newsletters' )
							) }
						</p>
						{ ! newspack_newsletters_blocks.has_recaptcha && (
							<p>
								{ __(
									"It's highly recommended that you enable reCAPTCHA protection to prevent spambots from using this form!",
									'newspack-newsletters'
								) }
							</p>
						) }
						<p>
							<a href={ newspack_newsletters_blocks.recaptcha_url }>
								{ __( 'Configure your reCAPTCHA settings.', 'newspack-newsletters' ) }
							</a>
						</p>
					</PanelBody>
				) }
			</InspectorControls>
			<div { ...blockProps }>
				<div className="newspack-newsletters-subscribe__state-bar">
					<span>{ __( 'Edited State', 'newspack-newsletters' ) }</span>
					<div>
						{ editedStateOptions.map( option => (
							<Button
								key={ option.value }
								data-is-active={ editedState === option.value }
								onClick={ () => setEditedState( option.value ) }
							>
								{ option.label }
							</Button>
						) ) }
					</div>
				</div>

				{ ! hasFetchedLists ? (
					<Spinner />
				) : (
					<div
						className={ classnames( {
							'newspack-newsletters-subscribe': true,
							'multiple-lists': lists.length > 1,
							'has-lists-after': 'after' === listsPosition,
						} ) }
						data-status="200"
					>
						{ editedState === 'initial' && (
							<form onSubmit={ ev => ev.preventDefault() }>
								{ hasMissingLists && (
									<Notice isDismissible={ false } status="error">
										{ __(
											'A previously selected list is no longer available. Please, revise the subscription lists selection.',
											'newspack-newsletters'
										) }
									</Notice>
								) }
								{ showListUi && (
									<div className="newspack-newsletters-lists">
										{ ( previewSelectAll || previewCount ) && (
											<div className="newspack-newsletters-lists__toolbar">
												<p
													className={ classnames( 'newspack-newsletters-lists__status', {
														'newspack-newsletters-lists__status--hidden': ! previewCount,
													} ) }
												>
													{ selectedStatus }
												</p>
												{ previewSelectAll && (
													<span className="newspack-newsletters-lists__select-all">
														{ selectedCount === selectableLists.length
															? __( 'Clear all', 'newspack-newsletters' )
															: __( 'Select all', 'newspack-newsletters' ) }
													</span>
												) }
											</div>
										) }
										<ul>
											{ lists.map( listId => (
												<li key={ listId }>
													<span className="list-checkbox">
														{ premiumLabel && ! isLegacyStyle && isListGated( listGates, listId ) && (
															<span className="newspack-ui__badge newspack-ui__badge--secondary" aria-hidden="true">
																{ premiumLabel }
															</span>
														) }
														<input
															id={ getListCheckboxId( listId ) }
															type="checkbox"
															checked={ isListSelected( listId ) }
															onChange={ toggleListCheckbox( listId ) }
														/>
													</span>
													<span className="list-details">
														<label htmlFor={ getListCheckboxId( listId ) }>
															{ showDetails && listConfig[ listId ]?.category?.trim() && (
																<span className="list-category">{ listConfig[ listId ]?.category }</span>
															) }
															<span className="list-title">
																{ listConfig[ listId ]?.title }
																{ showDetails && listConfig[ listId ]?.frequency?.trim() && (
																	<span className="list-frequency">
																		<span className="newspack-ui__badge newspack-ui__badge--outline">
																			{ listConfig[ listId ]?.frequency }
																		</span>
																	</span>
																) }
																{ premiumLabel &&
																	isListGated( listGates, listId ) &&
																	( isLegacyStyle ? (
																		<span className="list-premium-label">
																			{ ' ' }
																			{ sprintf(
																				/* translators: %s: label marking a premium list, such as "Premium". */
																				__( '(%s)', 'newspack-newsletters' ),
																				premiumLabel
																			) }
																		</span>
																	) : (
																		<span className="newspack-ui__badge newspack-ui__badge--secondary">
																			{ premiumLabel }
																		</span>
																	) ) }
															</span>
															{ displayDescription && (
																<ListDescription description={ listConfig[ listId ]?.description } />
															) }
														</label>
													</span>
												</li>
											) ) }
										</ul>
									</div>
								) }
								{ displayNameField && (
									<div className="newspack-newsletters-name-input">
										<div className="newspack-newsletters-name-input-item">
											<label>
												{ displayInputLabels && (
													<RichText
														onChange={ ( value: string ) => setAttributes( { nameLabel: value } ) }
														placeholder={ __( 'Name', 'newspack-newsletters' ) }
														value={ nameLabel }
														tagName="span"
													/>
												) }
											</label>
											<input type="text" placeholder={ namePlaceholder || __( 'Your name', 'newspack-newsletters' ) } />
										</div>
										{ displayLastNameField && (
											<div className="newspack-newsletters-name-input-item">
												<label>
													{ displayInputLabels && (
														<RichText
															onChange={ ( value: string ) => setAttributes( { lastNameLabel: value } ) }
															placeholder={ __( 'Last name', 'newspack-newsletters' ) }
															value={ lastNameLabel }
															tagName="span"
														/>
													) }
												</label>
												<input
													type="text"
													placeholder={ lastNamePlaceholder || __( 'Your last name', 'newspack-newsletters' ) }
												/>
											</div>
										) }
									</div>
								) }
								<div className="newspack-newsletters-email-input">
									<label>
										{ displayInputLabels && (
											<RichText
												onChange={ ( value: string ) => setAttributes( { emailLabel: value } ) }
												placeholder={ __( 'Email address', 'newspack-newsletters' ) }
												value={ emailLabel }
												tagName="span"
											/>
										) }
									</label>
									<input type="email" placeholder={ placeholder || __( 'Your email address', 'newspack-newsletters' ) } />
									<div className={ classnames( 'submit-button', { 'wp-element-button': isBlockTheme } ) } style={ buttonStyle }>
										<span>
											{ labelBefore }
											<RichText
												onChange={ ( value: string ) => setAttributes( { label: value } ) }
												placeholder={ __( 'Sign up', 'newspack-newsletters' ) }
												value={ label }
												tagName="span"
											/>
											{ labelAfter }
										</span>
									</div>
								</div>
							</form>
						) }
						{ editedState === 'success' && (
							<div className="newspack-newsletters-subscribe__response">
								<div className="newspack-newsletters-subscribe__icon" />
								<div className="newspack-newsletters-subscribe__message">
									<RichText
										onChange={ ( value: string ) => setAttributes( { successMessage: value } ) }
										placeholder={ __( 'Success message', 'newspack-newsletters' ) }
										value={ successMessage }
										tagName="p"
										className="message status-200"
										allowedFormats={ [ 'core/bold', 'core/italic' ] }
									/>
								</div>
								{ afterSuccessBehavior &&
									// Mirror the front-end guard: a 'custom' redirect with no URL
									// renders no button on the published page, so don't preview one.
									! ( 'custom' === afterSuccessBehavior && ! afterSuccessURL ) && (
										<div
											className={ classnames( 'newspack-newsletters-subscribe__continue submit-button', {
												'wp-element-button': isBlockTheme,
											} ) }
											style={ buttonStyle }
										>
											{ afterSuccessButtonLabel || __( 'Continue', 'newspack-newsletters' ) }
										</div>
									) }
							</div>
						) }
					</div>
				) }
			</div>
		</>
	);
}
