/**
 * "Export readers" modal: exports the readers matching the Readers screen's
 * current filters to CSV, through the same batched AJAX export the PHP screens use.
 */

/**
 * WordPress dependencies.
 */
import { speak } from '@wordpress/a11y';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { buildQueryString } from '@wordpress/url';
import {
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

export default function ExportReadersFlow( { view, total, onClose }: ExportReadersFlowProps ) {
	const config = window.newspackSubscribers?.export;
	const delimiters = config?.delimiters || {};
	const dateFormats = config?.dateFormats || {};
	const [ delimiter, setDelimiter ] = useState( Object.keys( delimiters )[ 0 ] || 'comma' );
	const [ dateFormat, setDateFormat ] = useState( Object.keys( dateFormats )[ 0 ] || 'custom' );
	const [ customFormat, setCustomFormat ] = useState( '' );
	const [ running, setRunning ] = useState( false );
	const [ percentage, setPercentage ] = useState( 0 );
	const [ error, setError ] = useState( '' );
	const [ notice, setNotice ] = useState( '' );
	// The last progress step read out, so each step updates the text but not every one is spoken.
	const announced = useRef( 0 );
	const closeButton = useRef< HTMLElement >( null );
	// The PHP dialog requires a custom format; an empty one would quietly export the default.
	const customFormatMissing = 'custom' === dateFormat && ! customFormat.trim();

	// A notice replaces the focused Export button, so keep focus inside the dialog.
	useEffect( () => {
		if ( notice ) {
			closeButton.current?.focus();
		}
	}, [ notice ] );

	const onProgress = ( value: number ) => {
		setPercentage( value );
		if ( value >= announced.current + ANNOUNCE_EVERY ) {
			announced.current = value - ( value % ANNOUNCE_EVERY );
			speak( progressText( value ) );
		}
	};

	const start = async () => {
		if ( ! config ) {
			return;
		}
		setRunning( true );
		setPercentage( 0 );
		setError( '' );
		announced.current = 0;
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
				} ),
				onProgress,
			} );
			// The response is a file attachment, so the page stays put.
			window.location.href = result.url;
			if ( result.notice ) {
				// The notice announces itself.
				setNotice( result.notice );
				setRunning( false );
			} else {
				speak( __( 'Export complete, downloading…', 'newspack-plugin' ) );
				onClose();
			}
		} catch ( e ) {
			setError( ( e as Error )?.message || failure );
			setRunning( false );
		}
	};

	return (
		<Modal
			title={ __( 'Export readers', 'newspack-plugin' ) }
			onRequestClose={ running ? () => {} : onClose }
			isDismissible={ ! running }
			size="small"
		>
			<VStack spacing={ 4 }>
				{ error && (
					<Notice status="error" isDismissible={ false }>
						{ error }
					</Notice>
				) }
				{ notice && (
					<Notice status="warning" isDismissible={ false }>
						{ notice }
					</Notice>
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
							options={ [ ...toOptions( dateFormats ), { value: 'custom', label: __( 'Custom', 'newspack-plugin' ) } ] }
							onChange={ setDateFormat }
							disabled={ running }
						/>
						{ 'custom' === dateFormat && (
							<TextControl
								__next40pxDefaultSize
								label={ __( 'Custom date format', 'newspack-plugin' ) }
								value={ customFormat }
								maxLength={ config?.maxCustomDateFormatLength }
								onChange={ setCustomFormat }
								disabled={ running }
							/>
						) }
					</>
				) }
				{ running && <p>{ progressText( percentage ) }</p> }
				<HStack spacing={ 2 } justify="flex-end">
					<Button ref={ closeButton } variant={ notice ? 'primary' : 'tertiary' } size="compact" disabled={ running } onClick={ onClose }>
						{ notice ? __( 'Close', 'newspack-plugin' ) : __( 'Cancel', 'newspack-plugin' ) }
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
