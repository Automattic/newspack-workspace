/**
 * External dependencies
 */
import type { ReactNode } from 'react';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { useBlockProps } from '@wordpress/block-editor';
import { Fragment } from '@wordpress/element';
import { decodeEntities } from '@wordpress/html-entities';

/**
 * Internal dependencies
 */
import { useLoopPost } from '../content-loop/context';
import { EmptyLabel } from '../content-loop/empty-label';
import { getSponsorByline, hasSponsorBylineData } from '../content-loop/sponsor-byline';
import type { BylineSponsor } from '../content-loop/sponsor-byline';

type EditProps = { context: { postId?: number }; isSelected: boolean };

const preventDefault = ( event: { preventDefault: () => void } ) => event.preventDefault();

const MaybeLink = ( { url, children }: { url: string; children: ReactNode } ) =>
	url ? (
		<a href={ url } target="_blank" rel="sponsored nofollow noreferrer" onClick={ preventDefault }>
			{ children }
		</a>
	) : (
		<>{ children }</>
	);

const SAMPLE: BylineSponsor[] = [
	{ name: __( 'Sponsor Name', 'newspack-content-blocks' ), url: '', byline: __( 'Sponsored by', 'newspack-content-blocks' ), logo: null },
];

const Edit = ( { context: { postId }, isSelected }: EditProps ) => {
	const post = useLoopPost( postId );
	const sponsorByline = getSponsorByline( post );
	const blockProps = useBlockProps( { className: sponsorByline?.show_authors ? 'entry-sponsors plus-author' : 'entry-sponsors' } );
	if ( hasSponsorBylineData( post ) && ! sponsorByline ) {
		return (
			<EmptyLabel blockProps={ blockProps } isSelected={ isSelected } note={ __( "This post isn't sponsored.", 'newspack-content-blocks' ) } />
		);
	}
	const sponsors = ( sponsorByline?.sponsors ?? SAMPLE ).map( sponsor => ( {
		...sponsor,
		name: decodeEntities( sponsor.name ),
		byline: decodeEntities( sponsor.byline ),
	} ) );
	const logos = sponsors.filter( sponsor => sponsor.logo?.src );
	return (
		<div { ...blockProps }>
			{ logos.length > 0 && (
				<span className="sponsor-logos">
					{ logos.map( ( sponsor, index ) => (
						<MaybeLink key={ index } url={ sponsor.url }>
							<img src={ sponsor.logo?.src } alt={ sponsor.name } width={ sponsor.logo?.width } height={ sponsor.logo?.height } />
						</MaybeLink>
					) ) }
				</span>
			) }
			<span className="byline sponsor-byline">
				{ `${ sponsors[ 0 ].byline } ` }
				{ sponsors.map( ( sponsor, index ) => (
					<Fragment key={ index }>
						<span className="author">
							<MaybeLink url={ sponsor.url }>{ sponsor.name }</MaybeLink>
						</span>
						{ index === sponsors.length - 2 && ` ${ __( 'and', 'newspack-content-blocks' ) } ` }
						{ index < sponsors.length - 2 && `${ __( ',', 'newspack-content-blocks' ) } ` }
					</Fragment>
				) ) }
			</span>
		</div>
	);
};

export default Edit;
