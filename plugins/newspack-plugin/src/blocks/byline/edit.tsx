/**
 * External dependencies
 */
import clsx from 'clsx';
import PropTypes from 'prop-types';

/**
 * WordPress dependencies
 */
import { __, _x } from '@wordpress/i18n';
import { useBlockProps } from '@wordpress/block-editor';
import { Spinner } from '@wordpress/components';

/**
 * Internal dependencies
 */
import './style.scss';
import { parseBylineForDisplay, formatAuthorsList, formatSponsorsList } from './utils';
import { useCustomByline } from '../../shared/hooks/use-custom-byline';
import { useCoAuthors } from '../../shared/hooks/use-coauthors';
import { useDefaultAuthor } from './hooks/use-default-author';
import { useBylineSponsors, sponsorsReplaceAuthors } from '../../shared/hooks/use-byline-sponsors';
import { BylineInspectorControls } from './inspector';
import type { BylineAttributes } from './inspector';

/**
 * Props for the Byline block edit component.
 */
type BylineEditProps = {
	/** Block attributes. */
	attributes: BylineAttributes;
	/** Block context. */
	context: {
		postId?: number;
		postType?: string;
	};
	/** Set attributes function. */
	setAttributes: ( attributes: Partial< BylineAttributes > ) => void;
};

/**
 * Edit component for the byline block.
 *
 * @param props               Component props.
 * @param props.attributes    Block attributes.
 * @param props.context       Block context.
 * @param props.setAttributes Set attributes function.
 * @return Edit component.
 */
export default function Edit( { attributes, context, setAttributes }: BylineEditProps ) {
	const { postId, postType = 'post' } = context;
	const blockProps = useBlockProps();

	const { bylineActive, bylineContent } = useCustomByline( postId, postType );
	const { authors: coAuthors, isCapAvailable } = useCoAuthors( postId, postType );
	const { authorDetails: defaultAuthor, isLoading: isLoadingAuthor } = useDefaultAuthor( postId, postType );
	const sponsors = useBylineSponsors( postId, postType );

	const showsAuthors = ! sponsorsReplaceAuthors( sponsors );
	const isCustomByline = Boolean( bylineActive && bylineContent );
	const hasCoAuthors = isCapAvailable && coAuthors?.length > 0;
	const prefix = attributes.prefix?.trim();

	if ( showsAuthors && ! isCustomByline && ! hasCoAuthors && isLoadingAuthor ) {
		return (
			<div { ...blockProps }>
				<Spinner />
			</div>
		);
	}

	let authorByline = null;
	if ( showsAuthors && isCustomByline ) {
		authorByline = <span className="byline">{ parseBylineForDisplay( bylineContent ) }</span>;
	} else if ( showsAuthors && hasCoAuthors ) {
		authorByline = (
			<span className="byline">
				{ prefix && `${ prefix } ` }
				{ formatAuthorsList( coAuthors, attributes.linkToAuthorArchive ) }
			</span>
		);
	} else if ( showsAuthors ) {
		const authorName = defaultAuthor?.name || __( 'Author Name', 'newspack-plugin' );
		authorByline = (
			<span className="byline">
				{ prefix && `${ prefix } ` }
				<span className="author vcard">
					{ attributes.linkToAuthorArchive ? (
						<a href="#author-link" onClick={ e => e.preventDefault() } className="url fn n">
							{ authorName }
						</a>
					) : (
						<span className="fn n">{ authorName }</span>
					) }
				</span>
			</span>
		);
	}

	const sponsorLabel = sponsors?.sponsors[ 0 ]?.byline.trim();
	const sponsorByline = sponsors ? (
		<span className="byline sponsor-byline">
			{ sponsorLabel && `${ sponsorLabel } ` }
			{ formatSponsorsList( sponsors.sponsors ) }
		</span>
	) : null;

	return (
		<>
			<BylineInspectorControls attributes={ attributes } setAttributes={ setAttributes } isCustomByline={ showsAuthors && isCustomByline } />
			<div { ...blockProps } className={ clsx( blockProps.className, sponsorByline && 'is-sponsored' ) }>
				{ authorByline }
				{ authorByline && sponsorByline && (
					<>
						{ ' ' }
						<span className="byline-separator" aria-hidden="true">
							{ _x( '·', 'separates the author and sponsor bylines', 'newspack-plugin' ) }
						</span>{ ' ' }
					</>
				) }
				{ sponsorByline }
			</div>
		</>
	);
}

Edit.propTypes = {
	attributes: PropTypes.shape( {
		prefix: PropTypes.string,
		linkToAuthorArchive: PropTypes.bool,
	} ).isRequired,
	context: PropTypes.shape( {
		postId: PropTypes.number,
		postType: PropTypes.string,
	} ).isRequired,
	setAttributes: PropTypes.func.isRequired,
};
