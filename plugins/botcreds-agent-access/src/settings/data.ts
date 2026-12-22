/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

declare global {
	interface Window {
		newspackAiSettings: {
			imagesUrl: string;
			// wp_localize_script hands scalars over as strings: '1' or ''.
			isAdmin: boolean | string;
			hasAny: boolean | string;
			missing: Partial< Record< JobId, string > >;
		};
	}
}

export const SETTINGS = {
	...window.newspackAiSettings,
	isAdmin: !! window.newspackAiSettings.isAdmin,
	// Whether the person, or for an administrator anyone, had a connection when the page loaded.
	hasAny: !! window.newspackAiSettings.hasAny,
};

export type JobId = 'look' | 'revenue' | 'build' | 'titles' | 'custom';
export type AppId = 'claude' | 'chatgpt';

export const APPS: Record< AppId, string > = { claude: 'Claude', chatgpt: 'ChatGPT' };

export const APP_IDS = Object.keys( APPS ) as AppId[];

/** Where each app's chat is. */
export const APP_URLS: Record< AppId, string > = { claude: 'https://claude.ai/new', chatgpt: 'https://chatgpt.com/' };

export const appName = ( app: AppId | '' ): string => ( app ? APPS[ app ] : __( 'AI app', 'botcreds-agent-access' ) );

/* translators: %s: an AI app, such as Claude. */
export const openLabel = ( app: AppId ): string => sprintf( __( 'Open %s', 'botcreds-agent-access' ), APPS[ app ] );

/**
 * What a person whose connection isn't approved yet needs to know.
 *
 * @param job The connection's job.
 */
export const pendingHint = ( job: JobId ): string =>
	'revenue' === job
		? __( 'An administrator needs to approve this connection before it can see orders.', 'botcreds-agent-access' )
		: __(
				'An administrator needs to approve this connection before it can change anything. Until then, it can only read your site.',
				'botcreds-agent-access'
		  );

export type Publishing = 'draft' | 'pending' | 'allow';

export type Connection = {
	id: string;
	user: string;
	// Empty for a connection made without choosing an app, such as on a profile screen.
	app: AppId | '';
	person: string;
	// Only in the list, and empty when the site doesn't show avatars.
	avatar?: string;
	job: JobId;
	everything: boolean;
	publishing: Publishing | 'none';
	status: 'pending' | 'active';
	lastUsed: string | null;
};

/** One connection, as the screens that change it read it. */
export type Details = Connection & { types: string[]; extra: boolean };

/** What the person asking may give a connection. */
export type Options = {
	jobs: JobId[];
	// Jobs that wait for an administrator, whatever the site's own approval setting.
	reviewed: JobId[];
	everything: boolean;
	publish: boolean;
	types: { value: string; label: string }[];
};

/** Jobs with settings of their own to change after connecting. */
export const EDITABLE_JOBS: JobId[] = [ 'build', 'custom' ];

/** A job and its choices, as the screens send them. */
export type Choice = { job: JobId; types: string[]; everything: boolean; publishing: Publishing };

export const choiceOf = ( details: Details ): Choice => ( {
	job: details.job,
	types: details.types,
	everything: details.everything,
	publishing: 'none' === details.publishing ? 'draft' : details.publishing,
} );

export type Job = {
	title: string;
	// One line on its card.
	description: string;
	ask: string;
	say: string;
	result:
		| { type: 'stories'; stories: [ title: string, section: string ][] }
		| { type: 'form'; heading: string; fields: string[]; button: string }
		| { type: 'report'; change: string; detail: string; bars: [ label: string, value: string, share: number ][] }
		| { type: 'search'; before: string; after: string; description: string }
		| { type: 'draft'; heading: string; saved: string; text: string };
	note: string;
};

/** The jobs a connection can be given, each with an example of what to ask for. */
export const JOBS: Record< JobId, Job > = {
	look: {
		title: __( 'Look things up', 'botcreds-agent-access' ),
		description: __( 'Search your archive and ask questions about your coverage.', 'botcreds-agent-access' ),
		ask: __( 'What have we published about flooding lately?', 'botcreds-agent-access' ),
		say: __(
			'Here are your latest four: two on the Fell Street culverts, one on creek gauges and a guide for readers.',
			'botcreds-agent-access'
		),
		result: {
			type: 'stories',
			stories: [
				[
					__( 'Fell Street culvert bids come in $1.5 million over the estimate', 'botcreds-agent-access' ),
					__( 'News', 'botcreds-agent-access' ),
				],
				[
					__( 'New creek gauges buy Northgate a head start on flash floods', 'botcreds-agent-access' ),
					__( 'Science', 'botcreds-agent-access' ),
				],
				[ __( 'City commits $8.2 million to replace Fell Street culverts', 'botcreds-agent-access' ), __( 'News', 'botcreds-agent-access' ) ],
				[ __( 'What to do before the Kettle River rises', 'botcreds-agent-access' ), __( 'News', 'botcreds-agent-access' ) ],
			],
		},
		note: __( 'It read your published stories. It didn’t change anything.', 'botcreds-agent-access' ),
	},
	revenue: {
		title: __( 'Report on revenue', 'botcreds-agent-access' ),
		description: __( 'Turn orders into a report. It can see customer details.', 'botcreds-agent-access' ),
		ask: __( 'Compare October and November membership revenue.', 'botcreds-agent-access' ),
		say: __( 'November was up 1.7%, or $1,192.', 'botcreds-agent-access' ),
		result: {
			type: 'report',
			change: '+1.7%',
			detail: __( '$1,192 more than October', 'botcreds-agent-access' ),
			bars: [
				[ __( 'October', 'botcreds-agent-access' ), '$72,180', 0.984 ],
				[ __( 'November', 'botcreds-agent-access' ), '$73,372', 1 ],
			],
		},
		note: __( 'It looked up your orders. It didn’t change anything.', 'botcreds-agent-access' ),
	},
	build: {
		title: __( 'Build something new', 'botcreds-agent-access' ),
		description: __( 'Make maps, charts, forms and interactive pages.', 'botcreds-agent-access' ),
		ask: __( 'Make a form where readers can tell us about flooding on their street.', 'botcreds-agent-access' ),
		say: __( 'Here’s your form. I put it on a draft page so you can check it first.', 'botcreds-agent-access' ),
		result: {
			type: 'form',
			heading: __( 'Has your street flooded?', 'botcreds-agent-access' ),
			fields: [
				__( 'Your name', 'botcreds-agent-access' ),
				__( 'Your street', 'botcreds-agent-access' ),
				__( 'What happened?', 'botcreds-agent-access' ),
			],
			button: __( 'Send', 'botcreds-agent-access' ),
		},
		note: __( 'Readers won’t see the page until you publish it.', 'botcreds-agent-access' ),
	},
	titles: {
		title: __( 'Improve search titles', 'botcreds-agent-access' ),
		description: __( 'Write better titles and descriptions for search engines.', 'botcreds-agent-access' ),
		ask: __( 'Shorten any search title over 60 characters.', 'botcreds-agent-access' ),
		say: __( 'I found 15 long ones and shortened them. Here’s the first.', 'botcreds-agent-access' ),
		result: {
			type: 'search',
			before: __( 'At this pace, Riverbend needs 40 years to replace its lead…', 'botcreds-agent-access' ),
			after: __( 'Riverbend needs 40 years to replace its lead pipes', 'botcreds-agent-access' ),
			description: __( 'Riverbend’s water utility counts about 6,400 lead service lines and replaced 160 last year.', 'botcreds-agent-access' ),
		},
		note: __( 'It changed the search titles. Your headlines and stories are the same.', 'botcreds-agent-access' ),
	},
	custom: {
		title: __( 'Do a custom job', 'botcreds-agent-access' ),
		description: __( 'Choose what it can change, such as posts, pages or images.', 'botcreds-agent-access' ),
		ask: __( 'Draft a story from my notes on tonight’s council meeting.', 'botcreds-agent-access' ),
		say: __( 'Here’s a draft. I saved it so you can check it before anyone sees it.', 'botcreds-agent-access' ),
		result: {
			type: 'draft',
			heading: __( 'City commits $8.2 million to replace Fell Street culverts', 'botcreds-agent-access' ),
			saved: __( 'Saved a minute ago', 'botcreds-agent-access' ),
			text: __(
				'Riverbend will spend $8.2 million to replace the 1961 culverts under Fell Street, the chokepoint behind Northgate’s repeated flash floods.',
				'botcreds-agent-access'
			),
		},
		note: __( 'This connection saves what it writes as a draft. Nothing was published.', 'botcreds-agent-access' ),
	},
};

/**
 * What a connection can do to the site, in plain words, so nobody has to open it to find out who can publish.
 *
 * @param item            The connection.
 * @param item.job        Its job.
 * @param item.everything Whether it can change anything its person can.
 * @param item.publishing What happens to its posts.
 */
export const reachOf = ( item: { job: JobId; everything: boolean; publishing: Publishing | 'none' } ): string => {
	const { job, everything, publishing } = item;
	if ( everything ) {
		switch ( publishing ) {
			case 'allow':
				return __( 'Can change anything the account can. Publishes without review.', 'botcreds-agent-access' );
			case 'pending':
				return __( 'Can change anything the account can. Sends posts for review.', 'botcreds-agent-access' );
			default:
				return __( 'Can change anything the account can. Saves posts as drafts.', 'botcreds-agent-access' );
		}
	}
	switch ( publishing ) {
		case 'allow':
			return __( 'Publishes posts without review.', 'botcreds-agent-access' );
		case 'pending':
			return __( 'Sends posts for review. An editor publishes.', 'botcreds-agent-access' );
		case 'draft':
			return __( 'Saves posts as drafts. A person publishes.', 'botcreds-agent-access' );
		default:
			if ( 'titles' === job ) {
				return __( 'Changes search titles. Can’t publish.', 'botcreds-agent-access' );
			}
			return 'revenue' === job
				? __( 'Reads orders and customer details. Can’t change anything.', 'botcreds-agent-access' )
				: __( 'Reads your site. Can’t change anything.', 'botcreds-agent-access' );
	}
};
