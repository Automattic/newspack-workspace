/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

declare global {
	interface Window {
		newspackAiSettings: {
			imagesUrl: string;
			// wp_localize_script hands scalars over as strings: '1' or ''.
			isAdmin: boolean | string;
		};
	}
}

export const SETTINGS = { ...window.newspackAiSettings, isAdmin: !! window.newspackAiSettings.isAdmin };

export type JobId = 'look' | 'revenue' | 'build' | 'titles' | 'custom';
export type AppId = 'claude' | 'chatgpt';

export const APPS: Record< AppId, string > = { claude: 'Claude', chatgpt: 'ChatGPT' };

export type Publishing = 'draft' | 'pending' | 'allow';

export type Connection = {
	id: string;
	uuid: string;
	person: string;
	job: JobId;
	everything: boolean;
	publishing: Publishing | 'none';
	status: 'pending' | 'active';
	connected: string;
	lastUsed: string | null;
};

/** One connection, as the screens that change it read it. */
export type Details = Connection & { types: string[]; extra: boolean; dropsExtra: Record< JobId, boolean > };

/** What the person asking may give a connection. */
export type Options = {
	jobs: JobId[];
	everything: boolean;
	publish: boolean;
	types: { value: string; label: string }[];
};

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
	description: string;
	ask: string;
	say: string;
	result: { heading?: string; items: string[] } | { stats: [ string, string ][] };
	note: string;
};

export const jobImage = ( job: JobId ): string => `${ SETTINGS.imagesUrl }${ job }.svg`;

/** The examples on the start screen. Each is a job a connection can be given. */
export const JOBS: Record< JobId, Job > = {
	look: {
		title: __( 'Look things up', 'botcreds-agent-access' ),
		description: __( 'Search your archive and ask questions about your coverage.', 'botcreds-agent-access' ),
		ask: __( 'What have we published about ambulances?', 'botcreds-agent-access' ),
		say: __( 'You’ve published four stories about ambulances: two investigations, an explainer and a short news item.', 'botcreds-agent-access' ),
		result: {
			items: [
				__( 'Ambulances missed the county’s standard on a third of calls', 'botcreds-agent-access' ),
				__( 'County rebids ambulance contract with a new station', 'botcreds-agent-access' ),
				__( 'How ambulance response times are measured', 'botcreds-agent-access' ),
				__( 'A $1 lease puts the ambulance post in a highway garage', 'botcreds-agent-access' ),
			],
		},
		note: __( 'It read your published stories. It didn’t change anything.', 'botcreds-agent-access' ),
	},
	revenue: {
		title: __( 'Report on revenue', 'botcreds-agent-access' ),
		description: __( 'Turn orders and subscriptions into a report you can share.', 'botcreds-agent-access' ),
		ask: __( 'Compare October and November subscription revenue.', 'botcreds-agent-access' ),
		say: __( 'November was up 1.7%, or $1,192.', 'botcreds-agent-access' ),
		result: {
			stats: [
				[ __( 'October', 'botcreds-agent-access' ), '$72,180' ],
				[ __( 'November', 'botcreds-agent-access' ), '$73,372' ],
			],
		},
		note: __( 'It looked up your orders. It didn’t change anything.', 'botcreds-agent-access' ),
	},
	build: {
		title: __( 'Build something new', 'botcreds-agent-access' ),
		description: __( 'Make maps, charts, forms and interactive pages. You publish them.', 'botcreds-agent-access' ),
		ask: __( 'Make a form where readers can tell us about a long ambulance wait.', 'botcreds-agent-access' ),
		say: __( 'Here’s your form. I put it on a draft page so you can check it first.', 'botcreds-agent-access' ),
		result: {
			heading: __( 'Tell us about a long ambulance wait', 'botcreds-agent-access' ),
			items: [
				__( 'Your name', 'botcreds-agent-access' ),
				__( 'Where were you?', 'botcreds-agent-access' ),
				__( 'What happened?', 'botcreds-agent-access' ),
			],
		},
		note: __( 'Readers won’t see the page until you publish it.', 'botcreds-agent-access' ),
	},
	titles: {
		title: __( 'Improve search titles', 'botcreds-agent-access' ),
		description: __( 'Write better titles and descriptions for search engines.', 'botcreds-agent-access' ),
		ask: __( 'Shorten any search title over 60 characters.', 'botcreds-agent-access' ),
		say: __( 'I found two long ones and shortened them.', 'botcreds-agent-access' ),
		result: {
			items: [
				__( 'Ambulance post moves into a highway garage for $1', 'botcreds-agent-access' ),
				__( 'The city will publish who owns its rentals', 'botcreds-agent-access' ),
			],
		},
		note: __( 'It changed the search titles. Your headlines and stories are the same.', 'botcreds-agent-access' ),
	},
	custom: {
		title: __( 'Something else', 'botcreds-agent-access' ),
		description: __(
			'These are only examples. Pick exactly what it can do, from drafting stories to uploading images.',
			'botcreds-agent-access'
		),
		ask: __( 'Draft a story from my notes on tonight’s council meeting.', 'botcreds-agent-access' ),
		say: __( 'Here’s a draft. I saved it so you can check it before anyone sees it.', 'botcreds-agent-access' ),
		result: {
			heading: __( 'Council delays the vote on the new budget', 'botcreds-agent-access' ),
			items: [ __( 'Draft, saved a minute ago', 'botcreds-agent-access' ) ],
		},
		note: __( 'This connection can only save drafts, because that’s all it was given. Nothing was published.', 'botcreds-agent-access' ),
	},
};

/** What the "Something else" picker offers. Revenue reads and search titles are jobs an administrator gives. */
export const AREAS = [
	[ __( 'Stories and pages', 'botcreds-agent-access' ), __( 'Write and edit drafts.', 'botcreds-agent-access' ) ],
	[ __( 'Images and files', 'botcreds-agent-access' ), __( 'Upload them to your media library.', 'botcreds-agent-access' ) ],
	[ __( 'Other content', 'botcreds-agent-access' ), __( 'Such as events or listings, when your site has them.', 'botcreds-agent-access' ) ],
];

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
				return __( 'Can change anything its person can, and publish on its own.', 'botcreds-agent-access' );
			case 'pending':
				return __( 'Can change anything its person can. Sends its posts for review.', 'botcreds-agent-access' );
			default:
				return __( 'Can change anything its person can. Saves its posts as drafts.', 'botcreds-agent-access' );
		}
	}
	switch ( publishing ) {
		case 'allow':
			return __( 'Can publish on its own.', 'botcreds-agent-access' );
		case 'pending':
			return __( 'Sends its posts for review. An editor publishes.', 'botcreds-agent-access' );
		case 'draft':
			return __( 'Saves drafts. A person publishes.', 'botcreds-agent-access' );
		default:
			return 'titles' === job
				? __( 'Changes search titles. Can’t publish.', 'botcreds-agent-access' )
				: __( 'Reads only. Can’t change anything.', 'botcreds-agent-access' );
	}
};
