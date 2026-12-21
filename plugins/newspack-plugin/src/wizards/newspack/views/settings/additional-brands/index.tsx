/**
 * Additional Brands page.
 */

/**
 * WordPress dependencies.
 */
import { __ } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';
import { useState, useEffect } from '@wordpress/element';

/**
 * Internal dependencies.
 */
import Brands from './brands';
import BrandUpsert from './brand-upsert';
import WizardsTab from '../../../../wizards-tab';
import WizardSection from '../../../../wizards-section';
import { Router, utils } from '../../../../../../packages/components/src';
import { useWizardApiFetch } from '../../../../hooks/use-wizard-api-fetch';
import { LOGO_KEYS, TAB_PATH } from './constants';

const { Route, Switch, useHistory, useRouteMatch, useLocation } = Router;

/**
 * The logos of a brand as they are saved: by ID.
 *
 * @param brand Brand.
 */
const getLogoIds = ( brand: Brand ) =>
	Object.fromEntries(
		LOGO_KEYS.filter( key => brand.meta[ key ] ).map( key => {
			const logo = brand.meta[ key ];
			return [ key, logo instanceof Object ? logo.id : logo ];
		} )
	);

export default function AdditionalBrands() {
	const { wizardApiFetch, isFetching, cache, errorMessage, resetError } = useWizardApiFetch( 'newspack-settings/additional-brands' );

	const brandsCache = cache( '/wp/v2/brand' );

	const [ brands, setBrands ] = useState< Brand[] >( [] );
	// `isFetching` starts false and the fetch is kicked off in an effect, so an empty
	// list alone cannot tell "nothing saved" from "not asked yet". Set from `onSuccess`
	// rather than `onFinally`: the hook returns early on a cache hit without running
	// its finally callback, and a failed load must not read as "no brands".
	const [ hasLoaded, setHasLoaded ] = useState( false );
	const [ loadError, setLoadError ] = useState( '' );
	const history = useHistory();
	const location = useLocation();
	const { path } = useRouteMatch();

	useEffect( () => {
		resetError();
	}, [ location.pathname ] );

	// Gated on `hasLoaded`: this runs before the first request is issued, and caching
	// the initial empty list would answer the next visit with one the server never sent.
	useEffect( () => {
		if ( ! hasLoaded ) {
			return;
		}
		brandsCache.set( brands );
	}, [ brands, hasLoaded ] );

	const wizardScreenProps = {
		isFetching,
		headerText: __( 'Brands', 'newspack-plugin' ),
		subHeaderText: __( 'Configure brands settings', 'newspack-plugin' ),
	};

	/**
	 * Fetching brands data.
	 */
	const fetchBrands = () => {
		wizardApiFetch< Brand[] >(
			{
				path: addQueryArgs( '/wp/v2/brand', { per_page: 100 } ),
			},
			{
				onError( error: { message?: string } ) {
					setLoadError( error?.message || __( 'Brands could not be loaded.', 'newspack-plugin' ) );
				},
				onSuccess( response ) {
					setLoadError( '' );
					setHasLoaded( true );
					setBrands(
						response.map( ( brand: Brand ) => ( {
							...brand,
							meta: {
								...brand.meta,
								_theme_colors: brand.meta._theme_colors?.length ? brand.meta._theme_colors : [],
								_menus: brand.meta._menus?.length ? brand.meta._menus : [],
							},
						} ) )
					);
				},
			}
		);
	};

	const upsertBrand = ( brandId: number, brand: Brand ) => {
		// The fetch hook leaves the error in place on success, so a retry that works would
		// otherwise keep the failed attempt's notice on screen.
		resetError();
		// BrandId is NaN when inserting new brand.
		wizardApiFetch< Brand >(
			{
				path: brandId ? `/wp/v2/brand/${ brandId }` : '/wp/v2/brand',
				method: 'POST',
				data: {
					...brand,
					meta: {
						...brand.meta,
						...getLogoIds( brand ),
					},
				},
			},
			{
				onSuccess( result ) {
					setBrands( ( brandsList: Brand[] ) => {
						// Is update
						if ( 0 === brandId ) {
							return [ result, ...brandsList ];
						}
						return brandsList.map( b => ( brandId === b.id ? result : b ) );
					} );
					history.push( TAB_PATH );
				},
			}
		);
	};

	const deleteBrand = ( brand: Brand ) => {
		if ( utils.confirmAction( __( 'Are you sure you want to delete this brand?', 'newspack-plugin' ) ) ) {
			wizardApiFetch< { deleted: boolean; previous: Brand } >(
				{
					path: addQueryArgs( `/wp/v2/brand/${ brand.id }`, {
						force: true,
					} ),
					method: 'DELETE',
				},
				{
					onSuccess( result ) {
						if ( result.deleted ) {
							setBrands( oldBrands => oldBrands.filter( oldBrand => brand.id !== oldBrand.id ) );
						}
					},
				}
			);
		}
	};

	// Set together, because each change to the brands resets the form.
	const fetchLogos = async ( brandId: number, logos: Partial< Record< BrandLogoKey, number > > ) => {
		const fetched = await Promise.all(
			Object.entries( logos )
				.filter( ( [ , id ] ) => id )
				.map( ( [ key, id ] ) =>
					wizardApiFetch< Attachment >( { path: `/wp/v2/media/${ id }` } )
						.then( attachment => [ [ key, { ...attachment, url: attachment.source_url } ] ] )
						// The brand keeps the ID, so saving it loses nothing.
						.catch( () => [] )
				)
		);
		const images = Object.fromEntries( fetched.flat() );
		if ( Object.keys( images ).length ) {
			setBrands( brandsList => brandsList.map( brand => ( brandId === brand.id ? { ...brand, meta: { ...brand.meta, ...images } } : brand ) ) );
		}
	};

	useEffect( fetchBrands, [] );

	return (
		// No title: the breadcrumb's last crumb is the page's h1 on every route here, so
		// a tab heading would repeat it.
		<WizardsTab isFetching={ isFetching }>
			<WizardSection>
				<Switch>
					<Route
						exact
						path={ path }
						render={ () => (
							<Brands
								{ ...wizardScreenProps }
								brands={ brands }
								hasLoaded={ hasLoaded }
								loadError={ loadError }
								deleteBrand={ deleteBrand }
							/>
						) }
					/>
					<Route
						path={ `${ path }/new` }
						render={ () => (
							<BrandUpsert
								{ ...wizardScreenProps }
								brands={ brands }
								upsertBrand={ upsertBrand }
								fetchLogos={ fetchLogos }
								wizardApiFetch={ wizardApiFetch }
								errorMessage={ errorMessage }
							/>
						) }
					/>
					<Route
						path={ `${ path }/:brandId` }
						render={ ( { match }: { match: { params: { brandId: string } } } ) => (
							<BrandUpsert
								{ ...wizardScreenProps }
								brands={ brands }
								editBrand={ Number( match.params.brandId ) }
								upsertBrand={ upsertBrand }
								fetchLogos={ fetchLogos }
								wizardApiFetch={ wizardApiFetch }
								errorMessage={ errorMessage }
							/>
						) }
					/>
				</Switch>
			</WizardSection>
		</WizardsTab>
	);
}
