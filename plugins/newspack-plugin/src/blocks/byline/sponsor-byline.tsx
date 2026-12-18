/**
 * External dependencies
 */
import type { ReactNode } from 'react';

/**
 * WordPress dependencies
 */
import { Fragment } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { BylineSponsor } from './hooks/use-sponsor-byline';

type SponsorBylineProps = {
	sponsors: BylineSponsor[];
	plusAuthors: boolean;
};

const preventDefault = ( event: { preventDefault: () => void } ) => event.preventDefault();

const MaybeLink = ( { url, children }: { url: string; children: ReactNode } ) =>
	url ? (
		<a href={ url } target="_blank" rel="sponsored nofollow noreferrer" onClick={ preventDefault }>
			{ children }
		</a>
	) : (
		<>{ children }</>
	);

/**
 * Editor preview of the sponsor byline, with the markup the block renders on the front end.
 *
 * @param props             Component props.
 * @param props.sponsors    Sponsors.
 * @param props.plusAuthors Whether the author byline follows.
 * @return The sponsor byline.
 */
export function SponsorByline( { sponsors, plusAuthors }: SponsorBylineProps ) {
	const logos = sponsors.filter( sponsor => sponsor.logo?.src );
	return (
		<span className={ plusAuthors ? 'entry-sponsors plus-author' : 'entry-sponsors' }>
			{ logos.length > 0 && (
				<span className="sponsor-logos">
					{ logos.map( sponsor => (
						<MaybeLink key={ sponsor.name } url={ sponsor.url }>
							<img src={ sponsor.logo?.src } alt={ sponsor.name } width={ sponsor.logo?.width } height={ sponsor.logo?.height } />
						</MaybeLink>
					) ) }
				</span>
			) }
			<span className="byline sponsor-byline">
				{ `${ sponsors[ 0 ]?.byline ?? '' } ` }
				{ sponsors.map( ( sponsor, index ) => (
					<Fragment key={ sponsor.name }>
						<span className="author">
							<MaybeLink url={ sponsor.url }>{ sponsor.name }</MaybeLink>
						</span>
						{ index === sponsors.length - 2 && __( ' and ', 'newspack-plugin' ) }
						{ index < sponsors.length - 2 && __( ', ', 'newspack-plugin' ) }
					</Fragment>
				) ) }
			</span>
		</span>
	);
}
