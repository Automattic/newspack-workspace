/* eslint-disable @wordpress/no-unsafe-wp-apis */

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

declare const newspack_blocks_data: Window[ 'newspack_blocks_data' ];

type WooProductMeta = { key: string; value: string };

type WooProduct = {
	id: number;
	name: string;
	price: string;
	meta_data?: WooProductMeta[];
	variations?: number[];
	newspack_has_seats?: boolean;
	newspack_is_donation?: boolean;
	newspack_is_giftable?: boolean;
	newspack_is_gift_only?: boolean;
	newspack_gift_summary?: string | null;
};

type WooVariation = {
	id: number;
	price: string;
	meta_data?: WooProductMeta[];
	attributes: Array< { name: string; option: string } >;
	newspack_has_seats?: boolean;
	newspack_is_giftable?: boolean;
	newspack_gift_summary?: string | null;
};

type NYPInfo = {
	isNYP?: boolean;
	suggestedPrice?: string;
	minPrice?: string;
	maxPrice?: string;
};

type CheckoutButtonAttributes = {
	placeholder?: string;
	style?: {
		border?: { radius?: number };
		typography?: { fontSize?: string | number };
	};
	text?: string;
	product?: string;
	price: string;
	variation?: string;
	width?: number;
	is_variable?: boolean;
	afterSuccessBehavior: string;
	afterSuccessButtonLabel: string;
	afterSuccessURL: string;
	coupon?: string;
	quantity?: number;
	gift?: boolean;
};

type SetAttributes = ( attributes: Partial< CheckoutButtonAttributes > ) => void;

function getVariationName( variation: WooVariation ) {
	const attributes = [];
	for ( const attribute of variation.attributes ) {
		attributes.push( attribute.name + ': ' + attribute.option );
	}
	return attributes.join( ', ' );
}

function getNYP( product?: { meta_data?: WooProductMeta[] } ): NYPInfo {
	return {
		isNYP: newspack_blocks_data?.can_use_name_your_price && product?.meta_data?.some( meta => meta.key === '_nyp' && meta.value === 'yes' ),
		suggestedPrice: product?.meta_data?.find( meta => meta.key === '_suggested_price' )?.value,
		minPrice: product?.meta_data?.find( meta => meta.key === '_min_price' )?.value,
		maxPrice: product?.meta_data?.find( meta => meta.key === '_maximum_price' )?.value,
	};
}

function WidthControl( { selectedWidth, setAttributes }: { selectedWidth?: number; setAttributes: SetAttributes } ) {
	function handleChange( newWidth: number ) {
		// Check if we are toggling the width off
		const width = selectedWidth === newWidth ? undefined : newWidth;

		// Update attributes.
		setAttributes( { width } );
	}

	return (
		<ToggleGroupControl
			label={ __( 'Width', 'newspack-blocks' ) }
			value={ selectedWidth ? String( selectedWidth ) : undefined }
			onChange={ ( value: string | undefined ) => handleChange( parseFloat( value as string ) ) }
			isBlock
			__next40pxDefaultSize
		>
			{ [ 25, 50, 75, 100 ].map( widthValue => (
				<ToggleGroupControlOption key={ widthValue } label={ `${ widthValue }%` } value={ String( widthValue ) } />
			) ) }
		</ToggleGroupControl>
	);
}

type ProductControlProps = {
	value?: string;
	price?: string;
	placeholder?: string;
	onChange: ( productId: string | undefined ) => void;
	onProduct: ( product: Partial< WooProduct > ) => void;
	giftOnly?: boolean;
	children?: import('react').ReactNode;
};

function ProductControl( props: ProductControlProps ) {
	const [ inFlight, setInFlight ] = useState( false );
	const [ suggestions, setSuggestions ] = useState< Record< string, string > >( {} );
	const [ selected, setSelected ] = useState< WooProduct | false >( false );
	const [ isChanging, setIsChanging ] = useState( false );
	const [ productError, setProductError ] = useState( '' );

	function fetchSuggestions( search: string ) {
		setInFlight( true );
		return apiFetch< WooProduct[] >( {
			// The search query is wrapped in quotes to ensure that the search is for
			// the exact phrase, matching the behavior of the FormTokenField component.
			path: `/wc/v2/products?search=${ encodeURIComponent( '"' + search + '"' ) }${ props.giftOnly ? '&per_page=100' : '' }`,
		} )
			.then( products => {
				const _suggestions: Record< string, string > = {};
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
		return apiFetch< WooProduct >( {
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
						__( 'Could not find a product with ID %s. Please select a different product.', 'newspack-blocks' ),
						// fetchSaved() only runs when props.value is set (see the effect below).
						props.value as string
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
	function onChange( tokens: ( string | { value: string } )[] ) {
		const productName = tokens[ 0 ];
		const productId = invert( suggestions )[ productName as string ];
		setIsChanging( false );
		props.onChange( productId );
	}
	const debouncedFetchProductSuggestions = debounce( fetchSuggestions, 200 );
	const handleInputChange = ( value: string ) => {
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
					<BaseControl label={ __( 'Product', 'newspack-blocks' ) } id="selected-product-control">
						<TextControl value={ selected.name } __next40pxDefaultSize disabled />
						<Button
							variant="link"
							onClick={ () => setIsChanging( true ) }
							aria-label={ __( 'Change the selected product', 'newspack-blocks' ) }
						>
							{ __( 'Edit', 'newspack-blocks' ) }
						</Button>
					</BaseControl>
					{ props.children }
				</>
			) : (
				<>
					<div className="newspack-checkout-button__product-field__tokenfield">
						<FormTokenField
							placeholder={ props.placeholder || __( 'Type to search for a product…', 'newspack-blocks' ) }
							label={ __( 'Product', 'newspack-blocks' ) }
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
							{ __( 'Cancel', 'newspack-blocks' ) }
						</Button>
					) }
				</>
			) }
			{ productError && <p className="newspack-checkout-button__product-field__error">{ productError }</p> }
		</div>
	);
}

function CheckoutButtonEdit( props: { attributes: CheckoutButtonAttributes; setAttributes: SetAttributes; className?: string } ) {
	const { attributes, setAttributes, className } = props;
	const { placeholder, style, text, product, price, variation, width, coupon, quantity, gift } = attributes;

	const [ productData, setProductData ] = useState< Partial< WooProduct > >( {} );
	const [ variations, setVariations ] = useState< WooVariation[] >( [] );
	const [ nyp, setNYP ] = useState< NYPInfo | false >( false );
	// Resolved server-side, like the donation flag: a seat count is only honoured
	// for a product sold per seat, so offering the control anywhere else would
	// invite a number that is discarded at checkout. Per-seat meta lives on the
	// variation for a tiered plan, hence the separate state for the chosen one.
	const [ variationHasSeats, setVariationHasSeats ] = useState( false );
	const [ variationIsGiftable, setVariationIsGiftable ] = useState< boolean | undefined >( undefined );
	const [ variationGiftSummary, setVariationGiftSummary ] = useState< string | null | undefined >( undefined );
	const hasSeats = variation ? variationHasSeats : !! productData?.newspack_has_seats;

	// Resolved server-side, since a donation is not always identifiable from the
	// product meta. Variations inherit it from their parent, which is the product
	// fetched here, so the selected variation needs no separate check.
	const isDonation = !! productData?.newspack_is_donation;

	const giftData = getGiftSubscriptionsData();
	const giftAvailability = getGiftAvailability( giftData );
	const showGiftControl = !! giftData && ( 'unavailable' !== giftAvailability || !! gift );
	const giftOnly = !! gift && 'enabled' === giftAvailability;
	let isProductGiftable: boolean | undefined;
	if ( product && productData?.id ) {
		isProductGiftable = variation ? variationIsGiftable : !! productData.newspack_is_giftable;
	}
	const someVariationsNotGiftable =
		giftOnly && ! variation && !! productData?.variations?.length && variations.some( item => ! item.newspack_is_giftable );
	let giftWarning = '';
	if ( giftOnly && false === isProductGiftable ) {
		giftWarning = __( "Readers can't buy this product as a gift. Choose another product, or they'll get a regular checkout.", 'newspack-blocks' );
	} else if ( someVariationsNotGiftable ) {
		giftWarning = __(
			"Some variations of this product can't be bought as a gift, so this button opens a regular checkout. Choose one variation to sell it as a gift.",
			'newspack-blocks'
		);
	}
	const announceGiftWarning = useRef( false );
	useEffect( () => {
		if ( announceGiftWarning.current && giftWarning ) {
			speak( giftWarning );
		}
		announceGiftWarning.current = false;
	}, [ gift ] );
	let giftHelp: import('react').ReactNode = gift
		? __( 'Readers pay once, and it doesn’t renew. Only products that can be gifted are listed.', 'newspack-blocks' )
		: __( "Readers pay once, and it doesn't renew.", 'newspack-blocks' );
	if ( 'unavailable' === giftAvailability ) {
		giftHelp = __( "This site can't offer gift subscriptions, so this button opens a regular checkout.", 'newspack-blocks' );
	} else if ( 'disabled' === giftAvailability ) {
		giftHelp = (
			<>
				{ __( 'Gift subscriptions are off, so this button opens a regular checkout.', 'newspack-blocks' ) }{ ' ' }
				{ giftData?.settings_url ? (
					<a href={ giftData.settings_url }>{ __( 'Turn on gift subscriptions', 'newspack-blocks' ) }</a>
				) : (
					__( 'Ask an administrator to turn them on.', 'newspack-blocks' )
				) }
			</>
		);
	}
	const giftSummary = giftOnly ? getGiftSummaryLine( variation ? variationGiftSummary : productData?.newspack_gift_summary ) : '';
	const giftableVariations = giftOnly ? variations.filter( item => item.newspack_is_giftable || item.id.toString() === variation ) : variations;

	function handleProduct( data: Partial< WooProduct > ) {
		setProductData( data );
		// Handle product variation data.
		if ( data?.variations?.length ) {
			setAttributes( { is_variable: true } );
			apiFetch< WooVariation[] >( { path: `/wc/v2/products/${ data.id }/variations?per_page=100` } )
				.then( res => {
					// Remove any variations without prices set.
					const priced_variations: WooVariation[] = [];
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
			apiFetch< WooVariation >( { path: `/wc/v2/products/${ product }/variations/${ variation }` } )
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
		if ( ! price && nyp && nyp.suggestedPrice ) {
			setAttributes( { price: nyp.suggestedPrice } );
		}
	}, [ nyp ] );

	function setButtonText( newText: string ) {
		// Remove anchor tags from button text content.
		setAttributes( { text: newText.replace( /<\/?a[^>]*>/g, '' ) } );
	}

	const borderProps = useBorderProps( attributes );
	const colorProps = useColorProps( attributes );
	const spacingProps = useSpacingProps( attributes );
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
					onChange={ ( value: string ) => setButtonText( value ) }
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
					} }
					identifier="text"
				/>
			</div>
			<InspectorControls>
				<PanelBody title={ __( 'Settings', 'newspack-blocks' ) }>
					{ showGiftControl && (
						<div className="newspack-checkout-button__gift-field">
							<ToggleControl
								__nextHasNoMarginBottom
								label={ __( 'Sell as a gift', 'newspack-blocks' ) }
								help={ giftHelp }
								checked={ !! gift }
								disabled={ 'enabled' !== giftAvailability && ! gift }
								onChange={ ( value: boolean ) => {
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
						{ ( productData?.variations?.length ?? 0 ) > 0 && (
							<>
								<CheckboxControl
									label={ __( 'Allow the reader to select the variation before checkout.', 'newspack-blocks' ) }
									checked={ ! variation }
									onChange={ ( value: boolean ) =>
										setAttributes( {
											variation: value ? '' : ( giftableVariations[ 0 ] ?? variations[ 0 ] ).id.toString(),
											price: '',
											quantity: undefined,
										} )
									}
								/>
								{ variations.length ? (
									<SelectControl
										label={ __( 'Variation', 'newspack-blocks' ) }
										help={ __( 'Select the product variation to be added to cart.', 'newspack-blocks' ) }
										value={ variation }
										disabled={ ! variation }
										options={ [
											{ label: '--', value: '' },
											...giftableVariations.map( item => ( {
												label: getVariationName( item ),
												value: item.id,
											} ) ),
										] }
										onChange={ ( value: string ) =>
											setAttributes( { variation: value.toString(), price: '', quantity: undefined } )
										}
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
												__( 'Donation products do not support coupons. "%s" will not be applied.', 'newspack-blocks' ),
												coupon
										  )
										: __( 'Donation products do not support coupons.', 'newspack-blocks' ) }
								</Notice>
							) }
							<CouponControl value={ coupon || '' } onChange={ value => setAttributes( { coupon: value } ) } disabled={ isDonation } />
						</>
					) }
					<WidthControl selectedWidth={ width } setAttributes={ setAttributes } />
				</PanelBody>
				<PanelBody title={ __( 'After purchase', 'newspack-blocks' ) }>
					<RedirectAfterSuccess setAttributes={ setAttributes } attributes={ attributes } />
				</PanelBody>
				{ nyp && nyp.isNYP && (
					<PanelBody title={ __( 'Name Your Price', 'newspack-blocks' ) }>
						<p>
							{ __(
								'This product has "Name Your Price" toggled on. You can set the custom price for this checkout.',
								'newspack-blocks'
							) }
						</p>
						<p>
							<strong>{ __( 'Suggested price:', 'newspack-blocks' ) }</strong> { nyp.suggestedPrice || 0 }
							{ nyp.minPrice && (
								<>
									<br />
									<strong>{ __( 'Minimum price:', 'newspack-blocks' ) }</strong> { nyp.minPrice }
								</>
							) }
							{ nyp.maxPrice && (
								<>
									<br />
									<strong>{ __( 'Maximum price:', 'newspack-blocks' ) }</strong> { nyp.maxPrice }
								</>
							) }
						</p>
						<TextControl
							type="number"
							label={ __( 'Custom Price', 'newspack-blocks' ) }
							placeholder={ nyp.suggestedPrice }
							value={ price }
							min={ ( parseFloat( nyp.minPrice as string ) || null ) as number | undefined }
							max={ ( parseFloat( nyp.maxPrice as string ) || null ) as number | undefined }
							onChange={ ( value: string ) => setAttributes( { price: value } ) }
							__next40pxDefaultSize
						/>
					</PanelBody>
				) }
				{ hasSeats && (
					<PanelBody title={ __( 'Seats', 'newspack-blocks' ) } initialOpen={ false }>
						<p>{ __( 'Optional. Pre-fill the number of seats. Readers can change it before paying.', 'newspack-blocks' ) }</p>
						<TextControl
							type="number"
							label={ __( 'Default seats', 'newspack-blocks' ) }
							value={ quantity || '' }
							min={ 1 }
							onChange={ ( value: string ) => setAttributes( { quantity: value ? parseInt( value, 10 ) : undefined } ) }
							__next40pxDefaultSize
						/>
					</PanelBody>
				) }
			</InspectorControls>
		</>
	);
}

export default CheckoutButtonEdit;
