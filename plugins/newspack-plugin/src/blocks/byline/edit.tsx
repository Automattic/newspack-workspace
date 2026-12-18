/**
 * External dependencies
 */
import PropTypes from 'prop-types';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { useBlockProps } from '@wordpress/block-editor';
import { Spinner } from '@wordpress/components';

/**
 * Internal dependencies
 */
import './style.scss';
import { parseBylineForDisplay, formatAuthorsList } from './utils';
import { useCustomByline } from '../../shared/hooks/use-custom-byline';
import { useCoAuthors } from '../../shared/hooks/use-coauthors';
import { useDefaultAuthor } from './hooks/use-default-author';
import { useSponsorByline } from './hooks/use-sponsor-byline';
import { SponsorByline } from './sponsor-byline';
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

	// Get custom byline data.
	const { bylineActive, bylineContent } = useCustomByline( postId, postType );

	// Get CoAuthors Plus authors.
	const { authors: coAuthors, isCapAvailable } = useCoAuthors( postId, postType );

	// Get default WordPress author.
	const { authorDetails: defaultAuthor, isLoading: isLoadingAuthor } = useDefaultAuthor( postId, postType );

	const sponsorByline = useSponsorByline( postId, postType, Boolean( attributes.showSponsors ) );
	const sponsorPreview = sponsorByline ? <SponsorByline sponsors={ sponsorByline.sponsors } plusAuthors={ sponsorByline.show_authors } /> : null;

	if ( sponsorByline && ! sponsorByline.show_authors ) {
		return (
			<>
				<BylineInspectorControls attributes={ attributes } setAttributes={ setAttributes } isCustomByline={ false } />
				<div { ...blockProps }>{ sponsorPreview }</div>
			</>
		);
	}

	// Determine which byline to show.
	const isCustomByline = bylineActive && bylineContent;
	const hasCoAuthors = isCapAvailable && coAuthors?.length > 0;

	// Loading state - show spinner while fetching default author (only when CAP has no authors).
	if ( ! isCustomByline && ! hasCoAuthors && isLoadingAuthor ) {
		return (
			<div { ...blockProps }>
				<Spinner />
			</div>
		);
	}

	// Render custom byline.
	if ( isCustomByline ) {
		const parsedByline = parseBylineForDisplay( bylineContent );
		return (
			<>
				<BylineInspectorControls attributes={ attributes } setAttributes={ setAttributes } isCustomByline={ true } />
				<div { ...blockProps }>
					{ sponsorPreview }
					<span className="byline">{ parsedByline }</span>
				</div>
			</>
		);
	}

	// Render CoAuthors Plus byline.
	if ( hasCoAuthors ) {
		return (
			<>
				<BylineInspectorControls attributes={ attributes } setAttributes={ setAttributes } isCustomByline={ false } />
				<div { ...blockProps }>
					{ sponsorPreview }
					<span className="byline">
						{ attributes.prefix?.trim() && `${ attributes.prefix.trim() } ` }
						{ formatAuthorsList( coAuthors, attributes.linkToAuthorArchive ) }
					</span>
				</div>
			</>
		);
	}

	// Render default WordPress author, or placeholder if no author found.
	const authorName = defaultAuthor?.name || __( 'Author Name', 'newspack-plugin' );
	return (
		<>
			<BylineInspectorControls attributes={ attributes } setAttributes={ setAttributes } isCustomByline={ false } />
			<div { ...blockProps }>
				{ sponsorPreview }
				<span className="byline">
					{ attributes.prefix?.trim() && `${ attributes.prefix.trim() } ` }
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
			</div>
		</>
	);
}

Edit.propTypes = {
	attributes: PropTypes.shape( {
		prefix: PropTypes.string,
		linkToAuthorArchive: PropTypes.bool,
		showSponsors: PropTypes.bool,
	} ).isRequired,
	context: PropTypes.shape( {
		postId: PropTypes.number,
		postType: PropTypes.string,
	} ).isRequired,
	setAttributes: PropTypes.func.isRequired,
};
