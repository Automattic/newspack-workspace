/**
 * WordPress dependencies
 */
import { useLayoutEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Icon, check } from '@wordpress/icons';
import { Badge, Stack, Tabs, Text } from '@wordpress/ui';

/**
 * External dependencies
 */
import { ai } from 'newspack-icons';
import {
	DURATION_COLOR,
	DURATION_EXIT,
	DURATION_REVEAL,
	EASE_COLOR,
	EASE_OUT,
	ENTER_OFFSET,
	prefersReducedMotion,
	travelDuration,
} from 'newspack-motion';

/**
 * Internal dependencies
 */
import { JOBS, SETTINGS, type Job, type JobId } from './data';
import { JOB_ICONS } from './job-icon';
import './examples.scss';

const EXAMPLES: JobId[] = [ 'look', 'build', 'revenue', 'titles', 'custom' ];

// The publication in the examples. It's made up.
const PUBLICATION = 'The Riverbend Gazette';

const Result = ( { result }: { result: Job[ 'result' ] } ) => {
	switch ( result.type ) {
		case 'stories':
			return (
				<ul className="newspack-ai-example__stories">
					{ result.stories.map( ( [ title, section ] ) => (
						<li key={ title } data-part>
							<strong>{ title }</strong>
							<span>{ section }</span>
						</li>
					) ) }
				</ul>
			);
		case 'form':
			return (
				<div className="newspack-ai-example__form">
					<strong data-part>{ result.heading }</strong>
					{ result.fields.map( field => (
						<span key={ field } data-part>
							{ field }
						</span>
					) ) }
					<b data-part>{ result.button }</b>
				</div>
			);
		case 'report':
			return (
				<div className="newspack-ai-example__report">
					<p data-part>
						<strong>{ result.change }</strong>
						{ result.detail }
					</p>
					<dl>
						{ result.bars.map( ( [ label, value, share ] ) => (
							<div key={ label } data-part>
								<dt>{ label }</dt>
								<dd>
									{ value }
									<span data-bar style={ { blockSize: `${ share * 160 }px` } } />
								</dd>
							</div>
						) ) }
					</dl>
				</div>
			);
		case 'search':
			return (
				<div className="newspack-ai-example__search">
					<div data-part>
						<Badge intent="none">{ __( 'Before', 'botcreds-agent-access' ) }</Badge>
						<del>{ result.before }</del>
					</div>
					<div data-part>
						<Badge intent="stable">{ __( 'After', 'botcreds-agent-access' ) }</Badge>
						<ins>{ result.after }</ins>
						<p>{ result.description }</p>
					</div>
				</div>
			);
		case 'draft':
			return (
				<div className="newspack-ai-example__draft">
					<Stack gap="sm" align="center" data-part>
						<Badge intent="draft">{ __( 'Draft', 'botcreds-agent-access' ) }</Badge>
						{ result.saved }
					</Stack>
					<strong data-part>{ result.heading }</strong>
					<p data-part>{ result.text }</p>
				</div>
			);
	}
};

// Each part starts halfway through the entrance of the one before it.
const STEP = DURATION_REVEAL / 2;

/**
 * Play a conversation: the question arrives a word at a time, then the answer, then what it made on the site.
 *
 * @param root The example.
 */
const play = ( root: HTMLElement ) => {
	const isReduced = prefersReducedMotion();
	const fade = { duration: DURATION_REVEAL, easing: isReduced ? EASE_COLOR : EASE_OUT, fill: 'backwards' as const };
	const enter = ( part: Element | null, delay: number ) =>
		part?.animate(
			[
				{ opacity: 0, transform: isReduced ? 'none' : `translateY( ${ ENTER_OFFSET }px )` },
				{ opacity: 1, transform: 'none' },
			],
			{ ...fade, delay }
		);

	let delay = 0;
	enter( root.querySelector( '.newspack-ai-example__ask' ), delay );
	root.querySelectorAll( '.newspack-ai-example__word' ).forEach( word => {
		delay += DURATION_EXIT / 2;
		word.animate( [ { opacity: 0 }, { opacity: 1 } ], { duration: DURATION_COLOR, easing: EASE_COLOR, fill: 'backwards', delay } );
	} );

	delay += DURATION_REVEAL + STEP;
	enter( root.querySelector( '.newspack-ai-example__answer' ), delay );
	root.querySelectorAll( '[data-part]' ).forEach( part => {
		delay += STEP;
		enter( part, delay );
	} );
	if ( ! isReduced ) {
		root.querySelectorAll< HTMLElement >( '[data-bar]' ).forEach( bar =>
			bar.animate( [ { clipPath: 'inset( 100% 0 0 )' }, { clipPath: 'inset( 0 )' } ], {
				...fade,
				duration: travelDuration( bar.offsetHeight ),
				delay,
			} )
		);
	}
	enter( root.querySelector( '.newspack-ai-example__note' ), delay + STEP );
};

const Example = ( { job, isReviewed, isPlaying }: { job: JobId; isReviewed: boolean; isPlaying: boolean } ) => {
	const { ask, say, result, note } = JOBS[ job ];
	const root = useRef< HTMLDivElement >( null );
	// Only as it appears, so the example being left doesn't replay, and before it paints, so the end isn't seen first.
	useLayoutEffect( () => {
		if ( isPlaying && root.current ) {
			play( root.current );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	const missing = SETTINGS.missing[ job ];
	let hint = '';
	if ( missing ) {
		/* translators: %s: a plugin, such as Yoast SEO. */
		hint = sprintf( __( 'This job needs %s on your site.', 'botcreds-agent-access' ), missing );
	} else if ( isReviewed ) {
		hint = __( 'An administrator has to approve this job first.', 'botcreds-agent-access' );
	}
	return (
		<div ref={ root } className="newspack-ai-example">
			<div className="newspack-ai-example__chat">
				<p className="newspack-ai-example__ask">
					<span className="screen-reader-text">
						{ __( 'You ask:', 'botcreds-agent-access' ) } { ask }
					</span>
					<span aria-hidden="true">
						{ ask.split( /(?<= )/ ).map( ( word, index ) => (
							<span key={ index } className="newspack-ai-example__word">
								{ word }
							</span>
						) ) }
					</span>
				</p>
				<div className="newspack-ai-example__answer">
					<span className="newspack-ai-example__app">
						<Icon icon={ ai } />
					</span>
					<p>
						<span className="screen-reader-text">{ __( 'It answers:', 'botcreds-agent-access' ) } </span>
						{ say }
					</p>
				</div>
				<p className="newspack-ai-example__note">
					<Icon icon={ check } size={ 24 } />
					<span>
						{ note }
						{ hint && <> { hint }</> }
					</span>
				</p>
			</div>
			<div className="newspack-ai-example__window">
				<div className="newspack-ai-example__bar">
					<i />
					<i />
					<i />
					<span>{ PUBLICATION }</span>
				</div>
				<Result result={ result } />
			</div>
		</div>
	);
};

/**
 * What people can ask their AI app for, one example per job: the chat, then what it leads to on the site. Plays when
 * a job is picked, and at once for someone with nothing connected.
 *
 * @param props          Component props.
 * @param props.isIntro  Whether this is the welcome, which has its own heading.
 * @param props.reviewed Jobs that wait for an administrator.
 */
const Examples = ( { isIntro, reviewed }: { isIntro: boolean; reviewed: JobId[] } ) => {
	const [ current, setCurrent ] = useState< JobId >( EXAMPLES[ 0 ] );
	const [ hasPicked, setHasPicked ] = useState( false );
	return (
		<Stack direction="column" gap="xl">
			{ ! isIntro && (
				<Stack direction="column" gap="xs" align="center" style={ { textAlign: 'center' } }>
					{ /* eslint-disable-next-line jsx-a11y/heading-has-content -- content is supplied via the Text children through @wordpress/ui's render prop. */ }
					<Text variant="heading-xl" render={ <h2 /> }>
						{ __( 'Examples', 'botcreds-agent-access' ) }
					</Text>
					<Text variant="body-md" render={ <p /> }>
						{ __( 'A sample request for each job, and the kind of answer you’d get.', 'botcreds-agent-access' ) }
					</Text>
				</Stack>
			) }
			<Tabs.Root
				value={ current }
				onValueChange={ job => {
					setCurrent( job as JobId );
					setHasPicked( true );
				} }
			>
				<Stack direction="column" gap="xl">
					<Tabs.List className="newspack-ai-example-tabs" aria-label={ __( 'Examples', 'botcreds-agent-access' ) }>
						{ EXAMPLES.map( job => (
							<Tabs.Tab key={ job } value={ job }>
								<Stack gap="sm" align="center">
									<Icon icon={ JOB_ICONS[ job ] } />
									{ JOBS[ job ].title }
								</Stack>
							</Tabs.Tab>
						) ) }
					</Tabs.List>
					{ EXAMPLES.map( job => (
						<Tabs.Panel key={ job } value={ job }>
							<Example job={ job } isReviewed={ reviewed.includes( job ) } isPlaying={ isIntro || hasPicked } />
						</Tabs.Panel>
					) ) }
				</Stack>
			</Tabs.Root>
		</Stack>
	);
};

export default Examples;
