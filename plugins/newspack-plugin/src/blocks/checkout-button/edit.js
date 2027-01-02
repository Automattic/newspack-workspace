/* eslint-disable @wordpress/no-unsafe-wp-apis */
/* globals newspack_blocks_data */

/**
 * External dependencies
 */
import classnames from 'classnames';
import { debounce, invert } from 'lodash';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import {
	InspectorControls,
	RichText,
	useBlockProps,
	__experimentalUseBorderProps as useBorderProps,
	__experimentalUseColorProps as useColorProps,
	__experimentalGetSpacingClassesAndStyles as useSpacingProps,
	__experimentalGetShadowClassesAndStyles as useShadowProps,
} from '@wordpress/block-editor';
import {
	PanelBody,
	BaseControl,
	CheckboxControl,
	TextControl,
	SelectControl,
	FormTokenField,
	Button,
	Notice,
	Spinner,
	ToggleControl,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalToggleGroupControl as ToggleGroupControl,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalToggleGroupControlOption as ToggleGroupControlOption,
} from '@wordpress/components';
import { useState, useEffect, useRef } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { speak } from '@wordpress/a11y';

/**
 * Internal dependencies
 */
import './edit.scss';
import RedirectAfterSuccess from '../../components/redirect-after-success';
import CouponControl from './coupon-control';
import { getGiftAvailability, getGiftSubscriptionsData, getGiftSummaryLine } from './gift';

function getVariationName( variation ) {
	const attributes = [];
	for ( const attribute of variation.attributes ) {
		attributes.push( attribute.name + ': ' + attribute.option );
	}
	return attributes.join( ', ' );
}

function getNYP( product ) {
	return {
		isNYP: newspack_blocks_data?.can_use_name_your_price && product?.meta_data?.some( meta => meta.key === '_nyp' && meta.value === 'yes' ),
		suggestedPrice: product?.meta_data?.find( meta => meta.key === '_suggested_price' )?.value,
		minPrice: product?.meta_data?.find( meta => meta.key === '_min_price' )?.value,
		maxPrice: product?.meta_data?.find( meta => meta.key === '_maximum_price' )?.value,
	};
}

function WidthControl( { selectedWidth, setAttributes } ) {
	function handleChange( newWidth ) {
		// Check if we are toggling the width off
		const width = selectedWidth === newWidth ? undefined : newWidth;

		// Update attributes.
		setAttributes( { width } );
	}

	return (
		<ToggleGroupControl
			label={ __( 'Width', 'newspack-plugin' ) }
			value={ selectedWidth ? String( selectedWidth ) : undefined }
			onChange={ value => handleChange( parseFloat( value ) ) }
			isBlock
			__next40pxDefaultSize
		>
			{ [ 25, 50, 75, 100 ].map( widthValue => (
				<ToggleGroupControlOption key={ widthValue } label={ `${ widthValue }%` } value={ String( widthValue ) } />
			) ) }
		</ToggleGroupControl>
	);
}

function ProductControl( props ) {
	const [ inFlight, setInFlight ] = useState( false );
	const [ suggestions, setSuggestions ] = useState( {} );
	const [ selected, setSelected ] = useState( false );
	const [ isChanging, setIsChanging ] = useState( false );
	const [ productError, setProductError ] = useState( '' );

	function fetchSuggestions( search ) {
		setInFlight( true );
		return apiFetch( {
			// The search query is wrapped in quotes to ensure that the search is for
			// the exact phrase, matching the behavior of the FormTokenField component.
			path: `/wc/v2/products?search=${ encodeURIComponent( '"' + search + '"' ) }${ props.giftOnly ? '&per_page=100' : '' }`,
		} )
			.then( products => {
				const _suggestions = {};
				products.forEach( product => {
					if ( props.giftOnly && ! product.newspack_is_giftable ) {
						return;
					}
					if ( ! props.giftOnly && product.newspack_is_gift_only ) {
						return;
					}
					if ( '' !== product.price || getNYP( product ).isNYP ) {
						// Variable products will populate price with one of the variations prices.
						_suggestions[ product.id ] = `${ product.id }: ${ product.name }`;
					}
				} );
				setSuggestions( _suggestions );
			} )
			.finally( () => setInFlight( false ) );
	}
	function fetchSaved() {
		setInFlight( true );
		return apiFetch( {
			path: `/wc/v2/products/${ props.value }`,
		} )
			.then( product => {
				setSuggestions( { [ product.id ]: `${ product.id }: ${ product.name }` } );
				setSelected( product );
				setProductError( '' );
				props.onProduct( product );
			} )
			.catch( () => {
				setProductError(
					sprintf(
						// translators: %s: product ID.
						__( 'Could not find a product with ID %s. Please select a different product.', 'newspack-plugin' ),
						props.value
					)
				);
			} )
			.finally( () => setInFlight( false ) );
	}
	useEffect( () => {
		setIsChanging( false );
		if ( props.value ) {
			fetchSaved();
		} else {
			setSelected( false );
			// Clear the parent's copy too, otherwise product-derived state (e.g.
			// whether this is a donation) keeps describing the product that was
			// just removed.
			props.onProduct( {} );
		}
	}, [ props.value ] );
	function onChange( tokens ) {
		const productName = tokens[ 0 ];
		const productId = invert( suggestions )[ productName ];
		setIsChanging( false );
		props.onChange( productId );
	}
	const debouncedFetchProductSuggestions = debounce( fetchSuggestions, 200 );
	const handleInputChange = value => {
		if ( value.length > 2 ) {
			setInFlight( true );
			debouncedFetchProductSuggestions( value );
		} else {
			setInFlight( false );
		}
	};
	if ( props.value && ! productError && ! selected && inFlight ) {
		return <Spinner />;
	}
	return (
		<div className="newspack-checkout-button__product-field">
			{ selected && ! isChanging ? (
				<>
					<BaseControl label={ __( 'Product', 'newspack-plugin' ) } id="selected-product-control">
						<TextControl value={ selected.name } __next40pxDefaultSize disabled />
						<Button
							variant="link"
							onClick={ () => setIsChanging( true ) }
							aria-label={ __( 'Change the selected product', 'newspack-plugin' ) }
						>
							{ __( 'Edit', 'newspack-plugin' ) }
						</Button>
					</BaseControl>
					{ props.children }
				</>
			) : (
				<>
					<div className="newspack-checkout-button__product-field__tokenfield">
						<FormTokenField
							placeholder={ props.placeholder || __( 'Type to search for a product…', 'newspack-plugin' ) }
							label={ __( 'Product', 'newspack-plugin' ) }
							maxLength={ 1 }
							onChange={ onChange }
							onInputChange={ handleInputChange }
							suggestions={ Object.values( suggestions ) }
							__next40pxDefaultSize
						/>
						{ inFlight && <Spinner /> }
					</div>
					{ selected && (
						<Button variant="link" onClick={ () => setIsChanging( false ) }>
							{ __( 'Cancel', 'newspack-plugin' ) }
						</Button>
					) }
				</>
			) }
			{ productError && <p className="newspack-checkout-button__product-field__error">{ productError }</p> }
		</div>
	);
}

function CheckoutButtonEdit( props ) {
	const { attributes, setAttributes, className } = props;
	const { placeholder, style, text, product, price, variation, width, coupon, quantity, gift } = attributes;

	const [ productData, setProductData ] = useState( {} );
	const [ variations, setVariations ] = useState( [] );
	const [ nyp, setNYP ] = useState( false );
	// Resolved server-side, like the donation flag: a seat count is only honoured
	// for a product sold per seat, so offering the control anywhere else would
	// invite a number that is discarded at checkout. Per-seat meta lives on the
	// variation for a tiered plan, hence the separate state for the chosen one.
	const [ variationHasSeats, setVariationHasSeats ] = useState( false );
	const [ variationIsGiftable, setVariationIsGiftable ] = useState( undefined );
	const [ variationGiftSummary, setVariationGiftSummary ] = useState( undefined );
	const hasSeats = variation ? variationHasSeats : !! productData?.newspack_has_seats;

	// Resolved server-side, since a donation is not always identifiable from the
	// product meta. Variations inherit it from their parent, which is the product
	// fetched here, so the selected variation needs no separate check.
	const isDonation = !! productData?.newspack_is_donation;

	const giftData = getGiftSubscriptionsData();
	const giftAvailability = getGiftAvailability( giftData );
	const showGiftControl = !! giftData && ( 'unavailable' !== giftAvailability || !! gift );
	const giftOnly = !! gift && 'enabled' === giftAvailability;
	let isProductGiftable;
	if ( product && productData?.id ) {
		isProductGiftable = variation ? variationIsGiftable : !! productData.newspack_is_giftable;
	}
	const someVariationsNotGiftable =
		giftOnly && ! variation && !! productData?.variations?.length && variations.some( item => ! item.newspack_is_giftable );
	let giftWarning = '';
	if ( giftOnly && false === isProductGiftable ) {
		giftWarning = __( "Readers can't buy this product as a gift. Choose another product, or they'll get a regular checkout.", 'newspack-plugin' );
	} else if ( someVariationsNotGiftable ) {
		giftWarning = __(
			"Some variations of this product can't be bought as a gift, so this button opens a regular checkout. Choose one variation to sell it as a gift.",
			'newspack-plugin'
		);
	}
	const announceGiftWarning = useRef( false );
	useEffect( () => {
		if ( announceGiftWarning.current && giftWarning ) {
			speak( giftWarning );
		}
		announceGiftWarning.current = false;
	}, [ gift ] );
	let giftHelp = gift
		? __( 'Readers pay once, and it doesn’t renew. Only products that can be gifted are listed.', 'newspack-plugin' )
		: __( "Readers pay once, and it doesn't renew.", 'newspack-plugin' );
	if ( 'unavailable' === giftAvailability ) {
		giftHelp = __( "This site can't offer gift subscriptions, so this button opens a regular checkout.", 'newspack-plugin' );
	} else if ( 'disabled' === giftAvailability ) {
		giftHelp = (
			<>
				{ __( 'Gift subscriptions are off, so this button opens a regular checkout.', 'newspack-plugin' ) }{ ' ' }
				{ giftData?.settings_url ? (
					<a href={ giftData.settings_url }>{ __( 'Turn on gift subscriptions', 'newspack-plugin' ) }</a>
				) : (
					__( 'Ask an administrator to turn them on.', 'newspack-plugin' )
				) }
			</>
		);
	}
	const giftSummary = giftOnly ? getGiftSummaryLine( variation ? variationGiftSummary : productData?.newspack_gift_summary ) : '';
	const giftableVariations = giftOnly ? variations.filter( item => item.newspack_is_giftable || item.id.toString() === variation ) : variations;

	function handleProduct( data ) {
		setProductData( data );
		// Handle product variation data.
		if ( data?.variations?.length ) {
			setAttributes( { is_variable: true } );
			apiFetch( { path: `/wc/v2/products/${ data.id }/variations?per_page=100` } )
				.then( res => {
					// Remove any variations without prices set.
					const priced_variations = [];
					res.forEach( re => {
						if ( '' !== re.price || getNYP( re ).isNYP ) {
							priced_variations.push( re );
						}
					} );
					setVariations( priced_variations );
				} )
				.catch( () => setVariations( [] ) );
		} else {
			setAttributes( { is_variable: false } );
			setVariations( [] );
		}

		// Handle NYP data.
		if ( ! variation ) {
			setNYP( getNYP( data ) );
		}
	}

	useEffect( () => {
		if ( variation ) {
			apiFetch( { path: `/wc/v2/products/${ product }/variations/${ variation }` } )
				.then( res => {
					setNYP( getNYP( res ) );
					setVariationHasSeats( !! res?.newspack_has_seats );
					setVariationIsGiftable( !! res?.newspack_is_giftable );
					setVariationGiftSummary( res?.newspack_gift_summary );
				} )
				.catch( () => {
					setNYP( {} );
					setVariationHasSeats( false );
					setVariationIsGiftable( undefined );
					setVariationGiftSummary( undefined );
				} );
		} else {
			setNYP( getNYP( productData ) );
			setVariationHasSeats( false );
			setVariationIsGiftable( undefined );
			setVariationGiftSummary( undefined );
		}
	}, [ variation ] );

	useEffect( () => {
		if ( ! price && nyp?.suggestedPrice ) {
			setAttributes( { price: nyp.suggestedPrice } );
		}
	}, [ nyp ] );

	function setButtonText( newText ) {
		// Remove anchor tags from button text content.
		setAttributes( { text: newText.replace( /<\/?a[^>]*>/g, '' ) } );
	}

	const borderProps = useBorderProps( attributes );
	const colorProps = useColorProps( attributes );
	const spacingProps = useSpacingProps( attributes );
	const shadowProps = useShadowProps( attributes );
	const blockProps = useBlockProps();
	return (
		<>
			<div
				{ ...blockProps }
				className={ classnames( blockProps.className, {
					[ `wp-block-button` ]: true,
					[ `has-custom-font-size` ]: blockProps.style.fontSize,
					[ `has-custom-width wp-block-button__width-${ width }` ]: width,
				} ) }
			>
				<RichText
					aria-label={ __( 'Button text' ) }
					placeholder={ placeholder || __( 'Add text…' ) }
					value={ text }
					onChange={ value => setButtonText( value ) }
					withoutInteractiveFormatting
					className={ classnames(
						className,
						'wp-block-button__link',
						'wp-block-newspack-blocks-checkout-button__button',
						colorProps.className,
						borderProps.className,
						{
							// For backwards compatibility add style that isn't
							// provided via block support.
							'no-border-radius': style?.border?.radius === 0,
						}
					) }
					style={ {
						...borderProps.style,
						...colorProps.style,
						...spacingProps.style,
						...shadowProps.style,
					} }
					identifier="text"
				/>
			</div>
			<InspectorControls>
				<PanelBody title={ __( 'Settings', 'newspack-plugin' ) }>
					{ showGiftControl && (
						<div className="newspack-checkout-button__gift-field">
							<ToggleControl
								__nextHasNoMarginBottom
								label={ __( 'Sell as a gift', 'newspack-plugin' ) }
								help={ giftHelp }
								checked={ !! gift }
								disabled={ 'enabled' !== giftAvailability && ! gift }
								onChange={ value => {
									announceGiftWarning.current = value;
									setAttributes( { gift: value } );
								} }
							/>
							{ giftWarning && (
								<Notice status="warning" isDismissible={ false } spokenMessage="">
									{ giftWarning }
								</Notice>
							) }
						</div>
					) }
					<ProductControl
						value={ product }
						price={ price }
						giftOnly={ giftOnly }
						onChange={ value => setAttributes( { product: value, variation: '', price: '', quantity: undefined } ) }
						onProduct={ handleProduct }
					>
						{ productData?.variations?.length > 0 && (
							<>
								<CheckboxControl
									label={ __( 'Allow the reader to select the variation before checkout.', 'newspack-plugin' ) }
									checked={ ! variation }
									onChange={ value =>
										setAttributes( {
											variation: value ? '' : ( giftableVariations[ 0 ] ?? variations[ 0 ] ).id.toString(),
											price: '',
											quantity: undefined,
										} )
									}
								/>
								{ variations.length ? (
									<SelectControl
										label={ __( 'Variation', 'newspack-plugin' ) }
										help={ __( 'Select the product variation to be added to cart.', 'newspack-plugin' ) }
										value={ variation }
										disabled={ ! variation }
										options={ [
											{ label: '--', value: '' },
											...giftableVariations.map( item => ( {
												label: getVariationName( item ),
												value: item.id,
											} ) ),
										] }
										onChange={ value => setAttributes( { variation: value.toString(), price: '', quantity: undefined } ) }
									/>
								) : (
									<Spinner />
								) }
							</>
						) }
					</ProductControl>
					{ giftSummary && <p className="newspack-checkout-button__gift-summary">{ giftSummary }</p> }
					{ newspack_blocks_data?.coupons_enabled && (
						<>
							{ /*
							 * Coupons are not supported on donation products. The control is
							 * disabled rather than hidden so a code stored before the product
							 * was swapped stays visible — and removable, since the block emits
							 * it regardless of donation status.
							 */ }
							{ isDonation && (
								<Notice status={ coupon ? 'warning' : 'info' } isDismissible={ false }>
									{ coupon
										? sprintf(
												// translators: %s: the coupon code stored on the block.
												__( 'Donation products do not support coupons. "%s" will not be applied.', 'newspack-plugin' ),
												coupon
										  )
										: __( 'Donation products do not support coupons.', 'newspack-plugin' ) }
								</Notice>
							) }
							<CouponControl value={ coupon } onChange={ value => setAttributes( { coupon: value } ) } disabled={ isDonation } />
						</>
					) }
					<WidthControl selectedWidth={ width } setAttributes={ setAttributes } />
				</PanelBody>
				<PanelBody title={ __( 'After purchase', 'newspack-plugin' ) }>
					<RedirectAfterSuccess setAttributes={ setAttributes } attributes={ attributes } />
				</PanelBody>
				{ nyp?.isNYP && (
					<PanelBody title={ __( 'Name Your Price', 'newspack-plugin' ) }>
						<p>
							{ __(
								'This product has "Name Your Price" toggled on. You can set the custom price for this checkout.',
								'newspack-plugin'
							) }
						</p>
						<p>
							<strong>{ __( 'Suggested price:', 'newspack-plugin' ) }</strong> { nyp.suggestedPrice || 0 }
							{ nyp.minPrice && (
								<>
									<br />
									<strong>{ __( 'Minimum price:', 'newspack-plugin' ) }</strong> { nyp.minPrice }
								</>
							) }
							{ nyp.maxPrice && (
								<>
									<br />
									<strong>{ __( 'Maximum price:', 'newspack-plugin' ) }</strong> { nyp.maxPrice }
								</>
							) }
						</p>
						<TextControl
							type="number"
							label={ __( 'Custom Price', 'newspack-plugin' ) }
							placeholder={ nyp.suggestedPrice }
							value={ price }
							min={ parseFloat( nyp.minPrice ) || null }
							max={ parseFloat( nyp.maxPrice ) || null }
							onChange={ value => setAttributes( { price: value } ) }
							__next40pxDefaultSize
						/>
					</PanelBody>
				) }
				{ hasSeats && (
					<PanelBody title={ __( 'Seats', 'newspack-plugin' ) } initialOpen={ false }>
						<p>{ __( 'Optional. Pre-fill the number of seats. Readers can change it before paying.', 'newspack-plugin' ) }</p>
						<TextControl
							type="number"
							label={ __( 'Default seats', 'newspack-plugin' ) }
							value={ quantity || '' }
							min={ 1 }
							onChange={ value => setAttributes( { quantity: value ? parseInt( value, 10 ) : undefined } ) }
							__next40pxDefaultSize
						/>
					</PanelBody>
				) }
			</InspectorControls>
		</>
	);
}

export default CheckoutButtonEdit;
