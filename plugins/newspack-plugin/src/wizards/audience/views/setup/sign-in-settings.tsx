/**
 * Audience Management > Configuration > Sign In.
 */

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { useEffect, useState } from '@wordpress/element';
import {
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalToggleGroupControl as ToggleGroupControl,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalToggleGroupControlOption as ToggleGroupControlOption,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalToggleGroupControlOptionIcon as ToggleGroupControlOptionIcon,
} from '@wordpress/components';
import { alignLeft, alignRight } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import { ImageUpload, SplitSection } from '../../../../../packages/components/src';
import type { ImageAttachment } from '../../../../../packages/components/src/image-upload';

type SignInSettingsProps = {
	config: Config;
	updateConfig: ( key: string, value: unknown ) => void;
	media?: SignInMedia;
};

export default function SignInSettings( { config, updateConfig, media }: SignInSettingsProps ) {
	const [ logo, setLogo ] = useState< ImageAttachment | null >( media?.logo ?? null );
	const [ image, setImage ] = useState< ImageAttachment | null >( media?.image ?? null );

	useEffect( () => {
		setLogo( media?.logo ?? null );
		setImage( media?.image ?? null );
	}, [ media ] );

	const isPage = config.sign_in_display === 'page';

	return (
		<SplitSection.Root>
			<SplitSection.Header
				title={ __( 'Sign In', 'newspack-plugin' ) }
				description={ __(
					"Readers sign in through a modal over the page they're reading, or on a full page of its own.",
					'newspack-plugin'
				) }
			/>
			<SplitSection.Content>
				<ToggleGroupControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					isBlock
					label={ __( 'Where Readers Sign In', 'newspack-plugin' ) }
					value={ isPage ? 'page' : 'modal' }
					onChange={ value => updateConfig( 'sign_in_display', value ) }
				>
					<ToggleGroupControlOption value="modal" label={ __( 'Modal', 'newspack-plugin' ) } />
					<ToggleGroupControlOption value="page" label={ __( 'Page', 'newspack-plugin' ) } />
				</ToggleGroupControl>
				{ isPage && (
					<>
						<ImageUpload
							withMargin={ false }
							label={ __( 'Logo', 'newspack-plugin' ) }
							help={ __(
								"Optional. Without one, the page shows the site icon, or the site logo if there's no icon, or the site title if there's neither.",
								'newspack-plugin'
							) }
							actionLabels={ {
								upload: __( 'Upload Logo', 'newspack-plugin' ),
								replace: __( 'Replace Logo', 'newspack-plugin' ),
								remove: __( 'Remove Logo', 'newspack-plugin' ),
							} }
							image={ logo }
							onChange={ attachment => {
								setLogo( attachment );
								updateConfig( 'sign_in_logo', attachment?.id ?? 0 );
							} }
						/>
						<ImageUpload
							withMargin={ false }
							label={ __( 'Image', 'newspack-plugin' ) }
							help={ __( 'Optional. Appears beside the form, and is hidden on small screens.', 'newspack-plugin' ) }
							actionLabels={ {
								upload: __( 'Upload Image', 'newspack-plugin' ),
								replace: __( 'Replace Image', 'newspack-plugin' ),
								remove: __( 'Remove Image', 'newspack-plugin' ),
							} }
							image={ image }
							onChange={ attachment => {
								setImage( attachment );
								updateConfig( 'sign_in_image', attachment?.id ?? 0 );
							} }
						/>
						{ Boolean( image ) && (
							<ToggleGroupControl
								__nextHasNoMarginBottom
								__next40pxDefaultSize
								isBlock
								label={ __( 'Image Position', 'newspack-plugin' ) }
								value={ config.sign_in_image_position === 'left' ? 'left' : 'right' }
								onChange={ value => updateConfig( 'sign_in_image_position', value ) }
							>
								<ToggleGroupControlOptionIcon value="left" icon={ alignLeft } label={ __( 'Left', 'newspack-plugin' ) } />
								<ToggleGroupControlOptionIcon value="right" icon={ alignRight } label={ __( 'Right', 'newspack-plugin' ) } />
							</ToggleGroupControl>
						) }
					</>
				) }
			</SplitSection.Content>
		</SplitSection.Root>
	);
}
