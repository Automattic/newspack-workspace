/* global newspackAudience */
/**
 * WordPress dependencies
 */
import { __, _x } from '@wordpress/i18n';
import {
	CheckboxControl,
	__experimentalToggleGroupControl as ToggleGroupControl, // eslint-disable-line @wordpress/no-unsafe-wp-apis
	__experimentalToggleGroupControlOption as ToggleGroupControlOption, // eslint-disable-line @wordpress/no-unsafe-wp-apis
	__experimentalToggleGroupControlOptionIcon as ToggleGroupControlOptionIcon, // eslint-disable-line @wordpress/no-unsafe-wp-apis
} from '@wordpress/components';
import { alignLeft, alignRight } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import { SplitSection, TextControl } from '../../../../../../packages/components/src';

/** The server cuts the name and label to this length too (My_Account_Saved_Stories::MAX_TEXT_LENGTH). */
const MAX_TEXT_LENGTH = 40;

/** The same for what the button that saves a story says (My_Account_Saved_Stories::MAX_BUTTON_LENGTH). */
const MAX_BUTTON_LENGTH = 20;

export type SavedStoriesValues = {
	my_account_saved_stories_name: string;
	my_account_saved_stories_save_label: string;
	my_account_saved_stories_saved_label: string;
	my_account_saved_stories_button_label: string;
	my_account_saved_stories_button_url: string;
	my_account_saved_stories_image_position: 'left' | 'right';
	my_account_saved_stories_image_size: 'small' | 'large';
	my_account_saved_stories_excerpt: boolean;
	my_account_saved_stories_author: boolean;
	my_account_saved_stories_author_avatar: boolean;
};

type SavedStoriesSettingsProps = {
	values: SavedStoriesValues;
	onChange: < Key extends keyof SavedStoriesValues >( key: Key, value: SavedStoriesValues[ Key ] ) => void;
	disabled: boolean;
};

export default function SavedStoriesSettings( { values, onChange, disabled }: SavedStoriesSettingsProps ) {
	const showAvatars = Boolean( newspackAudience.show_avatars );
	const canShowAvatar = showAvatars && values.my_account_saved_stories_author;
	let avatarHelp: string | undefined;
	if ( ! showAvatars ) {
		avatarHelp = __( 'Turn on Show Avatars in Settings > Discussion to use this.', 'newspack-plugin' );
	} else if ( ! canShowAvatar ) {
		avatarHelp = __( 'Turn on Show Author first.', 'newspack-plugin' );
	}
	return (
		<SplitSection.Root>
			<SplitSection.Header
				title={ __( 'Saved Stories', 'newspack-plugin' ) }
				description={ __(
					'Name the page and the button readers save stories with, and choose what the page shows. To add or remove the button, use Jetpack’s sharing buttons.',
					'newspack-plugin'
				) }
			/>
			<SplitSection.Content>
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					withMargin={ false }
					label={ __( 'Page Name', 'newspack-plugin' ) }
					help={ __( 'Readers see it in the My Account menu, on the page and on the Overview.', 'newspack-plugin' ) }
					placeholder={ __( 'Saved stories', 'newspack-plugin' ) }
					maxLength={ MAX_TEXT_LENGTH }
					value={ values.my_account_saved_stories_name }
					onChange={ ( value: string ) => onChange( 'my_account_saved_stories_name', value ) }
					disabled={ disabled }
				/>
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					withMargin={ false }
					label={ __( 'Button Label', 'newspack-plugin' ) }
					placeholder={ _x( 'Save', 'save a story to read later', 'newspack-plugin' ) }
					maxLength={ MAX_BUTTON_LENGTH }
					value={ values.my_account_saved_stories_save_label }
					onChange={ ( value: string ) => onChange( 'my_account_saved_stories_save_label', value ) }
					disabled={ disabled }
				/>
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					withMargin={ false }
					label={ __( 'Button Label After Saving', 'newspack-plugin' ) }
					help={ __( 'Selecting the button again removes the story.', 'newspack-plugin' ) }
					placeholder={ _x( 'Saved', 'the story is saved', 'newspack-plugin' ) }
					maxLength={ MAX_BUTTON_LENGTH }
					value={ values.my_account_saved_stories_saved_label }
					onChange={ ( value: string ) => onChange( 'my_account_saved_stories_saved_label', value ) }
					disabled={ disabled }
				/>
				<ToggleGroupControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					isBlock
					label={ __( 'Image Position', 'newspack-plugin' ) }
					value={ values.my_account_saved_stories_image_position }
					onChange={ value => onChange( 'my_account_saved_stories_image_position', value === 'left' ? 'left' : 'right' ) }
					disabled={ disabled }
				>
					<ToggleGroupControlOptionIcon value="left" icon={ alignLeft } label={ __( 'Left', 'newspack-plugin' ) } />
					<ToggleGroupControlOptionIcon value="right" icon={ alignRight } label={ __( 'Right', 'newspack-plugin' ) } />
				</ToggleGroupControl>
				<ToggleGroupControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					isBlock
					label={ __( 'Image Size', 'newspack-plugin' ) }
					help={ __( 'On a phone, a large image sits above the text.', 'newspack-plugin' ) }
					value={ values.my_account_saved_stories_image_size }
					onChange={ value => onChange( 'my_account_saved_stories_image_size', value === 'large' ? 'large' : 'small' ) }
					disabled={ disabled }
				>
					<ToggleGroupControlOption value="small" label={ __( 'Small', 'newspack-plugin' ) } />
					<ToggleGroupControlOption value="large" label={ __( 'Large', 'newspack-plugin' ) } />
				</ToggleGroupControl>
				<CheckboxControl
					__nextHasNoMarginBottom
					label={ __( 'Show Excerpt', 'newspack-plugin' ) }
					help={ __( 'Gated stories show an excerpt only when one is written for them, never text from the story.', 'newspack-plugin' ) }
					checked={ values.my_account_saved_stories_excerpt }
					onChange={ value => onChange( 'my_account_saved_stories_excerpt', value ) }
					disabled={ disabled }
				/>
				<CheckboxControl
					__nextHasNoMarginBottom
					label={ __( 'Show Author', 'newspack-plugin' ) }
					checked={ values.my_account_saved_stories_author }
					onChange={ value => onChange( 'my_account_saved_stories_author', value ) }
					disabled={ disabled }
				/>
				<CheckboxControl
					__nextHasNoMarginBottom
					label={ __( 'Show Author Avatar', 'newspack-plugin' ) }
					help={ avatarHelp }
					checked={ canShowAvatar && values.my_account_saved_stories_author_avatar }
					onChange={ value => onChange( 'my_account_saved_stories_author_avatar', value ) }
					disabled={ disabled || ! canShowAvatar }
				/>
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					withMargin={ false }
					label={ __( 'Empty Page Button Label', 'newspack-plugin' ) }
					help={ __( 'For readers who haven’t saved anything.', 'newspack-plugin' ) }
					placeholder={ __( 'Start reading', 'newspack-plugin' ) }
					maxLength={ MAX_TEXT_LENGTH }
					value={ values.my_account_saved_stories_button_label }
					onChange={ ( value: string ) => onChange( 'my_account_saved_stories_button_label', value ) }
					disabled={ disabled }
				/>
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					withMargin={ false }
					label={ __( 'Empty Page Button URL', 'newspack-plugin' ) }
					help={ __( 'Leave empty to send readers to the homepage.', 'newspack-plugin' ) }
					value={ values.my_account_saved_stories_button_url }
					onChange={ ( value: string ) => onChange( 'my_account_saved_stories_button_url', value ) }
					disabled={ disabled }
				/>
			</SplitSection.Content>
		</SplitSection.Root>
	);
}
