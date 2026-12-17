/**
 * WordPress dependencies
 */
import { useInnerBlocksProps } from '@wordpress/block-editor';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import metadata from './block.json';
import Edit from './edit';
import { countdown as icon } from '../../../../packages/icons';
import colors from '../../../../packages/colors/colors.module.scss';

export const title = __( 'Content Gate Countdown', 'newspack-plugin' );

const { name } = metadata;

const { metering_period: period } = newspack_blocks.content_gate_data || {};

export { metadata, name };

export const settings = {
	title,
	icon: {
		src: icon,
		foreground: colors[ 'primary-400' ],
	},
	keywords: [
		__( 'countdown', 'newspack-plugin' ),
		__( 'content gate', 'newspack-plugin' ),
		__( 'metered', 'newspack-plugin' ),
		__( 'paywall', 'newspack-plugin' ),
		__( 'tracking', 'newspack-plugin' ),
	],
	description: __(
		'Displays how many free articles remain before the paywall, helping users track access with a real-time countdown.',
		'newspack-plugin'
	),
	template: [
		[
			'core/group',
			{
				layout: {
					type: 'flex',
					orientation: 'horizontal',
					flexWrap: 'nowrap',
					justifyContent: 'space-between',
				},
			},
			[
				[
					'core/group',
					{
						layout: {
							type: 'flex',
							orientation: 'vertical',
							flexWrap: 'nowrap',
						},
						style: {
							spacing: {
								blockGap: 'var:preset|spacing|20',
							},
						},
					},
					[
						[
							'core/group',
							{
								layout: {
									type: 'flex',
									orientation: 'horizontal',
									flexWrap: 'nowrap',
								},
								style: {
									spacing: {
										blockGap: '0.25em',
									},
								},
							},
							[
								[
									'newspack/content-gate-countdown',
									{
										fontSize: 'small',
										lock: {
											move: false,
											remove: true,
										},
										style: {
											typography: {
												fontStyle: 'normal',
												fontWeight: '700',
											},
										},
									},
								],
								[
									'core/paragraph',
									{
										content: sprintf(
											/* translators: %s is the metered period, e.g. "month" or "week". */
											__( 'free articles this %s', 'newspack-plugin' ),
											period ?? ''
										),
										fontSize: 'small',
										style: {
											typography: {
												fontStyle: 'normal',
												fontWeight: '700',
												textTransform: 'uppercase',
											},
										},
									},
								],
							],
						],
						[
							'core/paragraph',
							{
								content: sprintf(
									/* translators: %1$s is subscribe message, %2$s is sign in link */
									__( '%1$s %2$s', 'newspack-plugin' ),
									__( 'Subscribe now and get unlimited access.', 'newspack-plugin' ),
									'<a href="#signin_modal">' + __( 'Sign in to an existing account.', 'newspack-plugin' ) + '</a>'
								),
								fontSize: 'small',
								style: {
									elements: {
										link: {
											color: {
												text: 'var:preset|color|medium-gray',
											},
										},
									},
								},
								textColor: 'medium-gray',
							},
						],
					],
				],
				[
					'newspack-blocks/checkout-button',
					{
						text: __( 'Subscribe\u00A0now', 'newspack-plugin' ),
					},
				],
			],
		],
	],
	edit: Edit,
	save: () => (
		<div
			{ ...useInnerBlocksProps.save( {
				className: 'newspack-content-gate-countdown__content',
			} ) }
		/>
	),
};
