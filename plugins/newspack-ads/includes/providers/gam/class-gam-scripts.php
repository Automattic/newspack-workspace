<?php
/**
 * Newspack Ads Google Ad Manager Provider Scripts.
 *
 * @package Newspack
 */

namespace Newspack_Ads\Providers;

use Newspack_Ads\Settings;
use Newspack_Ads\Providers;
use Newspack_Ads\Providers\GAM_Model;

defined( 'ABSPATH' ) || exit;

/**
 * Google Ad Manager Scripts.
 */
final class GAM_Scripts {

	/**
	 * Initialize scripts
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'wp_head', [ __CLASS__, 'insert_gpt_header_script' ], 1 );
		add_action( 'wp_footer', [ __CLASS__, 'insert_gpt_footer_script' ], 11 );
		add_action( 'newspack_ads_before_placement_ad', [ __CLASS__, 'print_fixed_height_css' ], 10, 3 );
	}

	/**
	 * Google Publisher Tag header script.
	 */
	public static function insert_gpt_header_script() {
		if ( ! \newspack_ads_should_show_ads() ) {
			return;
		}
		if ( ! Providers::is_provider_active( 'gam' ) ) {
			return;
		}
		?>
		<script async src="https://securepubads.g.doubleclick.net/tag/js/gpt.js"></script>
		<script>
			window.googletag = window.googletag || { cmd: [] };
		</script>
		<?php
	}

	/**
	 * Google Publisher Tag configuration script.
	 */
	public static function insert_gpt_footer_script() {
		if ( ! \newspack_ads_should_show_ads() ) {
			return;
		}
		if ( ! Providers::is_provider_active( 'gam' ) ) {
			return;
		}

		$parent_network_code = GAM_Model::get_parent_network_code();
		$network_code        = GAM_Model::get_active_network_code();

		$fixed_height = Settings::get_settings( 'fixed_height' );

		$prepared_unit_data = [];
		foreach ( GAM_Model::$slots as $slot_id => $ad_unit ) {
			$ad_targeting = GAM_Model::get_ad_targeting( $ad_unit );

			$container_id = esc_attr( 'div-gpt-ad-' . $slot_id . '-0' );
			$sizes        = $ad_unit['sizes'];

			/**
			 * Filters which container elements should restrict the bounds of its
			 * inner ads.
			 *
			 * @param string[] $bounds_selectors The selectors to restrict bounds.
			 * @param array    $ad_unit          Ad unit data.
			 * @param array    $sizes            Ad unit sizes.
			 */
			$bounds_selectors = apply_filters(
				'newspack_ads_gam_bounds_selectors',
				[
					'.wp-block-column',
					'.entry-content',
					'.sidebar',
					'.widget-area',
				],
				$ad_unit,
				$sizes
			);

			/**
			 * Filters the bleed allowed to extrapolate the ad container bounds in
			 * case the bounds are strict.
			 *
			 * @param int   $bounds_bleed The amount of bleed allowed.
			 * @param array $ad_unit      Ad unit data.
			 * @param array $sizes        Ad unit sizes.
			 */
			$bounds_bleed = apply_filters( 'newspack_ads_gam_bounds_bleed', 40, $ad_unit, $sizes );

			$prepared_unit_data[ $container_id ] = [
				'placement'        => $ad_unit['placement'],
				'unique_id'        => $ad_unit['unique_id'] ?? $slot_id,
				'name'             => esc_attr( $ad_unit['name'] ),
				'code'             => esc_attr( $ad_unit['code'] ),
				'path'             => $ad_unit['path'] ?? '',
				'sizes'            => $sizes,
				'fluid'            => (bool) $ad_unit['fluid'],
				'fixed_height'     => $fixed_height,
				'targeting'        => $ad_targeting,
				'sticky'           => GAM_Model::is_sticky( $ad_unit ),
				'size_map'         => GAM_Model::get_ad_unit_size_map( $ad_unit ),
				'bounds_selectors' => $bounds_selectors,
				'bounds_bleed'     => (int) $bounds_bleed ?? 0,
				'initial_display'  => apply_filters( 'newspack_ads_gam_ad_unit_initial_display', null, $ad_unit, $sizes ),
			];
		}

		// Gather common targeting data and remove from ad unit targeting.
		$common_targeting = [];
		if ( 1 < count( $prepared_unit_data ) ) {
			$common_targeting = array_uintersect_assoc(
				...array_values( array_column( $prepared_unit_data, 'targeting' ) ),
				...[
					function( $a, $b ) {
							return $a === $b ? 0 : 1;
					},
				]
			);
			foreach ( $prepared_unit_data as $container_id => $ad_unit ) {
				$prepared_unit_data[ $container_id ]['targeting'] = array_diff_key( $ad_unit['targeting'], $common_targeting );
			}
		}

		$ad_config = [
			'network_code'         => esc_attr( $parent_network_code ? $parent_network_code . ',' . $network_code : $network_code ),
			'disable_initial_load' => (bool) apply_filters( 'newspack_ads_disable_gtag_initial_load', false ),
		];

		/**
		 * Filters the ad config data parsed for gtag.
		 *
		 * @param array $ad_config Ad config data.
		 */
		$ad_config = apply_filters( 'newspack_ads_gtag_ad_config', $ad_config );

		/**
		 * Filters the ads data parsed for gtag.
		 *
		 * @param array $data {
		 *   Ads data parsed for gtag inline script, by the ID of each ad's container.
		 *
		 *   @type string $unique_id The ID of the ad displayed, such as its placement's. Shared by an ad's repeats on the page.
		 *   @type string $name      Ad name.
		 *   @type string $code      Ad code.
		 *   @type array  $sizes     Ad sizes.
		 *   @type bool   $fluid     Whether the ad is fluid.
		 *   @type array  $targeting Ad targeting.
		 *   @type bool   $sticky    Whether the ad is sticky.
		 * }
		 */
		$prepared_unit_data = apply_filters( 'newspack_ads_gtag_ads_data', $prepared_unit_data );

		do_action( 'newspack_ads_gtag_before_script', $ad_config, $prepared_unit_data );

		ob_start();
		self::print_gpt_script( $ad_config, $prepared_unit_data, $common_targeting );
		echo apply_filters( 'newspack_ads_frontend_js', ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		do_action( 'newspack_ads_gtag_after_script', $ad_config, $prepared_unit_data );
	}

	/**
	 * Print GPT/GAM script.
	 *
	 * @param array $ad_config          Ad config.
	 * @param array $prepared_unit_data Ad unit data.
	 * @param array $common_targeting   Common targeting.
	 */
	private static function print_gpt_script( $ad_config, $prepared_unit_data, $common_targeting ) {
		?>
		<script>
			( function() {
				var ad_config = <?php echo wp_json_encode( $ad_config ); ?>;
				var all_ad_units = <?php echo wp_json_encode( $prepared_unit_data ); ?>;
				var common_targeting = <?php echo wp_json_encode( $common_targeting ); ?>;
				var defined_ad_units = {};

				var boundsContainers = {};

				function inOrPastViewport( element ) {
					var bounding = element.getBoundingClientRect();
					return (
						bounding.right <= ( window.innerWidth || document.documentElement.clientWidth ) &&
						bounding.bottom <= ( window.innerHeight || document.documentElement.clientHeight )
					);
				}

				for ( var container_id in all_ad_units ) {
					var ad_unit = all_ad_units[ container_id ];
					var container = document.querySelector( '#' + container_id );
					if ( ! container ) {
						continue;
					}
					ad_unit.in_viewport = inOrPastViewport( container );
					container.ad_unit = ad_unit;
					<?php
					/**
					 * Identify the bounds container for this slot and use its offset
					 * width as bounds width.
					 */
					?>
					var boundsWidth = 0;
					findContainer:
					for ( var i = 0; i < ad_unit['bounds_selectors'].length; i++ ) {
						var selector = ad_unit['bounds_selectors'][ i ];
						if ( typeof boundsContainers[ selector ] === 'undefined' ) {
							boundsContainers[ selector ] = document.querySelectorAll( selector );
						}
						if ( boundsContainers[ selector ].length ) {
							for( var j = 0; j < boundsContainers[ selector ].length; j++ ) {
								var boundsContainer = boundsContainers[ selector ][ j ];
								if ( boundsContainer.contains( container ) ) {
									boundsWidth = boundsContainer.offsetWidth;
									break findContainer;
								}
							}
						}
					}
					<?php
					/**
					 * Iterate and remove size map rules with viewport larger than the
					 * container width, if a bounds container is identified.
					 *
					 * The available width is the bigger of the bounds container width or
					 * the direct parent offset width.
					 */
					?>
					var shouldUseBounds = !! boundsWidth;
					var availableWidth = window.innerWidth;
					if ( shouldUseBounds ) {
						var containerWidth = container.parentNode.offsetWidth;
						availableWidth = Math.max( boundsWidth, containerWidth ) + parseInt( ad_unit['bounds_bleed'] );
						for ( viewportWidth in ad_unit['size_map'] ) {
							var width = parseInt( viewportWidth );
							if ( width > availableWidth ) {
								delete ad_unit['size_map'][ viewportWidth ];
							}
						}
					}
					<?php
					/**
					 * Set fixed height on parentNode for slots within viewport. Slots
					 * outside of the viewport will have 'auto' height.
					 */
					?>
					if ( ad_unit.fixed_height.active && ! ad_unit.sticky ) {
						var height = 'auto';
						var prop = 'height';
						if ( ad_unit.in_viewport ) {
							for ( viewportWidth in ad_unit.size_map ) {
								if ( viewportWidth < availableWidth ) {
									height = 0;
									for ( size in ad_unit.size_map[ viewportWidth ] ) {
										height = Math.max( height, ad_unit.size_map[ viewportWidth ][ size ][1] );
									}
								}
							}
							if ( ad_unit.fixed_height.use_max_height && ad_unit.fixed_height.max_height < height ) {
								height = ad_unit.fixed_height.max_height;
								prop = 'min-height';
							}
							height = height + 'px';
						}
						container.parentNode.style[prop] = height;
					}
				}
				googletag.cmd.push(function() {
					for ( var container_id in all_ad_units ) {
						var ad_unit = all_ad_units[ container_id ];
						var container = document.querySelector( '#' + container_id );
						if ( ! container ) {
							continue;
						}

						var slotSizes = ad_unit['sizes'];
						if ( ad_unit['fluid'] ) {
							slotSizes = slotSizes.concat( 'fluid' );
						}

						var codeParts = [ ad_config['network_code'] ];
						if ( ad_unit.path && ad_unit.path.length ) {
							codeParts = codeParts.concat( ad_unit.path.map( function( parent ) {
								return parent['code'];
							} ) );
						}
						codeParts.push( ad_unit['code'] );
						var code = '/' + codeParts.join( '/' );
						defined_ad_units[ container_id ] = googletag.defineSlot(
							code,
							slotSizes,
							container_id
						).addService( googletag.pubads() );

						for ( var target_key in common_targeting ) {
							defined_ad_units[ container_id ].setTargeting( target_key, common_targeting[ target_key ] );
						}
						for ( var target_key in ad_unit['targeting'] ) {
							defined_ad_units[ container_id ].setTargeting( target_key, ad_unit['targeting'][ target_key ] );
						}

						<?php
						/**
						 * Build and set the responsive mapping.
						 *
						 * @see https://developers.google.com/doubleclick-gpt/guides/ad-sizes#responsive_ads
						 */
						?>
						var mapping = googletag.sizeMapping();
						<?php
						// Default base is to not show ads.
						?>
						var baseSizes = [];
						<?php
						// If the ad unit is fluid, base includes fluid.
						?>
						if( ad_unit['fluid'] ) {
							baseSizes = baseSizes.concat( 'fluid' );
						}
						<?php
						// Apply size map rules.
						?>
						for ( viewportWidth in ad_unit['size_map'] ) {
							var width = parseInt( viewportWidth );
							var mappedSizes = ad_unit['size_map'][ viewportWidth ];
							mapping.addSize( [ width, 0 ], baseSizes.concat( mappedSizes ) );
						}
						if ( ad_unit['sticky'] ) {
							mapping.addSize( [600, 0], baseSizes );
							var stickyContainer = container.parentNode;
							var stickyClose = stickyContainer.querySelector( 'button.newspack_sticky_ad__close' );
							var initialBodyPadding = document.body.style.paddingBottom;
							if ( stickyClose ) {
								stickyClose.addEventListener( 'click', function() {
									stickyContainer.parentNode.removeChild( stickyContainer );
									document.body.style.paddingBottom = initialBodyPadding;
								} );
							}
						}
						<?php
						// On viewports smaller than the smallest ad size, don't show any ads.
						?>
						mapping.addSize( [0, 0], baseSizes );
						defined_ad_units[ container_id ].defineSizeMapping( mapping.build() );
					}

					if ( ad_config['disable_initial_load'] ) {
						googletag.pubads().disableInitialLoad();
					}
					googletag.pubads().collapseEmptyDivs();
					googletag.pubads().enableSingleRequest();
					googletag.enableServices();

					for ( var container_id in defined_ad_units ) {
						googletag.display( container_id );
					}

					googletag.pubads().addEventListener( 'slotRenderEnded', function( event ) {
						var container = document.getElementById( event.slot.getSlotElementId() );
						if ( ! container ) {
							return;
						}
						var ad_unit = container.ad_unit;
						if ( ! ad_unit ) {
							return;
						}
						if ( event.size ) {
							container._size = event.size;
						}
						<?php
						/**
						 * Lock fixed height ad unit size mapping to prevent larger
						 * creatives to render on refresh control.
						 */
						?>
						if ( ad_unit.fixed_height.active && container.parentNode.style.height === 'auto' && event.size ) {
							container.parentNode.style.height = event.size[1] + 'px';
							event.slot.defineSizeMapping( googletag.sizeMapping().addSize( [ 0, 0 ], event.size ).build() );
						}
						<?php
						/**
						 * Handle slot visibility.
						 */
						?>
						if ( ad_unit.initial_display ) {
							container.style.display = ad_unit.initial_display;
						}
						if ( event.isEmpty && ( ad_unit.sticky || ! ad_unit.fixed_height.active || ( ad_unit.fixed_height.active && ! ad_unit.in_viewport ) ) ) {
							container.parentNode.style.display = 'none';
						} else {
							container.parentNode.style.display = 'flex';
						}
						<?php
						/**
						 * Identify fluid rendered ad and fix iframe width.
						 * GPT currently sets the iframe with `min-width` set to 100% and property `width` set to 0.
						 * This causes the iframe to be rendered with 0 width.
						 */
						?>
						var sizes = event.slot.getSizes();
						if (
							( event.size === null || event.size[0] === 0 ) &&
							Array.isArray( sizes ) && sizes.indexOf( 'fluid' ) !== -1
						) {
							if ( container ) {
								var iframe = container.querySelector( 'iframe' );
								if ( iframe ) {
									iframe.style.width = '100%';
								}
							}
						}
					} );
					<?php
					/**
					 * Handle Sticky Ads Rendering.
					 */
					?>
					googletag.pubads().addEventListener( 'slotRenderEnded', function( event ) {
						var container = document.getElementById( event.slot.getSlotElementId() );
						if ( ! container ) {
							return;
						}
						var ad_unit = container.ad_unit;
						if ( ! ad_unit || ! ad_unit.sticky ) {
							return;
						}
						if ( ! event.isEmpty ) {
							stickyContainer.style.display = 'flex';
							document.body.style.paddingBottom = stickyContainer.clientHeight + 'px';
						}
					} );
					<?php
					/**
					 * Sticky header & sticky ad handling.
					 *
					 * If the site uses sticky header and a sticky ad, the ad should
					 * be offset by the header height in order to stack the sticky
					 * elements on top of each other.
					 */
					?>
					( function () {
						var stickyAd = document.querySelector( '.h-stk .stick-to-top:last-child' );
						var siteHeader = document.querySelector( '.h-stk .site-header' );
						if ( stickyAd && siteHeader ) {
							stickyAd.style.top = 'calc(' + siteHeader.offsetHeight + 'px + 1rem)';
						}
					} )();
				} );
			} )();
		</script>
		<?php
	}

	/**
	 * Print media queries CSS to apply a fixed height to placements.
	 *
	 * @param string $placement_key  The placement key.
	 * @param string $hook_key       The placement hook hey.
	 * @param array  $placement_data The placement data.
	 */
	public static function print_fixed_height_css( $placement_key, $hook_key, $placement_data ) {
		if ( ! \newspack_ads_should_show_ads() ) {
			return;
		}
		// The sticky placement doesn't cause layout shift to require fixed height.
		if ( $placement_key === 'sticky' ) {
			return;
		}
		if ( ! Providers::is_provider_active( 'gam' ) ) {
			return;
		}
		if ( 'gam' !== $placement_data['provider'] ) {
			return;
		}

		$fixed_height = Settings::get_settings( 'fixed_height' );
		if ( ! $fixed_height['active'] ) {
			return;
		}

		$get_height = function( $height ) use ( $fixed_height ) {
			if ( $fixed_height['use_max_height'] && ! empty( $fixed_height['max_height'] ) ) {
				$height = min( $height, $fixed_height['max_height'] );
			}
			return sprintf( '%spx', $height );
		};

		$ad_units    = GAM_Model::get_ad_units( false );
		$ad_unit_idx = array_search( $placement_data['ad_unit'], array_column( $ad_units, 'id' ) );
		if ( false === $ad_unit_idx ) {
			return;
		}
		$ad_unit      = $ad_units[ $ad_unit_idx ];
		$container_id = esc_attr( sprintf( '.newspack_global_ad.%s', $placement_key ) );
		$size_map     = GAM_Model::get_ad_unit_size_map( $ad_unit );
		echo '<style>';
		foreach ( $size_map as $viewport_width => $sizes ) {
			$height = max( array_column( $sizes, 1 ) );
			$css    = sprintf( ' @media ( min-width: %1$dpx ) { %2$s { min-height: %3$dpx; } } ', $viewport_width, $container_id, $get_height( $height ) );
			echo esc_html( $css );
		}
		echo '</style>';
	}
}
GAM_Scripts::init();
