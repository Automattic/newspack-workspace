/**
 * "Export readers" modal: exports the readers matching the Readers screen's
 * current filters to CSV, through the same batched AJAX export the PHP screens use.
 */

/**
 * WordPress dependencies.
 */
import { speak } from '@wordpress/a11y';
import { useRef, useState } from '@wordpress/element';
import { decodeEntities } from '@wordpress/html-entities';
import { __, _n, sprintf } from '@wordpress/i18n';
import { buildQueryString } from '@wordpress/url';
import {
	CheckboxControl,
	Notice,
	SelectControl,
	TextControl,
	__experimentalHStack as HStack, // eslint-disable-line @wordpress/no-unsafe-wp-apis
	__experimentalVStack as VStack, // eslint-disable-line @wordpress/no-unsafe-wp-apis
} from '@wordpress/components';

/**
 * Internal dependencies.
 */
import { Button, Modal } from '../../../../packages/components/src';
import { formatCount } from '../../../../packages/components/src/breadcrumbs/format-count';
import type { View } from '../../../../packages/components/src/dataviews';
import { runExport } from '../../../csv-export/run-export';
import { useErrorNoticeFocus } from '../../hooks/use-error-notice-focus';
import { viewToParams } from '../data/use-subscribers';

interface ExportReadersFlowProps {
	view: View;
	total: number;
	onClose: () => void;
}

const toOptions = ( map: Record< string, string > ) => Object.entries( map ).map( ( [ value, label ] ) => ( { value, label } ) );

/** Screen readers hear progress at the start, then at most once per this many percent. */
const ANNOUNCE_EVERY = 25;

const progressText = ( percentage: number ) =>
	sprintf(
		/* translators: %d: export progress, as a percentage. */
		__( 'Exporting… %d%%', 'newspack-plugin' ),
		percentage
	);

// CheckboxControl gives its help text the ID `${ id }__help`, and an aria-describedby
// passed to it replaces that reference. So the checkbox gets its own aria-describedby
// only while the notice shows, naming the help text again beside the warning.
const PRINT_ONLY_ID = 'newspack-export-readers-print-only';
const PRINT_ONLY_WARNING_ID = `${ PRINT_ONLY_ID }__warning`;

/**
 * Standing state: no product is marked print, so "Print subscriptions only"
 * exports an empty file. Lists the shipping products nobody marked, each
 * linked to its editor, as the PHP subscriptions dialog does
 * (CSV_Exports::render_print_products_notice()). Silent, since it describes
 * how the site is set up rather than reporting an action.
 */
function UnmarkedPrintProductsNotice( { unmarked, warningId }: { unmarked: NewspackPrintProducts[ 'unmarked' ]; warningId: string } ) {
	const more = unmarked.total - unmarked.items.length;
	return (
		<Notice className="newspack-subscribers__print-notice" status="warning" isDismissible={ false } spokenMessage="">
			<p id={ warningId }>
				{ __(
					'No subscription product is marked “Includes print delivery” yet, so “Print subscriptions only” exports an empty file.',
					'newspack-plugin'
				) }
			</p>
			{ unmarked.items.length > 0 && (
				<>
					<p>{ __( 'These subscription products ship but aren’t marked:', 'newspack-plugin' ) }</p>
					<ul>
						{ unmarked.items.map( product => (
							<li key={ product.id }>
								<a href={ product.editUrl }>{ decodeEntities( product.name ) }</a>
							</li>
						) ) }
					</ul>
					{ more > 0 && (
						<p>
							{ sprintf(
								/* translators: %s: how many more products aren't marked, past the ones listed. */
								_n( 'and %s more', 'and %s more', more, 'newspack-plugin' ),
								formatCount( more )
							) }
						</p>
					) }
				</>
			) }
		</Notice>
	);
}

export default function ExportReadersFlow( { view, total, onClose }: ExportReadersFlowProps ) {
	const config = window.newspackSubscribers?.export;
	const delimiters = config?.delimiters || {};
	const dateFormats = config?.dateFormats || {};
	const [ delimiter, setDelimiter ] = useState( Object.keys( delimiters )[ 0 ] || 'comma' );
	const [ dateFormat, setDateFormat ] = useState( Object.keys( dateFormats )[ 0 ] || 'custom' );
	const [ customFormat, setCustomFormat ] = useState( '' );
	const [ printOnly, setPrintOnly ] = useState( false );
	// While nothing is marked, the checkbox is also described by the warning that it exports an empty file.
	const showPrintNotice = !! config?.printProducts && ! config.printProducts.hasAny;
	const [ running, setRunning ] = useState( false );
	const [ stopping, setStopping ] = useState( false );
	const [ stopped, setStopped ] = useState( false );
	const [ percentage, setPercentage ] = useState( 0 );
	const [ error, setError ] = useState( '' );
	const [ notice, setNotice ] = useState( '' );
	// The last progress step read out, so each step updates the text but not every one is spoken.
	const announced = useRef( 0 );
	const stopController = useRef< AbortController | null >( null );
	// The notice replaces the focused Export button, so focus moves to the notice itself,
	// which reads it out as content. If focus has gone elsewhere by then, it's spoken instead.
	const {
		wrapperProps: noticeWrapperProps,
		registerSubmit,
		spokenMessage,
	} = useErrorNoticeFocus( notice, __( 'Export notice', 'newspack-plugin' ) );
	// The PHP dialog requires a custom format; an empty one would quietly export the default.
	const customFormatMissing = 'custom' === dateFormat && ! customFormat.trim();

	const onProgress = ( value: number ) => {
		setPercentage( value );
		if ( value >= announced.current + ANNOUNCE_EVERY ) {
			announced.current = value - ( value % ANNOUNCE_EVERY );
			speak( progressText( value ) );
		}
	};

	const start = async ( event?: { currentTarget: Element | null } ) => {
		if ( ! config ) {
			return;
		}
		registerSubmit( event );
		setRunning( true );
		setPercentage( 0 );
		setError( '' );
		setStopped( false );
		announced.current = 0;
		const controller = new AbortController();
		stopController.current = controller;
		speak( progressText( 0 ) );
		const failure = __( 'Export failed. Please try again.', 'newspack-plugin' );
		try {
			// The server parses the filters with wp_parse_str, so they must stay array-shaped.
			const { page, per_page: perPage, ...filters } = viewToParams( view ); // eslint-disable-line @typescript-eslint/no-unused-vars
			const result = await runExport( {
				ajaxUrl: config.ajaxUrl,
				action: config.action,
				nonce: config.nonce,
				type: 'readers',
				listArgs: buildQueryString( filters as Record< string, unknown > ),
				exportConfig: buildQueryString( {
					delimiter,
					date_format: dateFormat,
					date_format_custom: customFormat,
					...( printOnly ? { print_only: 1 } : {} ),
				} ),
				onProgress,
				stop: { signal: controller.signal, action: config.stopAction },
			} );
			// The response is a file attachment, so the page stays put.
			window.location.href = result.url;
			if ( result.notice ) {
				setNotice( result.notice );
				setRunning( false );
			} else {
				speak( __( 'Export complete, downloading…', 'newspack-plugin' ) );
				onClose();
			}
		} catch ( e ) {
			if ( controller.signal.aborted ) {
				setStopped( true );
			} else {
				setError( ( e as Error )?.message || failure );
			}
			setStopping( false );
			setRunning( false );
		}
	};

	const stop = () => {
		setStopping( true );
		speak( __( 'Stopping…', 'newspack-plugin' ) );
		stopController.current?.abort();
	};

	let dismissLabel: string = __( 'Cancel', 'newspack-plugin' );
	if ( running ) {
		dismissLabel = __( 'Stop', 'newspack-plugin' );
	} else if ( notice ) {
		dismissLabel = __( 'Close', 'newspack-plugin' );
	}

	return (
		<Modal
			title={ __( 'Export readers', 'newspack-plugin' ) }
			onRequestClose={ running ? () => {} : onClose }
			isDismissible={ ! running }
			shouldCloseOnEsc={ ! running }
			shouldCloseOnClickOutside={ ! running }
			size="small"
		>
			<VStack spacing={ 4 }>
				{ error && (
					<Notice status="error" isDismissible={ false }>
						{ error }
					</Notice>
				) }
				{ notice && (
					<div { ...noticeWrapperProps }>
						<Notice status="warning" isDismissible={ false } spokenMessage={ spokenMessage }>
							{ notice }
						</Notice>
					</div>
				) }
				<p className="newspack-subscribers__modal-text">
					{ sprintf(
						/* translators: %s: number of readers matching the current filters. */
						__( 'Readers matching the current filters: %s', 'newspack-plugin' ),
						formatCount( total )
					) }
				</p>
				{ ! notice && (
					<>
						<SelectControl
							__next40pxDefaultSize
							label={ __( 'Separate fields by', 'newspack-plugin' ) }
							value={ delimiter }
							options={ toOptions( delimiters ) }
							onChange={ setDelimiter }
							disabled={ running }
						/>
						<SelectControl
							__next40pxDefaultSize
							label={ __( 'Date format', 'newspack-plugin' ) }
							value={ dateFormat }
							options={ [ ...toOptions( dateFormats ), { value: 'custom', label: __( 'Custom…', 'newspack-plugin' ) } ] }
							onChange={ setDateFormat }
							disabled={ running }
						/>
						{ 'custom' === dateFormat && (
							<TextControl
								__next40pxDefaultSize
								label={ __( 'Custom date format', 'newspack-plugin' ) }
								value={ customFormat }
								help={ __( 'PHP date format, e.g. d/m/Y', 'newspack-plugin' ) }
								maxLength={ config?.maxCustomDateFormatLength }
								onChange={ setCustomFormat }
								disabled={ running }
								required
							/>
						) }
						<CheckboxControl
							__nextHasNoMarginBottom
							id={ PRINT_ONLY_ID }
							label={ __( 'Print subscriptions only', 'newspack-plugin' ) }
							help={ __( 'Print rows come from subscription products marked “Includes print delivery”.', 'newspack-plugin' ) }
							checked={ printOnly }
							onChange={ setPrintOnly }
							disabled={ running }
							{ ...( showPrintNotice ? { 'aria-describedby': `${ PRINT_ONLY_ID }__help ${ PRINT_ONLY_WARNING_ID }` } : {} ) }
						/>
						{ showPrintNotice && config?.printProducts && (
							<UnmarkedPrintProductsNotice unmarked={ config.printProducts.unmarked } warningId={ PRINT_ONLY_WARNING_ID } />
						) }
					</>
				) }
				{ running && <p>{ stopping ? __( 'Stopping…', 'newspack-plugin' ) : progressText( percentage ) }</p> }
				{ /* In the progress line's place, beside the focused button, so it can't be scrolled out of view. */ }
				{ stopped && (
					<Notice status="info" isDismissible={ false }>
						{ __( 'Export stopped. Nothing was downloaded.', 'newspack-plugin' ) }
					</Notice>
				) }
				<HStack spacing={ 2 } justify="flex-end">
					{ /* One button for Stop and Cancel, so focus stays put when the run ends and the options come back. */ }
					<Button
						variant={ notice ? 'primary' : 'tertiary' }
						size="compact"
						disabled={ stopping }
						accessibleWhenDisabled
						onClick={ running ? stop : onClose }
					>
						{ dismissLabel }
					</Button>
					{ ! notice && (
						<Button
							variant="primary"
							size="compact"
							isBusy={ running }
							disabled={ running || customFormatMissing }
							accessibleWhenDisabled
							onClick={ start }
						>
							{ __( 'Export', 'newspack-plugin' ) }
						</Button>
					) }
				</HStack>
			</VStack>
		</Modal>
	);
}
