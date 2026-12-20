/**
 * WordPress dependencies
 */
import type { APIFetchMiddleware, APIFetchOptions } from '@wordpress/api-fetch';
import { date, gmdate } from '@wordpress/date';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { LoopPost } from '../context';
import { SAMPLE_AUTHORS, SAMPLE_STORIES, SampleAuthor, SampleStory } from './stories';

// Negative IDs can never belong to a real post, media item or user, so the
// sample records never shadow site content in the shared core-data store.
const POST_ID_BASE = -1000;
const MEDIA_ID_BASE = -2000;
const USER_ID_BASE = -3000;

const SAMPLE_DOMAIN = 'https://yourgroovydomain.com';

const getAssetsUrl = (): string => `${ window.newspack_content_blocks_data?.assets_path ?? '' }/content-loop-previews`;

const getImageUrl = ( story: SampleStory ): string => `${ getAssetsUrl() }/${ story.image }.webp`;

const getAuthorId = ( author: SampleAuthor ): number => USER_ID_BASE - SAMPLE_AUTHORS.indexOf( author ) - 1;

const getAvatarUrl = ( author: SampleAuthor ): string => `${ getAssetsUrl() }/avatar-${ author.slug }.svg`;

const getUserRecord = ( author: SampleAuthor ) => {
	const avatar = getAvatarUrl( author );
	return {
		id: getAuthorId( author ),
		name: author.name,
		slug: author.slug,
		description: '',
		link: `${ SAMPLE_DOMAIN }/author/${ author.slug }/`,
		avatar_urls: { 24: avatar, 48: avatar, 96: avatar },
	};
};

const getMediaRecord = ( index: number ) => {
	const story = SAMPLE_STORIES[ index ];
	const url = getImageUrl( story );
	return {
		id: MEDIA_ID_BASE - index - 1,
		type: 'attachment',
		media_type: 'image',
		mime_type: 'image/webp',
		alt_text: story.alt,
		source_url: url,
		caption: { raw: '', rendered: '' },
		title: { raw: story.alt, rendered: story.alt },
		media_details: { width: 480, height: 360, sizes: { full: { source_url: url, width: 480, height: 360 } } },
	};
};

const getPostRecord = ( index: number, now: number ) => {
	const story = SAMPLE_STORIES[ index ];
	const timestamp = now - story.hoursAgo * 3600 * 1000;
	const sponsorByline = story.sponsor
		? { show_authors: false, sponsors: [ { name: story.sponsor, url: '', byline: __( 'Sponsored by', 'newspack-content-blocks' ), logo: null } ] }
		: null;
	return {
		id: POST_ID_BASE - index - 1,
		type: 'post',
		post_type: 'post',
		status: 'publish',
		format: 'standard',
		sticky: false,
		slug: story.slug,
		link: `${ SAMPLE_DOMAIN }/${ story.slug }/`,
		date: date( 'Y-m-d\\TH:i:s', timestamp, undefined ),
		date_gmt: gmdate( 'Y-m-d\\TH:i:s', timestamp ),
		modified: date( 'Y-m-d\\TH:i:s', timestamp, undefined ),
		title: { raw: story.title, rendered: story.title },
		excerpt: { raw: story.excerpt, rendered: `<p>${ story.excerpt }</p>`, protected: false },
		content: { raw: '', rendered: '', protected: false },
		author: getAuthorId( story.author ),
		featured_media: MEDIA_ID_BASE - index - 1,
		categories: [],
		tags: [],
		meta: {},
		newspack_post_sponsors: story.sponsor ? [ { flag: __( 'Sponsored', 'newspack-content-blocks' ) as string } ] : ( false as const ),
		newspack_sponsors_show_categories: false,
		newspack_category_info: story.category,
		newspack_tag_labels: story.tagLabels ? story.tagLabels.map( flag => ( { flag } ) ) : ( false as const ),
		newspack_sponsor_byline: sponsorByline,
	};
};

/**
 * Sample posts for a Content Loop shown as a preview. `offset` skips the
 * stories that loops earlier in the same preview already show, as
 * deduplication does on the page.
 *
 * @param count  Number of posts.
 * @param offset Index of the first story.
 * @param now    Timestamp the sample dates count back from.
 * @return Posts in the shape the loop's item blocks read.
 */
export const getSamplePosts = ( count: number, offset = 0, now = Date.now() ): LoopPost[] =>
	Array.from( { length: Math.max( 0, count ) }, ( _, position ) => {
		const index = ( offset + position ) % SAMPLE_STORIES.length;
		const post = getPostRecord( index, now );
		return { id: post.id, type: 'post', post };
	} );

/**
 * Whether a post ID is one of the sample posts.
 *
 * @param id Post ID.
 */
export const isSamplePostId = ( id: unknown ): boolean => typeof id === 'number' && id < POST_ID_BASE && id >= POST_ID_BASE - SAMPLE_STORIES.length;

const SAMPLE_PATH = /^\/wp\/v2\/(posts|media|users)\/(-\d+)(?:[/?]|$)/;

/**
 * The REST record a sample ID stands for, or undefined when the path is not a
 * sample record's.
 *
 * @param path REST path, such as `/wp/v2/posts/-1001?context=edit`.
 * @param now  Timestamp the sample dates count back from.
 */
export const getSampleRecord = ( path: string, now = Date.now() ): Record< string, unknown > | undefined => {
	const match = SAMPLE_PATH.exec( path );
	if ( ! match ) {
		return undefined;
	}
	const id = Number( match[ 2 ] );
	if ( match[ 1 ] === 'posts' ) {
		const index = POST_ID_BASE - id - 1;
		return SAMPLE_STORIES[ index ] ? getPostRecord( index, now ) : undefined;
	}
	if ( match[ 1 ] === 'media' ) {
		const index = MEDIA_ID_BASE - id - 1;
		return SAMPLE_STORIES[ index ] ? getMediaRecord( index ) : undefined;
	}
	const author = SAMPLE_AUTHORS[ USER_ID_BASE - id - 1 ];
	return author ? getUserRecord( author ) : undefined;
};

/**
 * Answers requests for sample records from memory, so the item blocks in a
 * preview (title, image, byline, date) load them through core-data like any
 * post, without a request to the server.
 *
 * @param options API fetch options.
 * @param next    Next middleware.
 */
export const sampleRecordsMiddleware: APIFetchMiddleware = ( options: APIFetchOptions, next ) => {
	const record = options.path ? getSampleRecord( options.path ) : undefined;
	if ( ! record ) {
		return next( options );
	}
	const isRead = ! options.method || options.method === 'GET' || options.method === 'OPTIONS';
	const body = options.method === 'OPTIONS' ? {} : record;
	if ( options.parse === false ) {
		return Promise.resolve(
			new window.Response( JSON.stringify( body ), {
				status: isRead ? 200 : 403,
				headers: { 'Content-Type': 'application/json', Allow: 'GET' },
			} )
		);
	}
	return isRead ? Promise.resolve( body ) : Promise.reject( { code: 'rest_forbidden', message: '' } );
};
